<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Service;

use OCA\CrewLedger\AppInfo\Application;
use OCA\CrewLedger\Db\CompanyMapper;
use OCA\CrewLedger\Db\Job;
use OCA\CrewLedger\Db\JobMapper;
use OCA\CrewLedger\Db\PoMapper;
use OCA\CrewLedger\Db\Receipt;
use OCA\CrewLedger\Db\ReceiptMapper;
use OCA\CrewLedger\Db\Supplier;
use OCA\CrewLedger\Db\SupplierMapper;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;

/**
 * Receipts and QuickBooks (06, 07; 0.8.1). Decided 2026-12-26:
 * - A supplier invoice goes to QuickBooks as a bill: the supplier's vendor, one line on the job's
 *   sub-customer, the PO number in the memo, the due date, the files attached. The line's account is
 *   the one picked on the invoice, else the supplier's, else the company's account for jobs or for
 *   overhead. Sent with a button, or hourly when the company has that on.
 * - Nothing is sent twice: a sent invoice is remembered; a bill QuickBooks already has with the same
 *   vendor and number is linked instead; and an expense that looks like the invoice's payment stops
 *   the bill until someone decides (the cost would count twice).
 * - A bill changed, paid or deleted in QuickBooks is left alone. Payments are QuickBooks's: a paid
 *   bill marks the invoice paid with the payment's date.
 * - A card receipt is matched to the card's charge by amount and date. When only one of each fits,
 *   the charge gets the job and the photo on its own; otherwise the office picks. The charge's
 *   account is never changed, and a charge tagged with another job is left as it is.
 */
class QboPurchases {
	/** Days a charge may post before / after the date on the receipt. */
	public const DAYS_BEFORE = 1;
	public const DAYS_AFTER = 5;
	/** How long after an invoice an expense for the same amount may be its payment. */
	private const PAY_DAYS = 120;
	private const COST_TYPES = ['Cost of Goods Sold', 'Expense', 'Other Expense'];
	private const CARD_TYPES = ['Credit Card', 'Bank'];
	/** settled_by of invoices QuickBooks says are paid. */
	public const BY_QBO = 'quickbooks';

	public function __construct(
		private QboClient $client,
		private QboService $qbo,
		private ReceiptMapper $receipts,
		private ReceiptService $receiptService,
		private JobMapper $jobs,
		private CompanyMapper $companies,
		private SupplierMapper $suppliers,
		private PoMapper $pos,
		private IDBConnection $db,
		private IAppConfig $config,
		private ILockingProvider $locks,
		private ITimeFactory $time,
	) {
	}

	// ---- settings per company ----------------------------------------------------------------

	private function json(string $key): array {
		$v = json_decode($this->config->getValueString(Application::APP_ID, $key, ''), true);
		return is_array($v) ? $v : [];
	}

	/** @return array{job: string, overhead: string, suppliers: array<string, string>, cards: array<string, string>, autoBills: bool} */
	public function settings(int $cid): array {
		$a = $this->json('qbo_accounts_' . $cid);
		return ['job' => (string)($a['job'] ?? ''), 'overhead' => (string)($a['overhead'] ?? ''),
			'suppliers' => array_map('strval', (array)($a['suppliers'] ?? [])),
			'cards' => array_map('strval', $this->json('qbo_cards_' . $cid)),
			'autoBills' => $this->autoSince($cid) > 0];
	}

	private function autoSince(int $cid): int {
		return (int)$this->config->getValueString(Application::APP_ID, 'qbo_auto_bills_' . $cid, '0');
	}

	/** Active accounts of some types. @return array<string, array{id: string, name: string, type: string}> */
	private function accounts(int $cid, array $types): array {
		$out = [];
		foreach ($this->qbo->names($cid, 'account') as $a) {
			if ($a['active'] && in_array((string)$a['acct_type'], $types, true)) {
				$out[(string)$a['qbo_id']] = ['id' => (string)$a['qbo_id'], 'name' => (string)($a['full_name'] ?: $a['name']), 'type' => (string)$a['acct_type']];
			}
		}
		return $out;
	}

	/**
	 * @param array<string, mixed> $d job, overhead, suppliers (supplier id → account), cards (card → account), autoBills; only what's given changes
	 * @return list<string> errors
	 */
	public function saveSettings(int $cid, array $d, string $uid): array {
		$cost = $this->accounts($cid, self::COST_TYPES);
		$card = $this->accounts($cid, self::CARD_TYPES);
		$s = $this->settings($cid);
		foreach (['job', 'overhead'] as $k) {
			if (array_key_exists($k, $d)) {
				$v = (string)$d[$k];
				if ($v !== '' && !isset($cost[$v])) {
					return ['Pick an active cost of goods sold or expense account from QuickBooks.'];
				}
				$s[$k] = $v;
			}
		}
		foreach (['suppliers' => $cost, 'cards' => $card] as $k => $known) {
			foreach ((array)($d[$k] ?? []) as $key => $v) {
				if ((string)$v === '') {
					unset($s[$k][(string)$key]);
				} elseif (isset($known[(string)$v])) {
					$s[$k][(string)$key] = (string)$v;
				} else {
					return [$k === 'cards' ? 'Pick the card’s account from QuickBooks.' : 'Pick an active account from QuickBooks.'];
				}
			}
		}
		$this->config->setValueString(Application::APP_ID, 'qbo_accounts_' . $cid, json_encode(['job' => $s['job'], 'overhead' => $s['overhead'], 'suppliers' => (object)$s['suppliers']]) ?: '{}');
		$this->config->setValueString(Application::APP_ID, 'qbo_cards_' . $cid, json_encode((object)$s['cards']) ?: '{}');
		if (array_key_exists('autoBills', $d) && (bool)$d['autoBills'] !== $s['autoBills']) {
			$this->config->setValueString(Application::APP_ID, 'qbo_auto_bills_' . $cid, $d['autoBills'] ? (string)$this->time->getTime() : '0');
		}
		$this->qbo->log('qbo_settings', $cid, 'purchases', $uid, $d);
		return [];
	}

	// ---- what each receipt is in QuickBooks --------------------------------------------------

	/** @return array<int, array<string, mixed>> receipt id → row */
	public function docs(?int $cid = null): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('cl_qbo_docs');
		if ($cid !== null) {
			$qb->where($qb->expr()->eq('company_id', $qb->createNamedParameter($cid)));
		}
		$r = $qb->executeQuery();
		$out = [];
		while ($row = $r->fetch()) {
			$out[(int)$row['receipt_id']] = $row;
		}
		$r->closeCursor();
		return $out;
	}

	/** @return ?array<string, mixed> */
	public function doc(int $receiptId): ?array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('cl_qbo_docs')->where($qb->expr()->eq('receipt_id', $qb->createNamedParameter($receiptId)));
		$r = $qb->executeQuery();
		$row = $r->fetch();
		$r->closeCursor();
		return $row ?: null;
	}

	/** Is the receipt tied to a bill or charge that's still there? @param ?array<string, mixed> $doc */
	public static function live(?array $doc): bool {
		return $doc !== null && $doc['state'] === 'ok';
	}

	/** @param array<string, mixed> $set */
	private function saveDoc(int $receiptId, array $set): void {
		$have = $this->doc($receiptId);
		$qb = $this->db->getQueryBuilder();
		if ($have === null) {
			$qb->insert('cl_qbo_docs');
			foreach (['receipt_id' => $receiptId] + $set as $k => $v) {
				$qb->setValue($k, $qb->createNamedParameter($v));
			}
		} else {
			$qb->update('cl_qbo_docs');
			foreach ($set as $k => $v) {
				$qb->set($k, $qb->createNamedParameter($v));
			}
			$qb->where($qb->expr()->eq('receipt_id', $qb->createNamedParameter($receiptId)));
		}
		$qb->executeStatement();
	}

	/** @param ?array<string, mixed> $doc @return array{files: list<int>, tag: ?string} */
	private static function kept(?array $doc): array {
		$v = json_decode((string)($doc['attached'] ?? ''), true);
		return ['files' => array_map('intval', $v['files'] ?? []), 'tag' => isset($v['tag']) ? (string)$v['tag'] : null];
	}

	/** For receipt lists: what it is in QuickBooks. @param ?array<string, mixed> $doc @return ?array<string, mixed> */
	public static function short(?array $doc, int $files = 0): ?array {
		if ($doc === null) {
			return null;
		}
		return ['kind' => $doc['kind'], 'state' => $doc['state'], 'qboId' => $doc['qbo_id'], 'balance' => $doc['balance'] === null ? null : (float)$doc['balance'],
			'note' => $doc['note'], 'how' => $doc['how'], 'at' => (int)$doc['made_at'], 'by' => $doc['made_by'],
			'missingFiles' => max(0, $files - count(self::kept($doc)['files']))];
	}

	// ---- QuickBooks's expenses and charges, as read ------------------------------------------

	/** @return array<string, array<string, mixed>> purchase id → date, total, party, account, categories, customers */
	private function purchases(int $cid): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('cl_qbo_txns')->where($qb->expr()->eq('company_id', $qb->createNamedParameter($cid)))
			->andWhere($qb->expr()->eq('txn_type', $qb->createNamedParameter('Purchase')))->orderBy('txn_date')->addOrderBy('id');
		$r = $qb->executeQuery();
		$out = [];
		while ($x = $r->fetch()) {
			$id = (string)$x['qbo_id'];
			$out[$id] ??= ['id' => $id, 'date' => (string)$x['txn_date'], 'total' => 0.0, 'party' => (string)$x['party'], 'partyId' => (string)$x['party_id'],
				'account' => (string)$x['account_id'], 'doc' => $x['doc_number'], 'categories' => [], 'customers' => []];
			$out[$id]['total'] = round($out[$id]['total'] + (float)$x['amount'], 2);
			$out[$id]['categories'][(string)$x['category']] = true;
			if ((string)$x['qbo_customer_id'] !== '') {
				$out[$id]['customers'][(string)$x['qbo_customer_id']] = true;
			}
		}
		$r->closeCursor();
		foreach ($out as &$p) {
			$p['categories'] = array_values(array_filter(array_map('strval', array_keys($p['categories']))));
			$p['customers'] = array_map('strval', array_keys($p['customers']));
		}
		return $out;
	}

	private static function sameMoney(float $a, float $b): bool {
		return (int)round($a * 100) === (int)round($b * 100);
	}

	private static function plus(string $date, int $days): string {
		return (new \DateTimeImmutable($date))->modify(($days >= 0 ? '+' : '') . $days . ' days')->format('Y-m-d');
	}

	/** Charge ids already tied to a receipt. @param array<int, array<string, mixed>> $docs @return array<string, int> */
	private static function taken(array $docs): array {
		$out = [];
		foreach ($docs as $rid => $d) {
			if ($d['kind'] === 'charge' && $d['state'] === 'ok') {
				$out[(string)$d['qbo_id']] = $rid;
			}
		}
		return $out;
	}

	/** The QuickBooks account of the card on a receipt: by its label, else by its last four digits. @param array<string, string> $cards */
	public static function cardAccount(array $cards, string $card): ?string {
		$card = trim($card);
		if (isset($cards[$card])) {
			return $cards[$card];
		}
		if (preg_match('/(\d{4})(?!.*\d)/', $card, $m)) {
			$hit = [];
			foreach ($cards as $label => $acct) {
				if (preg_match('/\b' . $m[1] . '\b/', (string)$label)) {
					$hit[$acct] = true;
				}
			}
			if (count($hit) === 1) {
				return (string)array_key_first($hit);
			}
		}
		return null;
	}

	/**
	 * Which charges fit a card receipt: its card's account, the exact amount, the date 1 day before to
	 * 5 days after the one on the receipt; not already tied to a receipt.
	 *
	 * @param array<string, array<string, mixed>> $purchases
	 * @param array<string, int> $taken
	 * @return list<array<string, mixed>>
	 */
	private function chargesFor(Receipt $r, ?string $account, array $purchases, array $taken): array {
		if ($account === null || $r->getAmount() === null || !EntryRules::isDate((string)$r->getDocDate())) {
			return [];
		}
		$from = self::plus((string)$r->getDocDate(), -self::DAYS_BEFORE);
		$to = self::plus((string)$r->getDocDate(), self::DAYS_AFTER);
		return array_values(array_filter($purchases, fn ($p) => $p['account'] === $account && !isset($taken[$p['id']])
			&& self::sameMoney($p['total'], (float)$r->getAmount()) && $p['date'] >= $from && $p['date'] <= $to));
	}

	/**
	 * Expenses that look like a supplier invoice's payment: the exact amount, the same payee (or none
	 * given, as the bank feed often leaves it), up to 120 days after the invoice.
	 *
	 * @param array<string, array<string, mixed>> $purchases
	 * @param array<string, int> $taken
	 * @return list<array<string, mixed>>
	 */
	private function paymentsFor(Receipt $r, ?string $vendorId, array $purchases, array $taken, bool $payeeNeeded = false): array {
		if ($r->getAmount() === null || (float)$r->getAmount() <= 0) {
			return [];
		}
		$from = self::plus((string)$r->getDocDate(), -5);
		$to = self::plus((string)$r->getDocDate(), self::PAY_DAYS);
		$names = $this->payeeNames($r);
		return array_values(array_filter($purchases, function ($p) use ($r, $vendorId, $from, $to, $names, $taken, $payeeNeeded) {
			if (isset($taken[$p['id']]) || $p['date'] < $from || $p['date'] > $to || !self::sameMoney($p['total'], (float)$r->getAmount())) {
				return false;
			}
			if ($p['party'] === '' && $p['partyId'] === '') {
				return !$payeeNeeded;
			}
			return ($vendorId !== null && $p['partyId'] === $vendorId) || in_array(QboService::norm($p['party']), $names, true);
		}));
	}

	// ---- supplier invoices → bills -----------------------------------------------------------

	private function supplierOf(Receipt $r, int $cid): ?Supplier {
		$ids = [(int)$r->getSupplierId(), $r->getPoId() ? (int)$this->pos->getById((int)$r->getPoId())?->getSupplierId() : 0];
		$mine = $this->qbo->companySuppliers($cid);
		foreach ($ids as $id) {
			foreach ($mine as $s) {
				if ($id > 0 && (int)$s->getId() === $id) {
					return $s;
				}
			}
		}
		// 0.8.11: by its name on the list or another name learned for it
		return SupplierNames::match((string)$r->getVendor(), $mine);
	}

	/** Every name the receipt's vendor goes by, ready to compare with a payee (0.8.11). @return list<string> */
	private function payeeNames(Receipt $r): array {
		$s = $this->supplierOf($r, (int)$r->getCompanyId());
		return array_values(array_unique(array_filter(array_merge([QboService::norm((string)$r->getVendor())], $s !== null ? SupplierNames::keys($s) : []), fn ($n) => $n !== '')));
	}

	/** @return array{id: ?string, supplier: ?Supplier, add: bool, error: ?string} the QuickBooks vendor for a receipt */
	private function vendorOf(Receipt $r, int $cid): array {
		$s = $this->supplierOf($r, $cid);
		if ($s !== null) {
			$l = $this->qbo->links($cid, 'vendor')[(string)$s->getId()] ?? null;
			if ($l !== null) {
				return ['id' => (string)$l['qbo_id'], 'supplier' => $s, 'add' => false, 'error' => null];
			}
		}
		$name = $s !== null ? (string)$s->getName() : (string)$r->getVendor();
		if (trim($name) === '') {
			return ['id' => null, 'supplier' => null, 'add' => false, 'error' => 'Type the supplier’s name first.'];
		}
		$hits = array_values(array_filter($this->qbo->names($cid, 'vendor'), fn ($v) => QboService::norm((string)$v['name']) === QboService::norm($name)));
		if ($hits === [] && $s !== null) {
			// 0.8.11: the vendor may be in QuickBooks under another name learned for the supplier
			$keys = SupplierNames::keys($s);
			$hits = array_values(array_filter($this->qbo->names($cid, 'vendor'), fn ($v) => in_array(QboService::norm((string)$v['name']), $keys, true)));
		}
		if (count($hits) > 1) {
			return ['id' => null, 'supplier' => $s, 'add' => false, 'error' => "QuickBooks has more than one vendor named like “{$name}”. Link the right one on the QuickBooks tab › Names and jobs › Suppliers."];
		}
		if (count($hits) === 1) {
			return ['id' => (string)$hits[0]['qbo_id'], 'supplier' => $s, 'add' => false, 'error' => null];
		}
		if ($s !== null) {
			return ['id' => null, 'supplier' => $s, 'add' => true, 'error' => null];
		}
		return ['id' => null, 'supplier' => null, 'add' => false, 'error' => "“{$name}” isn’t a vendor in QuickBooks or a supplier for this company. Pick the supplier on the receipt, or add it on Purchasing › Suppliers."];
	}

	/**
	 * The account a receipt's cost posts to, and why.
	 *
	 * @return array{id: ?string, name: ?string, from: string}
	 */
	private function accountOf(Receipt $r, ?Job $j, ?Supplier $s, int $cid): array {
		$set = $this->settings($cid);
		$known = $this->accounts($cid, self::COST_TYPES);
		$kind = $j !== null && $j->getKind() === 'overhead' ? 'overhead' : 'job';
		foreach (['invoice' => (string)$r->getQboAccount(), 'supplier' => $s !== null ? ($set['suppliers'][(string)$s->getId()] ?? '') : '', $kind => $set[$kind]] as $from => $id) {
			if ($id !== '' && isset($known[$id])) {
				return ['id' => $id, 'name' => $known[$id]['name'], 'from' => $from];
			}
		}
		return ['id' => null, 'name' => null, 'from' => $kind];
	}

	/**
	 * What a supplier invoice's bill would say, or why it can't be made yet. Changes nothing.
	 *
	 * @return array<string, mixed>
	 */
	private function plan(Receipt $r): array {
		$cid = (int)$r->getCompanyId();
		$j = $r->getJobId() ? $this->jobs->getById((int)$r->getJobId()) : null;
		$errors = [];
		if ($r->getPaidHow() !== 'invoice') {
			$errors[] = 'Only supplier invoices to pay go to QuickBooks as bills.';
		}
		if ($r->getSettledAt() !== null) {
			$errors[] = 'It’s already marked paid.';
		}
		if (trim((string)$r->getInvoiceNumber()) === '') {
			$errors[] = 'Add the invoice number first.';
		}
		if ($r->getAmount() === null || (float)$r->getAmount() <= 0) {
			$errors[] = $r->getAmount() === null ? 'Add the amount first.' : 'Supplier credits aren’t sent. Enter them in QuickBooks.';
		}
		$v = $this->vendorOf($r, $cid);
		if ($v['error'] !== null) {
			$errors[] = $v['error'];
		}
		$a = $this->accountOf($r, $j, $v['supplier'], $cid);
		if ($a['id'] === null) {
			$errors[] = 'Pick the QuickBooks account for ' . ($a['from'] === 'overhead' ? 'overhead' : 'jobs') . ' on the QuickBooks tab › Bills and card charges, or pick one on this invoice.';
		}
		return ['errors' => $errors, 'job' => $j, 'vendor' => $v, 'account' => $a];
	}

	/** The job's sub-customer in QuickBooks, added first if needed; null for overhead. @return array{id: ?string, error: ?string, added: ?string} */
	private function customerFor(?Job $j, int $cid, string $uid): array {
		if ($j === null || !in_array($j->getKind(), ['job', 'standing'], true)) {
			return ['id' => null, 'error' => null, 'added' => null];
		}
		$l = $this->qbo->links($cid, 'job')[(string)$j->getId()] ?? null;
		if ($l !== null) {
			return ['id' => (string)$l['qbo_id'], 'error' => null, 'added' => null];
		}
		$p = $this->qbo->pushJob($j, $uid);
		return $p['errors'] === [] ? ['id' => (string)$p['qboId'], 'error' => null, 'added' => (string)$p['name']]
			: ['id' => null, 'error' => 'Job ' . $j->getNumber() . ' isn’t in QuickBooks yet: ' . implode(' ', $p['errors']), 'added' => null];
	}

	/** @return array<string, mixed> the bill's own fields */
	private function billFields(Receipt $r, string $vendorId, string $accountId, ?string $customerId): array {
		$po = $r->getPoId() ? $this->pos->getById((int)$r->getPoId()) : null;
		$j = $r->getJobId() ? $this->jobs->getById((int)$r->getJobId()) : null;
		$memo = array_filter([$po !== null ? 'PO ' . $po->getNumber() : null, $j !== null ? ($j->getKind() === 'overhead' ? 'Code ' : 'Job ') . $j->getNumber() : null, $r->getNote(), 'From CrewLedger']);
		$detail = ['AccountRef' => ['value' => $accountId]];
		if ($customerId !== null) {
			$detail += ['CustomerRef' => ['value' => $customerId], 'BillableStatus' => 'NotBillable'];
		}
		$b = [
			'VendorRef' => ['value' => $vendorId],
			'TxnDate' => (string)$r->getDocDate(),
			'DocNumber' => mb_substr(trim((string)$r->getInvoiceNumber()), 0, 21),
			'PrivateNote' => mb_substr(implode(' · ', $memo), 0, 4000),
			'Line' => [['DetailType' => 'AccountBasedExpenseLineDetail', 'Amount' => round((float)$r->getAmount(), 2),
				'Description' => mb_substr(trim(($po !== null ? 'PO ' . $po->getNumber() . ' ' : '') . ($j !== null ? $j->getNumber() . ' ' . $j->getDescription() : '')), 0, 4000),
				'AccountBasedExpenseLineDetail' => $detail]],
		];
		if ($r->getDueDate()) {
			$b['DueDate'] = (string)$r->getDueDate();
		}
		return $b;
	}

	/** @return array{errors: list<string>, notes: list<string>, expenses: list<array<string, mixed>>, linked: bool} */
	private static function result(array $errors, array $notes = [], array $expenses = [], bool $linked = false): array {
		return ['errors' => array_values($errors), 'notes' => array_values($notes), 'expenses' => $expenses, 'linked' => $linked];
	}

	/** One change at a time per receipt, so two clicks (or a click and the hourly run) can't both send it. */
	private function locked(int $receiptId, callable $f): array {
		$lock = 'crewledger/qbodoc/' . $receiptId;
		try {
			$this->locks->acquireLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
		} catch (LockedException) {
			return self::result(['This one is being sent right now.']);
		}
		try {
			return $f();
		} finally {
			$this->locks->releaseLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}

	/**
	 * Send a supplier invoice to QuickBooks as a bill, once.
	 *
	 * @param bool $anyway send it although QuickBooks has an expense that looks like its payment
	 * @param bool $again send a new one although its bill was deleted in QuickBooks
	 * @return array{errors: list<string>, notes: list<string>, expenses: list<array<string, mixed>>, linked: bool}
	 */
	public function sendBill(int $receiptId, string $uid, bool $anyway = false, bool $again = false, string $how = 'button'): array {
		return $this->locked($receiptId, fn () => $this->doSendBill($receiptId, $uid, $anyway, $again, $how));
	}

	private function doSendBill(int $receiptId, string $uid, bool $anyway, bool $again, string $how): array {
		$r = $this->receipts->getById($receiptId);
		if ($r === null) {
			return self::result(['Unknown receipt.']);
		}
		$cid = (int)$r->getCompanyId();
		if ($this->client->conn($cid) === null) {
			return self::result(['This company isn’t connected to QuickBooks.']);
		}
		$doc = $this->doc($receiptId);
		if (self::live($doc)) {
			return self::result(['It’s already in QuickBooks.']);
		}
		if ($doc !== null && $doc['state'] === 'deleted' && !$again) {
			return self::result(['Its bill was deleted in QuickBooks, so CrewLedger leaves it alone. Use Send again if it should be there.']);
		}
		$plan = $this->plan($r);
		if ($plan['errors'] !== []) {
			return self::result($plan['errors']);
		}
		$notes = [];
		$vendorId = $plan['vendor']['id'];
		// A bill the office already typed in QuickBooks, or one sent when the answer got lost on the way.
		$number = mb_substr(trim((string)$r->getInvoiceNumber()), 0, 21);
		if ($vendorId !== null) {
			$q = $this->client->queryAll($cid, 'Bill', "DocNumber = '" . addcslashes($number, "'\\") . "'");
			if (!$q['ok']) {
				return self::result(['Checking QuickBooks for the invoice number failed: ' . $q['message']]);
			}
			foreach ($q['rows'] as $b) {
				if ((string)($b['VendorRef']['value'] ?? '') !== $vendorId) {
					continue;
				}
				if (!self::sameMoney((float)($b['TotalAmt'] ?? 0), (float)$r->getAmount())) {
					return self::result(['QuickBooks already has bill ' . $number . ' from this vendor for $' . number_format((float)($b['TotalAmt'] ?? 0), 2) . ', but this invoice is $' . number_format((float)$r->getAmount(), 2) . '. Correct one of them first.']);
				}
				foreach ($this->docs($cid) as $rid => $d) {
					if ($rid !== $receiptId && $d['kind'] === 'bill' && $d['state'] === 'ok' && (string)$d['qbo_id'] === (string)$b['Id']) {
						return self::result(['That invoice number from this supplier is already on another receipt, and its bill is in QuickBooks. Is this one a duplicate?']);
					}
				}
				// one CrewLedger sent itself, when the answer never arrived, is still its own
				$ours = str_contains((string)($b['PrivateNote'] ?? ''), 'From CrewLedger');
				$this->saveDoc($receiptId, ['company_id' => $cid, 'kind' => 'bill', 'qbo_id' => (string)$b['Id'], 'state' => 'ok', 'sync_token' => $ours ? (string)($b['SyncToken'] ?? '0') : null, 'balance' => (string)(float)($b['Balance'] ?? 0),
					'attached' => null, 'note' => $ours ? null : 'Already in QuickBooks', 'how' => $ours ? $how : 'found', 'made_by' => $uid, 'made_at' => $this->time->getTime()]);
				$more = $ours ? $this->attach($r, $uid) : [];
				$this->qbo->log('qbo_push', $cid, 'bill_found', $uid, ['receipt' => $receiptId, 'number' => $number, 'qbo' => (string)$b['Id']]);
				$this->paidStatus($cid);
				return self::result([], array_merge(['QuickBooks already had this bill, so it was linked. No second bill was sent.'], $more), [], true);
			}
		}
		if (!$anyway) {
			$pay = $this->paymentsFor($r, $vendorId, $this->purchases($cid), self::taken($this->docs($cid)));
			if ($pay !== []) {
				return self::result(['QuickBooks already has an expense for this amount that may be this invoice’s payment. A bill would count the cost twice.'], [], $this->expenseRows($cid, $pay));
			}
		}
		$cust = $this->customerFor($plan['job'], $cid, $uid);
		if ($cust['error'] !== null) {
			return self::result([$cust['error']]);
		}
		if ($cust['added'] !== null) {
			$notes[] = 'Added job “' . $cust['added'] . '” to QuickBooks.';
		}
		if ($plan['vendor']['add']) {
			$s = $plan['vendor']['supplier'];
			$p = $this->qbo->pushVendor($cid, (int)$s->getId(), $uid);
			if ($p['errors'] !== []) {
				return self::result($p['errors'], $notes);
			}
			$vendorId = (string)$this->qbo->links($cid, 'vendor')[(string)$s->getId()]['qbo_id'];
			$notes[] = 'Added vendor “' . $s->getName() . '” to QuickBooks.';
		}
		$body = $this->billFields($r, (string)$vendorId, (string)$plan['account']['id'], $cust['id']);
		$res = $this->client->post($cid, 'bill', $body, 'clb-' . $receiptId . '-' . substr(hash('sha256', json_encode($body) . '|' . ($doc['made_at'] ?? '')), 0, 24));
		if (!$res['ok']) {
			return self::result(['Sending the bill failed: ' . $res['message']], $notes);
		}
		$b = $res['data']['Bill'];
		$this->saveDoc($receiptId, ['company_id' => $cid, 'kind' => 'bill', 'qbo_id' => (string)$b['Id'], 'state' => 'ok', 'sync_token' => (string)($b['SyncToken'] ?? '0'),
			'balance' => (string)(float)($b['Balance'] ?? $r->getAmount()), 'attached' => null, 'note' => null, 'how' => $how, 'made_by' => $uid, 'made_at' => $this->time->getTime()]);
		$this->qbo->log('qbo_push', $cid, 'bill', $uid, ['receipt' => $receiptId, 'number' => $number, 'qbo' => (string)$b['Id'], 'total' => (float)$r->getAmount(), 'account' => $plan['account']['name']]);
		return self::result([], array_merge($notes, $this->attach($r, $uid)));
	}

	/**
	 * Attach the receipt's files that aren't in QuickBooks yet. A file that fails is kept for another try.
	 *
	 * @return list<string> notes on what didn't work
	 */
	private function attach(Receipt $r, string $uid): array {
		$doc = $this->doc((int)$r->getId());
		if (!self::live($doc)) {
			return [];
		}
		$cid = (int)$doc['company_id'];
		$kept = self::kept($doc);
		$entity = $doc['kind'] === 'bill' ? 'Bill' : 'Purchase';
		$notes = [];
		$new = 0;
		foreach ($r->fileList() as $n => $f) {
			if (in_array((int)$f['id'], $kept['files'], true)) {
				continue;
			}
			$node = $this->receiptService->file($r, $n);
			if ($node === null) {
				$notes[] = 'The file “' . ($f['name'] ?? '') . '” wasn’t found, so it isn’t attached.';
				continue;
			}
			$ext = strtolower(pathinfo((string)$node->getName(), PATHINFO_EXTENSION));
			$mime = ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'heic' => 'image/heic', 'webp' => 'image/webp'][$ext] ?? $node->getMimeType();
			$u = $this->client->upload($cid, $entity, (string)$doc['qbo_id'], (string)$node->getName(), $mime, (string)$node->getContent());
			if (!$u['ok']) {
				$notes[] = 'The file “' . $node->getName() . '” wasn’t attached: ' . $u['message'];
				continue;
			}
			$kept['files'][] = (int)$f['id'];
			$new++;
		}
		$set = ['attached' => json_encode(array_filter($kept, fn ($v) => $v !== null)), 'note' => $notes === [] ? null : implode(' ', $notes)];
		if ($new > 0 && $doc['kind'] === 'bill' && $doc['sync_token'] !== null) {
			// attaching can raise the bill's version; keep the one after, so only someone's change counts as a change
			$g = $this->client->get($cid, 'bill/' . $doc['qbo_id']);
			if ($g['ok']) {
				$set['sync_token'] = (string)($g['data']['Bill']['SyncToken'] ?? $doc['sync_token']);
			}
		}
		$this->saveDoc((int)$r->getId(), $set);
		if ($new > 0) {
			$this->qbo->log('qbo_push', $cid, 'attach', $uid, ['receipt' => (int)$r->getId(), 'files' => $new, 'qbo' => (string)$doc['qbo_id']]);
		}
		return $notes;
	}

	/** Try again to attach what's missing. @return array{errors: list<string>, notes: list<string>, expenses: list<array<string, mixed>>, linked: bool} */
	public function attachAgain(int $receiptId, string $uid): array {
		return $this->locked($receiptId, function () use ($receiptId, $uid) {
			$r = $this->receipts->getById($receiptId);
			if ($r === null || !self::live($this->doc($receiptId))) {
				return self::result(['It isn’t in QuickBooks.']);
			}
			$notes = $this->attach($r, $uid);
			return self::result($notes);
		});
	}

	/**
	 * Correct a bill CrewLedger sent (after the invoice was corrected here), while nobody has touched or
	 * paid it in QuickBooks.
	 *
	 * @return array{errors: list<string>, notes: list<string>, expenses: list<array<string, mixed>>, linked: bool}
	 */
	public function updateBill(int $receiptId, string $uid): array {
		return $this->locked($receiptId, function () use ($receiptId, $uid) {
			$r = $this->receipts->getById($receiptId);
			$doc = $this->doc($receiptId);
			if ($r === null || !self::live($doc) || $doc['kind'] !== 'bill') {
				return self::result(['It isn’t a bill in QuickBooks.']);
			}
			if ($doc['sync_token'] === null) {
				return self::result(['The office typed this bill in QuickBooks, so CrewLedger leaves it alone. Change it there.']);
			}
			$cid = (int)$doc['company_id'];
			$g = $this->client->get($cid, 'bill/' . $doc['qbo_id']);
			if (!$g['ok']) {
				return self::result(['Reading the bill from QuickBooks failed: ' . $g['message']]);
			}
			$b = $g['data']['Bill'];
			if (!self::sameMoney((float)($b['Balance'] ?? 0), (float)($b['TotalAmt'] ?? 0))) {
				return self::result(['The bill has a payment in QuickBooks, so CrewLedger leaves it alone. Change it there.']);
			}
			if ((string)$b['SyncToken'] !== (string)$doc['sync_token']) {
				return self::result(['Someone changed the bill in QuickBooks, so CrewLedger leaves it alone. Change it there.']);
			}
			$plan = $this->plan($r);
			if ($plan['errors'] !== [] || $plan['vendor']['id'] === null) {
				return self::result($plan['errors'] ?: ['Link the supplier to its QuickBooks vendor first.']);
			}
			$cust = $this->customerFor($plan['job'], $cid, $uid);
			if ($cust['error'] !== null) {
				return self::result([$cust['error']]);
			}
			$f = $this->billFields($r, (string)$plan['vendor']['id'], (string)$plan['account']['id'], $cust['id']);
			if (isset($b['Line'][0]['Id'])) {
				$f['Line'][0]['Id'] = $b['Line'][0]['Id'];
			}
			if (!isset($f['DueDate'])) {
				unset($b['DueDate']);
			}
			$res = $this->client->post($cid, 'bill', $f + $b);
			if (!$res['ok']) {
				return self::result(['Updating the bill failed: ' . $res['message']]);
			}
			$n = $res['data']['Bill'];
			$this->saveDoc($receiptId, ['sync_token' => (string)$n['SyncToken'], 'balance' => (string)(float)($n['Balance'] ?? 0)]);
			$this->qbo->log('qbo_push', $cid, 'bill_update', $uid, ['receipt' => $receiptId, 'qbo' => (string)$n['Id'], 'total' => (float)$r->getAmount()]);
			return self::result([], array_merge(['Bill updated.'], $this->attach($r, $uid)));
		});
	}

	/**
	 * Send every supplier invoice that's ready. Ones that may already be paid in QuickBooks are left for a look.
	 *
	 * @return array{sent: int, linked: int, failed: list<string>}
	 */
	public function sendReady(int $cid, string $uid, string $how = 'button', int $since = 0): array {
		$out = ['sent' => 0, 'linked' => 0, 'failed' => []];
		$docs = $this->docs($cid);
		foreach ($this->receipts->findWhere(['company_id' => $cid, 'paid_how' => 'invoice'], 'doc_date') as $r) {
			if ($r->getSettledAt() !== null || isset($docs[(int)$r->getId()]) || (int)$r->getCreatedAt() < $since || $this->plan($r)['errors'] !== []) {
				continue;
			}
			$x = $this->sendBill((int)$r->getId(), $uid, false, false, $how);
			if ($x['errors'] !== []) {
				$out['failed'][] = $r->getVendor() . ' #' . $r->getInvoiceNumber() . ': ' . $x['errors'][0];
			} else {
				$out[$x['linked'] ? 'linked' : 'sent']++;
			}
		}
		return $out;
	}

	// ---- card receipts ↔ charges, invoices ↔ expenses ----------------------------------------

	/**
	 * Tie a receipt to a charge (or an invoice to the expense that paid it): the job goes on the charge's
	 * lines and the files are attached. The charge's accounts, amounts and payee stay as they are.
	 *
	 * @return array{errors: list<string>, notes: list<string>, expenses: list<array<string, mixed>>, linked: bool}
	 */
	public function applyCharge(int $receiptId, string $purchaseId, string $uid, string $how = 'hand'): array {
		return $this->locked($receiptId, function () use ($receiptId, $purchaseId, $uid, $how) {
			$r = $this->receipts->getById($receiptId);
			if ($r === null || !in_array($r->getPaidHow(), ['card', 'invoice'], true)) {
				return self::result(['Only card receipts and supplier invoices are matched to QuickBooks.']);
			}
			$cid = (int)$r->getCompanyId();
			$doc = $this->doc($receiptId);
			if (self::live($doc)) {
				return self::result(['It’s already in QuickBooks. Unlink it first.']);
			}
			if (isset(self::taken($this->docs($cid))[$purchaseId])) {
				return self::result(['Another receipt is already on that charge.']);
			}
			if (!isset($this->purchases($cid)[$purchaseId])) {
				return self::result(['That charge wasn’t found. Read from QuickBooks and look again.']);
			}
			$g = $this->client->get($cid, 'purchase/' . $purchaseId);
			if (!$g['ok']) {
				return self::result(['Reading the charge from QuickBooks failed: ' . $g['message']]);
			}
			$p = $g['data']['Purchase'];
			$total = (float)($p['TotalAmt'] ?? 0) * (!empty($p['Credit']) ? -1 : 1);
			if ($r->getAmount() === null || !self::sameMoney($total, (float)$r->getAmount())) {
				return self::result(['The charge is $' . number_format($total, 2) . ' in QuickBooks and the receipt is ' . ($r->getAmount() === null ? 'missing its amount' : '$' . number_format((float)$r->getAmount(), 2)) . '. Correct the receipt first.']);
			}
			$j = $r->getJobId() ? $this->jobs->getById((int)$r->getJobId()) : null;
			$onJob = $j !== null && in_array($j->getKind(), ['job', 'standing'], true);
			$link = $onJob ? ($this->qbo->links($cid, 'job')[(string)$j->getId()]['qbo_id'] ?? null) : null;
			// a job CrewLedger itself put there before (then unlinked) may be replaced; anyone else's stays
			$ours = $doc !== null && (string)$doc['qbo_id'] === $purchaseId ? self::kept($doc)['tag'] : null;
			$need = false;
			foreach ($p['Line'] ?? [] as $l) {
				$d = $l[$l['DetailType'] ?? ''] ?? null;
				if ($d === null) {
					continue;
				}
				$has = isset($d['CustomerRef']['value']) ? (string)$d['CustomerRef']['value'] : null;
				if ($has !== null && $has !== (string)$link && $has !== $ours) {
					return self::result(['That charge already has “' . ($d['CustomerRef']['name'] ?? 'another job') . '” on it in QuickBooks, so CrewLedger leaves it alone. Change the job there or on the receipt.']);
				}
				$need = $need || ($onJob ? $has === null || $has !== (string)$link : $has !== null);
			}
			$notes = [];
			$cust = $this->customerFor($j, $cid, $uid);
			if ($cust['error'] !== null) {
				return self::result([$cust['error']]);
			}
			if ($cust['added'] !== null) {
				$notes[] = 'Added job “' . $cust['added'] . '” to QuickBooks.';
			}
			if ($need) {
				foreach ($p['Line'] as &$l) {
					$k = $l['DetailType'] ?? '';
					if (!in_array($k, ['AccountBasedExpenseLineDetail', 'ItemBasedExpenseLineDetail'], true)) {
						continue;
					}
					if ($cust['id'] === null) {
						unset($l[$k]['CustomerRef'], $l[$k]['BillableStatus']);
					} else {
						$l[$k]['CustomerRef'] = ['value' => $cust['id']];
						$l[$k]['BillableStatus'] ??= 'NotBillable';
					}
				}
				unset($l);
				// the whole record goes back with only the job changed (QuickBooks blanks what's left out)
				$u = $this->client->post($cid, 'purchase', $p);
				if (!$u['ok']) {
					return self::result(['Putting the job on the charge failed: ' . $u['message']], $notes);
				}
				$this->qbo->storeTxn($cid, 'Purchase', $purchaseId, QboService::txnRows('Purchase', $u['data']['Purchase']));
			}
			$this->saveDoc($receiptId, ['company_id' => $cid, 'kind' => 'charge', 'qbo_id' => $purchaseId, 'state' => 'ok', 'sync_token' => null, 'balance' => null,
				'attached' => json_encode(['files' => $ours !== null ? self::kept($doc)['files'] : []] + ($cust['id'] !== null ? ['tag' => $cust['id']] : [])),
				'note' => null, 'how' => $how, 'made_by' => $uid, 'made_at' => $this->time->getTime()]);
			$this->qbo->log('qbo_push', $cid, 'charge', $uid, ['receipt' => $receiptId, 'qbo' => $purchaseId, 'job' => $j?->getNumber(), 'how' => $how]);
			if ($r->getPaidHow() === 'invoice' && $r->getSettledAt() === null) {
				$r->setSettledAt((string)($p['TxnDate'] ?? $r->getDocDate()));
				$r->setSettledBy(self::BY_QBO);
				$r = $this->receipts->update($r);
			}
			return self::result([], array_merge($notes, $this->attach($r, $uid)), [], true);
		});
	}

	/**
	 * Undo a link in CrewLedger. QuickBooks keeps what it has. The receipt isn't matched on its own again.
	 *
	 * @return array{errors: list<string>, notes: list<string>, expenses: list<array<string, mixed>>, linked: bool}
	 */
	public function unlink(int $receiptId, string $uid): array {
		return $this->locked($receiptId, function () use ($receiptId, $uid) {
			$doc = $this->doc($receiptId);
			if (!self::live($doc)) {
				return self::result(['It isn’t linked.']);
			}
			if ($doc['kind'] === 'bill' && $doc['how'] !== 'found') {
				return self::result(['CrewLedger sent this bill. Delete the bill in QuickBooks if it was a mistake; CrewLedger sees that at the next read.']);
			}
			$this->saveDoc($receiptId, ['state' => 'off']);
			$r = $this->receipts->getById($receiptId);
			if ($r !== null && $r->getSettledBy() === self::BY_QBO) {
				$r->setSettledAt(null);
				$r->setSettledBy(null);
				$this->receipts->update($r);
			}
			$this->qbo->log('qbo_link', (int)$doc['company_id'], 'unlink', $uid, ['receipt' => $receiptId, 'kind' => $doc['kind'], 'qbo' => (string)$doc['qbo_id']]);
			return self::result([], ['Unlinked. QuickBooks still has what was put there.']);
		});
	}

	/**
	 * How the company's card receipts and charges fit together.
	 *
	 * @return array{receipts: array<int, array{receipt: Receipt, why: string, charges: list<array<string, mixed>>}>, purchases: array<string, array<string, mixed>>, taken: array<string, int>, fits: array<string, list<int>>}
	 */
	private function matching(int $cid): array {
		$docs = $this->docs($cid);
		$taken = self::taken($docs);
		$purchases = $this->purchases($cid);
		$cards = $this->settings($cid)['cards'];
		$rows = [];
		$fits = [];
		foreach ($this->receipts->findWhere(['company_id' => $cid, 'paid_how' => 'card'], 'doc_date') as $r) {
			$rid = (int)$r->getId();
			if (self::live($docs[$rid] ?? null)) {
				continue;
			}
			$acct = self::cardAccount($cards, (string)$r->getCard());
			$c = $this->chargesFor($r, $acct, $purchases, $taken);
			foreach ($c as $x) {
				$fits[$x['id']][] = $rid;
			}
			if (count($c) > 1) {
				// 0.8.11: of several that fit, those paid to the receipt's vendor come first (the office still picks)
				$names = $this->payeeNames($r);
				$same = fn (array $x) => in_array(QboService::norm($x['party']), $names, true);
				usort($c, fn ($a, $b) => $same($b) <=> $same($a));
			}
			$rows[$rid] = ['receipt' => $r, 'why' => $r->getAmount() === null ? 'amount' : ($acct === null ? 'card' : ($c === [] ? 'none' : 'fits')), 'charges' => $c,
				'state' => $docs[$rid]['state'] ?? null, 'note' => $docs[$rid]['note'] ?? null];
		}
		$jobLinks = $this->qbo->links($cid, 'job');
		foreach ($rows as &$x) {
			if ($x['why'] !== 'fits') {
				continue;
			}
			$x['why'] = count($x['charges']) === 1 && count($fits[$x['charges'][0]['id']]) === 1 ? 'one' : 'several';
			if ($x['why'] === 'one') {
				$job = (string)($jobLinks[(string)$x['receipt']->getJobId()]['qbo_id'] ?? '');
				if (array_diff($x['charges'][0]['customers'], [$job]) !== []) {
					$x['why'] = 'otherjob';
				}
			}
		}
		return ['receipts' => $rows, 'purchases' => $purchases, 'taken' => $taken, 'fits' => $fits];
	}

	/** Match the card receipts where only one charge fits one receipt. @return int how many */
	public function autoMatch(int $cid, string $uid): int {
		$n = 0;
		foreach ($this->matching($cid)['receipts'] as $rid => $x) {
			// 'off' = someone unlinked it; 'error' = QuickBooks refused it before: both wait for the office
			if ($x['why'] !== 'one' || $x['state'] !== null) {
				continue;
			}
			$r = $this->applyCharge($rid, $x['charges'][0]['id'], $uid, 'auto');
			if ($r['errors'] === []) {
				$n++;
			} else {
				$this->saveDoc($rid, ['company_id' => $cid, 'kind' => 'charge', 'qbo_id' => $x['charges'][0]['id'], 'state' => 'error', 'note' => $r['errors'][0], 'how' => 'auto', 'made_by' => $uid, 'made_at' => $this->time->getTime()]);
			}
		}
		return $n;
	}

	// ---- after each read ---------------------------------------------------------------------

	/** @return array{billsPaid: int, chargesMatched: int, billsSent: int} */
	public function afterSync(int $cid, string $uid): array {
		$paid = $this->paidStatus($cid);
		$matched = $this->autoMatch($cid, $uid);
		$sent = $this->autoSince($cid) > 0 ? $this->sendReady($cid, $uid, 'auto', $this->autoSince($cid))['sent'] : 0;
		return ['billsPaid' => $paid, 'chargesMatched' => $matched, 'billsSent' => $sent];
	}

	/**
	 * Bring back what happened to the bills in QuickBooks: paid (with the date), payment taken back,
	 * partly paid, or deleted.
	 *
	 * @return int invoices newly paid
	 */
	private function paidStatus(int $cid): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select('txn_type', 'qbo_id', 'txn_date', 'amount', 'balance', 'linked_id')->from('cl_qbo_txns')->where($qb->expr()->eq('company_id', $qb->createNamedParameter($cid)))
			->andWhere($qb->expr()->in('txn_type', $qb->createNamedParameter(['Bill', 'BillPayment', 'Purchase'], \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_STR_ARRAY)));
		$res = $qb->executeQuery();
		$bills = $pays = $charges = [];
		while ($x = $res->fetch()) {
			if ($x['txn_type'] === 'Bill') {
				$bills[(string)$x['qbo_id']] = (float)$x['balance'];
			} elseif ($x['txn_type'] === 'BillPayment') {
				$pays[(string)$x['linked_id']] = max($pays[(string)$x['linked_id']] ?? '', (string)$x['txn_date']);
			} else {
				$charges[(string)$x['qbo_id']] = true;
			}
		}
		$res->closeCursor();
		$n = 0;
		foreach ($this->docs($cid) as $rid => $d) {
			if ($d['state'] !== 'ok') {
				continue;
			}
			$id = (string)$d['qbo_id'];
			$r = $this->receipts->getById($rid);
			if ($r === null) {
				continue;
			}
			$entity = $d['kind'] === 'bill' ? 'Bill' : 'Purchase';
			$balance = $bills[$id] ?? null;
			if ($d['kind'] === 'bill' ? $balance === null : !isset($charges[$id])) {
				// not among what was read: deleted, or dated before "Read QuickBooks from"
				$g = $this->client->get($cid, strtolower($entity) . '/' . $id);
				$gone = !$g['ok'] && ((string)($g['data']['Fault']['Error'][0]['code'] ?? '') === '610' || str_contains($g['message'], 'Object Not Found'));
				if ($gone) {
					$this->saveDoc($rid, ['state' => 'deleted', 'note' => ($d['kind'] === 'bill' ? 'Its bill' : 'Its charge') . ' was deleted in QuickBooks.']);
					$this->unsettle($r);
					$this->qbo->log('qbo_link', $cid, 'deleted', 'quickbooks', ['receipt' => $rid, 'kind' => $d['kind'], 'qbo' => $id]);
					continue;
				}
				if (!$g['ok'] || $d['kind'] !== 'bill') {
					continue;
				}
				$balance = (float)($g['data']['Bill']['Balance'] ?? 0);
				foreach ($g['data']['Bill']['LinkedTxn'] ?? [] as $lt) {
					if (str_starts_with((string)($lt['TxnType'] ?? ''), 'BillPayment')) {
						$pg = $this->client->get($cid, 'billpayment/' . $lt['TxnId']);
						$pays[$id] = max($pays[$id] ?? '', (string)($pg['data']['BillPayment']['TxnDate'] ?? ''));
					}
				}
			}
			if ($d['kind'] !== 'bill') {
				continue;
			}
			if ($d['balance'] === null || !self::sameMoney((float)$d['balance'], $balance)) {
				$this->saveDoc($rid, ['balance' => (string)$balance]);
			}
			if (self::sameMoney($balance, 0)) {
				$date = ($pays[$id] ?? '') !== '' ? $pays[$id] : $this->time->getDateTime()->format('Y-m-d');
				if ($r->getSettledAt() === null || ($r->getSettledBy() === self::BY_QBO && ($pays[$id] ?? '') !== '' && $r->getSettledAt() !== $date)) {
					$n += $r->getSettledAt() === null ? 1 : 0;
					$r->setSettledAt($date);
					$r->setSettledBy(self::BY_QBO);
					$this->receipts->update($r);
					$this->qbo->log('qbo_link', $cid, 'paid', 'quickbooks', ['receipt' => $rid, 'date' => $date]);
				}
			} else {
				$this->unsettle($r);
			}
		}
		return $n;
	}

	/** Not paid any more in QuickBooks: takes back only what QuickBooks said before. */
	private function unsettle(Receipt $r): void {
		if ($r->getSettledBy() === self::BY_QBO) {
			$r->setSettledAt(null);
			$r->setSettledBy(null);
			$this->receipts->update($r);
		}
	}

	/** The company is being connected to a different QuickBooks file: nothing from the old one may stay. */
	public function forgetFile(int $cid): void {
		foreach ($this->docs($cid) as $rid => $d) {
			$r = $this->receipts->getById($rid);
			if ($r !== null) {
				$this->unsettle($r);
			}
		}
		$qb = $this->db->getQueryBuilder();
		$qb->delete('cl_qbo_docs')->where($qb->expr()->eq('company_id', $qb->createNamedParameter($cid)))->executeStatement();
		$qb = $this->db->getQueryBuilder();
		$qb->update('cl_receipts')->set('qbo_account', $qb->createNamedParameter(null))->where($qb->expr()->eq('company_id', $qb->createNamedParameter($cid)))->executeStatement();
		foreach (['qbo_accounts_', 'qbo_cards_', 'qbo_auto_bills_'] as $k) {
			$this->config->deleteKey(Application::APP_ID, $k . $cid);
		}
	}

	// ---- for the screens ---------------------------------------------------------------------

	/** @param list<array<string, mixed>> $list @return list<array<string, mixed>> */
	private function expenseRows(int $cid, array $list): array {
		$cust = array_column($this->qbo->names($cid, 'customer'), 'full_name', 'qbo_id');
		$accts = array_column($this->qbo->names($cid, 'account'), 'name', 'qbo_id');
		$jobOf = array_map('intval', array_column(array_map(fn ($l) => ['q' => (string)$l['qbo_id'], 'j' => $l['local_key']], $this->qbo->links($cid, 'job')), 'j', 'q'));
		return array_values(array_map(fn ($p) => ['id' => $p['id'], 'date' => $p['date'], 'total' => $p['total'], 'party' => $p['party'], 'account' => $accts[$p['account']] ?? null,
			'categories' => $p['categories'], 'jobs' => array_map(fn ($c) => $cust[$c] ?? '?', $p['customers']),
			'jobIds' => array_map(fn ($c) => $jobOf[(string)$c] ?? null, array_values($p['customers']))], $list));
	}

	/** Everything the receipt panel shows about QuickBooks. @return array<string, mixed> */
	public function forReceipt(int $receiptId): array {
		$r = $this->receipts->getById($receiptId);
		$cid = (int)$r?->getCompanyId();
		if ($r === null || $this->client->conn($cid) === null) {
			return ['connected' => false];
		}
		$doc = $this->doc($receiptId);
		$out = ['connected' => true, 'doc' => self::short($doc, count($r->fileList())), 'accounts' => array_values($this->accounts($cid, self::COST_TYPES)), 'ready' => [], 'account' => null, 'charges' => [], 'expenses' => []];
		if ($r->getPaidHow() === 'invoice') {
			$p = $this->plan($r);
			$out['ready'] = $p['errors'];
			$out['account'] = $p['account'];
			if (!self::live($doc)) {
				$out['expenses'] = $this->expenseRows($cid, $this->paymentsFor($r, $p['vendor']['id'], $this->purchases($cid), self::taken($this->docs($cid))));
			}
		} elseif ($r->getPaidHow() === 'card' && !self::live($doc)) {
			$m = $this->matching($cid)['receipts'][$receiptId] ?? null;
			$out['why'] = $m['why'] ?? 'none';
			$out['charges'] = $this->expenseRows($cid, $m['charges'] ?? []);
		}
		return $out;
	}

	/**
	 * The month-end view: charges with no receipt, receipts with no charge, invoices to send, and what
	 * needs a look.
	 *
	 * @return array<string, mixed>
	 */
	public function month(int $cid, string $month): array {
		$c = $this->companies->getById($cid);
		$set = $this->settings($cid);
		$m = $this->matching($cid);
		$docs = $this->docs($cid);
		$cardAccts = array_flip(array_values($set['cards']));
		$receiptRow = fn (Receipt $r) => array_intersect_key($this->receiptService->row($r), array_flip(['id', 'docDate', 'vendor', 'amount', 'card', 'jobId', 'jobLabel', 'personName', 'invoiceNumber', 'dueDate', 'poNumber']));
		$in = fn (?string $d) => str_starts_with((string)$d, $month);
		$noReceipt = [];
		foreach ($m['purchases'] as $p) {
			if (isset($cardAccts[$p['account']]) && !isset($m['taken'][$p['id']]) && $in($p['date'])) {
				$noReceipt[] = $p;
			}
		}
		$rowsNo = $this->expenseRows($cid, $noReceipt);
		foreach ($rowsNo as &$x) {
			$x['fits'] = array_map(fn ($rid) => $receiptRow($m['receipts'][$rid]['receipt']), $m['fits'][$x['id']] ?? []);
		}
		unset($x);
		$noCharge = [];
		foreach ($m['receipts'] as $x) {
			if ($in($x['receipt']->getDocDate())) {
				$noCharge[] = $receiptRow($x['receipt']) + ['why' => $x['why'], 'charges' => $this->expenseRows($cid, $x['charges']), 'state' => $x['state'], 'note' => $x['note']];
			}
		}
		$matched = 0;
		$look = [];
		$bills = [];
		$allTaken = $m['taken'];
		$mine = $this->qbo->companySuppliers($cid);
		foreach ($this->receipts->findWhere(['company_id' => $cid], 'doc_date') as $r) {
			$d = $docs[(int)$r->getId()] ?? null;
			if (self::live($d) && $d['kind'] === 'charge' && $in($r->getDocDate())) {
				$matched++;
			}
			$short = self::short($d, count($r->fileList()));
			if ($d !== null && $d['state'] === 'deleted') {
				$look[] = $receiptRow($r) + ['text' => $d['note']];
			} elseif (self::live($d) && $short['missingFiles'] > 0 && $d['how'] !== 'found') {
				$look[] = $receiptRow($r) + ['text' => $d['note'] ?: 'Its file isn’t attached in QuickBooks yet.', 'attach' => true];
			}
			if (self::live($d) && $d['kind'] === 'bill' && $r->getSettledAt() === null) {
				$dup = $this->paymentsFor($r, $this->vendorOf($r, $cid)['id'], $m['purchases'], $allTaken, true);
				if ($dup !== []) {
					$look[] = $receiptRow($r) + ['text' => 'Its bill is unpaid, but QuickBooks also has an expense for the same amount on ' . $dup[0]['date'] . '. That may be its payment, counted twice. In QuickBooks, match the bank payment to the bill.'];
				}
			}
			if ($r->getPaidHow() === 'invoice' && $r->getSettledAt() === null && ($d === null || $d['state'] === 'off')) {
				$p = $this->plan($r);
				// 0.8.11: a name that fits no supplier: "Same as …?"
				if ($p['vendor']['supplier'] === null && $p['vendor']['id'] === null && trim((string)$r->getVendor()) !== '') {
					$same = SupplierNames::suggest((string)$r->getVendor(), $mine);
					$look[] = $receiptRow($r) + ['text' => '“' . $r->getVendor() . '” isn’t on the supplier list, so its bill can’t go to QuickBooks.' . ($same === [] ? ' Open it to pick the supplier.' : ''),
						'sameAs' => array_map(fn ($s) => ['id' => (int)$s->getId(), 'name' => (string)$s->getName()], $same)];
				}
				$pay = $p['errors'] === [] ? $this->paymentsFor($r, $p['vendor']['id'], $m['purchases'], $allTaken) : [];
				$bills[] = $receiptRow($r) + ['errors' => $p['errors'], 'account' => $p['account']['name'], 'expenses' => $this->expenseRows($cid, $pay)];
			}
		}
		$cards = array_values(array_unique(array_merge(ReceiptService::cards($c), array_filter(array_map(fn ($x) => trim((string)$x['receipt']->getCard()), $m['receipts'])))));
		return [
			'companyId' => $cid, 'month' => $month, 'settings' => $set,
			'costAccounts' => array_values($this->accounts($cid, self::COST_TYPES)),
			'cardAccounts' => array_values($this->accounts($cid, self::CARD_TYPES)),
			'cards' => array_map(fn ($k) => ['card' => $k, 'account' => self::cardAccount($set['cards'], $k)], $cards),
			'suppliers' => array_map(fn ($s) => ['id' => (int)$s->getId(), 'name' => $s->getName(), 'account' => $set['suppliers'][(string)$s->getId()] ?? ''], $this->qbo->companySuppliers($cid)),
			'bills' => $bills, 'look' => $look, 'chargesNoReceipt' => $rowsNo, 'receiptsNoCharge' => $noCharge, 'matched' => $matched,
		];
	}
}
