<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Service;

use OCA\CrewLedger\AppInfo\Application;
use OCA\CrewLedger\Db\Audit;
use OCA\CrewLedger\Db\AuditMapper;
use OCA\CrewLedger\Db\CompanyMapper;
use OCA\CrewLedger\Db\Job;
use OCA\CrewLedger\Db\JobMapper;
use OCA\CrewLedger\Db\SupplierMapper;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\IDateTimeZone;
use OCP\IDBConnection;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;

/**
 * QuickBooks Online sync (07, 0.7.0). Decided 2026-12-13:
 * - QBO is the master list of customers and vendors. CrewLedger links its job customers and its
 *   suppliers to them by name, and adds to QBO only what QBO doesn't have.
 * - Each job is a sub-customer of its customer in QBO, named "<job number> <description>" (it can be
 *   turned into a Project in QBO). CrewLedger adds jobs ("Send to QuickBooks", or automatically
 *   within the hour when the company setting is on); it never changes or removes anything in QBO.
 * - Read from QBO: customers, vendors, invoices, credit memos, sales receipts, payments, bills,
 *   vendor credits and expenses (checks, card charges). Bills and the job on card charges are
 *   written by QboPurchases (0.8.1). Charges still in the bank feed's "For review" list can't be read until accepted in QBO.
 */
class QboService {
	/** Transactions read, and how each line counts. */
	public const TXNS = ['Invoice', 'CreditMemo', 'SalesReceipt', 'Payment', 'Bill', 'BillPayment', 'VendorCredit', 'Purchase'];
	private const SUFFIXES = ['inc', 'incorporated', 'llc', 'l l c', 'co', 'corp', 'corporation', 'company', 'ltd', 'limited', 'lp', 'llp', 'pc', 'pllc'];

	public function __construct(
		private QboClient $client,
		private IDBConnection $db,
		private CompanyMapper $companies,
		private JobMapper $jobs,
		private SupplierMapper $suppliers,
		private AuditMapper $audit,
		private IAppConfig $config,
		private ILockingProvider $locks,
		private ITimeFactory $time,
		private IDateTimeZone $tz,
	) {
	}

	/**
	 * Today where the person sending is (0.8.10), or the server's default time zone for the hourly
	 * read. The server's clock is UTC, so an estimate sent after 7 pm Eastern was dated tomorrow.
	 */
	public function localToday(): string {
		return (new \DateTimeImmutable('@' . $this->time->getTime()))->setTimezone($this->tz->getTimeZone())->format('Y-m-d');
	}

	// ---- settings per company ----------------------------------------------------------------

	public function readFrom(int $cid): string {
		$v = $this->config->getValueString(Application::APP_ID, 'qbo_from_' . $cid, '');
		return EntryRules::isDate($v) ? $v : ((int)date('Y') . '-01-01');
	}

	/** When "add new jobs to QuickBooks" was turned on (0 = off). Only jobs made after it are added. */
	public function autoJobsSince(int $cid): int {
		return (int)$this->config->getValueString(Application::APP_ID, 'qbo_auto_jobs_' . $cid, '0');
	}

	/** @return array{errors: list<string>} */
	public function saveSettings(int $cid, ?string $from, ?bool $autoJobs, string $uid): array {
		if ($from !== null && $from !== '') {
			if (!EntryRules::isDate($from)) {
				return ['errors' => ['“Read QuickBooks from” must be a date.']];
			}
			if ($from !== $this->readFrom($cid)) {
				$this->config->setValueString(Application::APP_ID, 'qbo_from_' . $cid, $from);
				$this->client->updateConn($cid, ['last_cdc' => null]); // read everything again from the new date
			}
		}
		if ($autoJobs !== null) {
			$was = $this->autoJobsSince($cid) > 0;
			if ($autoJobs !== $was) {
				$this->config->setValueString(Application::APP_ID, 'qbo_auto_jobs_' . $cid, $autoJobs ? (string)$this->time->getTime() : '0');
			}
		}
		$this->log('qbo_settings', $cid, 'update', $uid, ['from' => $from, 'autoJobs' => $autoJobs]);
		return ['errors' => []];
	}

	// ---- names and links ---------------------------------------------------------------------

	/** "Made-Up Steel, Inc." → "made up steel": for matching names, case and punctuation ignored. */
	public static function norm(string $name): string {
		$s = strtolower(trim($name));
		$s = str_replace('&', ' and ', $s);
		$s = (string)preg_replace('/[^a-z0-9]+/', ' ', $s);
		$s = trim((string)preg_replace('/\s+/', ' ', $s));
		foreach (self::SUFFIXES as $suf) {
			if (str_ends_with($s, ' ' . $suf)) {
				$s = trim(substr($s, 0, -strlen($suf) - 1));
				break;
			}
		}
		return $s;
	}

	/** A sub-customer's name for a job: "8866 Grating" (no colons; QBO uses them between levels). */
	public static function jobName(Job $j): string {
		$n = trim((string)$j->getNumber() . ' ' . (string)($j->getDescription() ?? ''));
		$n = (string)preg_replace('/[:\t\r\n"]+/', ' ', $n);
		$n = trim((string)preg_replace('/\s+/', ' ', $n));
		return mb_substr($n, 0, 100);
	}

	/** Does a QBO sub-customer's own name belong to this job number ("8866", "8866 Grating", "8866-Grating")? */
	public static function nameIsJob(string $qboName, string $number): bool {
		$number = trim($number);
		return $number !== '' && (bool)preg_match('/^' . preg_quote($number, '/') . '(?![A-Za-z0-9])/i', trim($qboName));
	}

	/** @return list<array<string, mixed>> */
	public function names(int $cid, string $kind): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('cl_qbo_names')->where($qb->expr()->eq('company_id', $qb->createNamedParameter($cid)))
			->andWhere($qb->expr()->eq('kind', $qb->createNamedParameter($kind)))->orderBy('full_name');
		$r = $qb->executeQuery();
		$rows = $r->fetchAll();
		$r->closeCursor();
		return $rows;
	}

	/** @return array<string, array<string, mixed>> local key → link row */
	public function links(int $cid, string $kind): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('cl_qbo_links')->where($qb->expr()->eq('company_id', $qb->createNamedParameter($cid)))
			->andWhere($qb->expr()->eq('kind', $qb->createNamedParameter($kind)));
		$r = $qb->executeQuery();
		$out = [];
		while ($row = $r->fetch()) {
			$out[(string)$row['local_key']] = $row;
		}
		$r->closeCursor();
		return $out;
	}

	public function setLink(int $cid, string $kind, string $key, ?string $qboId, string $how, string $uid): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete('cl_qbo_links')->where($qb->expr()->eq('company_id', $qb->createNamedParameter($cid)))
			->andWhere($qb->expr()->eq('kind', $qb->createNamedParameter($kind)))
			->andWhere($qb->expr()->eq('local_key', $qb->createNamedParameter($key)))->executeStatement();
		if ($qboId === null) {
			return;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->insert('cl_qbo_links')->values([
			'company_id' => $qb->createNamedParameter($cid), 'kind' => $qb->createNamedParameter($kind),
			'local_key' => $qb->createNamedParameter($key), 'qbo_id' => $qb->createNamedParameter($qboId),
			'how' => $qb->createNamedParameter($how), 'linked_by' => $qb->createNamedParameter($uid),
			'linked_at' => $qb->createNamedParameter($this->time->getTime()),
		])->executeStatement();
	}

	/**
	 * Link (or unlink, qboId null) by hand from the QuickBooks tab: a customer name, a job or a supplier.
	 *
	 * @return array{errors: list<string>}
	 */
	public function link(int $cid, string $kind, string $key, ?string $qboId, string $uid): array {
		if (!in_array($kind, ['customer', 'job', 'vendor'], true) || trim($key) === '') {
			return ['errors' => ['Nothing to link.']];
		}
		$key = $kind === 'customer' ? self::norm($key) : $key;
		if ($qboId !== null && $qboId !== '') {
			$known = array_column($this->names($cid, $kind === 'vendor' ? 'vendor' : 'customer'), null, 'qbo_id');
			if (!isset($known[$qboId])) {
				return ['errors' => ['That QuickBooks name wasn’t found; press “Read from QuickBooks now” first.']];
			}
		}
		$this->setLink($cid, $kind, $key, $qboId !== '' ? $qboId : null, 'hand', $uid);
		$this->log('qbo_link', $cid, $qboId ? 'link' : 'unlink', $uid, ['kind' => $kind, 'key' => $key, 'qbo' => $qboId]);
		return ['errors' => []];
	}

	/** Store QBO's customers and vendors (all of them, active or not). @param list<array<string, mixed>> $rows */
	private function storeNames(int $cid, string $kind, array $rows): void {
		$this->db->beginTransaction();
		try {
			$qb = $this->db->getQueryBuilder();
			$qb->delete('cl_qbo_names')->where($qb->expr()->eq('company_id', $qb->createNamedParameter($cid)))
				->andWhere($qb->expr()->eq('kind', $qb->createNamedParameter($kind)))->executeStatement();
			foreach ($rows as $c) {
				$qb = $this->db->getQueryBuilder();
				$qb->insert('cl_qbo_names')->values([
					'company_id' => $qb->createNamedParameter($cid), 'kind' => $qb->createNamedParameter($kind),
					'qbo_id' => $qb->createNamedParameter((string)$c['Id']),
					// products and services (0.8.0) have a Name, not a DisplayName
					'name' => $qb->createNamedParameter(mb_substr((string)($c['DisplayName'] ?? $c['Name'] ?? ''), 0, 500)),
					'full_name' => $qb->createNamedParameter(mb_substr((string)($c['FullyQualifiedName'] ?? $c['DisplayName'] ?? $c['Name'] ?? ''), 0, 1000)),
					'parent_qbo_id' => $qb->createNamedParameter(isset($c['ParentRef']['value']) ? (string)$c['ParentRef']['value'] : null),
					'is_job' => $qb->createNamedParameter(!empty($c['Job']), \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_BOOL),
					'is_project' => $qb->createNamedParameter(!empty($c['IsProject']), \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_BOOL),
					'active' => $qb->createNamedParameter(($c['Active'] ?? true) !== false, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_BOOL),
					// accounts (0.8.1): "Cost of Goods Sold", "Expense", "Credit Card", "Bank"…
					'acct_type' => $qb->createNamedParameter(isset($c['AccountType']) ? mb_substr((string)$c['AccountType'], 0, 64) : null),
				])->executeStatement();
			}
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
	}

	private function addName(int $cid, string $kind, array $c): void {
		$qb = $this->db->getQueryBuilder();
		$qb->insert('cl_qbo_names')->values([
			'company_id' => $qb->createNamedParameter($cid), 'kind' => $qb->createNamedParameter($kind),
			'qbo_id' => $qb->createNamedParameter((string)$c['Id']), 'name' => $qb->createNamedParameter((string)($c['DisplayName'] ?? '')),
			'full_name' => $qb->createNamedParameter((string)($c['FullyQualifiedName'] ?? $c['DisplayName'] ?? '')),
			'parent_qbo_id' => $qb->createNamedParameter(isset($c['ParentRef']['value']) ? (string)$c['ParentRef']['value'] : null),
			'is_job' => $qb->createNamedParameter(!empty($c['Job']), \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_BOOL),
			'is_project' => $qb->createNamedParameter(false, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_BOOL),
			'active' => $qb->createNamedParameter(true, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_BOOL),
		])->executeStatement();
	}

	/** Jobs and standing jobs of a company that can be in QBO (not overhead, time off or quotes). @return list<Job> */
	private function companyJobs(int $cid): array {
		return array_values(array_filter($this->jobs->findWhere(['company_id' => $cid]), fn (Job $j) => in_array($j->getKind(), ['job', 'standing'], true)));
	}

	/**
	 * Link what can be linked by name and hasn't been linked yet: customer names to top-level QBO
	 * customers, jobs to sub-customers whose name starts with the job number, suppliers ticked for
	 * the company to vendors. Only unique matches; links made by hand are never changed.
	 *
	 * @return array{customers: int, jobs: int, vendors: int}
	 */
	public function autoLink(int $cid): array {
		$made = ['customers' => 0, 'jobs' => 0, 'vendors' => 0];
		$cust = $this->names($cid, 'customer');
		$top = [];
		foreach ($cust as $c) {
			if (empty($c['parent_qbo_id']) && !$c['is_job']) {
				$top[self::norm((string)$c['name'])][] = (string)$c['qbo_id'];
			}
		}
		$subs = array_values(array_filter($cust, fn ($c) => !empty($c['parent_qbo_id']) || (bool)$c['is_job']));
		$custLinks = $this->links($cid, 'customer');
		$jobLinks = $this->links($cid, 'job');
		foreach ($this->companyJobs($cid) as $j) {
			$k = self::norm((string)$j->getCustomer());
			if ($k !== '' && !isset($custLinks[$k]) && count($top[$k] ?? []) === 1) {
				$this->setLink($cid, 'customer', $k, $top[$k][0], 'name', 'auto');
				$custLinks[$k] = ['qbo_id' => $top[$k][0]];
				$made['customers']++;
			}
			if (!isset($jobLinks[(string)$j->getId()])) {
				$m = array_values(array_filter($subs, fn ($s) => self::nameIsJob((string)$s['name'], (string)$j->getNumber())));
				if (count($m) === 1) {
					$this->setLink($cid, 'job', (string)$j->getId(), (string)$m[0]['qbo_id'], 'name', 'auto');
					$made['jobs']++;
				}
			}
		}
		$vend = [];
		foreach ($this->names($cid, 'vendor') as $v) {
			$vend[self::norm((string)$v['name'])][] = (string)$v['qbo_id'];
		}
		$vendLinks = $this->links($cid, 'vendor');
		foreach ($this->companySuppliers($cid) as $s) {
			$k = self::norm((string)$s->getName());
			if (!isset($vend[$k])) {
				// 0.8.11: in QuickBooks under another name learned for it
				$k = array_values(array_filter(SupplierNames::keys($s), fn ($x) => isset($vend[$x])));
				$k = count($k) === 1 ? $k[0] : '';
			}
			if (!isset($vendLinks[(string)$s->getId()]) && count($vend[$k] ?? []) === 1) {
				$this->setLink($cid, 'vendor', (string)$s->getId(), $vend[$k][0], 'name', 'auto');
				$made['vendors']++;
			}
		}
		return $made;
	}

	/** @return list<\OCA\CrewLedger\Db\Supplier> suppliers ticked for the company */
	public function companySuppliers(int $cid): array {
		$out = [];
		foreach ($this->suppliers->findWhere([], 'name') as $s) {
			if ($s->getActive() !== false && array_key_exists((string)$cid, SupplierService::companiesOf($s))) {
				$out[] = $s;
			}
		}
		return $out;
	}

	// ---- reading transactions ----------------------------------------------------------------

	/**
	 * A QBO transaction as stored rows: one per line that matters.
	 *
	 * @param array<string, mixed> $t
	 * @return list<array<string, mixed>>
	 */
	public static function txnRows(string $type, array $t): array {
		$base = ['txn_type' => $type, 'qbo_id' => (string)$t['Id'], 'txn_date' => $t['TxnDate'] ?? null, 'doc_number' => $t['DocNumber'] ?? null];
		$party = (string)($t['CustomerRef']['name'] ?? $t['VendorRef']['name'] ?? $t['EntityRef']['name'] ?? '');
		$cust = isset($t['CustomerRef']['value']) ? (string)$t['CustomerRef']['value'] : null;
		$rows = [];
		switch ($type) {
			case 'Invoice':
				$rows[] = $base + ['line_no' => 0, 'party' => $party, 'qbo_customer_id' => $cust, 'amount' => (float)($t['TotalAmt'] ?? 0), 'balance' => (float)($t['Balance'] ?? 0)];
				break;
			case 'CreditMemo':
				$rows[] = $base + ['line_no' => 0, 'party' => $party, 'qbo_customer_id' => $cust, 'amount' => -(float)($t['TotalAmt'] ?? 0), 'balance' => null];
				break;
			case 'SalesReceipt':
				$rows[] = $base + ['line_no' => 0, 'party' => $party, 'qbo_customer_id' => $cust, 'amount' => (float)($t['TotalAmt'] ?? 0), 'balance' => null];
				break;
			case 'Payment':
				$applied = 0.0;
				foreach ($t['Line'] ?? [] as $i => $l) {
					foreach ($l['LinkedTxn'] ?? [] as $lt) {
						if (($lt['TxnType'] ?? '') === 'Invoice') {
							$rows[] = $base + ['line_no' => $i + 1, 'party' => $party, 'qbo_customer_id' => $cust, 'amount' => (float)($l['Amount'] ?? 0),
								'balance' => null, 'linked_type' => 'Invoice', 'linked_id' => (string)$lt['TxnId']];
							$applied += (float)($l['Amount'] ?? 0);
						}
					}
				}
				$left = round((float)($t['TotalAmt'] ?? 0) - $applied, 2);
				if ($left > 0.004) {
					$rows[] = $base + ['line_no' => 0, 'party' => $party, 'qbo_customer_id' => $cust, 'amount' => $left, 'balance' => null];
				}
				break;
			case 'BillPayment':
				// which bills a payment paid, for the paid date on supplier invoices (0.8.1)
				foreach ($t['Line'] ?? [] as $i => $l) {
					foreach ($l['LinkedTxn'] ?? [] as $lt) {
						if (($lt['TxnType'] ?? '') === 'Bill') {
							$rows[] = $base + ['line_no' => $i + 1, 'party' => $party, 'party_id' => $t['VendorRef']['value'] ?? null, 'qbo_customer_id' => null,
								'amount' => (float)($l['Amount'] ?? 0), 'balance' => null, 'linked_type' => 'Bill', 'linked_id' => (string)$lt['TxnId']];
						}
					}
				}
				break;
			case 'Bill':
			case 'VendorCredit':
			case 'Purchase':
				$partyId = $t['VendorRef']['value'] ?? $t['EntityRef']['value'] ?? null;
				$account = $type === 'Purchase' ? ($t['AccountRef']['value'] ?? null) : null;
				$sign = ($type === 'VendorCredit' || ($type === 'Purchase' && !empty($t['Credit']))) ? -1.0 : 1.0;
				foreach ($t['Line'] ?? [] as $i => $l) {
					$d = $l['AccountBasedExpenseLineDetail'] ?? $l['ItemBasedExpenseLineDetail'] ?? null;
					if ($d === null) {
						continue;
					}
					$rows[] = $base + ['line_no' => $i + 1, 'party' => $party, 'qbo_customer_id' => isset($d['CustomerRef']['value']) ? (string)$d['CustomerRef']['value'] : null,
						'amount' => $sign * (float)($l['Amount'] ?? 0), 'balance' => $type === 'Bill' ? (float)($t['Balance'] ?? 0) : null,
						'party_id' => $partyId, 'account_id' => $account, 'category' => isset($d['AccountRef']['name']) ? mb_substr((string)$d['AccountRef']['name'], 0, 255) : null];
				}
				break;
		}
		return $rows;
	}

	/** Replace a transaction's stored rows (deleted in QBO → removed). @param list<array<string, mixed>> $rows */
	public function storeTxn(int $cid, string $type, string $id, array $rows): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete('cl_qbo_txns')->where($qb->expr()->eq('company_id', $qb->createNamedParameter($cid)))
			->andWhere($qb->expr()->eq('txn_type', $qb->createNamedParameter($type)))
			->andWhere($qb->expr()->eq('qbo_id', $qb->createNamedParameter($id)))->executeStatement();
		foreach ($rows as $r) {
			$qb = $this->db->getQueryBuilder();
			$vals = ['company_id' => $cid] + $r;
			$vals['party'] = isset($vals['party']) ? mb_substr((string)$vals['party'], 0, 500) : null;
			$qb->insert('cl_qbo_txns');
			foreach ($vals as $k => $v) {
				$qb->setValue($k, $qb->createNamedParameter($v));
			}
			$qb->executeStatement();
		}
	}

	/**
	 * A company is being connected to a different QuickBooks file (0.7.5): its links (jobs, customers,
	 * suppliers) and what was read from the old file point at the old file's records, so they go.
	 * Nothing in QuickBooks or in CrewLedger's own jobs, customers or suppliers changes.
	 *
	 * @return array{links: int, names: int, transactions: int}
	 */
	public function forgetFile(int $cid): array {
		\OCP\Server::get(QboPurchases::class)->forgetFile($cid);
		// The items picked for estimates are the old file's too (0.8.1).
		$this->config->deleteKey(Application::APP_ID, 'qbo_items_' . $cid);
		$out = [];
		foreach (['links' => 'cl_qbo_links', 'names' => 'cl_qbo_names', 'transactions' => 'cl_qbo_txns'] as $k => $table) {
			$qb = $this->db->getQueryBuilder();
			$out[$k] = $qb->delete($table)->where($qb->expr()->eq('company_id', $qb->createNamedParameter($cid)))->executeStatement();
		}
		return $out;
	}

	private function clearTxns(int $cid): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete('cl_qbo_txns')->where($qb->expr()->eq('company_id', $qb->createNamedParameter($cid)))->executeStatement();
	}

	/**
	 * Read everything new from a company's QBO file: names in full, transactions since the last read
	 * (QBO's change list, up to 30 days back) or from the "read from" date. Then link by name and,
	 * when the setting is on, add new jobs.
	 *
	 * @return array{ok: bool, message: string, counts: array<string, int>}
	 */
	public function sync(int $cid, string $uid = 'background'): array {
		$conn = $this->client->conn($cid);
		if ($conn === null) {
			return ['ok' => false, 'message' => 'Not connected to QuickBooks.', 'counts' => []];
		}
		$lock = 'crewledger/qbo/' . $cid;
		try {
			$this->locks->acquireLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
		} catch (LockedException) {
			return ['ok' => false, 'message' => 'A read from QuickBooks is already running for this company.', 'counts' => []];
		}
		try {
			$r = $this->doSync($cid, $conn, $uid);
			$this->client->updateConn($cid, $r['ok'] ? ['last_sync' => $this->time->getTime(), 'last_error' => null] : ['last_error' => $r['message']]);
			return $r;
		} catch (\Throwable $e) {
			$this->client->updateConn($cid, ['last_error' => 'Reading from QuickBooks stopped: ' . $e->getMessage()]);
			return ['ok' => false, 'message' => 'Reading from QuickBooks stopped: ' . $e->getMessage(), 'counts' => []];
		} finally {
			$this->locks->releaseLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}

	/** @param array<string, mixed> $conn */
	private function doSync(int $cid, array $conn, string $uid): array {
		$counts = [];
		$started = gmdate('Y-m-d\TH:i:s\Z', $this->time->getTime() - 60);
		// 0.8.0: products/services too, for the estimate lines' items
		foreach (['customer' => 'Customer', 'vendor' => 'Vendor', 'item' => 'Item', 'account' => 'Account'] as $kind => $entity) {
			$r = $this->client->queryAll($cid, $entity, 'Active IN (true, false)');
			if (!$r['ok']) {
				return ['ok' => false, 'message' => $r['message'], 'counts' => $counts];
			}
			$this->storeNames($cid, $kind, $r['rows']);
			$counts[$kind . 's'] = count($r['rows']);
		}
		$from = $this->readFrom($cid);
		$last = (string)($conn['last_cdc'] ?? '');
		$useCdc = $last !== '' && strtotime($last) > $this->time->getTime() - 29 * 86400;
		$txns = 0;
		if ($useCdc) {
			$r = $this->client->get($cid, 'cdc', ['entities' => implode(',', self::TXNS), 'changedSince' => $last]);
			if (!$r['ok']) {
				return ['ok' => false, 'message' => $r['message'], 'counts' => $counts];
			}
			foreach ($r['data']['CDCResponse'][0]['QueryResponse'] ?? [] as $qr) {
				foreach (self::TXNS as $type) {
					foreach ($qr[$type] ?? [] as $t) {
						$deleted = ($t['status'] ?? '') === 'Deleted' || (($t['TxnDate'] ?? '9999') < $from);
						$this->storeTxn($cid, $type, (string)$t['Id'], $deleted ? [] : self::txnRows($type, $t));
						$txns++;
					}
				}
			}
		} else {
			$this->clearTxns($cid);
			foreach (self::TXNS as $type) {
				$r = $this->client->queryAll($cid, $type, "TxnDate >= '" . $from . "'");
				if (!$r['ok']) {
					return ['ok' => false, 'message' => $r['message'], 'counts' => $counts];
				}
				foreach ($r['rows'] as $t) {
					$this->storeTxn($cid, $type, (string)$t['Id'], self::txnRows($type, $t));
				}
				$txns += count($r['rows']);
			}
		}
		$this->client->updateConn($cid, ['last_cdc' => $started]);
		$counts['transactions'] = $txns;
		$counts['changesOnly'] = $useCdc;
		$counts += array_map(fn ($n) => $n, array_combine(['linkedCustomers', 'linkedJobs', 'linkedVendors'], array_values($this->autoLink($cid))));
		if ($this->autoJobsSince($cid) > 0) {
			$sent = 0;
			$jobLinks = $this->links($cid, 'job');
			foreach ($this->companyJobs($cid) as $j) {
				if ($j->getStatus() === 'open' && !isset($jobLinks[(string)$j->getId()]) && (int)$j->getCreatedAt() >= $this->autoJobsSince($cid)) {
					$p = $this->pushJob($j, 'auto');
					$sent += $p['errors'] === [] ? 1 : 0;
					// 0.8.0: new jobs sent automatically take their estimate too, when there's one to make
					if ($p['errors'] === [] && $this->estimateBody($j)['errors'] === []) {
						$this->pushEstimate($j, 'auto');
					}
				}
			}
			$counts['jobsAdded'] = $sent;
		}
		// 0.8.1: paid status on bills, card charges matched to receipts, bills sent on their own
		$counts += \OCP\Server::get(QboPurchases::class)->afterSync($cid, $uid);
		return ['ok' => true, 'message' => '', 'counts' => $counts];
	}

	// ---- adding to QBO -----------------------------------------------------------------------

	/**
	 * Add a job to QBO as a sub-customer of its customer (adding the customer first if QBO doesn't
	 * have it). Nothing happens if the job is already linked.
	 *
	 * @return array{errors: list<string>, qboId: ?string, name: ?string, customerAdded: bool}
	 */
	public function pushJob(Job $j, string $uid): array {
		$cid = (int)$j->getCompanyId();
		$out = ['errors' => [], 'qboId' => null, 'name' => null, 'customerAdded' => false];
		if (!in_array($j->getKind(), ['job', 'standing'], true)) {
			return ['errors' => ['Only jobs and standing jobs go to QuickBooks.']] + $out;
		}
		if ($this->client->conn($cid) === null) {
			return ['errors' => ['This company isn’t connected to QuickBooks.']] + $out;
		}
		if (isset($this->links($cid, 'job')[(string)$j->getId()])) {
			return ['errors' => ['Already linked to QuickBooks.']] + $out;
		}
		$customer = trim((string)$j->getCustomer());
		if ($customer === '') {
			return ['errors' => ['The job has no customer.']] + $out;
		}
		$ck = self::norm($customer);
		$custLink = $this->links($cid, 'customer')[$ck] ?? null;
		$custId = $custLink['qbo_id'] ?? null;
		if ($custId === null) {
			$top = array_values(array_filter($this->names($cid, 'customer'), fn ($c) => empty($c['parent_qbo_id']) && !$c['is_job'] && self::norm((string)$c['name']) === $ck));
			if (count($top) > 1) {
				return ['errors' => ["QuickBooks has more than one customer named like “{$customer}”: link the right one on the QuickBooks tab first."]] + $out;
			}
			if (count($top) === 1) {
				$custId = (string)$top[0]['qbo_id'];
				$this->setLink($cid, 'customer', $ck, $custId, 'name', $uid);
			} else {
				$r = $this->client->post($cid, 'customer', ['DisplayName' => mb_substr((string)preg_replace('/[:\t\r\n"]+/', ' ', $customer), 0, 100)]);
				if (!$r['ok']) {
					return ['errors' => ['Adding the customer to QuickBooks failed: ' . $r['message']]] + $out;
				}
				$c = $r['data']['Customer'];
				$this->addName($cid, 'customer', $c);
				$custId = (string)$c['Id'];
				$this->setLink($cid, 'customer', $ck, $custId, 'created', $uid);
				$out['customerAdded'] = true;
				$this->log('qbo_push', $cid, 'customer', $uid, ['name' => $customer, 'qbo' => $custId]);
			}
		}
		$name = self::jobName($j);
		$r = $this->client->post($cid, 'customer', ['DisplayName' => $name, 'Job' => true, 'BillWithParent' => true, 'ParentRef' => ['value' => $custId]]);
		if (!$r['ok']) {
			return ['errors' => ['Adding the job to QuickBooks failed: ' . $r['message']]] + $out;
		}
		$c = $r['data']['Customer'];
		$this->addName($cid, 'customer', $c);
		$this->setLink($cid, 'job', (string)$j->getId(), (string)$c['Id'], 'created', $uid);
		$this->log('qbo_push', $cid, 'job', $uid, ['job' => $j->getNumber(), 'qbo' => (string)$c['Id'], 'name' => $name]);
		return ['errors' => [], 'qboId' => (string)$c['Id'], 'name' => $name, 'customerAdded' => $out['customerAdded']];
	}

	// ---- Estimates (0.8.0, decided 2026-12-20) -------------------------------------------------
	// A job's estimate goes to QuickBooks with the job ("Send to QuickBooks"), from what CrewLedger has
	// from the S/O log: one line per job (part number and rev, qty × unit price), or the sold value as
	// one line. The line's product/service is picked per type of work on the QuickBooks tab. While the
	// estimate is still Pending in QuickBooks, "Update estimate" changes it; once it's accepted, closed
	// or invoiced, CrewLedger leaves it alone. QuickBooks turns it into invoices; those are read back.

	public const WORK_TYPES = ['fab' => 'Fabrication', 'mach' => 'Machining', 'mix' => 'Fab and machining', 'field' => 'Field', 'default' => 'Anything else'];

	/** @return array<string, string> type of work → QuickBooks item id */
	public function estimateItems(int $cid): array {
		$v = json_decode($this->config->getValueString(Application::APP_ID, 'qbo_items_' . $cid, ''), true);
		return is_array($v) ? array_filter(array_map('strval', array_intersect_key($v, self::WORK_TYPES))) : [];
	}

	/**
	 * @param array<string, string|null> $items type of work → item id ('' or null = none)
	 * @return list<string> errors
	 */
	public function setEstimateItems(int $cid, array $items, string $uid): array {
		$known = array_column(array_filter($this->names($cid, 'item'), fn ($i) => $i['active']), 'name', 'qbo_id');
		$out = [];
		foreach (self::WORK_TYPES as $k => $label) {
			$id = (string)($items[$k] ?? '');
			if ($id === '') {
				continue;
			}
			if (!isset($known[$id])) {
				return ["The item picked for {$label} isn’t an active product or service in QuickBooks. Read from QuickBooks and pick again."];
			}
			$out[$k] = $id;
		}
		$this->config->setValueString(Application::APP_ID, 'qbo_items_' . $cid, json_encode($out) ?: '{}');
		$this->log('qbo_settings', $cid, 'estimate_items', $uid, $out);
		return [];
	}

	/**
	 * What the estimate would say for a job, or why it can't be made.
	 *
	 * @return array{errors: list<string>, body: array<string, mixed>, total: float}
	 */
	public function estimateBody(Job $j): array {
		$cid = (int)$j->getCompanyId();
		$items = $this->estimateItems($cid);
		$item = $items[(string)$j->getWorkType()] ?? $items['default'] ?? null;
		$errors = [];
		if ($item === null) {
			$errors[] = 'Pick the QuickBooks items for estimates on the QuickBooks tab (type of work: ' . (self::WORK_TYPES[(string)$j->getWorkType()] ?? 'not set') . ').';
		}
		$qty = (float)($j->getQty() ?? 0);
		$price = (float)($j->getUnitPrice() ?? 0);
		$part = trim((string)$j->getPartNumber() . ($j->getPartRev() ? ' Rev ' . $j->getPartRev() : ''));
		$desc = trim($part . ($part !== '' && $j->getDescription() ? ' — ' : '') . ($part === '' || $j->getDescription() !== $j->getPartNumber() ? (string)$j->getDescription() : ''));
		if ($qty > 0 && $price > 0) {
			$line = ['qty' => $qty, 'price' => round($price, 4), 'amount' => round($qty * $price, 2)];
		} elseif ((float)$j->getSoldValue() > 0) {
			$line = ['qty' => 1.0, 'price' => round((float)$j->getSoldValue(), 2), 'amount' => round((float)$j->getSoldValue(), 2)];
		} else {
			$errors[] = 'The job has no quantity and unit price, and no sold value, so there’s nothing to put on the estimate.';
			$line = ['qty' => 0, 'price' => 0, 'amount' => 0];
		}
		$memo = array_filter([
			$j->getCustomerPo() ? 'Customer PO ' . $j->getCustomerPo() : null,
			$j->getDueDate() ? 'Due ' . $j->getDueDate() : ($j->getDueNote() ? $j->getDueNote() : null),
			$j->getPartialShipment() ? 'Partial shipments' : null,
		]);
		$body = [
			'CustomerRef' => ['value' => null],
			'DocNumber' => mb_substr((string)$j->getNumber(), 0, 21),
			'TxnDate' => $this->localToday(),
			'Line' => [[
				'DetailType' => 'SalesItemLineDetail',
				'Description' => mb_substr($desc !== '' ? $desc : (string)$j->getNumber(), 0, 4000),
				'Amount' => $line['amount'],
				'SalesItemLineDetail' => ['ItemRef' => ['value' => $item], 'Qty' => $line['qty'], 'UnitPrice' => $line['price']],
			]],
			'CustomerMemo' => ['value' => mb_substr(implode(' · ', $memo), 0, 1000)],
			'PrivateNote' => mb_substr('From CrewLedger job ' . $j->getNumber(), 0, 4000),
		];
		if ($memo === []) {
			unset($body['CustomerMemo']);
		}
		return ['errors' => $errors, 'body' => $body, 'total' => $line['amount']];
	}

	/**
	 * Send the job's estimate, or update it while it's still Pending in QuickBooks.
	 *
	 * @return array{errors: list<string>, qboId: ?string, status: ?string, updated: bool}
	 */
	public function pushEstimate(Job $j, string $uid): array {
		$cid = (int)$j->getCompanyId();
		$out = ['errors' => [], 'qboId' => null, 'status' => null, 'updated' => false];
		$jobLink = $this->links($cid, 'job')[(string)$j->getId()] ?? null;
		if ($jobLink === null) {
			return ['errors' => ['Send the job to QuickBooks first.']] + $out;
		}
		$e = $this->estimateBody($j);
		if ($e['errors'] !== []) {
			return ['errors' => $e['errors']] + $out;
		}
		$body = $e['body'];
		$body['CustomerRef']['value'] = (string)$jobLink['qbo_id'];
		$est = $this->links($cid, 'estimate')[(string)$j->getId()] ?? null;
		if ($est !== null) {
			$cur = $this->client->get($cid, 'estimate/' . $est['qbo_id']);
			if (!$cur['ok']) {
				return ['errors' => ['Reading the estimate from QuickBooks failed: ' . $cur['message']]] + $out;
			}
			$q = $cur['data']['Estimate'] ?? [];
			$status = (string)($q['TxnStatus'] ?? 'Pending');
			$invoiced = array_filter($q['LinkedTxn'] ?? [], fn ($l) => ($l['TxnType'] ?? '') === 'Invoice') !== [];
			if ($status !== 'Pending' || $invoiced) {
				return ['errors' => ['The estimate is ' . ($invoiced ? 'already invoiced' : strtolower($status)) . ' in QuickBooks, so CrewLedger leaves it alone. Change it in QuickBooks if needed.'], 'qboId' => (string)$est['qbo_id'], 'status' => $invoiced ? 'Invoiced' : $status] + $out;
			}
			$body = ['Id' => (string)$q['Id'], 'SyncToken' => (string)$q['SyncToken'], 'sparse' => true] + $body;
			unset($body['TxnDate']);
		}
		$r = $this->client->post($cid, 'estimate', $body);
		if (!$r['ok']) {
			return ['errors' => [($est ? 'Updating' : 'Sending') . ' the estimate failed: ' . $r['message']]] + $out;
		}
		$q = $r['data']['Estimate'];
		if ($est === null) {
			$this->setLink($cid, 'estimate', (string)$j->getId(), (string)$q['Id'], 'created', $uid);
		}
		$this->log('qbo_push', $cid, $est ? 'estimate_update' : 'estimate', $uid, ['job' => $j->getNumber(), 'qbo' => (string)$q['Id'], 'total' => $e['total']]);
		return ['errors' => [], 'qboId' => (string)$q['Id'], 'status' => (string)($q['TxnStatus'] ?? 'Pending'), 'updated' => $est !== null];
	}

	/**
	 * The estimate's state in QuickBooks, read live for the job panel.
	 *
	 * @return ?array{qboId: string, number: ?string, total: float, status: string, sentAt: int, error: ?string}
	 */
	public function estimateOf(Job $j): ?array {
		$cid = (int)$j->getCompanyId();
		$est = $this->links($cid, 'estimate')[(string)$j->getId()] ?? null;
		if ($est === null) {
			return null;
		}
		$out = ['qboId' => (string)$est['qbo_id'], 'number' => null, 'total' => 0.0, 'status' => '?', 'sentAt' => (int)$est['linked_at'], 'error' => null];
		$r = $this->client->conn($cid) === null ? ['ok' => false, 'message' => 'not connected'] : $this->client->get($cid, 'estimate/' . $est['qbo_id']);
		if (!$r['ok']) {
			return ['error' => $r['message']] + $out;
		}
		$q = $r['data']['Estimate'] ?? [];
		$invoiced = array_filter($q['LinkedTxn'] ?? [], fn ($l) => ($l['TxnType'] ?? '') === 'Invoice') !== [];
		return ['number' => $q['DocNumber'] ?? null, 'total' => (float)($q['TotalAmt'] ?? 0), 'status' => $invoiced ? 'Invoiced' : (string)($q['TxnStatus'] ?? 'Pending')] + $out;
	}

	/**
	 * Add a supplier to QBO as a vendor (name, phone, email).
	 *
	 * @return array{errors: list<string>}
	 */
	public function pushVendor(int $cid, int $supplierId, string $uid): array {
		$s = null;
		foreach ($this->companySuppliers($cid) as $x) {
			if ((int)$x->getId() === $supplierId) {
				$s = $x;
			}
		}
		if ($s === null) {
			return ['errors' => ['That supplier isn’t ticked for this company.']];
		}
		if (isset($this->links($cid, 'vendor')[(string)$supplierId])) {
			return ['errors' => ['Already linked to QuickBooks.']];
		}
		$body = ['DisplayName' => mb_substr((string)preg_replace('/[:\t\r\n"]+/', ' ', (string)$s->getName()), 0, 100)];
		if (($s->getPhone() ?? '') !== '') {
			$body['PrimaryPhone'] = ['FreeFormNumber' => (string)$s->getPhone()];
		}
		if (($s->getEmail() ?? '') !== '' && filter_var($s->getEmail(), FILTER_VALIDATE_EMAIL)) {
			$body['PrimaryEmailAddr'] = ['Address' => (string)$s->getEmail()];
		}
		$r = $this->client->post($cid, 'vendor', $body);
		if (!$r['ok']) {
			return ['errors' => ['Adding the vendor to QuickBooks failed: ' . $r['message']]];
		}
		$v = $r['data']['Vendor'];
		$this->addName($cid, 'vendor', $v);
		$this->setLink($cid, 'vendor', (string)$supplierId, (string)$v['Id'], 'created', $uid);
		$this->log('qbo_push', $cid, 'vendor', $uid, ['supplier' => $s->getName(), 'qbo' => (string)$v['Id']]);
		return ['errors' => []];
	}

	// ---- figures per job ---------------------------------------------------------------------

	/**
	 * QBO figures for every linked job of the given companies (null = all): invoiced (invoices −
	 * credit memos + sales receipts), paid (payments applied to its invoices + sales receipts), open
	 * balance, and costs QBO has on the job (bill, expense and vendor-credit lines tagged with it).
	 * Paid can be limited to payments dated in a range.
	 *
	 * @return array<int, array{qboId: string, invoiced: float, paid: float, balance: float, costs: float, invoices: list<array<string, mixed>>, costLines: int}>
	 */
	public function jobFigures(?array $companyIds = null, ?string $paidFrom = null, ?string $paidTo = null): array {
		$out = [];
		foreach ($this->client->conns() as $conn) {
			$cid = (int)$conn['company_id'];
			if ($companyIds !== null && !in_array($cid, $companyIds, true)) {
				continue;
			}
			$byQbo = [];
			foreach ($this->links($cid, 'job') as $jobId => $l) {
				$byQbo[(string)$l['qbo_id']] = (int)$jobId;
				$out[(int)$jobId] = ['qboId' => (string)$l['qbo_id'], 'invoiced' => 0.0, 'paid' => 0.0, 'balance' => 0.0, 'costs' => 0.0, 'invoices' => [], 'costLines' => 0];
			}
			if ($byQbo === []) {
				continue;
			}
			$qb = $this->db->getQueryBuilder();
			$qb->select('*')->from('cl_qbo_txns')->where($qb->expr()->eq('company_id', $qb->createNamedParameter($cid)));
			$res = $qb->executeQuery();
			$rows = $res->fetchAll();
			$res->closeCursor();
			$invoiceJob = [];
			foreach ($rows as $r) {
				if ($r['txn_type'] === 'Invoice' && isset($byQbo[(string)$r['qbo_customer_id']])) {
					$invoiceJob[(string)$r['qbo_id']] = $byQbo[(string)$r['qbo_customer_id']];
				}
			}
			foreach ($rows as $r) {
				$amt = (float)$r['amount'];
				$jid = $byQbo[(string)$r['qbo_customer_id']] ?? null;
				$inRange = ($paidFrom === null || (string)$r['txn_date'] >= $paidFrom) && ($paidTo === null || (string)$r['txn_date'] <= $paidTo);
				switch ($r['txn_type']) {
					case 'Invoice':
						if ($jid !== null) {
							$out[$jid]['invoiced'] += $amt;
							$out[$jid]['balance'] += (float)$r['balance'];
							$out[$jid]['invoices'][] = ['doc' => $r['doc_number'], 'date' => $r['txn_date'], 'amount' => $amt, 'balance' => (float)$r['balance']];
						}
						break;
					case 'CreditMemo':
						if ($jid !== null) {
							$out[$jid]['invoiced'] += $amt;
						}
						break;
					case 'SalesReceipt':
						if ($jid !== null) {
							$out[$jid]['invoiced'] += $amt;
							if ($inRange) {
								$out[$jid]['paid'] += $amt;
							}
						}
						break;
					case 'Payment':
						$pj = $r['linked_type'] === 'Invoice' ? ($invoiceJob[(string)$r['linked_id']] ?? null) : null;
						if ($pj !== null && $inRange) {
							$out[$pj]['paid'] += $amt;
						}
						break;
					case 'BillPayment':
						break;
					default: // Bill, VendorCredit, Purchase lines tagged with the job
						if ($jid !== null) {
							$out[$jid]['costs'] += $amt;
							$out[$jid]['costLines']++;
						}
				}
			}
		}
		foreach ($out as &$f) {
			foreach (['invoiced', 'paid', 'balance', 'costs'] as $k) {
				$f[$k] = round($f[$k], 2);
			}
			usort($f['invoices'], fn ($a, $b) => strcmp((string)$a['date'], (string)$b['date']));
		}
		return $out;
	}

	/**
	 * Profit and loss from QBO for a period (Reports API), as the main totals.
	 *
	 * @return array{ok: bool, message: string, income: float, cogs: float, gross: float, expenses: float, otherIncome: float, otherExpenses: float, net: float}
	 */
	public function profitAndLoss(int $cid, string $from, string $to): array {
		$zero = ['income' => 0.0, 'cogs' => 0.0, 'gross' => 0.0, 'expenses' => 0.0, 'otherIncome' => 0.0, 'otherExpenses' => 0.0, 'net' => 0.0];
		$r = $this->client->get($cid, 'reports/ProfitAndLoss', ['start_date' => $from, 'end_date' => $to, 'accounting_method' => 'Accrual']);
		if (!$r['ok']) {
			return ['ok' => false, 'message' => $r['message']] + $zero;
		}
		return ['ok' => true, 'message' => ''] + self::plTotals($r['data']);
	}

	/** @param array<string, mixed> $report @return array<string, float> */
	public static function plTotals(array $report): array {
		$map = ['Income' => 'income', 'COGS' => 'cogs', 'GrossProfit' => 'gross', 'Expenses' => 'expenses', 'OtherIncome' => 'otherIncome', 'OtherExpenses' => 'otherExpenses', 'NetIncome' => 'net'];
		$out = array_fill_keys(array_values($map), 0.0);
		$walk = function (array $rows) use (&$walk, &$out, $map): void {
			foreach ($rows as $row) {
				$g = $row['group'] ?? null;
				if ($g !== null && isset($map[$g])) {
					$cols = $row['Summary']['ColData'] ?? [];
					$v = $cols[count($cols) - 1]['value'] ?? '0';
					$out[$map[$g]] = (float)str_replace(',', '', (string)$v);
				}
				if (isset($row['Rows']['Row'])) {
					$walk($row['Rows']['Row']);
				}
			}
		};
		$walk($report['Rows']['Row'] ?? []);
		if ($out['gross'] === 0.0) {
			$out['gross'] = $out['income'] - $out['cogs'];
		}
		return $out;
	}

	public function log(string $entity, int $id, string $action, string $uid, array $data): void {
		$a = new Audit();
		$a->setEntity($entity);
		$a->setEntityId($id);
		$a->setAction($action);
		$a->setUid($uid);
		$a->setData(json_encode($data) ?: null);
		$a->setCreatedAt($this->time->getTime());
		$this->audit->insert($a);
	}

	/** Status for the QuickBooks tab, per company. @return list<array<string, mixed>> */
	public function status(): array {
		$conns = array_column($this->client->conns(), null, 'company_id');
		$out = [];
		foreach ($this->companies->findWhere([]) as $c) {
			$cid = (int)$c->getId();
			$k = $conns[$cid] ?? null;
			$jobs = $this->companyJobs($cid);
			$jobLinks = $this->links($cid, 'job');
			$out[] = [
				'companyId' => $cid, 'code' => $c->getCode(), 'name' => $c->getName(),
				'connected' => $k !== null, 'qboName' => $k['qbo_name'] ?? null, 'env' => $k['env'] ?? null,
				'connectedBy' => $k['connected_by'] ?? null, 'connectedAt' => isset($k['connected_at']) ? (int)$k['connected_at'] : null,
				'signInUntil' => isset($k['refresh_expires']) ? (int)$k['refresh_expires'] : null,
				'hardUntil' => isset($k['refresh_hard_expires']) ? (int)$k['refresh_hard_expires'] : null,
				'lastSync' => isset($k['last_sync']) ? (int)$k['last_sync'] : null, 'lastError' => $k['last_error'] ?? null,
				'readFrom' => $this->readFrom($cid), 'autoJobs' => $this->autoJobsSince($cid) > 0,
				'openJobs' => count(array_filter($jobs, fn (Job $j) => $j->getStatus() === 'open')),
				'openJobsLinked' => count(array_filter($jobs, fn (Job $j) => $j->getStatus() === 'open' && isset($jobLinks[(string)$j->getId()]))),
				// 0.8.0: products/services read from QuickBooks, and the one picked per type of work
				'items' => array_values(array_map(fn ($i) => ['id' => (string)$i['qbo_id'], 'name' => $i['full_name'] ?: $i['name']],
					array_filter($this->names($cid, 'item'), fn ($i) => $i['active']))),
				'estimateItems' => $this->estimateItems($cid),
			];
		}
		return $out;
	}

	/**
	 * What links there are, and what can still be linked, for the QuickBooks tab.
	 *
	 * @return array<string, mixed>
	 */
	public function matching(int $cid): array {
		$cust = $this->names($cid, 'customer');
		$byId = array_column($cust, null, 'qbo_id');
		$custLinks = $this->links($cid, 'customer');
		$jobLinks = $this->links($cid, 'job');
		$customers = [];
		$jobs = [];
		foreach ($this->companyJobs($cid) as $j) {
			$name = trim((string)$j->getCustomer());
			$k = self::norm($name);
			if ($k !== '' && !isset($customers[$k])) {
				$l = $custLinks[$k] ?? null;
				$customers[$k] = ['key' => $k, 'name' => $name, 'qboId' => $l['qbo_id'] ?? null, 'qboName' => $l ? ($byId[$l['qbo_id']]['full_name'] ?? '(not in QuickBooks any more)') : null, 'how' => $l['how'] ?? null, 'jobs' => 0];
			}
			if ($k !== '') {
				$customers[$k]['jobs']++;
			}
			$l = $jobLinks[(string)$j->getId()] ?? null;
			$jobs[] = ['jobId' => (int)$j->getId(), 'number' => $j->getNumber(), 'customer' => $name, 'description' => $j->getDescription(), 'status' => $j->getStatus(),
				'qboId' => $l['qbo_id'] ?? null, 'qboName' => $l ? ($byId[$l['qbo_id']]['full_name'] ?? '(not in QuickBooks any more)') : null, 'how' => $l['how'] ?? null,
				'sendAs' => self::jobName($j)];
		}
		usort($jobs, fn ($a, $b) => [$a['status'] !== 'open', $b['number']] <=> [$b['status'] !== 'open', $a['number']]);
		$vendLinks = $this->links($cid, 'vendor');
		$vById = array_column($this->names($cid, 'vendor'), null, 'qbo_id');
		$vendors = [];
		foreach ($this->companySuppliers($cid) as $s) {
			$l = $vendLinks[(string)$s->getId()] ?? null;
			$vendors[] = ['supplierId' => (int)$s->getId(), 'name' => $s->getName(), 'qboId' => $l['qbo_id'] ?? null, 'qboName' => $l ? ($vById[$l['qbo_id']]['name'] ?? '(not in QuickBooks any more)') : null, 'how' => $l['how'] ?? null];
		}
		$pick = fn (array $rows, bool $topOnly) => array_values(array_map(fn ($r) => ['id' => $r['qbo_id'], 'name' => $r['full_name'] ?: $r['name'], 'active' => (bool)$r['active']],
			array_filter($rows, fn ($r) => $topOnly ? (empty($r['parent_qbo_id']) && !$r['is_job']) : (!empty($r['parent_qbo_id']) || (bool)$r['is_job']))));
		return ['customers' => array_values($customers), 'jobs' => $jobs, 'vendors' => $vendors,
			'qboCustomers' => $pick($cust, true), 'qboJobs' => $pick($cust, false),
			'qboVendors' => array_values(array_map(fn ($r) => ['id' => $r['qbo_id'], 'name' => $r['name'], 'active' => (bool)$r['active']], $this->names($cid, 'vendor')))];
	}
}
