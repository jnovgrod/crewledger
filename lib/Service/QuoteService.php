<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Service;

use OCA\CrewLedger\Db\Company;
use OCA\CrewLedger\Db\CompanyMapper;
use OCA\CrewLedger\Db\Job;
use OCA\CrewLedger\Db\JobMapper;
use OCA\CrewLedger\Db\PersonMapper;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception as DbException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\ITempManager;
use Psr\Log\LoggerInterface;

/**
 * Quotes: numbers (L26-0412), the quote folder in Estimating and its copy of the estimate template.
 *
 * CrewLedger is the master register: every quote number comes from one counter per company
 * per year, so numbers can't drift or repeat.
 */
class QuoteService {
	public const WORK_TYPES = ['fab' => 'Fabrication', 'mach' => 'Machining', 'mix' => 'Fab and machining', 'field' => 'Field'];

	public function __construct(
		private IDBConnection $db,
		private CompanyMapper $companies,
		private JobMapper $jobs,
		private PersonMapper $people,
		private SetupService $setup,
		private IRootFolder $root,
		private ITempManager $temp,
		private ITimeFactory $time,
		private LoggerInterface $logger,
	) {
	}

	// --- numbers -------------------------------------------------------------------

	/** The company's quote letter: its setting, else the first letter of its code (LT → L). */
	public static function prefix(Company $c): string {
		$p = strtoupper(trim((string)$c->getQuotePrefix()));
		if ($p === '') {
			$p = (string)preg_replace('/[^A-Z]/', '', strtoupper((string)$c->getCode()));
			$p = substr($p, 0, 1) ?: 'Q';
		}
		return $p;
	}

	/** Digits in the count: a company setting, 3 to 6 (default 4). */
	public static function digits(Company $c): int {
		$d = (int)$c->getQuoteDigits();
		return $d >= 3 && $d <= 6 ? $d : 4;
	}

	/** L + 26 + - + 0412, or LT + 26 + - + 201 with 3 digits */
	public static function format(string $prefix, int $year, int $n, int $digits = 4): string {
		return sprintf('%s%02d-%0' . $digits . 'd', $prefix, $year % 100, $n);
	}

	private static function fmt(Company $c, int $year, int $n): string {
		return self::format(self::prefix($c), $year, $n, self::digits($c));
	}

	/** @return array{prefix: string, yy: int, n: int}|null */
	public static function parse(string $number): ?array {
		if (!preg_match('/^([A-Z]{1,4})(\d{2})-(\d{3,6})$/', $number, $m)) {
			return null;
		}
		return ['prefix' => $m[1], 'yy' => (int)$m[2], 'n' => (int)$m[3]];
	}

	public function year(): int {
		return (int)$this->time->getDateTime()->format('Y');
	}

	/** The number the next new quote will get (nothing is reserved). */
	public function peekNext(Company $c, ?int $year = null): string {
		$year ??= $this->year();
		$n = $this->counterValue((int)$c->getId(), $year) ?? ($this->highestUsed($c, $year) + 1);
		while ($this->numberUsed($c, self::fmt($c, $year, $n))) {
			$n++;
		}
		return self::fmt($c, $year, $n);
	}

	/** Hand out the next quote number. Safe when two people add quotes at the same moment. */
	public function allocate(Company $c, ?int $year = null): string {
		$year ??= $this->year();
		$this->ensureCounter($c, $year);
		return $this->take($c, $year, 'quote', fn (int $v) => self::fmt($c, $year, $v));
	}

	/**
	 * Take the next value of a counter and return it formatted, skipping numbers already in use.
	 * Two people taking at once each get their own number: the update only succeeds on the value read.
	 *
	 * @param callable(int): string $format
	 */
	public function take(Company $c, int $year, string $kind, callable $format): string {
		for ($i = 0; $i < 200; $i++) {
			$v = (int)$this->counterValue((int)$c->getId(), $year, $kind);
			$qb = $this->db->getQueryBuilder();
			$qb->update('cl_counters')
				->set('next_value', $qb->createNamedParameter($v + 1, IQueryBuilder::PARAM_INT))
				->where($qb->expr()->eq('company_id', $qb->createNamedParameter($c->getId(), IQueryBuilder::PARAM_INT)))
				->andWhere($qb->expr()->eq('kind', $qb->createNamedParameter($kind)))
				->andWhere($qb->expr()->eq('year', $qb->createNamedParameter($year, IQueryBuilder::PARAM_INT)))
				->andWhere($qb->expr()->eq('next_value', $qb->createNamedParameter($v, IQueryBuilder::PARAM_INT)));
			if ($qb->executeStatement() !== 1) {
				continue; // someone else took it; try again
			}
			$number = $format($v);
			if (!$this->numberUsed($c, $number)) {
				return $number;
			}
		}
		throw new \RuntimeException('Could not get a free ' . $kind . ' number.');
	}

	/**
	 * Set where this year's numbering continues from, e.g. 101 after quotes numbered the old way.
	 *
	 * @return list<string> errors
	 */
	public function setNext(Company $c, int $next, ?int $year = null): array {
		$year ??= $this->year();
		if ($next < 1 || $next > 999999) {
			return ['The next quote number must be between 1 and 999999.'];
		}
		if ($this->numberUsed($c, self::fmt($c, $year, $next))) {
			return [self::fmt($c, $year, $next) . ' is already used.'];
		}
		$this->writeCounter($c, $year, 'quote', $next);
		return [];
	}

	/** Set a counter's next value, creating the counter if needed. */
	public function writeCounter(Company $c, int $year, string $kind, int $next): void {
		$this->ensureCounter($c, $year, $kind, $next);
		$qb = $this->db->getQueryBuilder();
		$qb->update('cl_counters')
			->set('next_value', $qb->createNamedParameter($next, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($c->getId(), IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('kind', $qb->createNamedParameter($kind)))
			->andWhere($qb->expr()->eq('year', $qb->createNamedParameter($year, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	public function counterValue(int $companyId, int $year, string $kind = 'quote'): ?int {
		$qb = $this->db->getQueryBuilder();
		$qb->select('next_value')->from('cl_counters')
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('kind', $qb->createNamedParameter($kind)))
			->andWhere($qb->expr()->eq('year', $qb->createNamedParameter($year, IQueryBuilder::PARAM_INT)));
		$r = $qb->executeQuery();
		$v = $r->fetchOne();
		$r->closeCursor();
		return $v === false ? null : (int)$v;
	}

	public function ensureCounter(Company $c, int $year, string $kind = 'quote', ?int $first = null): void {
		if ($this->counterValue((int)$c->getId(), $year, $kind) !== null) {
			return;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->insert('cl_counters')->values([
			'company_id' => $qb->createNamedParameter($c->getId(), IQueryBuilder::PARAM_INT),
			'kind' => $qb->createNamedParameter($kind),
			'year' => $qb->createNamedParameter($year, IQueryBuilder::PARAM_INT),
			'next_value' => $qb->createNamedParameter($first ?? ($this->highestUsed($c, $year) + 1), IQueryBuilder::PARAM_INT),
		]);
		try {
			$qb->executeStatement();
		} catch (DbException $e) {
			if ($e->getReason() !== DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw $e;
			}
		}
	}

	/** Highest counter already used this year by quotes in the new format (e.g. loaded from a file). */
	private function highestUsed(Company $c, int $year): int {
		$stem = sprintf('%s%02d-', self::prefix($c), $year % 100);
		$qb = $this->db->getQueryBuilder();
		$qb->select('number')->from('cl_jobs')
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($c->getId(), IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->like('number', $qb->createNamedParameter($this->db->escapeLikeParameter($stem) . '%')));
		$r = $qb->executeQuery();
		$max = 0;
		while (($num = $r->fetchOne()) !== false) {
			$p = self::parse((string)$num);
			if ($p !== null) {
				$max = max($max, $p['n']);
			}
		}
		$r->closeCursor();
		return $max;
	}

	public function numberUsed(Company $c, string $number): bool {
		return $this->jobs->findOneWhere(['company_id' => (int)$c->getId(), 'number' => $number]) !== null;
	}

	// --- adding a quote ------------------------------------------------------------

	/**
	 * Add a quote: check the form, take the next number, save, then make its folder and estimate.
	 * The quote is kept even if the folder can't be made; the office can retry the folder.
	 *
	 * @param array<string, mixed> $data company, customer (required); description, dueDate, estimatorId,
	 *                                   workType, sitePlace, siteState, salesRef, notes
	 * @return array{row: ?array<string, mixed>, errors: list<string>, notes: list<string>}
	 */
	public function create(array $data, string $uid): array {
		$allowed = ['companyId', 'customer', 'description', 'dueDate', 'estimatorId', 'workType', 'sitePlace', 'siteState', 'salesRef', 'salesRep', 'notes', 'prevailing', 'quoteDate', 'quoteValue', 'jobCode', 'siteCounty', 'quoteContact', 'quoteContactPhone'];
		$data = array_intersect_key($data, array_flip($allowed));
		$data += ['kind' => 'quote', 'status' => 'open'];
		$company = isset($data['companyId']) && $data['companyId'] !== '' ? $this->companies->getById((int)$data['companyId']) : null;
		$errors = [];
		if ($company === null) {
			$errors[] = 'Pick the company quoting.';
		}
		if (trim((string)($data['customer'] ?? '')) === '') {
			$errors[] = 'Enter the customer.';
		}
		// Check everything before taking a number, so a rejected form doesn't use one up.
		$errors = array_values(array_unique(array_merge($errors, $this->setup->validate('job', $data + ['number' => 'X']))));
		if ($errors !== []) {
			return ['row' => null, 'errors' => $errors, 'notes' => []];
		}
		/** @var Company $company */
		$data['number'] = $this->allocate($company);
		$r = $this->setup->save('job', $data, $uid);
		if ($r['errors'] !== []) {
			return ['row' => null, 'errors' => $r['errors'], 'notes' => []];
		}
		/** @var Job $job */
		$job = $this->jobs->getById((int)$r['row']['id']);
		$f = $this->ensureFolder($job, $uid);
		return ['row' => ($f['job'] ?? $job)->jsonSerialize(), 'errors' => [], 'notes' => $f['notes']];
	}

	// --- folder and estimate -------------------------------------------------------

	/** "L26-0412 Acme - Steel catwalk", with characters Files doesn't allow removed. */
	public static function folderName(Job $job): string {
		$name = trim((string)$job->getNumber() . ' ' . self::cleanName((string)$job->getCustomer()));
		$desc = self::cleanName((string)$job->getDescription());
		if ($desc !== '') {
			$name .= ' - ' . $desc;
		}
		$name = trim(mb_substr($name, 0, 150), ' .-');
		return $name !== '' ? $name : 'quote';
	}

	public static function cleanName(string $s): string {
		$s = (string)preg_replace('#[\\\\/:*?"<>|\x00-\x1F]+#', ' ', $s);
		$s = (string)preg_replace('/\.{2,}/', ' ', $s);
		return trim((string)preg_replace('/\s+/', ' ', $s), ' .');
	}

	/** A folder path a company can set: no "..", no characters Files doesn't allow. */
	public static function safePath(string $p): bool {
		return !str_contains($p, '..') && !preg_match('#[\\\\:*?"<>|\x00-\x1F]#', $p);
	}

	/**
	 * "Quote, Job Info, Pictures" → the names; null if any name isn't allowed.
	 *
	 * @return list<string>|null
	 */
	public static function subfolderNames(string $list): ?array {
		$out = [];
		foreach (explode(',', $list) as $n) {
			$n = trim($n);
			if ($n === '') {
				continue;
			}
			if ($n === '.' || str_contains($n, '..') || preg_match('#[/\\\\:*?"<>|\x00-\x1F]#', $n)) {
				return null;
			}
			$out[] = $n;
		}
		return $out;
	}

	/** Year folder a quote is filed under: the year it was quoted, from its number. */
	public static function yearOf(Job $job, int $fallback): int {
		$p = self::parse((string)$job->getNumber());
		return $p !== null ? 2000 + $p['yy'] : $fallback;
	}

	/**
	 * Make the quote's folder (or find it again) and put a filled-in copy of the estimate template in it.
	 * Never overwrites: an existing estimate file is left alone.
	 *
	 * @return array{job: ?Job, notes: list<string>, errors: list<string>}
	 */
	public function ensureFolder(Job $job, string $uid): array {
		$company = $this->companies->getById((int)$job->getCompanyId());
		if ($company === null) {
			return ['job' => null, 'notes' => [], 'errors' => ['Unknown company.']];
		}
		$base = trim((string)$company->getQuotesFolder(), '/ ');
		if ($base === '') {
			$msg = 'No folder made: set “Quotes folder” for ' . $company->getCode() . ' on the Companies tab, then press “Make folder”.';
			return ['job' => $job, 'notes' => [$msg], 'errors' => [$msg]];
		}
		$notes = [];
		try {
			$home = $this->root->getUserFolder($uid);
			$folder = null;
			if ($job->getFolderPath()) {
				try {
					$n = $home->get($job->getFolderPath());
					$folder = $n instanceof Folder ? $n : null;
				} catch (\Throwable) {
					$folder = null; // moved or deleted: make it again
				}
			}
			if ($folder === null) {
				$parts = array_merge(explode('/', $base), [(string)self::yearOf($job, $this->year()), self::folderName($job)]);
				$folder = $this->mkdirs($home, $parts, $base);
			}
			foreach (self::subfolderNames((string)$company->getQuoteSubfolders()) ?? [] as $sub) {
				if (!$folder->nodeExists($sub)) {
					$folder->newFolder($sub);
				}
			}
			$notes = array_merge($notes, $this->copyTemplate($company, $job, $folder, $home));
			$job->setFolderPath($home->getRelativePath($folder->getPath()));
			$job = $this->jobs->update($job);
			return ['job' => $job, 'notes' => $notes, 'errors' => []];
		} catch (\Throwable $e) {
			$this->logger->error('CrewLedger could not make the folder for quote ' . $job->getNumber(), ['exception' => $e]);
			$msg = 'The quote was saved, but its folder couldn’t be made: ' . $e->getMessage();
			return ['job' => $job, 'notes' => [$msg], 'errors' => [$msg]];
		}
	}

	/** @param list<string> $parts */
	private function mkdirs(Folder $folder, array $parts, string $base): Folder {
		$first = true;
		foreach ($parts as $part) {
			$part = trim($part);
			if ($part === '' || $part === '.' || $part === '..') {
				continue;
			}
			if ($first && !$folder->nodeExists($part)) {
				// The top folder is a team folder; don't quietly make a private look-alike.
				throw new \RuntimeException("you don’t have a folder called “{$part}” (from the quotes folder “{$base}”). Check the name, or ask for access to it.");
			}
			$first = false;
			$next = $folder->nodeExists($part) ? $folder->get($part) : $folder->newFolder($part);
			if (!$next instanceof Folder) {
				throw new \RuntimeException("“{$part}” exists but isn’t a folder.");
			}
			$folder = $next;
		}
		return $folder;
	}

	/** @return list<string> notes */
	private function copyTemplate(Company $c, Job $job, Folder $folder, Folder $home): array {
		$path = trim((string)$c->getEstimateTemplate(), '/ ');
		if ($path === '') {
			return ['No estimate added: set “Estimate template” for ' . $c->getCode() . ' on the Companies tab.'];
		}
		try {
			$tpl = $home->get($path);
		} catch (\Throwable) {
			return ["No estimate added: the template “{$path}” wasn’t found in your Files."];
		}
		if (!$tpl instanceof File) {
			return ["No estimate added: “{$path}” isn’t a file."];
		}
		$ext = strtolower(pathinfo($tpl->getName(), PATHINFO_EXTENSION));
		$name = $job->getNumber() . ' Estimate' . ($ext !== '' ? '.' . $ext : '');
		if ($folder->nodeExists($name)) {
			return [];
		}
		$bytes = $tpl->getContent();
		$notes = [];
		if ($ext === 'ods') {
			$tmp = $this->temp->getTemporaryFile('.ods');
			try {
				$r = OdsTemplate::fill($bytes, $this->templateValues($c, $job), (string)$tmp);
				$bytes = $r['bytes'];
				if ($r['filled'] === []) {
					$notes[] = 'Estimate copied. Its cells weren’t filled in: the template has no named cells like quote_number (see the README).';
				}
			} catch (\Throwable $e) {
				$notes[] = 'Estimate copied without filling in the quote details: ' . $e->getMessage();
			}
		}
		$folder->newFile($name, $bytes);
		return $notes;
	}

	/** @return array<string, ?string> named cell => value */
	public function templateValues(Company $c, Job $job): array {
		$estimator = $job->getEstimatorId() !== null ? $this->people->getById($job->getEstimatorId()) : null;
		$created = $job->getCreatedAt() ? (new \DateTimeImmutable('@' . $job->getCreatedAt()))
			->setTimezone($this->time->getDateTime()->getTimezone())->format('Y-m-d') : $this->time->getDateTime()->format('Y-m-d');
		return [
			'quote_number' => $job->getNumber(),
			'quote_company' => $c->getName(),
			'quote_customer' => $job->getCustomer(),
			'quote_description' => $job->getDescription(),
			'quote_date' => $created,
			'quote_due' => $job->getDueDate(),
			'quote_estimator' => $estimator?->getDisplayName(),
			'quote_site' => $job->getSiteState() ? trim($job->getSitePlace() . ', ' . $job->getSiteState(), ', ') : null,
			'quote_work_type' => self::WORK_TYPES[$job->getWorkType() ?? ''] ?? null,
			'quote_sales_ref' => $job->getSalesRef(),
		];
	}
}
