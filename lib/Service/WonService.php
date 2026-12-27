<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Service;

use OCA\CrewLedger\Db\Audit;
use OCA\CrewLedger\Db\AuditMapper;
use OCA\CrewLedger\Db\Company;
use OCA\CrewLedger\Db\CompanyMapper;
use OCA\CrewLedger\Db\Job;
use OCA\CrewLedger\Db\JobMapper;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\ITempManager;
use Psr\Log\LoggerInterface;

/**
 * Winning a quote, in two parts.
 *
 * markWon() is quick and all-or-nothing (one database transaction): job number, the job itself,
 * quote ↔ job link, quote marked won, quoting hours moved to the job.
 *
 * finish() does the slower steps that touch Files, Talk and Deck: move the quote folder into Jobs,
 * read the estimate's totals, make the crew-side folders, make the job chat, update the Deck card.
 * Each step's result is kept on the job, so finish() can be run again and only redoes what failed.
 */
class WonService {
	/** Named cells read from the estimate (see 02). */
	public const TOTALS = ['est_total_hours', 'est_sell_total', 'est_material', 'est_outside', 'est_equipment',
		'est_markup', 'est_contingency', 'est_cost_total', 'est_labor', 'est_units', 'est_hardware_total', 'est_run_cost'];
	public const STEPS = ['folder' => 'Quote folder moved to Jobs', 'estimate' => 'Estimate totals read',
		'crew' => 'Crew folder made', 'chat' => 'Job chat made', 'card' => 'Deck card updated'];

	public function __construct(
		private IDBConnection $db,
		private CompanyMapper $companies,
		private JobMapper $jobs,
		private AuditMapper $audit,
		private QuoteService $quotes,
		private JobNumbers $numbers,
		private JobFolders $folders,
		private TalkService $talk,
		private DeckService $deck,
		private EntryService $entryService,
		private IRootFolder $root,
		private ITempManager $temp,
		private ITimeFactory $time,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Make the job from a quote. Running it again on a won quote returns the same job.
	 *
	 * @return array{job: ?Job, errors: list<string>}
	 */
	public function markWon(Job $quote, string $uid, string $via, ?string $salesNumber = null, ?string $customerPo = null): array {
		$po = self::cleanPo($customerPo);
		if ($po === false) {
			return ['job' => null, 'errors' => ['The customer PO # is up to 64 characters.']];
		}
		// The database may be briefly locked by someone else winning a quote at the same moment.
		for ($try = 1; ; $try++) {
			$r = $this->markWonOnce($quote, $uid, $via, $salesNumber, $po);
			if (!($r['retry'] ?? false) || $try >= 5) {
				unset($r['retry']);
				return $r;
			}
			usleep(random_int(100000, 400000) * $try);
		}
	}

	/** @return array{job: ?Job, errors: list<string>, retry?: bool} */
	private function markWonOnce(Job $quote, string $uid, string $via, ?string $salesNumber, ?string $customerPo = null): array {
		if ($quote->getKind() !== 'quote') {
			return ['job' => null, 'errors' => ['That isn’t a quote.']];
		}
		if ($quote->getStatus() === 'won' && $quote->getWonJobId()) {
			return ['job' => $this->jobs->getById((int)$quote->getWonJobId()), 'errors' => []];
		}
		$c = $this->companies->getById((int)$quote->getCompanyId());
		if ($c === null) {
			return ['job' => null, 'errors' => ['Unknown company.']];
		}
		$year = (int)$this->time->getDateTime()->format('Y');
		$now = $this->time->getTime();

		// A sales rep's quote takes his job number, typed in now or kept on the quote.
		$sales = null;
		if (JobNumbers::isSalesRepJob($c, $quote)) {
			$typed = $salesNumber !== null && trim($salesNumber) !== '' ? $salesNumber : $quote->getSalesRef();
			$s = JobNumbers::salesRefNumber($c, $typed);
			if ($s['number'] === null) {
				return ['job' => null, 'errors' => [(string)$s['error']]];
			}
			if ($this->quotes->numberUsed($c, $s['number'])) {
				return ['job' => null, 'errors' => ["Job {$s['number']} already exists. Check the sales rep’s job number."]];
			}
			$sales = $s['number'];
			$quote->setSalesRef(substr($sales, strlen(strtoupper(trim((string)$c->getSalesRefPrefix())))));
		}

		$this->db->beginTransaction();
		try {
			// Re-read inside the transaction so two people pressing Won get one job.
			$fresh = $this->jobs->getById((int)$quote->getId());
			if ($fresh === null || ($fresh->getStatus() === 'won' && $fresh->getWonJobId())) {
				$this->db->rollBack();
				return ['job' => $fresh?->getWonJobId() ? $this->jobs->getById((int)$fresh->getWonJobId()) : null, 'errors' => []];
			}
			$fresh->setSalesRef($quote->getSalesRef());
			$quote = $fresh;
			$number = $sales ?? $this->numbers->allocate($c, $year);

			$job = new Job();
			$job->setCompanyId((int)$c->getId());
			$job->setNumber($number);
			$job->setKind('job');
			$job->setStatus('open');
			foreach (['Customer', 'Description', 'SitePlace', 'SiteState', 'SalesRef', 'SalesRep', 'WorkType', 'EstimatorId'] as $f) {
				$job->{'set' . $f}($quote->{'get' . $f}());
			}
			$job->setPrevailing((bool)$quote->getPrevailing());
			$job->setJobCode($quote->getJobCode());
			$job->setSiteCounty($quote->getSiteCounty());
			$job->setPinned(false);
			$job->setQuoteId((int)$quote->getId());
			$job->setCreatedAt($now);
			$job->setWonAt($now);
			$job->setWonBy($uid);
			$job->setDeckCardId($quote->getDeckCardId());
			$job->setSoldValue($quote->getSoldValue());
			// The customer's PO # (0.7.1): asked for at Won; may be left for later.
			$job->setCustomerPo($customerPo ?? $quote->getCustomerPo());
			$job = $this->jobs->insert($job);

			$quote->setStatus('won');
			$quote->setLostAt(null);
			$quote->setWonJobId((int)$job->getId());
			$quote->setWonAt($now);
			$quote->setWonBy($uid);
			$this->jobs->update($quote);

			// The quote's material list, supplier requests and estimate link carry on with the job (0.8.3).
			foreach (['cl_materials', 'cl_rfqs', 'cl_est_links'] as $table) {
				$qb = $this->db->getQueryBuilder();
				$qb->update($table)->set('job_id', $qb->createNamedParameter((int)$job->getId()))->where($qb->expr()->eq('job_id', $qb->createNamedParameter((int)$quote->getId())))->executeStatement();
			}

			$moved = $this->moveHours($quote, $job);
			$job->setWonSteps(json_encode(['hours' => ['ok' => true, 'msg' => $moved . ' quoting hour entries moved'], 'via' => $via]) ?: null);
			$job = $this->jobs->update($job);

			$this->log('job', (int)$job->getId(), 'won', $uid, ['quote' => $quote->getNumber(), 'via' => $via, 'hoursMoved' => $moved]);
			$this->log('job', (int)$quote->getId(), 'won', $uid, ['job' => $number, 'via' => $via]);
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			if (self::isLock($e)) {
				return ['job' => null, 'errors' => ['The quote wasn’t marked won: the database was busy. Try again.'], 'retry' => true];
			}
			$this->logger->error('CrewLedger could not mark quote ' . $quote->getNumber() . ' won', ['exception' => $e]);
			return ['job' => null, 'errors' => ['The quote wasn’t marked won: ' . $e->getMessage()]];
		}
		return ['job' => $job, 'errors' => []];
	}

	/**
	 * A job added by hand (no quote): the next number from the company's counter, or a sales rep's or
	 * other typed number; then the same steps as Won (office folder named with the number, crew folder,
	 * chat, Deck card in Won). Overhead codes and standing jobs are still added with the plain form.
	 *
	 * @param array<string, mixed> $d companyId, number (empty = next), salesRep, customer, description,
	 *                                workType, sitePlace, siteState, siteCounty, jobCode, prevailing, notes
	 * @return array{job: ?Job, errors: list<string>}
	 */
	public function newJob(array $d, string $uid): array {
		$c = $this->companies->getById((int)($d['companyId'] ?? 0));
		if ($c === null) {
			return ['job' => null, 'errors' => ['Pick the company.']];
		}
		$customer = trim((string)($d['customer'] ?? ''));
		if ($customer === '') {
			return ['job' => null, 'errors' => ['Enter the customer.']];
		}
		$code = strtoupper(trim((string)($d['jobCode'] ?? '')));
		$codes = JobCode::codes($c->getJobCodes());
		if ($code !== '' && $codes !== [] && !isset($codes[$code])) {
			return ['job' => null, 'errors' => ["Job code {$code} isn’t on " . $c->getCode() . '’s list (' . implode(', ', array_keys($codes)) . ').']];
		}
		$state = strtoupper(trim((string)($d['siteState'] ?? '')));
		if ($state !== '' && !UsStates::valid($state)) {
			return ['job' => null, 'errors' => ['Pick the job site’s state from the list (“' . $state . '” isn’t a US state).']];
		}
		$work = in_array($d['workType'] ?? '', ['fab', 'mach', 'mix', 'field'], true) ? (string)$d['workType'] : null;
		$po = self::cleanPo(isset($d['customerPo']) ? (string)$d['customerPo'] : null);
		if ($po === false) {
			return ['job' => null, 'errors' => ['The customer PO # is up to 64 characters.']];
		}
		$typed = trim((string)($d['number'] ?? ''));
		$salesRep = !empty($d['salesRep']) && trim((string)$c->getSalesRefPrefix()) !== '';
		$number = null;
		if ($salesRep) {
			$s = JobNumbers::salesRefNumber($c, $typed);
			if ($s['number'] === null) {
				return ['job' => null, 'errors' => [$typed === '' ? 'Enter the sales rep’s job number.' : (string)$s['error']]];
			}
			$number = $s['number'];
		} elseif ($typed !== '') {
			$number = strtoupper($typed);
			if (!JobNumbers::validNumber($number)) {
				return ['job' => null, 'errors' => ['Job numbers use letters, digits, - and . only.']];
			}
		}
		if ($number !== null && $this->quotes->numberUsed($c, $number)) {
			return ['job' => null, 'errors' => ["{$number} is already used. Leave the number empty to get the next one."]];
		}
		$year = (int)$this->time->getDateTime()->format('Y');
		$now = $this->time->getTime();
		$this->db->beginTransaction();
		try {
			$job = new Job();
			$job->setCompanyId((int)$c->getId());
			$job->setNumber($number ?? $this->numbers->allocate($c, $year));
			$job->setKind('job');
			$job->setStatus('open');
			$job->setCustomer($customer);
			$job->setDescription(trim((string)($d['description'] ?? '')) ?: null);
			$job->setWorkType($work);
			$job->setSitePlace(trim((string)($d['sitePlace'] ?? '')) ?: null);
			$job->setSiteState($state ?: null);
			$job->setSiteCounty(trim((string)($d['siteCounty'] ?? '')) ?: null);
			$job->setJobCode($code ?: null);
			$job->setCustomerPo($po);
			$job->setPrevailing(!empty($d['prevailing']));
			$job->setSalesRep($salesRep);
			$job->setSalesRef($salesRep ? substr((string)$number, strlen(strtoupper(trim((string)$c->getSalesRefPrefix())))) : null);
			$job->setNotes(trim((string)($d['notes'] ?? '')) ?: null);
			$job->setPinned(false);
			$job->setCreatedAt($now);
			$job->setWonAt($now);
			$job->setWonBy($uid);
			$job->setWonSteps(json_encode(['via' => 'new job']) ?: null);
			$job = $this->jobs->insert($job);
			$this->log('job', (int)$job->getId(), 'create', $uid, ['number' => $job->getNumber(), 'via' => 'new job']);
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			$this->logger->error('CrewLedger could not add a job', ['exception' => $e]);
			return ['job' => null, 'errors' => ['The job wasn’t added: ' . $e->getMessage()]];
		}
		return ['job' => $job, 'errors' => []];
	}

	/** A typed customer PO #: null when empty, false when too long. */
	public static function cleanPo(?string $po): string|null|false {
		$po = trim((string)EntryRules::cleanText($po, 1000));
		if ($po === '') {
			return null;
		}
		return mb_strlen($po) > 64 ? false : $po;
	}

	private static function isLock(\Throwable $e): bool {
		for ($x = $e; $x !== null; $x = $x->getPrevious()) {
			if ($x instanceof \OCP\DB\Exception && in_array($x->getReason(), [\OCP\DB\Exception::REASON_DEADLOCK, \OCP\DB\Exception::REASON_LOCK_WAIT_TIMEOUT], true)) {
				return true;
			}
			if (preg_match('/database is locked|deadlock|lock wait timeout/i', $x->getMessage())) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Quoting hours on the quote become hours on the job. Only the job changes: hours, pay,
	 * approval and pay period stay as they were, so closed payroll is unaffected. The quote
	 * number stays on each entry.
	 */
	private function moveHours(Job $quote, Job $job): int {
		$qb = $this->db->getQueryBuilder();
		$qb->update('cl_entries')
			->set('job_id', $qb->createNamedParameter($job->getId(), IQueryBuilder::PARAM_INT))
			->set('quote_id', $qb->createNamedParameter($quote->getId(), IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('job_id', $qb->createNamedParameter($quote->getId(), IQueryBuilder::PARAM_INT)));
		$moved = $qb->executeStatement();
		// Hours logged on the Quoting code for this quote (0.4.3).
		$quoting = $this->entryService->quotingJob($this->companies->getById((int)$quote->getCompanyId()));
		if ($quoting !== null) {
			$qb = $this->db->getQueryBuilder();
			$qb->update('cl_entries')
				->set('job_id', $qb->createNamedParameter($job->getId(), IQueryBuilder::PARAM_INT))
				->where($qb->expr()->eq('job_id', $qb->createNamedParameter($quoting->getId(), IQueryBuilder::PARAM_INT)))
				->andWhere($qb->expr()->eq('quote_id', $qb->createNamedParameter($quote->getId(), IQueryBuilder::PARAM_INT)));
			$moved += $qb->executeStatement();
		}
		return $moved;
	}

	/**
	 * The slower steps. Each is skipped if it already worked.
	 *
	 * @return array{job: Job, steps: array<string, array{ok: bool, msg: string}>}
	 */
	public function finish(Job $job, string $uid): array {
		$steps = $this->steps($job);
		$quote = $job->getQuoteId() ? $this->jobs->getById((int)$job->getQuoteId()) : null;
		$c = $this->companies->getById((int)$job->getCompanyId());
		if ($c === null) {
			return ['job' => $job, 'steps' => $steps];
		}
		$year = (int)(new \DateTimeImmutable('@' . ($job->getWonAt() ?: $this->time->getTime())))
			->setTimezone($this->time->getDateTime()->getTimezone())->format('Y');

		$run = function (string $step, callable $fn) use (&$steps, &$job): void {
			if (($steps[$step]['ok'] ?? false) === true) {
				return;
			}
			try {
				$steps[$step] = $fn();
			} catch (\Throwable $e) {
				$this->logger->error("CrewLedger Won step {$step} failed for job " . $job->getNumber(), ['exception' => $e]);
				$steps[$step] = ['ok' => false, 'msg' => $e->getMessage()];
			}
			$job->setWonSteps(json_encode($steps) ?: null);
			$job = $this->jobs->update($job);
		};

		$run('folder', function () use ($c, $quote, &$job, $year, $uid) {
			if ($quote === null) {
				// A job added by hand: an office folder named with its number.
				$r = $this->folders->ensureOfficeFolder($c, $job, $year, $uid);
				if ($r['path'] === null) {
					return ['ok' => false, 'msg' => implode(' ', $r['errors'])];
				}
				$job->setFolderPath($r['path']);
				return ['ok' => true, 'msg' => trim($r['path'] . '. ' . implode(' ', $r['notes']))];
			}
			$r = $this->folders->moveQuoteFolder($c, $quote, $job, $year, $uid);
			if ($r['path'] === null) {
				return ['ok' => false, 'msg' => implode(' ', $r['errors'])];
			}
			$job->setFolderPath($r['path']);
			// The quote's folder is now the job's: point the quote there too.
			$quote->setFolderPath($r['path']);
			$this->jobs->update($quote);
			return ['ok' => true, 'msg' => trim($r['path'] . '. ' . implode(' ', $r['notes']))];
		});

		$run('estimate', function () use ($quote, &$job, $uid) {
			return $this->readEstimate($job, $quote, $uid);
		});

		$run('crew', function () use ($c, &$job, $uid) {
			$r = $this->folders->ensureCrewFolders($c, $job, $uid);
			if ($r['paths'] !== []) {
				$job->setCrewFolders(implode("\n", $r['paths']));
			}
			return ['ok' => $r['errors'] === [] && $r['paths'] !== [], 'msg' => trim(implode(', ', $r['paths']) . ' ' . implode(' ', $r['errors']))];
		});

		$run('chat', function () use (&$job, $uid, &$steps, $quote) {
			if (!$this->talk->available()) {
				return ['ok' => false, 'msg' => 'Talk isn’t installed or enabled.'];
			}
			if (($steps['crew']['ok'] ?? false) !== true) {
				return ['ok' => false, 'msg' => 'Waiting for the crew folder.'];
			}
			if ($job->getTalkToken() === null && $quote !== null && $quote->getTalkToken() !== null) {
				// The quote's chat carries on as the job's chat (0.4.3).
				$job->setTalkToken($quote->getTalkToken());
				$job = $this->jobs->update($job);
			}
			$r = $this->talk->ensureJobRoom($job, $uid);
			if ($r['job'] !== null) {
				$job = $r['job'];
			}
			return ['ok' => $r['errors'] === [], 'msg' => $r['errors'] === [] ? (string)$this->talk->roomUrl($job->getTalkToken()) : implode(' ', $r['errors'])];
		});

		$run('card', function () use (&$job, $uid) {
			if (!$this->deck->available()) {
				return ['ok' => true, 'msg' => 'Deck isn’t installed.'];
			}
			$notes = $this->deck->ensureCard($job, $uid);
			$job = $this->jobs->getById((int)$job->getId()) ?? $job;
			return ['ok' => $notes === [], 'msg' => $notes === [] ? 'Card titled “' . DeckService::title($job) . '”' : implode(' ', $notes)];
		});

		if ($quote !== null && $quote->getDeckCardId() !== $job->getDeckCardId()) {
			// The job took over the quote's card (or made a new one); the quote keeps a pointer for history.
			$quote->setDeckCardId(null);
			$this->jobs->update($quote);
		}
		return ['job' => $job, 'steps' => $steps];
	}

	/** @return array<string, array{ok: bool, msg: string}> */
	public function steps(Job $job): array {
		$s = json_decode((string)$job->getWonSteps(), true);
		return is_array($s) ? $s : [];
	}

	/** True when a won job still has a step to do. */
	public function unfinished(Job $job): bool {
		$steps = $this->steps($job);
		foreach (array_keys(self::STEPS) as $k) {
			if (($steps[$k]['ok'] ?? false) !== true) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Read the estimate's named totals into the job: hours → hour budget, sell → sold value,
	 * markup → target margin (markup ÷ (1 + markup), the margin on sell). Everything read is kept.
	 *
	 * @return array{ok: bool, msg: string}
	 */
	private function readEstimate(Job $job, ?Job $quote, string $uid): array {
		$file = $this->findEstimate($job, $quote, $uid);
		if ($file === null) {
			return ['ok' => true, 'msg' => 'No estimate (.ods) found in the job folder; hour budget and sold value left empty.'];
		}
		$tmp = $this->temp->getTemporaryFile('.ods');
		$v = OdsTemplate::read($file->getContent(), self::TOTALS, (string)$tmp);
		$found = array_filter($v, fn ($x) => $x !== null);
		if ($found === []) {
			return ['ok' => true, 'msg' => '“' . $file->getName() . '” has no named totals (est_total_hours, est_sell_total…); hour budget and sold value left empty.'];
		}
		$job->setEstimateTotals(json_encode($found) ?: null);
		if ($v['est_total_hours'] !== null) {
			$job->setBudgetHours(round($v['est_total_hours'], 2));
		}
		if ($v['est_sell_total'] !== null) {
			$job->setSoldValue(round($v['est_sell_total'], 2));
		}
		$markup = $v['est_markup'];
		if (($v['est_cost_total'] ?? 0) > 0 && ($v['est_sell_total'] ?? 0) > 0) {
			// Labor sold at a set price can mark a job up more than 100 %, so the totals say it best.
			$job->setTargetMargin(round(1 - $v['est_cost_total'] / $v['est_sell_total'], 4));
		} elseif ($markup !== null) {
			$markup = $markup > 1 ? $markup / 100 : $markup; // 30 or 0.30 both mean 30 %
			$job->setTargetMargin(round($markup / (1 + $markup), 4));
		}
		$msg = sprintf('From “%s”: %s h budget, $%s sold, %s target margin.', $file->getName(),
			$job->getBudgetHours() !== null ? number_format($job->getBudgetHours(), 1) : '—',
			$job->getSoldValue() !== null ? number_format($job->getSoldValue(), 2) : '—',
			$job->getTargetMargin() !== null ? number_format($job->getTargetMargin() * 100, 1) . ' %' : '—');
		if ($v['est_total_hours'] === 0.0 || $v['est_sell_total'] === 0.0) {
			$msg .= ' (Zero: was the estimate filled in and saved?)';
		}
		return ['ok' => true, 'msg' => $msg];
	}

	/** "L26-0412 Estimate.ods" in the job folder, else in the quote folder if it didn't move. */
	public function findEstimate(Job $job, ?Job $quote, string $uid): ?File {
		$home = $this->root->getUserFolder($uid);
		$want = $quote !== null ? $quote->getNumber() . ' Estimate.ods' : null;
		foreach (array_filter([$job->getFolderPath(), $quote?->getFolderPath()]) as $path) {
			try {
				$f = $home->get((string)$path);
			} catch (\Throwable) {
				continue;
			}
			if (!$f instanceof Folder) {
				continue;
			}
			if ($want !== null && $f->nodeExists($want) && ($n = $f->get($want)) instanceof File) {
				return $n;
			}
			foreach ($f->getDirectoryListing() as $n) {
				if ($n instanceof File && str_ends_with(strtolower($n->getName()), '.ods') && stripos($n->getName(), 'estimate') !== false) {
					return $n;
				}
			}
		}
		return null;
	}

	/**
	 * Read a quote's quoted value (est_sell_total) from its estimate, when the estimate has changed
	 * since it was last read (0.6.0, quote win rate and pipeline). A value typed on the quote wins
	 * over it in reports; this only keeps the estimate's figure up to date. Quiet: a quote without
	 * an estimate, or one the person can't open, keeps what it had.
	 *
	 * @return bool whether the quote was changed
	 */
	public function refreshQuoteValue(Job $quote, string $uid): bool {
		if ($quote->getKind() !== 'quote' || $uid === '' || ($quote->getFolderPath() ?? '') === '') {
			return false;
		}
		try {
			$file = $this->findEstimate($quote, $quote, $uid);
			if ($file === null) {
				return false;
			}
			$mtime = (int)$file->getMTime();
			if ($quote->getQuoteEstMtime() !== null && (int)$quote->getQuoteEstMtime() === $mtime) {
				return false;
			}
			$tmp = $this->temp->getTemporaryFile('.ods');
			$v = OdsTemplate::read($file->getContent(), ['est_sell_total'], (string)$tmp);
		} catch (\Throwable) {
			return false;
		}
		$quote->setQuoteEstMtime($mtime);
		$quote->setQuoteEstValue($v['est_sell_total'] !== null && $v['est_sell_total'] > 0 ? round($v['est_sell_total'], 2) : null);
		$this->jobs->update($quote);
		return true;
	}

	/** Mark a quote lost (from the Quotes tab or the Deck lost stack). */
	public function markLost(Job $quote, string $uid, string $via): ?string {
		if ($quote->getKind() !== 'quote') {
			return 'That isn’t a quote.';
		}
		if ($quote->getStatus() === 'won') {
			return 'This quote is already won (job ' . ($this->jobs->getById((int)$quote->getWonJobId())?->getNumber() ?? '?') . ').';
		}
		if ($quote->getStatus() !== 'lost') {
			// Keep the quoted value as it stood when it was lost (0.6.0, win rate by dollars).
			$this->refreshQuoteValue($quote, $uid);
			$quote->setStatus('lost');
			// Its Deck card is archived this many days from now (company setting), once.
			$quote->setLostAt($this->time->getTime());
			$quote->setWonSteps(self::withoutLostArchived($quote->getWonSteps()));
			$this->jobs->update($quote);
			$this->log('job', (int)$quote->getId(), 'lost', $uid, ['via' => $via]);
			$this->talk->setQuoteRoomOpen($quote, false);
		}
		return null;
	}

	/** @param array<string, mixed> $data */
	private function log(string $entity, int $id, string $action, string $uid, array $data): void {
		$a = new Audit();
		$a->setEntity($entity);
		$a->setEntityId($id);
		$a->setAction($action);
		$a->setUid($uid);
		$a->setData(json_encode($data) ?: null);
		$a->setCreatedAt($this->time->getTime());
		$this->audit->insert($a);
	}

	public function company(Job $j): ?Company {
		return $this->companies->getById((int)$j->getCompanyId());
	}

	/** Forget that a lost quote's card was archived, so a later loss archives it again. */
	public static function withoutLostArchived(?string $steps): ?string {
		$s = json_decode((string)$steps, true);
		if (!is_array($s) || !array_key_exists('lostArchived', $s)) {
			return $steps;
		}
		unset($s['lostArchived']);
		return $s === [] ? null : (json_encode($s) ?: null);
	}
}
