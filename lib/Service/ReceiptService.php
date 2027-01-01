<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Service;

use OCA\CrewLedger\Db\Audit;
use OCA\CrewLedger\Db\AuditMapper;
use OCA\CrewLedger\Db\Company;
use OCA\CrewLedger\Db\CompanyMapper;
use OCA\CrewLedger\Db\Job;
use OCA\CrewLedger\Db\JobMapper;
use OCA\CrewLedger\Db\Person;
use OCA\CrewLedger\Db\PersonMapper;
use OCA\CrewLedger\Db\Po;
use OCA\CrewLedger\Db\PoMapper;
use OCA\CrewLedger\Db\Receipt;
use OCA\CrewLedger\Db\ReceiptMapper;
use OCA\CrewLedger\Db\Supplier;
use OCA\CrewLedger\Export\OdsWriter;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IAppData;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\IUserManager;
use OCP\TaskProcessing\IManager as TaskManager;
use OCP\TaskProcessing\Task;
use Psr\Log\LoggerInterface;

/**
 * Receipts and supplier invoices (06; 0.4.4). Anyone with a login adds them from the phone (photo) or
 * the office (scan or PDF), on a job or an overhead code. The file is saved in the job's office folder
 * under Receipts, or for overhead and jobs without a folder in the company's receipts folder by
 * year and month, as someone in the office (crew can't see office folders). How it was paid:
 * company card (which card), paid personally (to pay back), supplier invoice (owed until marked
 * paid) or company check / cash. If the server can read text from pictures (Nextcloud Assistant
 * OCR), vendor, date and amount left empty are filled in from it.
 */
class ReceiptService {
	public const KINDS = ['receipt' => 'Receipt', 'invoice' => 'Supplier invoice'];
	public const PAID = ['card' => 'Company card', 'personal' => 'Paid personally', 'invoice' => 'Invoice to pay', 'company' => 'Company check or cash'];
	private const UPLOADS = 'receipt-uploads';
	private const PART_MAX = 1048576;
	private const FILE_MAX = 26214400;
	private const OCR = 'core:image2text:ocr';
	/** @var array<int, string> supplier id => name, for lists */
	private array $supplierNames = [];

	public function __construct(
		private ReceiptMapper $receipts,
		private JobMapper $jobs,
		private CompanyMapper $companies,
		private PersonMapper $people,
		private AuditMapper $audit,
		private IRootFolder $root,
		private IAppData $appData,
		private IUserManager $users,
		private ITimeFactory $time,
		private LoggerInterface $logger,
		private TaskManager $tasks,
		private PoMapper $pos,
		private \OCA\CrewLedger\Db\SupplierMapper $suppliers,
	) {
	}

	// --- uploads in parts (phones send photos in pieces, so a server's upload limit doesn't matter)

	private static function okToken(string $t): bool {
		return (bool)preg_match('/^[a-z0-9]{8,40}$/', $t);
	}

	private function uploads(): \OCP\Files\SimpleFS\ISimpleFolder {
		try {
			return $this->appData->getFolder(self::UPLOADS);
		} catch (NotFoundException) {
			return $this->appData->newFolder(self::UPLOADS);
		}
	}

	/** @return list<string> errors */
	public function part(string $uid, string $token, int $index, string $base64): array {
		if (!self::okToken($token) || $index < 0 || $index > 99) {
			return ['Bad upload.'];
		}
		if ($index === 0) {
			$this->cleanUploads();
		}
		$data = base64_decode($base64, true);
		if ($data === false || $data === '' || strlen($data) > self::PART_MAX) {
			return ['Bad upload piece.'];
		}
		$this->uploads()->newFile(self::partName($uid, $token, $index), $data);
		return [];
	}

	private static function partName(string $uid, string $token, int $i): string {
		return md5($uid) . '_' . $token . '_' . sprintf('%02d', $i);
	}

	/** An uploaded file (sent in pieces with uploadFile), for other parts of CrewLedger; the pieces are removed. */
	public function takeUpload(string $uid, string $token): ?string {
		return $this->assemble($uid, $token);
	}

	/** The uploaded file, put together from its parts (which are then removed). */
	private function assemble(string $uid, string $token): ?string {
		if (!self::okToken($token)) {
			return null;
		}
		$dir = $this->uploads();
		$out = '';
		for ($i = 0; $i < 100; $i++) {
			$name = self::partName($uid, $token, $i);
			if (!$dir->fileExists($name)) {
				break;
			}
			$f = $dir->getFile($name);
			$out .= $f->getContent();
			$f->delete();
			if (strlen($out) > self::FILE_MAX) {
				return null;
			}
		}
		return $out === '' ? null : $out;
	}

	/** Leftover parts more than a day old (an upload that was never finished). */
	public function cleanUploads(): void {
		try {
			$cut = $this->time->getTime() - 86400;
			foreach ($this->uploads()->getDirectoryListing() as $f) {
				if ($f->getMTime() < $cut) {
					$f->delete();
				}
			}
		} catch (\Throwable) {
		}
	}

	private static function fileType(string $data): ?array {
		$h = substr($data, 0, 12);
		return match (true) {
			str_starts_with($h, "\xFF\xD8\xFF") => ['jpg', 'image/jpeg'],
			str_starts_with($h, "\x89PNG") => ['png', 'image/png'],
			str_starts_with($h, '%PDF') => ['pdf', 'application/pdf'],
			substr($h, 0, 4) === 'RIFF' && substr($h, 8, 4) === 'WEBP' => ['webp', 'image/webp'],
			substr($h, 4, 4) === 'ftyp' && in_array(substr($h, 8, 4), ['heic', 'heix', 'mif1', 'heif'], true) => ['heic', 'image/heic'],
			default => null,
		};
	}

	// --- who may do what -------------------------------------------------------------------------

	/** Someone in the office who can file into the company's folders: its approvers first. */
	public function officeUid(int $companyId): ?string {
		$any = null;
		foreach ($this->people->findWhere(['is_approver' => true, 'active' => true], 'id') as $p) {
			if ($p->getUid() === null || $this->users->get($p->getUid()) === null) {
				continue;
			}
			if ($p->getCompanyId() === $companyId) {
				return $p->getUid();
			}
			$any ??= $p->getUid();
		}
		return $any;
	}

	public function canSee(Receipt $r, ?Person $p, string $uid, bool $office): bool {
		return $office || $r->getCreatedBy() === $uid || ($p !== null && $r->getPersonId() === $p->getId());
	}

	/** The person who added it may change it until the office has paid it (back); the office always. */
	public function canChange(Receipt $r, ?Person $p, string $uid, bool $office): bool {
		return $office || ($this->canSee($r, $p, $uid, false) && $r->getSettledAt() === null);
	}

	// --- adding and changing ---------------------------------------------------------------------

	/** @return array{0: ?string, 1: ?string} [YYYY-MM-DD or null, error] */
	private static function date(mixed $v, bool $required, string $label): array {
		$v = trim((string)($v ?? ''));
		if ($v === '') {
			return [null, $required ? "Enter the {$label}." : null];
		}
		return EntryRules::isDate($v) ? [$v, null] : [null, "The {$label} must be a date."];
	}

	/** "$1,234.5" → "1234.50"; empty → null; anything else → false. */
	public static function money(mixed $v): string|false|null {
		$s = str_replace([',', '$', ' '], '', trim((string)($v ?? '')));
		if ($s === '') {
			return null;
		}
		if (!preg_match('/^-?\d{1,9}(\.\d{1,2})?$/', $s)) {
			return false;
		}
		return number_format((float)$s, 2, '.', '');
	}

	/** @return list<string> the company's cards as typed on the Companies tab, e.g. "1234 Amex" */
	public static function cards(?Company $c): array {
		return array_values(array_filter(array_map('trim', preg_split('/[;\n]/', (string)$c?->getCards()) ?: [])));
	}

	/**
	 * Check and apply the fields of a receipt.
	 *
	 * @param array<string, mixed> $d
	 * @return list<string> errors
	 */
	private function fill(Receipt $r, array $d, bool $office): array {
		$errors = [];
		$was = ['id' => $r->getId(), 'vendor' => (string)$r->getVendor(), 'supplier' => (int)$r->getSupplierId(), 'company' => (int)$r->getCompanyId(), 'how' => $r->getPaidHow()];
		$po = null;
		// 0.4.7: a supplier invoice (or a card receipt for material ordered ahead) linked to its PO
		// takes the PO's job.
		if (array_key_exists('poId', $d)) {
			// 0.8.10: 0 is no PO too. The office form sent 0 for a receipt without a PO (since 0.4.7), so saving
			// any change to such a receipt said "That PO isn't open or doesn't exist."
			$poId = (int)($d['poId'] ?? 0) > 0 ? (int)$d['poId'] : null;
			$po = $poId ? $this->pos->getById($poId) : null;
			// 0.8.10: a link the receipt already has, to a PO that is cancelled or gone, doesn't stop other
			// changes from saving; it stays as it was and no longer sets the job. Only picking such a PO is refused.
			$kept = $poId !== null && $r->getPoId() !== null && $poId === (int)$r->getPoId();
			if ($poId !== null && ($po === null || $po->getStatus() === 'cancelled')) {
				if (!$kept) {
					$errors[] = 'That PO isn’t open or doesn’t exist.';
				}
				$po = null;
			} elseif ($po !== null) {
				$d['jobId'] = (int)$po->getJobId();
			}
			$r->setPoId($po !== null ? (int)$po->getId() : ($kept ? $poId : null));
		}
		$job = isset($d['jobId']) ? $this->jobs->getById((int)$d['jobId']) : ($r->getJobId() ? $this->jobs->getById((int)$r->getJobId()) : null);
		if ($job === null || in_array($job->getKind(), ['quote', 'timeoff'], true)) {
			$errors[] = 'Pick the job or overhead code it was for.';
		} elseif (!$office && $job->getStatus() !== 'open' && isset($d['jobId']) && (int)$d['jobId'] !== (int)$r->getJobId()
			&& !EntryRules::inCloseGrace($job, date('Y-m-d', $this->time->getTime()))) {
			// 0.8.0: receipts on closed jobs are the office's (late supplier invoices); the phone keeps to open jobs
			$errors[] = 'Job ' . $job->getNumber() . ' is closed. The office adds receipts on closed jobs.';
		} else {
			$r->setJobId((int)$job->getId());
			$r->setCompanyId((int)$job->getCompanyId());
		}
		$kind = (string)($d['kind'] ?? $r->getKind() ?? 'receipt');
		if (!isset(self::KINDS[$kind])) {
			$errors[] = 'Receipt or supplier invoice?';
		}
		$r->setKind($kind);
		$how = (string)($d['paidHow'] ?? $r->getPaidHow() ?? '');
		if (!isset(self::PAID[$how])) {
			$errors[] = 'Say how it was paid.';
		}
		$r->setPaidHow($how);
		if (array_key_exists('vendor', $d)) {
			$r->setVendor(mb_substr(trim((string)$d['vendor']), 0, 128) ?: null);
		}
		$errors = array_merge($errors, $this->fillSupplier($r, $d, $office, $was, $po));
		// 0.7.3: bought on our terms (invoiced later). The supplier is picked from those the company has
		// terms with; on the phone that's the only way to say "invoiced".
		if ($how === 'invoice' && !$office) {
			$sup = $r->getSupplierId() ? $this->suppliers->getById((int)$r->getSupplierId()) : null;
			if ($sup === null) {
				$errors[] = 'Pick the supplier we have terms with.';
			} elseif ($r->getCompanyId() && ($sup->getActive() === false || !array_key_exists((string)$r->getCompanyId(), SupplierService::termsOf($sup)))) {
				$errors[] = $sup->getName() . ' isn’t on the terms list for this job’s company. Pay another way, or ask the office.';
			}
		}
		if (array_key_exists('docDate', $d) || $r->getDocDate() === null) {
			[$v, $e] = self::date($d['docDate'] ?? '', false, 'date');
			$e ? $errors[] = $e : $r->setDocDate($v ?? $this->time->getDateTime()->format('Y-m-d'));
		}
		if (array_key_exists('amount', $d)) {
			$m = self::money($d['amount']);
			$m === false ? $errors[] = 'The amount should be a number, e.g. 123.45.' : $r->setAmount($m);
		}
		$card = array_key_exists('card', $d) ? trim((string)$d['card']) : (string)$r->getCard();
		if ($how === 'card') {
			if ($card === '') {
				$errors[] = 'Which company card?';
			}
			$r->setCard(mb_substr($card, 0, 64) ?: null);
		} else {
			$r->setCard(null);
		}
		if (array_key_exists('invoiceNumber', $d)) {
			$r->setInvoiceNumber(mb_substr(trim((string)$d['invoiceNumber']), 0, 64) ?: null);
		}
		if (array_key_exists('dueDate', $d)) {
			[$v, $e] = self::date($d['dueDate'], false, 'due date');
			$e ? $errors[] = $e : $r->setDueDate($v);
		}
		if ($how !== 'invoice') {
			$r->setDueDate(null);
		}
		if (array_key_exists('note', $d)) {
			$r->setNote(mb_substr(trim((string)$d['note']), 0, 1000) ?: null);
		}
		// 0.8.1: the QuickBooks account for this invoice, when it isn't the usual one
		if ($office && array_key_exists('qboAccount', $d)) {
			$r->setQboAccount(mb_substr(trim((string)$d['qboAccount']), 0, 32) ?: null);
		}
		if ($office && array_key_exists('personId', $d)) {
			$r->setPersonId($d['personId'] === null || $d['personId'] === '' ? null : (int)$d['personId']);
		}
		if (!in_array($how, ['personal', 'invoice'], true)) {
			$r->setSettledAt(null);
			$r->setSettledBy(null);
		}
		return $errors;
	}

	/** @return list<Supplier> active suppliers the company buys from */
	private function companySuppliers(int $companyId): array {
		return array_values(array_filter($this->suppliers->findWhere([], 'name'), fn ($s) => $s->getActive() !== false && array_key_exists((string)$companyId, SupplierService::companiesOf($s))));
	}

	/**
	 * Tie the receipt to its supplier (0.8.11): the one picked, or the one the typed name means. An
	 * invoice to pay entered in the office needs one; anything else may come from a store that isn't on
	 * the list. What a receipt already had never stops another change from saving.
	 *
	 * @param array<string, mixed> $d
	 * @param array{id: ?int, vendor: string, supplier: int, company: int, how: ?string} $was before this change
	 * @return list<string> errors
	 */
	private function fillSupplier(Receipt $r, array $d, bool $office, array $was, ?Po $po): array {
		$cid = (int)$r->getCompanyId();
		$given = array_key_exists('supplierId', $d);
		$sid = (int)($d['supplierId'] ?? 0);
		$invoice = $r->getPaidHow() === 'invoice';
		$vendor = (string)$r->getVendor();
		$sameVendor = $was['id'] !== null && $vendor === $was['vendor'];
		if (!$given && $sameVendor) {
			$sid = $was['supplier'];
		}
		$mine = $this->companySuppliers($cid);
		$sup = null;
		if ($sid > 0) {
			$sup = $this->suppliers->getById($sid);
			if ($sup === null && $sid !== $was['supplier']) {
				return ['Unknown supplier.'];
			}
			$usable = $sup !== null && (in_array($sid, array_map(fn ($s) => (int)$s->getId(), $mine), true)
				|| ($sid === $was['supplier'] && $cid === $was['company']) || ($po !== null && (int)$po->getSupplierId() === $sid));
			if ($sup !== null && !$usable) {
				if ($invoice && $office && $cid > 0) {
					return [$sup->getName() . ' isn’t on ' . ($this->companies->getById($cid)?->getCode() ?? 'this company') . '’s supplier list. Tick the company for it on Purchasing › Suppliers, or pick another supplier.'];
				}
				if (!$invoice) {
					// a store this company doesn't buy from on the list: the name stays, without the tie
					$r->setVendor((string)$sup->getName());
					$sup = null;
				}
			}
		} elseif ($vendor !== '') {
			$sup = SupplierNames::match($vendor, $mine);
		} elseif ($invoice && $office && $po !== null && (int)$po->getSupplierId() > 0) {
			$sup = $this->suppliers->getById((int)$po->getSupplierId());
		}
		$r->setSupplierId($sup === null ? null : (int)$sup->getId());
		if ($sup !== null && ($given || !$sameVendor || $vendor === '')) {
			$r->setVendor((string)$sup->getName());
		}
		// An invoice saved before 0.8.11 with a name that fits no supplier can still be changed.
		if ($sup === null && $invoice && $office && $cid > 0 && !($was['how'] === 'invoice' && $sameVendor)) {
			return [$vendor === '' ? 'Pick the supplier this invoice is from.'
				: '“' . $vendor . '” isn’t on the supplier list. Pick the supplier, say which one it’s another name for, or add it.'];
		}
		return [];
	}

	/**
	 * "Same as …?" (0.8.11): the vendor typed on a receipt is another name for a supplier. The name is
	 * remembered and this receipt tied to the supplier.
	 *
	 * @return array{receipt: ?array<string, mixed>, errors: list<string>}
	 */
	public function sameAs(int $id, int $supplierId, string $uid): array {
		$r = $this->receipts->getById($id);
		if ($r === null) {
			return ['receipt' => null, 'errors' => ['Unknown receipt.']];
		}
		$sup = null;
		foreach ($this->companySuppliers((int)$r->getCompanyId()) as $s) {
			$sup = (int)$s->getId() === $supplierId ? $s : $sup;
		}
		if ($sup === null) {
			return ['receipt' => null, 'errors' => ['That supplier isn’t ticked for this receipt’s company.']];
		}
		$l = \OCP\Server::get(SupplierService::class)->learnName($supplierId, (string)$r->getVendor(), $uid);
		if ($l['errors'] !== []) {
			return ['receipt' => null, 'errors' => $l['errors']];
		}
		$before = $r->jsonSerialize();
		$r->setSupplierId($supplierId);
		$r->setVendor((string)$sup->getName());
		$r->setUpdatedAt($this->time->getTime());
		$r = $this->receipts->update($r);
		$this->log($id, 'supplier', $uid, ['before' => $before]);
		return ['receipt' => $this->row($r), 'errors' => []];
	}

	/**
	 * @param array<string, mixed> $d jobId, kind, paidHow, card, vendor, docDate, amount, invoiceNumber,
	 *                                dueDate, note, uploads: list<{token, name}>
	 * @return array{receipt: ?array<string, mixed>, errors: list<string>, notes: list<string>}
	 */
	public function add(?Person $p, string $uid, array $d, bool $office): array {
		$r = new Receipt();
		$errors = $this->fill($r, $d, $office);
		$uploads = is_array($d['uploads'] ?? null) ? array_slice($d['uploads'], 0, 10) : [];
		if ($uploads === []) {
			$errors[] = 'Add a photo or scan.';
		}
		if ($errors !== []) {
			return ['receipt' => null, 'errors' => $errors, 'notes' => []];
		}
		$files = [];
		foreach ($uploads as $u) {
			$data = $this->assemble($uid, (string)($u['token'] ?? ''));
			if ($data === null) {
				return ['receipt' => null, 'errors' => ['A photo didn’t arrive completely (or is over 25 MB). Try again.'], 'notes' => []];
			}
			$type = self::fileType($data);
			if ($type === null) {
				return ['receipt' => null, 'errors' => ['Photos (JPEG, PNG, HEIC) and PDFs only.'], 'notes' => []];
			}
			$files[] = [$data, $type];
		}
		$job = $this->jobs->getById((int)$r->getJobId());
		$company = $this->companies->getById((int)$r->getCompanyId());
		if (!$office || empty($d['personId'])) {
			$r->setPersonId($p?->getId() ?? null);
		}
		$r->setCreatedBy($uid);
		$now = $this->time->getTime();
		$r->setCreatedAt($now);
		$r->setUpdatedAt($now);
		$saved = $this->store($company, $job, $r, $files, $uid);
		if ($saved['errors'] !== []) {
			return ['receipt' => null, 'errors' => $saved['errors'], 'notes' => []];
		}
		$r->setFiles(json_encode($saved['files']) ?: null);
		$r = $this->receipts->insert($r);
		$this->log((int)$r->getId(), 'create', $uid, ['job' => $job->getNumber(), 'files' => array_column($saved['files'], 'path')]);
		$notes = $this->startOcr($r, $saved['by']);
		return ['receipt' => $this->row($r), 'errors' => [], 'notes' => $notes];
	}

	/**
	 * Save the files: the job's office folder › Receipts, else the company's receipts folder › year › month.
	 *
	 * @param list<array{0: string, 1: array{0: string, 1: string}}> $files
	 * @return array{files: list<array{id: int, path: string, name: string}>, by: ?string, errors: list<string>}
	 */
	private function store(?Company $c, Job $job, Receipt $r, array $files, string $uid): array {
		if ($c === null) {
			return ['files' => [], 'by' => null, 'errors' => ['Unknown company.']];
		}
		$date = (string)$r->getDocDate();
		$parts = [];
		if ($job->getFolderPath()) {
			$parts = [[trim((string)$job->getFolderPath(), '/'), ['Receipts']]];
		}
		$base = trim((string)$c->getReceiptsFolder(), '/ ');
		if ($base !== '') {
			$parts[] = [$base, [substr($date, 0, 4), substr($date, 0, 7)]];
		}
		if ($parts === []) {
			return ['files' => [], 'by' => null, 'errors' => ['Nowhere to file it: ' . $job->getNumber() . ' has no office folder and ' . $c->getCode()
				. ' has no receipts folder. The office sets “Receipts folder” on the Companies tab.']];
		}
		// Whoever adds it, if they can see the folder; otherwise someone in the office.
		$who = array_values(array_unique(array_filter([$uid, $this->officeUid((int)$c->getId())])));
		foreach ($parts as [$top, $sub]) {
			foreach ($who as $u) {
				try {
					$home = $this->root->getUserFolder($u);
					// The team folder must be there already; folders inside it are made as needed.
					$segs = array_values(array_filter(explode('/', $top), fn ($x) => $x !== ''));
					if ($segs === [] || !$home->nodeExists($segs[0])) {
						continue;
					}
					$folder = $home->get($segs[0]);
					if (!$folder instanceof Folder || !$folder->isCreatable()) {
						continue;
					}
					foreach (array_merge(array_slice($segs, 1), $sub) as $s) {
						$next = $folder->nodeExists($s) ? $folder->get($s) : $folder->newFolder($s);
						if (!$next instanceof Folder) {
							throw new \RuntimeException("“{$s}” isn’t a folder.");
						}
						$folder = $next;
					}
					$stem = self::stem($r, $job, $top !== trim((string)$job->getFolderPath(), '/'));
					$out = [];
					foreach ($files as $i => [$data, [$ext]]) {
						$name = self::freeName($folder, $stem . (count($files) > 1 ? ' p' . ($i + 1) : ''), $ext);
						$f = $folder->newFile($name, $data);
						$out[] = ['id' => (int)$f->getId(), 'path' => $home->getRelativePath($f->getPath()), 'name' => $name];
					}
					return ['files' => $out, 'by' => $u, 'errors' => []];
				} catch (\Throwable $e) {
					$this->logger->warning('CrewLedger could not file a receipt in ' . $top, ['exception' => $e]);
				}
			}
		}
		return ['files' => [], 'by' => null, 'errors' => ['The file couldn’t be saved: no one who can open “' . $parts[0][0] . '” could write there. The office checks the folder and the Receipts folder setting.']];
	}

	private static function stem(Receipt $r, Job $job, bool $withJob): string {
		$bits = [(string)$r->getDocDate()];
		if ($withJob) {
			$bits[] = (string)$job->getNumber();
		}
		$bits[] = $r->getVendor() ?: ($r->getKind() === 'invoice' ? 'Invoice' : 'Receipt');
		if ($r->getInvoiceNumber()) {
			$bits[] = '#' . $r->getInvoiceNumber();
		}
		if ($r->getAmount() !== null) {
			$bits[] = $r->getAmount();
		}
		return QuoteService::cleanName(implode(' ', $bits));
	}

	private static function freeName(Folder $f, string $stem, string $ext): string {
		$name = "{$stem}.{$ext}";
		for ($i = 2; $f->nodeExists($name); $i++) {
			$name = "{$stem} ({$i}).{$ext}";
		}
		return $name;
	}

	/**
	 * @param array<string, mixed> $d
	 * @return array{receipt: ?array<string, mixed>, errors: list<string>}
	 */
	public function update(int $id, ?Person $p, string $uid, bool $office, array $d): array {
		$r = $this->receipts->getById($id);
		if ($r === null || !$this->canSee($r, $p, $uid, $office)) {
			return ['receipt' => null, 'errors' => ['Unknown receipt.']];
		}
		if (!$this->canChange($r, $p, $uid, $office)) {
			return ['receipt' => null, 'errors' => ['The office has already paid this; ask them to change it.']];
		}
		$before = $r->jsonSerialize();
		unset($d['uploads']);
		$errors = $this->fill($r, $d, $office);
		$doc = $this->qboDoc($id);
		if ($errors === [] && QboPurchases::live($doc)) {
			$isCharge = $doc['kind'] === 'charge';
			if ((int)$r->getCompanyId() !== (int)$before['companyId'] || $r->getPaidHow() !== $before['paidHow']
				|| ($isCharge && ((int)$r->getJobId() !== (int)$before['jobId'] || (float)$r->getAmount() !== (float)$before['amount']))) {
				$errors[] = $isCharge ? 'It’s matched to a charge in QuickBooks. Unlink it there first (office › Receipts), then change the job, amount or how it was paid.'
					: 'Its bill is in QuickBooks, so the company and how it was paid can’t change.';
			}
		}
		if ($errors !== []) {
			return ['receipt' => null, 'errors' => $errors];
		}
		$r->setUpdatedAt($this->time->getTime());
		$r = $this->receipts->update($r);
		$this->log($id, 'update', $uid, ['before' => $before]);
		return ['receipt' => $this->row($r), 'errors' => []];
	}

	/**
	 * Mark a supplier invoice paid, or a personal purchase paid back (office). $date null = not yet.
	 *
	 * @return array{receipt: ?array<string, mixed>, errors: list<string>}
	 */
	public function settle(int $id, ?string $date, string $uid): array {
		$r = $this->receipts->getById($id);
		if ($r === null) {
			return ['receipt' => null, 'errors' => ['Unknown receipt.']];
		}
		if (!in_array($r->getPaidHow(), ['personal', 'invoice'], true)) {
			return ['receipt' => null, 'errors' => ['Only supplier invoices and personal purchases are marked paid.']];
		}
		if (QboPurchases::live($this->qboDoc($id)) && $r->getPaidHow() === 'invoice') {
			return ['receipt' => null, 'errors' => ['It’s in QuickBooks, which keeps the payments. Pay it there; it shows paid here after the next read.']];
		}
		if ($date !== null && !EntryRules::isDate($date)) {
			return ['receipt' => null, 'errors' => ['The paid date must be a date.']];
		}
		$r->setSettledAt($date);
		$r->setSettledBy($date === null ? null : $uid);
		$r->setUpdatedAt($this->time->getTime());
		$r = $this->receipts->update($r);
		$this->log($id, $date === null ? 'unsettle' : 'settle', $uid, ['date' => $date]);
		return ['receipt' => $this->row($r), 'errors' => []];
	}

	/**
	 * Take a receipt off the list. Its files stay where they were filed (nothing is deleted).
	 *
	 * @return list<string> errors
	 */
	public function remove(int $id, ?Person $p, string $uid, bool $office): array {
		$r = $this->receipts->getById($id);
		if ($r === null || !$this->canSee($r, $p, $uid, $office)) {
			return ['Unknown receipt.'];
		}
		if (!$this->canChange($r, $p, $uid, $office)) {
			return ['The office has already paid this; ask them.'];
		}
		if (($doc = $this->qboDoc($id)) !== null && $doc['state'] === 'ok') {
			return [$doc['kind'] === 'bill' ? 'Its bill is in QuickBooks. Delete the bill there first; it can be removed here after the next read.' : 'It’s matched to a charge in QuickBooks. The office unlinks it first.'];
		}
		$this->log($id, 'remove', $uid, ['receipt' => $r->jsonSerialize(), 'files' => $r->fileList()]);
		$this->receipts->delete($r);
		return [];
	}

	// --- reading ---------------------------------------------------------------------------------

	/** What the receipt is in QuickBooks (0.8.1). @return ?array<string, mixed> */
	private function qboDoc(int $id): ?array {
		return \OCP\Server::get(QboPurchases::class)->doc($id);
	}

	/** @return array<string, mixed> */
	public function row(Receipt $r, ?array $jobs = null, ?array $people = null, ?array $docs = null): array {
		$job = $jobs[(int)$r->getJobId()] ?? $this->jobs->getById((int)$r->getJobId());
		$person = $r->getPersonId() !== null ? ($people[(int)$r->getPersonId()] ?? $this->people->getById((int)$r->getPersonId())) : null;
		return $r->jsonSerialize() + [
			'jobNumber' => $job?->getNumber(),
			// 0.8.0: the description too, so standing jobs of one customer can be told apart
			'jobLabel' => $job ? JobName::full($job, $this->companies->getById((int)$job->getCompanyId())?->getCode()) : null,
			'personName' => $person?->getDisplayName(),
			'poNumber' => $r->getPoId() ? $this->pos->getById((int)$r->getPoId())?->getNumber() : null,
			// 0.8.10: so the office form can say a linked PO was cancelled or is gone
			'poStatus' => $r->getPoId() ? ($this->pos->getById((int)$r->getPoId())?->getStatus() ?? 'missing') : null,
			// 0.8.11: the supplier it's tied to (the vendor may be typed another way)
			'supplierName' => $r->getSupplierId() ? ($this->supplierNames[(int)$r->getSupplierId()] ??= (string)$this->suppliers->getById((int)$r->getSupplierId())?->getName()) : null,
			'open' => in_array($r->getPaidHow(), ['personal', 'invoice'], true) && $r->getSettledAt() === null,
			// 0.7.3: bought on terms, the supplier's invoice not entered yet (the office adds its number)
			'invoiceToCome' => self::invoiceToCome($r),
			'ocrPending' => $r->getOcrState() === 'pending',
			'qbo' => QboPurchases::short($docs !== null ? ($docs[(int)$r->getId()] ?? null) : $this->qboDoc((int)$r->getId()), count($r->fileList())),
		];
	}

	/**
	 * Bought on our terms from the phone (a supplier picked from the terms list, 0.7.3) and the
	 * supplier's invoice not entered yet. Invoices the office typed without a number don't count (since
	 * 0.8.11 those have a supplier too, so it goes by the kind: the phone's are always receipts).
	 */
	public static function invoiceToCome(Receipt $r): bool {
		return $r->getPaidHow() === 'invoice' && $r->getKind() !== 'invoice' && $r->getSupplierId() !== null && ($r->getInvoiceNumber() ?? '') === '' && $r->getSettledAt() === null;
	}

	/** @return list<array<string, mixed>> the person's own, newest first */
	public function mine(?Person $p, string $uid, int $limit = 60): array {
		$seen = [];
		$out = [];
		$lists = [$this->receipts->findWhere(['created_by' => $uid])];
		if ($p !== null) {
			$lists[] = $this->receipts->findWhere(['person_id' => (int)$p->getId()]);
		}
		foreach ($lists as $list) {
			foreach ($list as $r) {
				if (!isset($seen[$r->getId()])) {
					$seen[$r->getId()] = true;
					$out[] = $r;
				}
			}
		}
		usort($out, fn ($a, $b) => [$b->getDocDate(), $b->getId()] <=> [$a->getDocDate(), $a->getId()]);
		return array_map(fn ($r) => $this->row($r), array_slice($out, 0, $limit));
	}

	/**
	 * The office list. Filters: companyId, month (YYYY-MM), jobId, status (open | paid | all),
	 * paidHow, q (vendor, job, invoice number, note).
	 *
	 * @param array<string, mixed> $f
	 * @return list<array<string, mixed>>
	 */
	public function list(array $f): array {
		$where = [];
		if (!empty($f['companyId'])) {
			$where['company_id'] = (int)$f['companyId'];
		}
		if (!empty($f['jobId'])) {
			$where['job_id'] = (int)$f['jobId'];
		}
		if (!empty($f['paidHow']) && isset(self::PAID[$f['paidHow']])) {
			$where['paid_how'] = (string)$f['paidHow'];
		}
		$month = preg_match('/^\d{4}-\d{2}$/', (string)($f['month'] ?? '')) ? (string)$f['month'] : null;
		$q = mb_strtolower(trim((string)($f['q'] ?? '')));
		$jobs = [];
		$people = [];
		foreach ($this->people->findWhere([]) as $p) {
			$people[(int)$p->getId()] = $p;
		}
		$out = [];
		$docs = \OCP\Server::get(QboPurchases::class)->docs();
		foreach ($this->receipts->findWhere($where, 'doc_date') as $r) {
			if ($month !== null && !str_starts_with((string)$r->getDocDate(), $month)) {
				continue;
			}
			$open = in_array($r->getPaidHow(), ['personal', 'invoice'], true) && $r->getSettledAt() === null;
			$status = (string)($f['status'] ?? 'all');
			$toCome = self::invoiceToCome($r);
			if (($status === 'open' && !$open) || ($status === 'paid' && $open) || ($status === 'tocome' && !$toCome)) {
				continue;
			}
			$jid = (int)$r->getJobId();
			$jobs[$jid] ??= $this->jobs->getById($jid);
			$row = $this->row($r, $jobs, $people, $docs);
			if ($q !== '' && !str_contains(mb_strtolower(implode(' ', [$row['vendor'], $row['supplierName'], $row['jobLabel'], $row['invoiceNumber'], $row['note'], $row['personName'], $row['card'], $row['poNumber']])), $q)) {
				continue;
			}
			$out[] = $row;
		}
		usort($out, fn ($a, $b) => [$b['docDate'], $b['id']] <=> [$a['docDate'], $a['id']]);
		return $out;
	}

	/** The n-th file of a receipt, found by its file id (so a folder rename doesn't lose it). */
	public function file(Receipt $r, int $n): ?File {
		$f = $r->fileList()[$n] ?? null;
		if ($f === null) {
			return null;
		}
		try {
			foreach ($this->root->getById((int)$f['id']) as $node) {
				if ($node instanceof File) {
					return $node;
				}
			}
		} catch (\Throwable) {
		}
		return null;
	}

	public function getReceipt(int $id): ?Receipt {
		return $this->receipts->getById($id);
	}

	/** A spreadsheet of the list (for the bookkeeper), with totals by how it was paid. */
	public function export(array $rows, string $title): string {
		$lines = [[['v' => 'Date', 'b' => true], ['v' => 'Job', 'b' => true], ['v' => 'Vendor', 'b' => true], ['v' => 'Type', 'b' => true],
			['v' => 'Invoice #', 'b' => true], ['v' => 'PO', 'b' => true], ['v' => 'Amount', 'b' => true], ['v' => 'Paid how', 'b' => true], ['v' => 'Card', 'b' => true],
			['v' => 'Due', 'b' => true], ['v' => 'Paid / paid back', 'b' => true], ['v' => 'Who', 'b' => true], ['v' => 'Note', 'b' => true], ['v' => 'File', 'b' => true]]];
		$totals = [];
		foreach ($rows as $x) {
			$lines[] = [$x['docDate'], $x['jobLabel'], $x['vendor'], self::KINDS[$x['kind']] ?? $x['kind'], $x['invoiceNumber'], $x['poNumber'] ?? null,
				$x['amount'] !== null ? (float)$x['amount'] : null, self::PAID[$x['paidHow']] ?? $x['paidHow'], $x['card'], $x['dueDate'],
				$x['settledAt'], $x['personName'], $x['note'], implode(', ', array_column($x['files'], 'path'))];
			$key = self::PAID[$x['paidHow']] ?? $x['paidHow'];
			$totals[$key] = ($totals[$key] ?? 0) + (float)($x['amount'] ?? 0);
		}
		$lines[] = [];
		foreach ($totals as $k => $v) {
			$lines[] = [null, null, null, null, null, ['v' => $k, 'b' => true], round($v, 2)];
		}
		$w = new OdsWriter();
		$w->addSheet(mb_substr($title, 0, 30), $lines, ['2.3cm', '5cm', '5cm', '3cm', '2.5cm', '2.3cm', '2.5cm', '3.5cm', '3cm', '2.3cm', '2.8cm', '3.5cm', '6cm', '10cm']);
		return $w->toString();
	}

	// --- reading the text on a picture (when the server offers it) --------------------------------

	/** @return list<string> notes */
	private function startOcr(Receipt $r, ?string $uid): array {
		if ($uid === null) {
			return [];
		}
		try {
			if (!in_array(self::OCR, $this->tasks->getAvailableTaskTypeIds(false, $uid), true)) {
				return [];
			}
			$ids = array_map(fn ($f) => (int)$f['id'], $r->fileList());
			$task = new Task(self::OCR, ['input' => $ids], 'crewledger', $uid, 'receipt:' . $r->getId());
			$this->tasks->scheduleTask($task);
			$r->setOcrState('pending');
			$this->receipts->update($r);
			return ['The server is reading the picture; empty vendor, date and amount fill in shortly. Check them.'];
		} catch (\Throwable $e) {
			$this->logger->info('CrewLedger: no text reading for receipt ' . $r->getId() . ': ' . $e->getMessage());
			return [];
		}
	}

	/** Called when the server has read the text: fills in what's still empty. */
	public function ocrDone(int $id, ?string $text): void {
		$r = $this->receipts->getById($id);
		if ($r === null) {
			return;
		}
		if ($text === null || trim($text) === '') {
			$r->setOcrState('failed');
			$this->receipts->update($r);
			return;
		}
		$found = self::readText($text);
		if (!$r->getVendor() && $found['vendor']) {
			$r->setVendor($found['vendor']);
			$r->setSupplierId(SupplierNames::match($found['vendor'], $this->companySuppliers((int)$r->getCompanyId()))?->getId());
		}
		if ($r->getAmount() === null && $found['amount'] !== null) {
			$r->setAmount($found['amount']);
		}
		$addedOn = (new \DateTimeImmutable('@' . (int)$r->getCreatedAt()))->setTimezone($this->time->getDateTime()->getTimezone())->format('Y-m-d');
		if ($found['date'] !== null && $r->getDocDate() === $addedOn) {
			// The date was left as the day it was added: the receipt's own date is better.
			$r->setDocDate($found['date']);
		}
		if (!$r->getInvoiceNumber() && $found['invoice'] && $r->getKind() === 'invoice') {
			$r->setInvoiceNumber($found['invoice']);
		}
		$r->setOcrText(mb_substr($text, 0, 20000));
		$r->setOcrState('read');
		$this->receipts->update($r);
	}

	/**
	 * Best guesses from a receipt's text: vendor (first line with letters), date, the total, an
	 * invoice number.
	 *
	 * @return array{vendor: ?string, date: ?string, amount: ?string, invoice: ?string}
	 */
	public static function readText(string $text): array {
		$lines = array_values(array_filter(array_map('trim', preg_split('/\R/', $text) ?: [])));
		$vendor = null;
		foreach (array_slice($lines, 0, 6) as $l) {
			if (preg_match('/\p{L}{3,}/u', $l) && !preg_match('/receipt|invoice|welcome|thank/i', $l)) {
				$vendor = mb_substr(preg_replace('/\s+/', ' ', $l), 0, 60);
				break;
			}
		}
		$date = null;
		if (preg_match('/\b(20\d{2})-(\d{1,2})-(\d{1,2})\b/', $text, $m)) {
			$date = sprintf('%04d-%02d-%02d', $m[1], $m[2], $m[3]);
		} elseif (preg_match('/\b(\d{1,2})[\/.-](\d{1,2})[\/.-](20\d{2}|\d{2})\b/', $text, $m)) {
			$y = strlen($m[3]) === 2 ? 2000 + (int)$m[3] : (int)$m[3];
			$date = sprintf('%04d-%02d-%02d', $y, $m[1], $m[2]);
		}
		if ($date !== null && !EntryRules::isDate($date)) {
			$date = null;
		}
		$money = '/\$?\s*(\d{1,3}(?:,\d{3})*|\d+)\.(\d{2})\b/';
		$amount = null;
		foreach ($lines as $l) {
			if (preg_match('/\b(grand\s+total|total|amount\s+due|balance\s+due)\b/i', $l) && !preg_match('/sub\s*-?\s*total|tax/i', $l)
				&& preg_match_all($money, $l, $mm, PREG_SET_ORDER)) {
				$last = end($mm);
				$amount = number_format((float)(str_replace(',', '', $last[1]) . '.' . $last[2]), 2, '.', '');
			}
		}
		if ($amount === null && preg_match_all($money, $text, $mm, PREG_SET_ORDER)) {
			$max = 0.0;
			foreach ($mm as $x) {
				$max = max($max, (float)(str_replace(',', '', $x[1]) . '.' . $x[2]));
			}
			$amount = $max > 0 ? number_format($max, 2, '.', '') : null;
		}
		$invoice = preg_match('/invoice\s*(?:no\.?|number|#)?\s*[:#]?\s*([A-Z0-9-]{3,20})/i', $text, $m) ? $m[1] : null;
		return ['vendor' => $vendor, 'date' => $date, 'amount' => $amount, 'invoice' => $invoice];
	}

	private function log(int $id, string $action, string $uid, array $data): void {
		$a = new Audit();
		$a->setEntity('receipt');
		$a->setEntityId($id);
		$a->setAction($action);
		$a->setUid($uid);
		$a->setData(json_encode($data) ?: null);
		$a->setCreatedAt($this->time->getTime());
		$this->audit->insert($a);
	}
}
