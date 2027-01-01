<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Service;

use OCA\CrewLedger\AppInfo\Application;
use OCA\CrewLedger\Db\CompanyMapper;
use OCA\CrewLedger\Db\CrewDayMapper;
use OCA\CrewLedger\Db\EntryMapper;
use OCA\CrewLedger\Db\JobMapper;
use OCA\CrewLedger\Db\PeriodMapper;
use OCA\CrewLedger\Db\PersonMapper;
use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;

/**
 * "Download all data": everything CrewLedger keeps, as one JSON file, for the office's own backup.
 * Companies, people, jobs and quotes are in the setup-file shape (with their ids), so the file can
 * also be loaded back as a setup file; time entries, crew sheet lines, pay periods and number
 * counters are added as they're stored. Nothing is changed by exporting.
 */
class ExportService {
	public function __construct(
		private CompanyMapper $companies,
		private PersonMapper $people,
		private JobMapper $jobs,
		private EntryMapper $entries,
		private CrewDayMapper $crewDays,
		private PeriodMapper $periods,
		private IDBConnection $db,
		private IAppManager $apps,
		private ITimeFactory $time,
		private PayRateService $rates,
		private \OCA\CrewLedger\Db\SupplierMapper $suppliers,
		private BenefitService $benefits,
		private LaborCostService $labor,
		private SupplierTypes $types,
	) {
	}

	/** @return list<array<string, mixed>> suppliers with their companies by code: {"LT": "account number"} */
	private function supplierRows(): array {
		$codes = [];
		foreach ($this->companies->findWhere([]) as $c) {
			$codes[(string)$c->getId()] = $c->getCode();
		}
		$out = [];
		foreach ($this->suppliers->findWhere([], 'id') as $s) {
			$row = $s->jsonSerialize();
			$by = [];
			foreach (SupplierService::companiesOf($s) as $cid => $acct) {
				$by[$codes[$cid] ?? $cid] = $acct;
			}
			$row['companies'] = $by;
			// 0.7.3: terms by company code, loadable back like companies
			$terms = [];
			foreach (SupplierService::termsOf($s) as $cid => $t) {
				$terms[$codes[$cid] ?? $cid] = $t;
			}
			$row['types'] = array_map(fn ($t) => $this->types->all()[$t], $this->types->of($s->getTypes()));
			unset($row['terms'], $row['aliases']);
			// 0.8.11: other names it's known by, loadable back
			if (SupplierNames::others($s) !== []) {
				$row['otherNames'] = SupplierNames::others($s);
			}
			if ($terms !== []) {
				$row['terms'] = $terms;
			}
			$out[] = $row;
		}
		return $out;
	}

	/** @return array<string, mixed> */
	public function all(bool $withRates = false): array {
		$codes = [];
		$companies = [];
		foreach ($this->companies->findWhere([], 'code') as $c) {
			$codes[(int)$c->getId()] = $c->getCode();
			$companies[] = $c->jsonSerialize();
		}
		$co = fn (array $row) => ['company' => $codes[(int)($row['companyId'] ?? 0)] ?? null] + $row;
		$people = array_map(fn ($p) => $co($p->jsonSerialize()), $this->people->findWhere([], 'id'));
		$jobs = [];
		$quotes = [];
		foreach ($this->jobs->findWhere([], 'id') as $j) {
			$row = $co($j->jsonSerialize());
			if ($j->getKind() === 'quote') {
				$row['folder'] = $row['folderPath'] ?? null;
				$row['deckCard'] = $row['deckCardId'] ?? null;
				$quotes[] = $row;
			} else {
				$row['officeFolder'] = $row['folderPath'] ?? null;
				$row['crewFolder'] = $row['crewFolders'] ?? null;
				$row['deckCard'] = $row['deckCardId'] ?? null;
				$jobs[] = $row;
			}
		}
		$numberOf = [];
		foreach ($jobs as $j) {
			$numberOf[(int)$j['id']] = $j['number'];
		}
		foreach ($quotes as &$q) {
			$q['wonJob'] = isset($q['wonJobId']) ? ($numberOf[(int)$q['wonJobId']] ?? null) : null;
		}
		unset($q);
		$qb = $this->db->getQueryBuilder();
		$r = $qb->select('*')->from('cl_counters')->orderBy('id')->executeQuery();
		$counters = $r->fetchAll();
		$r->closeCursor();
		$table = function (string $name): array {
			$qb = $this->db->getQueryBuilder();
			$r = $qb->select('*')->from($name)->orderBy('id')->executeQuery();
			$rows = $r->fetchAll();
			$r->closeCursor();
			return $rows;
		};
		return [
			'_about' => 'CrewLedger data export (backup). Companies, people, jobs and quotes can be loaded back as a setup file; the rest is for safekeeping.',
			'exportedAt' => gmdate('c', $this->time->getTime()),
			'appVersion' => $this->apps->getAppVersion(Application::APP_ID),
			'companies' => $companies,
			'people' => $people,
			'jobs' => $jobs,
			'quotes' => $quotes,
			'entries' => array_map(fn ($e) => $e->jsonSerialize(), $this->entries->findWhere([], 'id')),
			'crewSheetLines' => array_map(fn ($d) => $d->jsonSerialize(), $this->crewDays->findWhere([], 'id')),
			'payPeriods' => array_map(fn ($p) => $p->jsonSerialize(), $this->periods->findWhere([], 'id')),
			'counters' => $counters,
			'receipts' => $table('cl_receipts'),
			'timeOffRequests' => $table('cl_timeoff'),
			'ptoHours' => $table('cl_pto'),
			'prevailingWageRates' => $table('cl_pw_rates'),
			// 0.4.7 purchasing. Suppliers are in the setup-file shape too, so they load back.
			'suppliers' => $this->supplierRows(),
			'materials' => $table('cl_materials'),
			// 0.8.3: which estimate file each list was read from
			'estimateLinks' => $table('cl_est_links'),
			'supplierTypes' => $this->types->list(),
			'quoteRequests' => $table('cl_rfqs'),
			'purchaseOrders' => $table('cl_pos'),
			'purchaseOrderLines' => $table('cl_po_lines'),
			'deliveries' => $table('cl_po_deliveries'),
			// 0.8.2: emails sent to suppliers (addresses, subject, message, what became of them; no mailbox sign-ins)
			'supplierEmails' => $table('cl_emails'),
			'overtimeWeeks' => $table('cl_ot_weeks'),
			// 0.7.0: which QuickBooks customer, job (sub-customer) and vendor each name, job and supplier is linked to.
			// No sign-in tokens, and nothing read from QuickBooks: that is read again after connecting.
			'quickbooksLinks' => $table('cl_qbo_links'),
			// 0.8.1: which receipts are which bills and charges, and the shop words for the spell checker
			'quickbooksReceipts' => $table('cl_qbo_docs'),
			'spellWords' => $table('cl_spell_words'),
		] + ($withRates
			? ['payRates' => $this->rates->export(), 'benefits' => $this->benefits->export(), 'laborCost' => $this->labor->export()]
			: ['payRates' => '(left out: only people ticked “Sees pay rates” get pay rates in their download)', 'benefits' => '(left out with pay rates)', 'laborCost' => '(left out with pay rates)']);
	}
}
