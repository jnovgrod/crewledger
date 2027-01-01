<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Service;

use OCA\CrewLedger\AppInfo\Application;
use OCA\CrewLedger\Db\Audit;
use OCA\CrewLedger\Db\AuditMapper;
use OCA\CrewLedger\Db\Company;
use OCA\CrewLedger\Db\CompanyMapper;
use OCA\CrewLedger\Db\Job;
use OCA\CrewLedger\Db\JobMapper;
use OCA\CrewLedger\Db\PayRateMapper;
use OCA\CrewLedger\Db\Person;
use OCA\CrewLedger\Db\PersonMapper;
use OCA\CrewLedger\Db\PoMapper;
use OCA\CrewLedger\Db\SupplierMapper;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IAppConfig;
use OCP\IDBConnection;

/**
 * Reports (08), built in 0.5.0, worked out from CrewLedger's own records:
 *
 *  - job profit: approved hours × each worker's job cost per hour (09) + the week's overtime premium,
 *    receipts and supplier invoices (06), open POs not yet invoiced (committed), against the sold
 *    value, hour budget and target margin;
 *  - labor cost by job and person, and overhead vs job hours (utilization);
 *  - workers' comp: wages and hours per comp class, shop vs site, by state;
 *  - open POs and spend by supplier.
 *
 * Only approved hours are costed; hours not approved yet are shown beside them. Labor figures are
 * for people who see pay rates; the controller decides who gets which parts.
 */
class ReportService {
	public const TIME_OFF = ['VAC', 'HOL', 'UNP'];
	public const OT_LIMIT = 40.0;

	/** @var array<string, mixed> */
	private array $memo = [];

	public function __construct(
		private JobMapper $jobs,
		private PersonMapper $people,
		private CompanyMapper $companies,
		private PayRateMapper $payRates,
		private BenefitService $benefits,
		private LaborCostService $labor,
		private PurchasingService $purchasing,
		private PoMapper $pos,
		private SupplierMapper $suppliers,
		private EntryService $entryService,
		private AuditMapper $audit,
		private IDBConnection $db,
		private ITimeFactory $time,
		private IAppConfig $config,
	) {
	}

	/** What the companies together are called on reports (a setting kept on the server; e.g. the holding company). */
	public function combinedName(): string {
		return trim($this->config->getValueString(Application::APP_ID, 'combined_name', '')) ?: 'All companies';
	}

	// ---- small pure helpers (unit-tested) ----------------------------------------------------

	/** Monday of the week a date falls in (weeks run Monday to Sunday, 04). */
	public static function monday(string $date): string {
		$d = new \DateTimeImmutable($date);
		return $d->modify('-' . ((int)$d->format('N') - 1) . ' days')->format('Y-m-d');
	}

	/**
	 * Each person-week's overtime and which jobs carry it. Only worked hours (no PTO, holiday or
	 * unpaid time) of hourly people belong in $worked. A week's choice is a job id (all its overtime
	 * goes there, if the job has hours that week), null (spread), or missing (not set yet: spread).
	 *
	 * @param list<array{person: int, date: string, job: int, hours: float}> $worked
	 * @param array<string, ?int> $choice "personId|monday" => job id or null
	 * @return list<array{person: int, week: string, lastDate: string, total: float, otHours: float, jobs: array<int, float>, alloc: array<int, float>, choice: ?int, set: bool}>
	 */
	public static function overtimeWeeks(array $worked, array $choice, float $limit = self::OT_LIMIT): array {
		$weeks = [];
		foreach ($worked as $w) {
			$k = $w['person'] . '|' . self::monday($w['date']);
			$weeks[$k] ??= ['person' => (int)$w['person'], 'week' => self::monday($w['date']), 'lastDate' => $w['date'], 'total' => 0.0, 'jobs' => []];
			$weeks[$k]['total'] += (float)$w['hours'];
			$weeks[$k]['jobs'][(int)$w['job']] = ($weeks[$k]['jobs'][(int)$w['job']] ?? 0.0) + (float)$w['hours'];
			if ($w['date'] > $weeks[$k]['lastDate']) {
				$weeks[$k]['lastDate'] = $w['date'];
			}
		}
		$out = [];
		foreach ($weeks as $k => $wk) {
			$ot = round($wk['total'] - $limit, 4);
			if ($ot <= 0) {
				continue;
			}
			$set = array_key_exists($k, $choice);
			$pick = $set ? $choice[$k] : null;
			$alloc = [];
			if ($pick !== null && isset($wk['jobs'][$pick])) {
				$alloc[$pick] = $ot;
			} else {
				$pick = null;
				foreach ($wk['jobs'] as $j => $h) {
					$alloc[$j] = $ot * $h / $wk['total'];
				}
			}
			ksort($wk['jobs']);
			$out[] = $wk + ['otHours' => $ot, 'alloc' => $alloc, 'choice' => $pick, 'set' => $set];
		}
		usort($out, fn ($a, $b) => [$a['week'], $a['person']] <=> [$b['week'], $b['person']]);
		return $out;
	}

	/**
	 * One job's profit line. Contribution = sold − materials − labor − overtime premium (08:
	 * equipment not costed yet). Margins are fractions (0.25 = 25%).
	 *
	 * @param array{sold: ?float, budgetHours: ?float, targetMargin: ?float, hours: float, labor: float, ot: float, materials: float, committed: float} $in
	 * @return array<string, ?float>
	 */
	public static function profit(array $in): array {
		$cost = $in['materials'] + $in['labor'] + $in['ot'];
		$sold = $in['sold'];
		$contribution = $sold === null ? null : $sold - $cost;
		$margin = $sold !== null && $sold > 0 ? $contribution / $sold : null;
		return [
			'cost' => round($cost, 2),
			'contribution' => $contribution === null ? null : round($contribution, 2),
			'margin' => $margin === null ? null : round($margin, 4),
			'marginVsTarget' => $margin !== null && $in['targetMargin'] !== null ? round($margin - $in['targetMargin'], 4) : null,
			'perHour' => $contribution !== null && $in['hours'] > 0 ? round($contribution / $in['hours'], 2) : null,
			'hoursOver' => $in['budgetHours'] !== null ? round($in['hours'] - $in['budgetHours'], 2) : null,
			// with committed POs, what the job will look like once they're invoiced
			'contributionAfterCommitted' => $contribution === null ? null : round($contribution - $in['committed'], 2),
		];
	}

	/**
	 * Workers' comp class for an hour: site hours go to the field class, shop hours to the shop
	 * class; a person with only one class uses it for both. Null when they have none.
	 */
	public static function compClass(?string $shop, ?string $field, string $location): ?string {
		$shop = mb_strtoupper(trim((string)$shop));
		$field = mb_strtoupper(trim((string)$field));
		$c = $location === 'site' ? ($field ?: $shop) : ($shop ?: $field);
		return $c === '' ? null : $c;
	}

	/** Calendar quarters of a year and policy years from a company's comp rate dates. @return list<array{label: string, from: string, to: string}> */
	public static function periods(int $year, array $policyStarts, string $today): array {
		$out = [];
		foreach ([1, 2, 3, 4] as $q) {
			$from = sprintf('%04d-%02d-01', $year, $q * 3 - 2);
			$to = (new \DateTimeImmutable($from))->modify('+3 months -1 day')->format('Y-m-d');
			$out[] = ['label' => "Q$q $year", 'from' => $from, 'to' => $to, 'kind' => 'quarter'];
		}
		$starts = array_values(array_unique($policyStarts));
		sort($starts);
		foreach ($starts as $i => $s) {
			$next = $starts[$i + 1] ?? (new \DateTimeImmutable($s))->modify('+1 year')->format('Y-m-d');
			$to = (new \DateTimeImmutable($next))->modify('-1 day')->format('Y-m-d');
			if ($s > $today) {
				continue;
			}
			$out[] = ['label' => 'Policy year from ' . $s, 'from' => $s, 'to' => $to, 'kind' => 'policy'];
		}
		return $out;
	}

	// ---- loading -----------------------------------------------------------------------------

	/** @return array<int, Company> */
	public function companyMap(): array {
		return $this->memo['companies'] ??= array_column(array_map(fn (Company $c) => [(int)$c->getId(), $c], $this->companies->findWhere([], 'code')), 1, 0);
	}

	/** @return array<int, Job> */
	public function jobMap(): array {
		return $this->memo['jobs'] ??= array_column(array_map(fn (Job $j) => [(int)$j->getId(), $j], $this->jobs->findWhere([], 'number')), 1, 0);
	}

	/** @return array<int, Person> */
	public function personMap(): array {
		return $this->memo['people'] ??= array_column(array_map(fn (Person $p) => [(int)$p->getId(), $p], $this->people->findWhere([], 'display_name')), 1, 0);
	}

	/**
	 * Time entries as plain rows, by date range and/or job ids.
	 *
	 * @param list<int>|null $jobIds
	 * @return list<array{id: int, person: int, date: string, job: int, hours: float, location: string, state: ?string, place: ?string, status: string, crewDay: ?int}>
	 */
	public function entries(?string $from, ?string $to, ?array $jobIds = null): array {
		if ($jobIds === []) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'person_id', 'work_date', 'job_id', 'hours', 'location', 'loc_state', 'loc_place', 'status', 'crew_day_id')->from('cl_entries');
		if ($from !== null) {
			$qb->andWhere($qb->expr()->gte('work_date', $qb->createNamedParameter($from)));
		}
		if ($to !== null) {
			$qb->andWhere($qb->expr()->lte('work_date', $qb->createNamedParameter($to)));
		}
		if ($jobIds !== null) {
			$qb->andWhere($qb->expr()->in('job_id', $qb->createNamedParameter($jobIds, IQueryBuilder::PARAM_INT_ARRAY)));
		}
		$qb->orderBy('work_date')->addOrderBy('id');
		$r = $qb->executeQuery();
		$out = [];
		while ($row = $r->fetch()) {
			$out[] = ['id' => (int)$row['id'], 'person' => (int)$row['person_id'], 'date' => (string)$row['work_date'], 'job' => (int)$row['job_id'],
				'hours' => (float)$row['hours'], 'location' => (string)$row['location'] === 'site' ? 'site' : 'shop', 'state' => $row['loc_state'] ?: null, 'place' => $row['loc_place'] ?: null,
				'status' => (string)$row['status'], 'crewDay' => $row['crew_day_id'] === null ? null : (int)$row['crew_day_id']];
		}
		$r->closeCursor();
		return $out;
	}

	/** @param list<int>|null $jobIds @return list<array<string, mixed>> receipts and supplier invoices */
	public function receipts(?string $from, ?string $to, ?array $jobIds = null): array {
		if ($jobIds === []) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'company_id', 'job_id', 'kind', 'vendor', 'doc_date', 'amount', 'po_id', 'invoice_number', 'supplier_id')->from('cl_receipts');
		if ($from !== null) {
			$qb->andWhere($qb->expr()->gte('doc_date', $qb->createNamedParameter($from)));
		}
		if ($to !== null) {
			$qb->andWhere($qb->expr()->lte('doc_date', $qb->createNamedParameter($to)));
		}
		if ($jobIds !== null) {
			$qb->andWhere($qb->expr()->in('job_id', $qb->createNamedParameter($jobIds, IQueryBuilder::PARAM_INT_ARRAY)));
		}
		$qb->orderBy('doc_date')->addOrderBy('id');
		$r = $qb->executeQuery();
		$out = [];
		while ($row = $r->fetch()) {
			$out[] = ['id' => (int)$row['id'], 'company' => (int)$row['company_id'], 'job' => $row['job_id'] === null ? null : (int)$row['job_id'], 'kind' => $row['kind'],
				'vendor' => trim((string)$row['vendor']), 'date' => $row['doc_date'], 'amount' => (float)$row['amount'], 'po' => $row['po_id'] === null ? null : (int)$row['po_id'],
				'invoice' => $row['invoice_number'], 'supplier' => (int)$row['supplier_id']];
		}
		$r->closeCursor();
		return $out;
	}

	/** Is this receipt from another of the companies (its name or code is the vendor)? Left out of combined totals. */
	public static function isIntercompany(string $vendor, int $companyId, array $companies): bool {
		$v = mb_strtolower(trim($vendor));
		if ($v === '') {
			return false;
		}
		foreach ($companies as $id => $c) {
			if ((int)$id === $companyId) {
				continue;
			}
			$name = mb_strtolower(trim((string)$c['name']));
			$code = mb_strtolower(trim((string)$c['code']));
			if (($name !== '' && str_contains($v, $name)) || ($code !== '' && ($v === $code || str_starts_with($v, $code . ' ')))) {
				return true;
			}
		}
		return false;
	}

	/** @return array<int, array{name: string, code: string}> */
	private function companyNames(): array {
		return array_map(fn (Company $c) => ['name' => (string)$c->getName(), 'code' => (string)$c->getCode()], $this->companyMap());
	}

	/**
	 * What one of a person's hours costs on a date: pay and job cost per hour (09). Pay uses the rate
	 * in force that day; the job cost per hour is worked out once per month (and again from the day a
	 * new pay rate starts), so a report stays quick.
	 *
	 * @return array{hasPay: bool, pay: float, jobCost: float, salary: bool, salaryYear: float, taxPct: float}
	 */
	public function rateOn(int $personId, string $date): array {
		$list = $this->memo['rates'][$personId] ??= $this->payRates->findWhere(['person_id' => $personId]);
		$rate = PayRateService::onDate($list, $date);
		if ($rate === null) {
			return ['hasPay' => false, 'pay' => 0.0, 'jobCost' => 0.0, 'salary' => false, 'salaryYear' => 0.0, 'taxPct' => 0.0];
		}
		$asOf = max(substr($date, 0, 7) . '-01', (string)$rate->getEffectiveFrom());
		$k = "rate|$personId|$asOf";
		if (!isset($this->memo[$k])) {
			$p = $this->personMap()[$personId] ?? null;
			$calc = $p === null ? null : $this->benefits->forPerson($p, $asOf);
			$salary = $rate->getPayType() === 'salary';
			$this->memo[$k] = [
				'hasPay' => true,
				'pay' => $salary ? (float)$rate->getAmount() / PayRateService::YEAR_HOURS : (float)$rate->getAmount(),
				'jobCost' => (float)($calc['jobCostPerHour'] ?? 0.0),
				'salary' => $salary,
				'salaryYear' => $salary ? (float)$rate->getAmount() : 0.0,
				'taxPct' => $calc !== null && $calc['wagesAnnual'] > 0 ? (float)$calc['taxAnnual'] / (float)$calc['wagesAnnual'] : 0.0,
			];
		}
		return $this->memo[$k];
	}

	/** Is the job a time-off code (PTO, holiday, unpaid)? */
	public function isTimeOff(?Job $j): bool {
		return $j !== null && ($j->getKind() === 'timeoff' || in_array(mb_strtoupper((string)$j->getNumber()), self::TIME_OFF, true));
	}

	// ---- overtime ----------------------------------------------------------------------------

	/** @return array<string, ?int> "personId|monday" => job id or null */
	public function otChoices(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('person_id', 'week_start', 'job_id')->from('cl_ot_weeks')->orderBy('id');
		$r = $qb->executeQuery();
		$out = [];
		while ($row = $r->fetch()) {
			$out[$row['person_id'] . '|' . $row['week_start']] = $row['job_id'] === null ? null : (int)$row['job_id'];
		}
		$r->closeCursor();
		return $out;
	}

	/**
	 * Set where a person's overtime premium for a week goes: a job they worked that week, or spread.
	 *
	 * @return list<string> errors
	 */
	public function setOtChoice(int $personId, string $date, ?int $jobId, string $uid): array {
		if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $this->people->getById($personId) === null) {
			return ['Unknown person or week.'];
		}
		$week = self::monday($date);
		$end = (new \DateTimeImmutable($week))->modify('+6 days')->format('Y-m-d');
		if ($jobId !== null) {
			$worked = array_filter($this->entries($week, $end), fn ($e) => $e['person'] === $personId && $e['job'] === $jobId);
			if ($worked === []) {
				return ['That job has no hours from this person in the week of ' . $week . '.'];
			}
		}
		$before = $this->otChoices()[$personId . '|' . $week] ?? 'not set';
		$qb = $this->db->getQueryBuilder();
		$qb->delete('cl_ot_weeks')->where($qb->expr()->eq('person_id', $qb->createNamedParameter($personId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('week_start', $qb->createNamedParameter($week)));
		$qb->executeStatement();
		$qb = $this->db->getQueryBuilder();
		$qb->insert('cl_ot_weeks')->values([
			'person_id' => $qb->createNamedParameter($personId, IQueryBuilder::PARAM_INT),
			'week_start' => $qb->createNamedParameter($week),
			'job_id' => $qb->createNamedParameter($jobId, $jobId === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT),
			'set_by' => $qb->createNamedParameter($uid),
			'set_at' => $qb->createNamedParameter($this->time->getTime(), IQueryBuilder::PARAM_INT),
		]);
		$qb->executeStatement();
		$this->log('ot_week', $personId, 'set', $uid, ['week' => $week, 'before' => $before, 'after' => $jobId ?? 'spread']);
		unset($this->memo['otc']);
		return [];
	}

	/**
	 * Overtime for the weeks covering a set of entries: each week's premium in $ (half the pay rate
	 * plus the employer's payroll taxes on it) and how it's shared between jobs. Salaried people
	 * (no overtime pay) and people without a pay rate are left out.
	 *
	 * @param list<array<string, mixed>> $entries any entries; their weeks are looked at in full
	 * @return array{weeks: list<array<string, mixed>>, byJob: array<int, array{hours: float, cost: float}>, byJobPerson: array<string, array{hours: float, cost: float}>}
	 */
	private function overtime(array $entries, bool $withCost): array {
		if ($entries === []) {
			return ['weeks' => [], 'byJob' => [], 'byJobPerson' => []];
		}
		$dates = array_column($entries, 'date');
		$from = self::monday(min($dates));
		$to = (new \DateTimeImmutable(self::monday(max($dates))))->modify('+6 days')->format('Y-m-d');
		$jobs = $this->jobMap();
		$worked = [];
		foreach ($this->entries($from, $to) as $e) {
			if ($e['status'] !== 'approved' || $this->isTimeOff($jobs[$e['job']] ?? null)) {
				continue;
			}
			$r = $this->rateOn($e['person'], $e['date']);
			if (!$r['hasPay'] || $r['salary']) {
				continue;
			}
			$worked[] = $e;
		}
		$weeks = self::overtimeWeeks($worked, $this->memo['otc'] ??= $this->otChoices());
		$byJob = [];
		$byJobPerson = [];
		foreach ($weeks as &$w) {
			$r = $this->rateOn($w['person'], $w['lastDate']);
			$perHour = 0.5 * $r['pay'] * (1 + $r['taxPct']);
			$w['premium'] = $withCost ? round($w['otHours'] * $perHour, 2) : null;
			foreach ($w['alloc'] as $j => $h) {
				$c = $h * $perHour;
				$byJob[$j]['hours'] = ($byJob[$j]['hours'] ?? 0.0) + $h;
				$byJob[$j]['cost'] = ($byJob[$j]['cost'] ?? 0.0) + $c;
				$k = $j . '|' . $w['person'];
				$byJobPerson[$k]['hours'] = ($byJobPerson[$k]['hours'] ?? 0.0) + $h;
				$byJobPerson[$k]['cost'] = ($byJobPerson[$k]['cost'] ?? 0.0) + $c;
			}
		}
		unset($w);
		return ['weeks' => $weeks, 'byJob' => $byJob, 'byJobPerson' => $byJobPerson];
	}

	/** Overtime weeks as the screen shows them (person, week, hours per job, choice). @return list<array<string, mixed>> */
	private function otRows(array $weeks, bool $withCost): array {
		$jobs = $this->jobMap();
		$people = $this->personMap();
		return array_map(fn ($w) => [
			'personId' => $w['person'], 'person' => ($people[$w['person']] ?? null)?->getDisplayName() ?? '?', 'week' => $w['week'],
			'total' => round($w['total'], 2), 'otHours' => round($w['otHours'], 2), 'premium' => $withCost ? $w['premium'] : null,
			'jobs' => array_map(fn ($j, $h) => ['jobId' => $j, 'number' => ($jobs[$j] ?? null)?->getNumber() ?? '?', 'label' => $this->jobLabel($jobs[$j] ?? null), 'hours' => round($h, 2)], array_keys($w['jobs']), $w['jobs']),
			'choice' => $w['choice'], 'set' => $w['set'],
		], $weeks);
	}

	public function jobLabel(?Job $j): string {
		if ($j === null) {
			return '';
		}
		return JobName::full($j, ($this->companyMap()[(int)$j->getCompanyId()] ?? null)?->getCode());
	}

	// ---- 1. job profit -----------------------------------------------------------------------

	/**
	 * Jobs closed in a date range (or open jobs, to date), with whole-job figures.
	 *
	 * @param ?int $companyId null = all companies combined
	 * @param string $which closed | open
	 * @return array<string, mixed>
	 */
	public function jobProfit(?int $companyId, string $from, string $to, string $which, bool $withLabor): array {
		$companies = $this->companyMap();
		$jobs = array_filter($this->jobMap(), fn (Job $j) => in_array($j->getKind(), ['job', 'standing'], true)
			&& ($companyId === null || (int)$j->getCompanyId() === $companyId));
		$notes = [];
		// Last activity: for jobs closed before 0.5.0, which have no closed date.
		$ids = array_keys($jobs);
		$entries = $this->entries(null, null, $ids);
		$receipts = $this->receipts(null, null, $ids);
		$last = [];
		foreach (array_merge($entries, $receipts) as $x) {
			if ($x['job'] !== null && (string)$x['date'] > ($last[$x['job']] ?? '')) {
				$last[$x['job']] = (string)$x['date'];
			}
		}
		$picked = [];
		foreach ($jobs as $id => $j) {
			if ($which === 'open') {
				if ($j->getStatus() === 'open') {
					$picked[$id] = ['closed' => null, 'guess' => false];
				}
				continue;
			}
			if ($j->getStatus() !== 'closed') {
				continue;
			}
			$closed = $j->getClosedAt() ?: null;
			$guess = $closed === null;
			$closed ??= $last[$id] ?? null;
			if ($closed !== null && $closed >= $from && $closed <= $to) {
				$picked[$id] = ['closed' => $closed, 'guess' => $guess];
			}
		}
		if (array_filter($picked, fn ($p) => $p['guess']) !== []) {
			$notes[] = 'Jobs closed before CrewLedger 0.5.0 have no closed date; their last hours or receipt is used (marked “last activity”).';
		}
		$entries = array_values(array_filter($entries, fn ($e) => isset($picked[$e['job']])));
		$receipts = array_values(array_filter($receipts, fn ($r) => isset($picked[$r['job']])));
		$ot = $this->overtime(array_values(array_filter($entries, fn ($e) => $e['status'] === 'approved')), $withLabor);
		$cnames = $this->companyNames();
		$rows = [];
		$missingPay = [];
		foreach ($picked as $id => $pk) {
			$j = $jobs[$id];
			$cid = (int)$j->getCompanyId();
			$hours = 0.0;
			$pending = 0.0;
			$labor = 0.0;
			$site = 0.0;
			foreach ($entries as $e) {
				if ($e['job'] !== $id) {
					continue;
				}
				if ($e['status'] !== 'approved') {
					$pending += $e['hours'];
					continue;
				}
				$hours += $e['hours'];
				if ($e['location'] === 'site') {
					$site += $e['hours'];
				}
				if ($withLabor) {
					$r = $this->rateOn($e['person'], $e['date']);
					if (!$r['hasPay']) {
						$missingPay[$e['person']] = true;
					}
					$labor += $e['hours'] * $r['jobCost'];
				}
			}
			$materials = 0.0;
			$inter = 0.0;
			foreach ($receipts as $r) {
				if ($r['job'] !== $id) {
					continue;
				}
				$materials += $r['amount'];
				if (self::isIntercompany($r['vendor'], $cid, $cnames)) {
					$inter += $r['amount'];
				}
			}
			$committed = 0.0;
			$openPos = 0;
			foreach ($this->pos->findWhere(['job_id' => $id, 'status' => 'open']) as $po) {
				$row = $this->purchasing->poRow($po, true);
				$committed += max(0.0, (float)$row['total'] - (float)$row['invoiced']);
				$openPos++;
			}
			$est = json_decode((string)$j->getEstimateTotals(), true) ?: [];
			$in = [
				'sold' => $j->getSoldValue() === null ? null : (float)$j->getSoldValue(),
				'budgetHours' => $j->getBudgetHours() === null ? null : (float)$j->getBudgetHours(),
				'targetMargin' => $j->getTargetMargin() === null ? null : (float)$j->getTargetMargin(),
				'hours' => $hours,
				'labor' => $withLabor ? $labor : 0.0,
				'ot' => $withLabor ? (float)($ot['byJob'][$id]['cost'] ?? 0.0) : 0.0,
				'materials' => $materials,
				'committed' => $committed,
			];
			$p = self::profit($in);
			$row = [
				'jobId' => $id, 'number' => $j->getNumber(), 'company' => ($companies[$cid] ?? null)?->getCode(), 'companyId' => $cid, 'label' => $this->jobLabel($j),
				'customer' => $j->getCustomer(), 'description' => $j->getDescription(), 'jobCode' => $j->getJobCode(), 'status' => $j->getStatus(),
				'closed' => $pk['closed'], 'closedGuess' => $pk['guess'],
				'sold' => $in['sold'], 'budgetHours' => $in['budgetHours'], 'targetMargin' => $in['targetMargin'],
				'soldTyped' => trim((string)$j->getBudgetNote()) !== '' ? $j->getBudgetNote() : null,
				'hours' => round($hours, 2), 'pendingHours' => round($pending, 2), 'siteHours' => round($site, 2), 'hoursOver' => $p['hoursOver'],
				'otHours' => round((float)($ot['byJob'][$id]['hours'] ?? 0.0), 2),
				'materials' => round($materials, 2), 'intercompany' => round($inter, 2), 'committed' => round($committed, 2), 'openPos' => $openPos,
				'estMaterials' => isset($est['est_material']) || isset($est['est_outside']) ? round(((float)($est['est_material'] ?? 0) + (float)($est['est_outside'] ?? 0)) * max(1.0, (float)($est['est_units'] ?? 1)), 2) : null, // per unit in the estimate
			];
			if ($withLabor) {
				$row += ['labor' => round($labor, 2), 'otCost' => round($in['ot'], 2), 'cost' => $p['cost'], 'contribution' => $p['contribution'],
					'margin' => $p['margin'], 'marginVsTarget' => $p['marginVsTarget'], 'perHour' => $p['perHour'], 'contributionAfterCommitted' => $p['contributionAfterCommitted']];
			}
			$rows[] = $row;
		}
		usort($rows, fn ($a, $b) => [$a['company'], (string)$a['number']] <=> [$b['company'], (string)$b['number']]);
		if ($missingPay !== []) {
			$names = array_map(fn ($pid) => ($this->personMap()[$pid] ?? null)?->getDisplayName() ?? '?', array_keys($missingPay));
			$notes[] = 'No pay rate on some days for ' . implode(', ', $names) . ': those hours are costed at $0 (Pay rates tab).';
		}
		if (array_filter($rows, fn ($r) => $r['sold'] === null) !== []) {
			$notes[] = 'Jobs with no sold value show cost but no profit: type it on the job (Jobs tab › the job › Sold value and budget).';
		}
		$weeksForJobs = $ot['weeks'];
		if (array_filter($weeksForJobs, fn ($w) => !$w['set']) !== []) {
			$notes[] = 'Some overtime weeks aren’t assigned yet: their premium is spread over the week’s jobs until you pick a job.';
		}
		return [
			'rows' => $rows,
			'totals' => $this->profitTotals($rows, $withLabor),
			'overtime' => !$withLabor ? [] : $this->otRows(array_values(array_filter($weeksForJobs, fn ($w) => array_intersect_key($w['jobs'], $picked) !== [])), $withLabor),
			'notes' => $notes,
			'withLabor' => $withLabor,
		];
	}

	/** Totals per company and all combined (intercompany receipts left out of the combined line). @return list<array<string, mixed>> */
	private function profitTotals(array $rows, bool $withLabor): array {
		$sum = function (array $rs, string $label, bool $combined) use ($withLabor): array {
			$t = ['label' => $label, 'jobs' => count($rs)];
			foreach (['sold', 'budgetHours', 'hours', 'pendingHours', 'otHours', 'materials', 'committed', 'intercompany'] as $k) {
				$t[$k] = round(array_sum(array_map(fn ($r) => (float)($r[$k] ?? 0), $rs)), 2);
			}
			if ($combined) {
				$t['materials'] = round($t['materials'] - $t['intercompany'], 2);
			}
			if ($withLabor) {
				$t['labor'] = round(array_sum(array_column($rs, 'labor')), 2);
				$t['otCost'] = round(array_sum(array_column($rs, 'otCost')), 2);
				// Profit only over jobs that have a sold value.
				$sold = array_filter($rs, fn ($r) => $r['sold'] !== null);
				$soldSum = array_sum(array_column($sold, 'sold'));
				$contribution = array_sum(array_column($sold, 'contribution')) + ($combined ? array_sum(array_column($sold, 'intercompany')) : 0);
				$t['contribution'] = $sold === [] ? null : round($contribution, 2);
				$t['margin'] = $soldSum > 0 ? round($contribution / $soldSum, 4) : null;
				$hrs = array_sum(array_column($sold, 'hours'));
				$t['perHour'] = $hrs > 0 && $sold !== [] ? round($contribution / $hrs, 2) : null;
				$t['cost'] = round($t['materials'] + $t['labor'] + $t['otCost'], 2);
			}
			return $t;
		};
		$out = [];
		$byCo = [];
		foreach ($rows as $r) {
			$byCo[$r['company']][] = $r;
		}
		foreach ($byCo as $code => $rs) {
			$out[] = $sum($rs, (string)$code, false);
		}
		if (count($byCo) > 1) {
			$out[] = $sum($rows, $this->combinedName(), true);
		}
		return $out;
	}

	// ---- 2. labor cost by job and person; utilization ------------------------------------------

	/** @return array<string, mixed> */
	public function laborByJob(?int $companyId, string $from, string $to): array {
		$jobs = $this->jobMap();
		$people = $this->personMap();
		$companies = $this->companyMap();
		$entries = array_values(array_filter($this->entries($from, $to), function ($e) use ($jobs, $companyId) {
			$j = $jobs[$e['job']] ?? null;
			return $j !== null && !$this->isTimeOff($j) && ($companyId === null || (int)$j->getCompanyId() === $companyId);
		}));
		$ot = $this->overtime(array_values(array_filter($entries, fn ($e) => $e['status'] === 'approved')), true);
		$rows = [];
		$missing = [];
		foreach ($entries as $e) {
			$k = $e['job'] . '|' . $e['person'];
			$rows[$k] ??= ['jobId' => $e['job'], 'personId' => $e['person'], 'hours' => 0.0, 'pendingHours' => 0.0, 'labor' => 0.0];
			if ($e['status'] !== 'approved') {
				$rows[$k]['pendingHours'] += $e['hours'];
				continue;
			}
			$r = $this->rateOn($e['person'], $e['date']);
			if (!$r['hasPay']) {
				$missing[$e['person']] = true;
			}
			$rows[$k]['hours'] += $e['hours'];
			$rows[$k]['labor'] += $e['hours'] * $r['jobCost'];
		}
		// Overtime charged to a job in a week partly outside the range still belongs to the range's entries' weeks.
		foreach ($ot['byJobPerson'] as $k => $o) {
			if (isset($rows[$k])) {
				$rows[$k]['otHours'] = $o['hours'];
				$rows[$k]['otCost'] = $o['cost'];
			}
		}
		$out = [];
		foreach ($rows as $r) {
			$j = $jobs[$r['jobId']];
			$out[] = [
				'jobId' => $r['jobId'], 'number' => $j->getNumber(), 'label' => $this->jobLabel($j), 'kind' => $j->getKind(), 'company' => ($companies[(int)$j->getCompanyId()] ?? null)?->getCode(),
				'personId' => $r['personId'], 'person' => ($people[$r['personId']] ?? null)?->getDisplayName() ?? '?',
				'hours' => round($r['hours'], 2), 'pendingHours' => round($r['pendingHours'], 2),
				'costPerHour' => $r['hours'] > 0 ? round($r['labor'] / $r['hours'], 2) : null, 'labor' => round($r['labor'], 2),
				'otHours' => round((float)($r['otHours'] ?? 0), 2), 'otCost' => round((float)($r['otCost'] ?? 0), 2),
				'total' => round($r['labor'] + (float)($r['otCost'] ?? 0), 2),
			];
		}
		usort($out, fn ($a, $b) => [$a['company'], (string)$a['number'], $a['person']] <=> [$b['company'], (string)$b['number'], $b['person']]);
		$notes = [];
		if ($missing !== []) {
			$notes[] = 'No pay rate on some days for ' . implode(', ', array_map(fn ($pid) => ($people[$pid] ?? null)?->getDisplayName() ?? '?', array_keys($missing))) . ': those hours are costed at $0.';
		}
		$shown = [];
		foreach ($out as $r) {
			$shown[$r['jobId'] . '|' . $r['personId']] = true;
		}
		$weeks = array_values(array_filter($ot['weeks'], function ($w) use ($shown) {
			foreach (array_keys($w['jobs']) as $j) {
				if (isset($shown[$j . '|' . $w['person']])) {
					return true;
				}
			}
			return false;
		}));
		return ['rows' => $out, 'overtime' => $this->otRows($weeks, true), 'notes' => $notes];
	}

	/**
	 * Hours per person: on jobs, standing jobs, quoting, other overhead codes, PTO, holiday, unpaid.
	 * Utilization = job and standing-job hours ÷ (those + overhead). Hours only, no pay.
	 *
	 * @return array<string, mixed>
	 */
	public function utilization(?int $companyId, string $from, string $to): array {
		$jobs = $this->jobMap();
		$people = $this->personMap();
		$companies = $this->companyMap();
		$quoting = [];
		foreach ($companies as $c) {
			$q = $this->entryService->quotingJob($c);
			if ($q !== null) {
				$quoting[(int)$q->getId()] = true;
			}
		}
		$rows = [];
		$codes = [];
		foreach ($this->entries($from, $to) as $e) {
			$p = $people[$e['person']] ?? null;
			$j = $jobs[$e['job']] ?? null;
			if ($p === null || $j === null || ($companyId !== null && (int)$p->getCompanyId() !== $companyId)) {
				continue;
			}
			$pid = $e['person'];
			$rows[$pid] ??= ['personId' => $pid, 'person' => $p->getDisplayName(), 'company' => ($companies[(int)$p->getCompanyId()] ?? null)?->getCode(),
				'job' => 0.0, 'standing' => 0.0, 'quoting' => 0.0, 'overhead' => 0.0, 'pto' => 0.0, 'holiday' => 0.0, 'unpaid' => 0.0, 'codes' => [], 'pending' => 0.0];
			if ($e['status'] !== 'approved') {
				$rows[$pid]['pending'] += $e['hours'];
			}
			$num = mb_strtoupper((string)$j->getNumber());
			if ($this->isTimeOff($j)) {
				$rows[$pid][$num === 'HOL' ? 'holiday' : ($num === 'UNP' ? 'unpaid' : 'pto')] += $e['hours'];
			} elseif ($j->getKind() === 'overhead') {
				$bucket = isset($quoting[(int)$j->getId()]) ? 'quoting' : 'overhead';
				$rows[$pid][$bucket] += $e['hours'];
				$label = $this->jobLabel($j);
				$rows[$pid]['codes'][$label] = ($rows[$pid]['codes'][$label] ?? 0.0) + $e['hours'];
				$codes[$label] = true;
			} elseif ($j->getKind() === 'standing') {
				$rows[$pid]['standing'] += $e['hours'];
			} else {
				$rows[$pid]['job'] += $e['hours'];
			}
		}
		$finish = function (array $r): array {
			$jobHours = $r['job'] + $r['standing'];
			$worked = $jobHours + $r['quoting'] + $r['overhead'];
			foreach (['job', 'standing', 'quoting', 'overhead', 'pto', 'holiday', 'unpaid', 'pending'] as $k) {
				$r[$k] = round($r[$k], 2);
			}
			$r['codes'] = array_map(fn ($h) => round($h, 2), $r['codes']);
			$r['worked'] = round($worked, 2);
			$r['utilization'] = $worked > 0 ? round($jobHours / $worked, 4) : null;
			return $r;
		};
		$out = array_map($finish, array_values($rows));
		usort($out, fn ($a, $b) => [$a['company'], $a['person']] <=> [$b['company'], $b['person']]);
		$totals = [];
		$byCo = [];
		foreach ($out as $r) {
			$byCo[$r['company']][] = $r;
		}
		$add = function (array $rs, string $label) use ($finish): array {
			$t = ['personId' => null, 'person' => $label, 'company' => $label, 'job' => 0.0, 'standing' => 0.0, 'quoting' => 0.0, 'overhead' => 0.0, 'pto' => 0.0, 'holiday' => 0.0, 'unpaid' => 0.0, 'pending' => 0.0, 'codes' => []];
			foreach ($rs as $r) {
				foreach (['job', 'standing', 'quoting', 'overhead', 'pto', 'holiday', 'unpaid', 'pending'] as $k) {
					$t[$k] += $r[$k];
				}
				foreach ($r['codes'] as $c => $h) {
					$t['codes'][$c] = ($t['codes'][$c] ?? 0.0) + $h;
				}
			}
			return $finish($t);
		};
		foreach ($byCo as $code => $rs) {
			$totals[] = $add($rs, (string)$code);
		}
		if (count($byCo) > 1) {
			$totals[] = $add($out, $this->combinedName());
		}
		$codes = array_keys($codes);
		sort($codes);
		return ['rows' => $out, 'totals' => $totals, 'codes' => $codes,
			'notes' => ['Utilization = hours on jobs and standing jobs ÷ (those + overhead, quoting included). PTO, holiday and LWOP are listed apart. Approved and not-yet-approved hours are both counted here.']];
	}

	// ---- 3. workers' comp --------------------------------------------------------------------

	/**
	 * Wages and hours per comp class, shop vs site, by state, for the employer company. Straight-time
	 * wages; the overtime premium is shown apart and not included. PTO and holiday pay go to the
	 * class where the person worked more hours in the range. Salaried pay for the range (salary ×
	 * days ÷ days in the year) is split by their hours. Approved hours only.
	 *
	 * @return array<string, mixed>
	 */
	public function workersComp(?int $companyId, string $from, string $to): array {
		$jobs = $this->jobMap();
		$people = $this->personMap();
		$companies = $this->companyMap();
		$notes = [];
		$byPerson = [];
		foreach ($this->entries($from, $to) as $e) {
			$p = $people[$e['person']] ?? null;
			if ($p === null || $e['status'] !== 'approved' || ($companyId !== null && (int)$p->getCompanyId() !== $companyId)) {
				continue;
			}
			$byPerson[$e['person']][] = $e;
		}
		$groups = [];
		$detail = [];
		$noClass = [];
		$noPay = [];
		$otTotal = [];
		$add = function (int $cid, string $state, ?string $class, string $where, float $hours, float $wages, string $date, int $pid) use (&$groups, &$detail, $people): void {
			$rate = null;
			$desc = '';
			if ($class !== null) {
				$c = $this->labor->classesOn($cid, $date)[$class] ?? null;
				if ($c !== null) {
					$rate = (float)$c->getRate();
					$desc = (string)$c->getDescription();
				}
			}
			$k = "$cid|$state|" . ($class ?? '') . "|$where|" . ($rate ?? '');
			$groups[$k] ??= ['companyId' => $cid, 'state' => $state, 'class' => $class, 'description' => $desc, 'where' => $where, 'rate' => $rate, 'hours' => 0.0, 'wages' => 0.0];
			$groups[$k]['hours'] += $hours;
			$groups[$k]['wages'] += $wages;
			$dk = "$pid|$k";
			$detail[$dk] ??= ['person' => ($people[$pid] ?? null)?->getDisplayName() ?? '?', 'companyId' => $cid, 'state' => $state, 'class' => $class, 'where' => $where, 'hours' => 0.0, 'wages' => 0.0];
			$detail[$dk]['hours'] += $hours;
			$detail[$dk]['wages'] += $wages;
		};
		$days = (int)(new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->days + 1;
		foreach ($byPerson as $pid => $list) {
			$p = $people[$pid];
			$cid = (int)$p->getCompanyId();
			$shopState = (string)(($companies[$cid] ?? null)?->getShopState() ?? '');
			$worked = [];
			$timeoff = [];
			foreach ($list as $e) {
				if ($this->isTimeOff($jobs[$e['job']] ?? null)) {
					$timeoff[] = $e;
				} else {
					$worked[] = $e;
				}
			}
			// Class with more hours (for PTO and holiday pay).
			$byClass = [];
			foreach ($worked as $e) {
				$cl = self::compClass($p->getCompShop(), $p->getCompField(), $e['location']);
				$byClass[$cl ?? ''] = ($byClass[$cl ?? ''] ?? 0.0) + $e['hours'];
			}
			arsort($byClass);
			$first = $byClass === [] ? null : (string)array_key_first($byClass);
			$mainClass = $first === null || $first === '' ? self::compClass($p->getCompShop(), $p->getCompField(), 'shop') : $first;
			if (self::compClass($p->getCompShop(), $p->getCompField(), 'shop') === null) {
				$noClass[$pid] = true;
			}
			$salaryRate = $this->rateOn($pid, $to);
			if ($salaryRate['hasPay'] && $salaryRate['salary']) {
				$year = (int)(new \DateTimeImmutable($to))->format('L') ? 366 : 365;
				$pay = $salaryRate['salaryYear'] * $days / $year;
				$sum = array_sum(array_column($worked, 'hours'));
				foreach ($worked as $e) {
					$add($cid, $e['state'] ?: $shopState, self::compClass($p->getCompShop(), $p->getCompField(), $e['location']), $e['location'], $e['hours'], $pay * $e['hours'] / $sum, $e['date'], $pid);
				}
				if ($worked === []) {
					$add($cid, $shopState, $mainClass, 'shop', 0.0, $pay, $to, $pid);
				}
				continue;
			}
			foreach ($worked as $e) {
				$r = $this->rateOn($pid, $e['date']);
				if (!$r['hasPay']) {
					$noPay[$pid] = true;
				}
				$add($cid, $e['state'] ?: $shopState, self::compClass($p->getCompShop(), $p->getCompField(), $e['location']), $e['location'], $e['hours'], $e['hours'] * $r['pay'], $e['date'], $pid);
			}
			foreach ($timeoff as $e) {
				$num = mb_strtoupper((string)$jobs[$e['job']]->getNumber());
				if ($num === 'UNP') {
					continue;
				}
				$r = $this->rateOn($pid, $e['date']);
				$add($cid, $shopState, $mainClass, 'pto', $e['hours'], $e['hours'] * $r['pay'], $e['date'], $pid);
			}
		}
		// Overtime premium, shown apart.
		$allWorked = [];
		foreach ($byPerson as $list) {
			foreach ($list as $e) {
				if (!$this->isTimeOff($jobs[$e['job']] ?? null)) {
					$allWorked[] = $e;
				}
			}
		}
		$ot = $this->overtime($allWorked, true);
		foreach ($ot['weeks'] as $w) {
			if (!isset($byPerson[$w['person']]) || $w['week'] < self::monday($from) || $w['week'] > $to) {
				continue;
			}
			$r = $this->rateOn($w['person'], $w['lastDate']);
			$otTotal[$w['person']] = ($otTotal[$w['person']] ?? 0.0) + $w['otHours'] * 0.5 * $r['pay'];
		}
		$rows = array_map(function ($g) use ($companies) {
			return $g + ['company' => ($companies[$g['companyId']] ?? null)?->getCode(), 'hours' => round($g['hours'], 2), 'wages' => round($g['wages'], 2),
				'premium' => $g['rate'] === null ? null : round($g['wages'] / 100 * $g['rate'], 2)];
		}, array_values($groups));
		foreach ($rows as &$r) {
			$r['hours'] = round($r['hours'], 2);
			$r['wages'] = round($r['wages'], 2);
		}
		unset($r);
		usort($rows, fn ($a, $b) => [$a['company'], $a['state'], (string)$a['class'], $a['where']] <=> [$b['company'], $b['state'], (string)$b['class'], $b['where']]);
		// Per class (all states and places) for the policy audit.
		$byClassTotals = [];
		foreach ($rows as $r) {
			$k = $r['company'] . '|' . ($r['class'] ?? '');
			$byClassTotals[$k] ??= ['company' => $r['company'], 'class' => $r['class'], 'description' => $r['description'], 'hours' => 0.0, 'wages' => 0.0, 'premium' => 0.0, 'unrated' => false];
			$byClassTotals[$k]['hours'] += $r['hours'];
			$byClassTotals[$k]['wages'] += $r['wages'];
			$byClassTotals[$k]['premium'] += (float)$r['premium'];
			$byClassTotals[$k]['unrated'] = $byClassTotals[$k]['unrated'] || $r['premium'] === null;
		}
		$byClassTotals = array_map(fn ($t) => array_merge($t, ['hours' => round($t['hours'], 2), 'wages' => round($t['wages'], 2), 'premium' => round($t['premium'], 2)]), array_values($byClassTotals));
		if ($noClass !== []) {
			$notes[] = 'No comp class for ' . implode(', ', array_map(fn ($pid) => $people[$pid]->getDisplayName(), array_keys($noClass))) . ' (Labor cost › Workers): their wages are listed without a class.';
		}
		if ($noPay !== []) {
			$notes[] = 'No pay rate on some days for ' . implode(', ', array_map(fn ($pid) => $people[$pid]->getDisplayName(), array_keys($noPay))) . ': those hours have $0 wages.';
		}
		if (array_filter($rows, fn ($r) => $r['class'] !== null && $r['rate'] === null) !== []) {
			$notes[] = 'Some classes have no rate on those dates (Labor cost › Workers’ comp): no premium worked out for them.';
		}
		$notes[] = 'Wages are straight time; the overtime premium is listed apart and not included, as comp audits usually leave it out. PTO and holiday pay go to the class where the person worked more hours. LWOP isn’t wages.';
		$otRows = [];
		foreach ($otTotal as $pid => $v) {
			$otRows[] = ['person' => $people[$pid]->getDisplayName(), 'premium' => round($v, 2)];
		}
		$details = array_map(fn ($d) => array_merge($d, ['company' => ($companies[$d['companyId']] ?? null)?->getCode(), 'hours' => round($d['hours'], 2), 'wages' => round($d['wages'], 2)]), array_values($detail));
		usort($details, fn ($a, $b) => [$a['person'], $a['state'], (string)$a['class']] <=> [$b['person'], $b['state'], (string)$b['class']]);
		return ['rows' => $rows, 'byClass' => $byClassTotals, 'detail' => $details, 'otPremium' => $otRows, 'notes' => $notes];
	}

	/** Quarters of the year and each company's policy years (from its comp rate dates). @return array<string, mixed> */
	public function compPeriods(?int $companyId, int $year): array {
		$starts = [];
		$qb = $this->db->getQueryBuilder();
		$qb->selectDistinct('effective_from')->from('cl_comp_classes');
		if ($companyId !== null) {
			$qb->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)));
		}
		$r = $qb->executeQuery();
		while ($v = $r->fetchOne()) {
			$starts[] = (string)$v;
		}
		$r->closeCursor();
		return ['periods' => self::periods($year, $starts, $this->time->getDateTime()->format('Y-m-d'))];
	}

	// ---- 4. open POs and spend by supplier -----------------------------------------------------

	/** @return array<string, mixed> */
	public function purchasing(?int $companyId, string $from, string $to): array {
		$companies = $this->companyMap();
		$open = [];
		foreach ($this->pos->findWhere(['status' => 'open'], 'po_date') as $po) {
			if ($companyId !== null && (int)$po->getCompanyId() !== $companyId) {
				continue;
			}
			$r = $this->purchasing->poRow($po, true);
			$ordered = array_sum(array_map(fn ($l) => (float)$l['qty'], $r['lines']));
			$got = array_sum(array_map(fn ($l) => min((float)$l['qty'], (float)$l['received']), $r['lines']));
			$open[] = ['id' => $r['id'], 'number' => $r['number'], 'company' => ($companies[(int)$r['companyId']] ?? null)?->getCode(), 'jobId' => $r['jobId'], 'job' => $r['jobLabel'], 'supplier' => $r['supplierName'],
				'poDate' => $r['poDate'], 'needBy' => $r['needBy'], 'total' => $r['total'], 'priceMissing' => $r['priceMissing'], 'invoiced' => $r['invoiced'],
				'balance' => round(max(0.0, $r['total'] - $r['invoiced']), 2), 'received' => $ordered > 0 ? round($got / $ordered, 4) : null, 'allReceived' => $r['allReceived'], 'flag' => $r['flag'] ?? null];
		}
		$suppliers = [];
		$listed = $this->suppliers->findWhere([], 'name');
		foreach ($listed as $s) {
			$suppliers[(int)$s->getId()] = (string)$s->getName();
		}
		$poSupplier = [];
		$cnames = $this->companyNames();
		$spend = [];
		foreach ($this->receipts($from, $to) as $rc) {
			if ($companyId !== null && $rc['company'] !== $companyId) {
				continue;
			}
			$name = null;
			$how = 'name';
			if ($rc['po'] !== null) {
				$poSupplier[$rc['po']] ??= (function () use ($rc) {
					$po = $this->pos->getById($rc['po']);
					$s = $po === null ? null : $this->suppliers->getById((int)$po->getSupplierId());
					return $s?->getName();
				})();
				$name = $poSupplier[$rc['po']];
				$how = 'po';
			}
			if ($name === null) {
				// 0.8.11: the supplier it's tied to, else the one the typed name means
				$name = $suppliers[$rc['supplier']] ?? SupplierNames::match($rc['vendor'], $listed)?->getName();
				$how = $name === null ? 'typed' : 'name';
			}
			$name ??= $rc['vendor'] !== '' ? $rc['vendor'] : '(no vendor typed)';
			$k = mb_strtolower($name);
			$code = (string)(($companies[$rc['company']] ?? null)?->getCode() ?? '?');
			$spend[$k] ??= ['supplier' => $name, 'onList' => $how !== 'typed', 'count' => 0, 'total' => 0.0, 'onPos' => 0.0, 'byCompany' => [], 'intercompany' => false];
			$spend[$k]['count']++;
			$spend[$k]['total'] += $rc['amount'];
			if ($rc['po'] !== null) {
				$spend[$k]['onPos'] += $rc['amount'];
			}
			$spend[$k]['byCompany'][$code] = ($spend[$k]['byCompany'][$code] ?? 0.0) + $rc['amount'];
			if (self::isIntercompany($name, $rc['company'], $cnames)) {
				$spend[$k]['intercompany'] = true;
			}
		}
		$spend = array_map(fn ($s) => array_merge($s, ['total' => round($s['total'], 2), 'onPos' => round($s['onPos'], 2), 'byCompany' => array_map(fn ($v) => round($v, 2), $s['byCompany'])]), array_values($spend));
		usort($spend, fn ($a, $b) => $b['total'] <=> $a['total']);
		// A column per company that has spend in the range (or the company asked for).
		$seen = [];
		foreach ($spend as $s) {
			foreach (array_keys($s['byCompany']) as $c) {
				$seen[(string)$c] = true;
			}
		}
		$codes = $companyId === null
			? array_values(array_filter(array_map(fn ($c) => (string)$c->getCode(), $companies), fn ($c) => isset($seen[$c])))
			: [(string)($companies[$companyId] ?? null)?->getCode()];
		$notes = ['Spend = receipts and supplier invoices dated in the range. Invoices linked to a PO count under the PO’s supplier; other receipts under the supplier whose name matches what was typed, or under the typed name.'];
		if (array_filter($spend, fn ($s) => $s['intercompany']) !== []) {
			$notes[] = 'Purchases from another of the companies are marked; they’re a cost to one company and income to the other, so they’re left out of the combined total.';
		}
		return [
			'open' => $open,
			'openTotal' => round(array_sum(array_column($open, 'balance')), 2),
			'spend' => $spend,
			'spendTotal' => round(array_sum(array_map(fn ($s) => $s['intercompany'] && $companyId === null ? 0.0 : $s['total'], $spend)), 2),
			'codes' => $codes,
			'notes' => $notes,
		];
	}

	// ---- sold value, hour budget and target margin typed on a job ----------------------------

	/**
	 * Type or change a job's sold value, hour budget and target margin (jobs without an estimate,
	 * change orders). The estimate's own figures stay in its saved totals; every change is logged.
	 *
	 * @param array<string, mixed> $d soldValue, budgetHours, targetMargin (percent), note
	 * @return array{job: ?array<string, mixed>, errors: list<string>}
	 */
	public function saveBudget(int $jobId, array $d, string $uid): array {
		$j = $this->jobs->getById($jobId);
		if ($j === null || !in_array($j->getKind(), ['job', 'standing'], true)) {
			return ['job' => null, 'errors' => ['Unknown job.']];
		}
		$num = function ($v, float $max, string $what) use (&$errors): ?float {
			if ($v === null || trim((string)$v) === '') {
				return null;
			}
			$s = str_replace([',', '$', '%', ' '], '', (string)$v);
			if (!is_numeric($s) || (float)$s < 0 || (float)$s > $max) {
				$errors[] = "$what: a number from 0 to " . number_format($max) . '.';
				return null;
			}
			return round((float)$s, 2);
		};
		$errors = [];
		$sold = $num($d['soldValue'] ?? null, 100000000, 'Sold value');
		$budget = $num($d['budgetHours'] ?? null, 1000000, 'Hour budget');
		$margin = $num($d['targetMargin'] ?? null, 99, 'Target margin (%)');
		$note = EntryRules::cleanText(isset($d['note']) ? (string)$d['note'] : null, 500);
		if ($errors !== []) {
			return ['job' => null, 'errors' => $errors];
		}
		$before = ['soldValue' => $j->getSoldValue(), 'budgetHours' => $j->getBudgetHours(), 'targetMargin' => $j->getTargetMargin(), 'note' => $j->getBudgetNote()];
		$j->setSoldValue($sold);
		$j->setBudgetHours($budget);
		$j->setTargetMargin($margin === null ? null : round($margin / 100, 4));
		$j->setBudgetNote($note === '' ? null : $note);
		$j = $this->jobs->update($j);
		$this->log('job_budget', $jobId, 'update', $uid, ['before' => $before, 'after' => ['soldValue' => $sold, 'budgetHours' => $budget, 'targetMargin' => $j->getTargetMargin(), 'note' => $j->getBudgetNote()]]);
		unset($this->memo['jobs']);
		return ['job' => $j->jsonSerialize(), 'errors' => []];
	}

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
}
