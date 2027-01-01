<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Service;

use OCA\CrewLedger\Db\Job;
use OCA\CrewLedger\Db\JobMapper;
use OCA\CrewLedger\Migration\Version000600Date20261213180000;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;

/**
 * The rest of spec 08's reports (0.6.0): quote win rate, quote pipeline, overtime, withholding /
 * locality, cross-company (with a monthly intercompany bill at cost) and PTO. Company month and the
 * sales rep's commission wait for QuickBooks Online (07); prevailing-wage forms come with certified
 * payroll (05).
 */
class MoreReports {
	/** Pipeline age groups, in days since the quote date. */
	public const AGES = [[0, 30, '0–30 days'], [31, 60, '31–60 days'], [61, 90, '61–90 days'], [91, PHP_INT_MAX, 'Over 90 days']];
	/** Stop reading estimates after this many seconds on one report (the rest are read next time). */
	private const READ_SECONDS = 20;

	public function __construct(
		private ReportService $r,
		private JobMapper $jobs,
		private WonService $won,
		private PtoService $pto,
		private IDBConnection $db,
		private ITimeFactory $time,
	) {
	}

	private function today(): string {
		return $this->time->getDateTime()->format('Y-m-d');
	}

	// ---- quotes ------------------------------------------------------------------------------

	/**
	 * When a quote was made: the date typed on it, else a date in an old-style number (991204-01-XF),
	 * else the day it was added to CrewLedger.
	 */
	public static function quoteDate(?string $typed, string $number, ?int $createdAt): ?string {
		if ($typed !== null && $typed !== '') {
			return $typed;
		}
		$d = Version000600Date20261213180000::dateFromNumber($number);
		if ($d !== null) {
			return $d;
		}
		return $createdAt ? (new \DateTimeImmutable('@' . $createdAt))->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('Y-m-d') : null;
	}

	/**
	 * A quote's dollar value and where it came from. Won: the job's sold value; else the value typed
	 * on the quote; else what its estimate says (est_sell_total).
	 *
	 * @return array{0: ?float, 1: string} value, source (job | typed | estimate | none)
	 */
	public static function quoteValue(?string $typed, ?float $estimate, ?float $wonSold): array {
		if ($wonSold !== null && $wonSold > 0) {
			return [round($wonSold, 2), 'job'];
		}
		if ($typed !== null && $typed !== '' && is_numeric($typed) && (float)$typed > 0) {
			return [round((float)$typed, 2), 'typed'];
		}
		if ($estimate !== null && $estimate > 0) {
			return [round($estimate, 2), 'estimate'];
		}
		return [null, 'none'];
	}

	/**
	 * Win rate for a group of quotes. Won ÷ (won + lost); open quotes are listed but don't count.
	 *
	 * @param list<array{status: string, value: ?float}> $rows
	 * @return array<string, mixed>
	 */
	public static function winGroup(array $rows): array {
		$g = ['quotes' => 0, 'won' => 0, 'lost' => 0, 'open' => 0, 'wonValue' => 0.0, 'lostValue' => 0.0, 'openValue' => 0.0, 'noValue' => 0];
		foreach ($rows as $q) {
			$st = in_array($q['status'], ['won', 'lost'], true) ? $q['status'] : 'open';
			$g['quotes']++;
			$g[$st]++;
			if ($q['value'] === null) {
				$g['noValue']++;
			} else {
				$g[$st . 'Value'] += $q['value'];
			}
		}
		$decided = $g['won'] + $g['lost'];
		$decidedValue = $g['wonValue'] + $g['lostValue'];
		$g['winRate'] = $decided > 0 ? round($g['won'] / $decided, 4) : null;
		$g['winRateValue'] = $decidedValue > 0 ? round($g['wonValue'] / $decidedValue, 4) : null;
		foreach (['wonValue', 'lostValue', 'openValue'] as $k) {
			$g[$k] = round($g[$k], 2);
		}
		return $g;
	}

	/** Pipeline age group for a quote this many days old. */
	public static function ageGroup(int $days): string {
		foreach (self::AGES as [$lo, $hi, $label]) {
			if ($days >= $lo && $days <= $hi) {
				return $label;
			}
		}
		return self::AGES[0][2];
	}

	/**
	 * Quotes as report rows (company filter), after reading changed estimates.
	 *
	 * @return array{rows: list<array<string, mixed>>, notes: list<string>}
	 */
	private function quoteRows(?int $companyId, string $uid, ?callable $keep = null): array {
		$jobs = $this->r->jobMap();
		$people = $this->r->personMap();
		$cos = $this->r->companyMap();
		$quotes = array_values(array_filter($jobs, fn (Job $j) => $j->getKind() === 'quote' && ($companyId === null || (int)$j->getCompanyId() === $companyId)));
		$rows = [];
		foreach ($quotes as $q) {
			$date = self::quoteDate($q->getQuoteDate(), (string)$q->getNumber(), $q->getCreatedAt());
			$row = ['id' => (int)$q->getId(), 'q' => $q, 'date' => $date, 'status' => (string)$q->getStatus()];
			if ($keep === null || $keep($row)) {
				$rows[] = $row;
			}
		}
		// Read estimates that changed (open and lost quotes; won ones use the job's sold value).
		$notes = [];
		$start = microtime(true);
		$left = 0;
		foreach ($rows as $row) {
			$q = $row['q'];
			if ($row['status'] === 'won' || ($q->getQuoteValue() ?? '') !== '') {
				continue;
			}
			if (microtime(true) - $start > self::READ_SECONDS) {
				$left++;
				continue;
			}
			$this->won->refreshQuoteValue($q, $uid);
		}
		if ($left > 0) {
			$notes[] = "$left estimates weren’t read this time (it was taking long); run the report again to read the rest.";
		}
		$out = [];
		foreach ($rows as $row) {
			/** @var Job $q */
			$q = $row['q'];
			$job = $q->getWonJobId() ? ($jobs[(int)$q->getWonJobId()] ?? null) : null;
			[$value, $source] = self::quoteValue($q->getQuoteValue(), $q->getQuoteEstValue(), $row['status'] === 'won' ? $job?->getSoldValue() : null);
			$est = $q->getEstimatorId() ? ($people[(int)$q->getEstimatorId()] ?? null) : null;
			$out[] = [
				'id' => $row['id'], 'company' => ($cos[(int)$q->getCompanyId()] ?? null)?->getCode() ?? '', 'companyId' => (int)$q->getCompanyId(),
				'number' => (string)$q->getNumber(), 'date' => $row['date'], 'dateTyped' => ($q->getQuoteDate() ?? '') !== '',
				'customer' => (string)$q->getCustomer(), 'description' => (string)$q->getDescription(),
				'workType' => (string)($q->getWorkType() ?? ''), 'estimator' => $est?->getDisplayName() ?? '', 'status' => $row['status'] === 'won' || $row['status'] === 'lost' ? $row['status'] : 'open',
				'value' => $value, 'source' => $source, 'job' => $job?->getNumber(), 'jobId' => $job?->getId(),
				'due' => $q->getDueDate(), 'followup' => $q->getFollowupDate(),
			];
		}
		usort($out, fn ($a, $b) => [$a['date'] ?? '', $a['company'], $a['number']] <=> [$b['date'] ?? '', $b['company'], $b['number']]);
		return ['rows' => $out, 'notes' => $notes];
	}

	private const WORK = ['fab' => 'Fabrication', 'mach' => 'Machining', 'mix' => 'Fab and machining', 'field' => 'Field', '' => '(not set)'];

	/**
	 * Quote win rate for quotes dated in a range: by company, estimator, type of work, customer and
	 * month, by count and by dollars.
	 *
	 * @return array<string, mixed>
	 */
	public function quoteWinRate(?int $companyId, string $from, string $to, string $uid): array {
		$q = $this->quoteRows($companyId, $uid, fn ($row) => $row['date'] !== null && $row['date'] >= $from && $row['date'] <= $to);
		$rows = $q['rows'];
		$by = [];
		$keys = [
			'company' => fn ($x) => $x['company'],
			'estimator' => fn ($x) => $x['estimator'] !== '' ? $x['estimator'] : '(no estimator)',
			'workType' => fn ($x) => self::WORK[$x['workType']] ?? $x['workType'],
			'customer' => fn ($x) => $x['customer'] !== '' ? $x['customer'] : '(no customer)',
			'month' => fn ($x) => substr((string)$x['date'], 0, 7),
		];
		foreach ($keys as $k => $f) {
			$groups = [];
			foreach ($rows as $x) {
				$groups[$f($x)][] = $x;
			}
			$list = [];
			foreach ($groups as $label => $rs) {
				$list[] = ['label' => (string)$label] + self::winGroup($rs);
			}
			usort($list, $k === 'month' ? fn ($a, $b) => $a['label'] <=> $b['label'] : fn ($a, $b) => [$b['quotes'], $a['label']] <=> [$a['quotes'], $b['label']]);
			$by[$k] = $list;
		}
		$notes = array_merge($q['notes'], [
			'Win rate = won ÷ (won + lost); open quotes are counted apart. By dollars: won $ ÷ (won $ + lost $), using quotes that have a value.',
			'Value: a won quote uses its job’s sold value; otherwise the value typed on the quote, else the estimate’s total (est_sell_total). Quotes without any are counted under “no value”.',
			'Quote date: typed on the quote, else the date in an old-style quote number, else the Deck card’s or the day the quote was added to CrewLedger.',
		]);
		return ['rows' => $rows, 'by' => $by, 'total' => self::winGroup($rows), 'notes' => $notes];
	}

	/**
	 * Open quotes, any date: age, value, follow-up due. Totals by age group.
	 *
	 * @return array<string, mixed>
	 */
	public function quotePipeline(?int $companyId, string $uid): array {
		$today = $this->today();
		$q = $this->quoteRows($companyId, $uid, fn ($row) => !in_array($row['status'], ['won', 'lost'], true));
		$rows = [];
		$ages = [];
		foreach (self::AGES as [, , $label]) {
			$ages[$label] = ['label' => $label, 'quotes' => 0, 'value' => 0.0, 'noValue' => 0];
		}
		foreach ($q['rows'] as $x) {
			$days = $x['date'] !== null ? (int)(new \DateTimeImmutable($x['date']))->diff(new \DateTimeImmutable($today))->format('%r%a') : 0;
			$days = max(0, $days);
			$x['age'] = $days;
			$x['ageGroup'] = self::ageGroup($days);
			$x['followupDue'] = $x['followup'] !== null && $x['followup'] !== '' && $x['followup'] <= $today;
			$x['pastDue'] = $x['due'] !== null && $x['due'] !== '' && $x['due'] < $today;
			$rows[] = $x;
			$ages[$x['ageGroup']]['quotes']++;
			if ($x['value'] === null) {
				$ages[$x['ageGroup']]['noValue']++;
			} else {
				$ages[$x['ageGroup']]['value'] += $x['value'];
			}
		}
		usort($rows, fn ($a, $b) => [$b['age'], $a['number']] <=> [$a['age'], $b['number']]);
		$total = ['label' => 'All open quotes', 'quotes' => count($rows), 'value' => round(array_sum(array_map(fn ($x) => $x['value'] ?? 0.0, $rows)), 2),
			'noValue' => count(array_filter($rows, fn ($x) => $x['value'] === null)), 'followupDue' => count(array_filter($rows, fn ($x) => $x['followupDue']))];
		$ages = array_values(array_map(fn ($a) => ['value' => round($a['value'], 2)] + $a, $ages));
		return ['rows' => $rows, 'ages' => $ages, 'total' => $total, 'today' => $today, 'notes' => array_merge($q['notes'], [
			'Age = days since the quote date. Value: typed on the quote, else the estimate’s total (est_sell_total).',
			'Follow-up due: the follow-up date is today or past. Past due: the quote’s due date has passed and it’s still open.',
		])];
	}

	// ---- overtime ----------------------------------------------------------------------------

	/**
	 * Overtime by person and week, and by job: weeks starting in the range. Approved hours worked
	 * (PTO, holiday and unpaid left out) over 40 a Monday–Sunday week; hourly people (salaried
	 * left out). With costs: the premium (half the pay rate plus the employer's payroll taxes on it).
	 *
	 * @return array<string, mixed>
	 */
	public function overtime(?int $companyId, string $from, string $to, bool $withCost): array {
		$first = ReportService::monday($from);
		$last = (new \DateTimeImmutable(ReportService::monday($to)))->modify('+6 days')->format('Y-m-d');
		$jobs = $this->r->jobMap();
		$people = $this->r->personMap();
		$cos = $this->r->companyMap();
		$worked = [];
		$pending = [];
		$noRate = [];
		foreach ($this->r->entries($first, $last) as $e) {
			$p = $people[$e['person']] ?? null;
			if ($p === null || $this->r->isTimeOff($jobs[$e['job']] ?? null) || ($companyId !== null && (int)$p->getCompanyId() !== $companyId)) {
				continue;
			}
			$rate = $this->r->rateOn($e['person'], $e['date']);
			if ($rate['salary'] || (!$rate['hasPay'] && $p->getPayType() === 'salary')) {
				continue;
			}
			if ($e['status'] !== 'approved') {
				$k = $e['person'] . '|' . ReportService::monday($e['date']);
				$pending[$k] = ($pending[$k] ?? 0.0) + $e['hours'];
				continue;
			}
			if (!$rate['hasPay']) {
				$noRate[$e['person']] = $p->getDisplayName();
			}
			$worked[] = $e;
		}
		$weeks = ReportService::overtimeWeeks($worked, $this->r->otChoices());
		$rows = [];
		$byJob = [];
		foreach ($weeks as $w) {
			$p = $people[$w['person']];
			$rate = $this->r->rateOn($w['person'], $w['lastDate']);
			$perHour = $rate['hasPay'] ? 0.5 * $rate['pay'] * (1 + $rate['taxPct']) : null;
			$charged = $w['choice'] !== null ? (($jobs[$w['choice']] ?? null)?->getNumber() ?? '?') : null;
			$rows[] = [
				'personId' => $w['person'], 'person' => $p->getDisplayName(), 'company' => ($cos[(int)$p->getCompanyId()] ?? null)?->getCode() ?? '',
				'week' => $w['week'], 'total' => round($w['total'], 2), 'otHours' => round($w['otHours'], 2),
				'chargedTo' => $charged, 'chargedToId' => $w['choice'], 'set' => $w['set'],
				'jobs' => array_map(fn ($j, $h) => ['jobId' => $j, 'number' => ($jobs[$j] ?? null)?->getNumber() ?? '?', 'hours' => round($h, 2)], array_keys($w['jobs']), $w['jobs']),
				'premium' => $withCost && $perHour !== null ? round($w['otHours'] * $perHour, 2) : null,
				'pending' => round($pending[$w['person'] . '|' . $w['week']] ?? 0.0, 2),
			];
			foreach ($w['alloc'] as $j => $h) {
				$byJob[$j] ??= ['jobId' => $j, 'job' => $this->r->jobLabel($jobs[$j] ?? null), 'company' => ($cos[(int)(($jobs[$j] ?? null)?->getCompanyId())] ?? null)?->getCode() ?? '', 'otHours' => 0.0, 'premium' => $withCost ? 0.0 : null, 'people' => []];
				$byJob[$j]['otHours'] += $h;
				if ($withCost && $perHour !== null) {
					$byJob[$j]['premium'] += $h * $perHour;
				}
				$byJob[$j]['people'][$p->getDisplayName()] = true;
			}
		}
		$byJob = array_values(array_map(fn ($b) => ['otHours' => round($b['otHours'], 2), 'premium' => $b['premium'] === null ? null : round($b['premium'], 2), 'people' => implode(', ', array_keys($b['people']))] + $b, $byJob));
		usort($byJob, fn ($a, $b) => $b['otHours'] <=> $a['otHours']);
		$notes = ['Overtime = approved hours worked over 40 in a Monday–Sunday week (PTO, holiday and LWOP left out). Salaried people are left out. Weeks starting from ' . $first . ' to ' . ReportService::monday($to) . '.',
			'Charged to: the job picked for that week (Reports › Job profit › Overtime weeks), else spread over the week’s jobs by their hours.'];
		if ($withCost) {
			$notes[] = 'Premium = overtime hours × half the pay rate × (1 + the employer’s payroll taxes).';
		}
		if ($noRate !== []) {
			$notes[] = 'No pay rate, so no premium: ' . implode(', ', $noRate) . '.';
		}
		if (array_sum($pending) > 0) {
			$notes[] = 'Hours not approved yet aren’t counted (shown per week).';
		}
		return ['rows' => $rows, 'byJob' => $byJob, 'withCost' => $withCost, 'totals' => ['otHours' => round(array_sum(array_column($rows, 'otHours')), 2),
			'premium' => $withCost ? round(array_sum(array_map(fn ($x) => $x['premium'] ?? 0.0, $rows)), 2) : null], 'notes' => $notes];
	}

	// ---- withholding / locality --------------------------------------------------------------

	/**
	 * Where an hour was worked, for withholding: state and county or city. Site hours: the job
	 * site's state and county (else its town); shop hours: the shop's state and town.
	 *
	 * @return array{0: string, 1: string}
	 */
	public static function placeOf(array $e, ?Job $job, ?string $shopState, ?string $shopPlace): array {
		if ($e['location'] === 'site') {
			$state = $job?->getSiteState() ?: ($e['state'] ?? '');
			$local = $job?->getSiteCounty() ?: ($job?->getSitePlace() ?: ($e['place'] ?? ''));
			return [(string)$state, (string)$local];
		}
		return [(string)(($e['state'] ?? '') ?: $shopState), (string)(($e['place'] ?? '') ?: $shopPlace) . ' (shop)'];
	}

	/**
	 * Each person's hours by state and county or city, for the company that pays them. With wages:
	 * straight-time pay at the rate that day (salary ÷ 2080 an hour).
	 *
	 * @return array<string, mixed>
	 */
	public function locality(?int $companyId, string $from, string $to, bool $withWages): array {
		$jobs = $this->r->jobMap();
		$people = $this->r->personMap();
		$cos = $this->r->companyMap();
		$cells = [];
		$off = [];
		$pending = 0.0;
		foreach ($this->r->entries($from, $to) as $e) {
			$p = $people[$e['person']] ?? null;
			$j = $jobs[$e['job']] ?? null;
			if ($p === null || $j === null) {
				continue;
			}
			$payer = EntryRules::payCompanyId($p, $j, $e['date']);
			if ($companyId !== null && $payer !== $companyId) {
				continue;
			}
			if ($e['status'] !== 'approved') {
				$pending += $e['hours'];
				continue;
			}
			$rate = $withWages ? $this->r->rateOn($e['person'], $e['date']) : null;
			$wage = $rate !== null && $rate['hasPay'] ? $e['hours'] * $rate['pay'] : null;
			if ($this->r->isTimeOff($j)) {
				$k = $e['person'] . '|' . $payer;
				$off[$k] ??= ['person' => $p->getDisplayName(), 'company' => ($cos[$payer] ?? null)?->getCode() ?? '', 'hours' => 0.0, 'wages' => $withWages ? 0.0 : null];
				$off[$k]['hours'] += $e['hours'];
				if ($wage !== null) {
					$off[$k]['wages'] += $wage;
				}
				continue;
			}
			$shopCo = $e['location'] === 'shop' ? ($cos[$payer] ?? null) : null;
			[$state, $local] = self::placeOf($e, $j, $shopCo?->getShopState(), $shopCo?->getShopPlace());
			$k = implode('|', [$e['person'], $payer, $state, $local]);
			$cells[$k] ??= ['personId' => $e['person'], 'person' => $p->getDisplayName(), 'company' => ($cos[$payer] ?? null)?->getCode() ?? '',
				'state' => $state !== '' ? $state : '?', 'locality' => $local !== '' ? $local : '(not known)', 'hours' => 0.0, 'wages' => $withWages ? 0.0 : null, 'noRate' => false];
			$cells[$k]['hours'] += $e['hours'];
			if ($withWages) {
				if ($wage === null) {
					$cells[$k]['noRate'] = true;
				} else {
					$cells[$k]['wages'] += $wage;
				}
			}
		}
		$rows = array_values(array_map(fn ($c) => ['hours' => round($c['hours'], 2), 'wages' => $c['wages'] === null ? null : round($c['wages'], 2)] + $c, $cells));
		usort($rows, fn ($a, $b) => [$a['company'], $a['person'], $a['state'], $a['locality']] <=> [$b['company'], $b['person'], $b['state'], $b['locality']]);
		$places = [];
		foreach ($rows as $x) {
			$k = $x['state'] . '|' . $x['locality'];
			$places[$k] ??= ['state' => $x['state'], 'locality' => $x['locality'], 'hours' => 0.0, 'wages' => $withWages ? 0.0 : null, 'people' => []];
			$places[$k]['hours'] += $x['hours'];
			if ($withWages) {
				$places[$k]['wages'] += $x['wages'] ?? 0.0;
			}
			$places[$k]['people'][$x['person']] = true;
		}
		$places = array_values(array_map(fn ($c) => ['hours' => round($c['hours'], 2), 'wages' => $c['wages'] === null ? null : round($c['wages'], 2), 'people' => count($c['people'])] + $c, $places));
		usort($places, fn ($a, $b) => [$a['state'], $a['locality']] <=> [$b['state'], $b['locality']]);
		$off = array_values(array_map(fn ($c) => ['hours' => round($c['hours'], 2), 'wages' => $c['wages'] === null ? null : round($c['wages'], 2)] + $c, $off));
		$notes = ['Hours by where they were worked, for the company that pays them. Site hours: the job site’s state and county (or town if no county is set); shop hours: the shop’s state and town.',
			'PTO, holiday and LWOP weren’t worked anywhere, so they’re listed apart.'];
		if ($withWages) {
			$notes[] = 'Wages are straight time at the pay rate that day (salary ÷ 2080 an hour); overtime premium not included.';
		}
		if ($pending > 0) {
			$notes[] = round($pending, 2) . ' hours not approved yet aren’t counted.';
		}
		return ['rows' => $rows, 'places' => $places, 'timeOff' => $off, 'withWages' => $withWages, 'notes' => $notes];
	}

	// ---- cross-company -----------------------------------------------------------------------

	/**
	 * Work one company did for the other in a range, each way, at cost: hours on the other
	 * company's jobs and overhead paid by this company (people on crew sheets, people who work for
	 * both before their split-pay date), receipts this company paid on the other's jobs, and
	 * equipment noted on crew sheets. Monthly bill per direction. Labor is costed at the worker's
	 * job cost per hour (09) plus any overtime premium charged to those jobs, when withCost.
	 *
	 * @return array<string, mixed>
	 */
	public function crossCompany(string $from, string $to, bool $withCost): array {
		$jobs = $this->r->jobMap();
		$people = $this->r->personMap();
		$cos = $this->r->companyMap();
		$code = fn (?int $id) => $id === null ? '?' : (($cos[$id] ?? null)?->getCode() ?? '?');
		$labor = [];
		$pending = [];
		$entriesForOt = [];
		foreach ($this->r->entries($from, $to) as $e) {
			$p = $people[$e['person']] ?? null;
			$j = $jobs[$e['job']] ?? null;
			if ($p === null || $j === null || $this->r->isTimeOff($j) || $j->getCompanyId() === null) {
				continue;
			}
			$payer = EntryRules::payCompanyId($p, $j, $e['date']);
			$for = (int)$j->getCompanyId();
			if ($payer === null || $payer === $for) {
				continue;
			}
			$month = substr($e['date'], 0, 7);
			$k = implode('|', [$month, $payer, $for, $e['person'], $e['job']]);
			if ($e['status'] !== 'approved') {
				$pending[$k] = ($pending[$k] ?? 0.0) + $e['hours'];
				continue;
			}
			$labor[$k] ??= ['month' => $month, 'paidBy' => $code($payer), 'paidById' => $payer, 'for' => $code($for), 'forId' => $for, 'personId' => $e['person'], 'person' => $p->getDisplayName(),
				'jobId' => $e['job'], 'job' => $this->r->jobLabel($j), 'hours' => 0.0, 'cost' => $withCost ? 0.0 : null, 'ot' => $withCost ? 0.0 : null, 'noRate' => false];
			$labor[$k]['hours'] += $e['hours'];
			if ($withCost) {
				$rate = $this->r->rateOn($e['person'], $e['date']);
				if ($rate['hasPay']) {
					$labor[$k]['cost'] += $e['hours'] * $rate['jobCost'];
				} else {
					$labor[$k]['noRate'] = true;
				}
				$entriesForOt[] = $e;
			}
		}
		if ($withCost && $entriesForOt !== []) {
			// Overtime premium charged to these jobs for these people, by the month of the week's last day.
			$first = ReportService::monday(min(array_column($entriesForOt, 'date')));
			$last = (new \DateTimeImmutable(ReportService::monday(max(array_column($entriesForOt, 'date')))))->modify('+6 days')->format('Y-m-d');
			$worked = [];
			foreach ($this->r->entries($first, $last) as $e) {
				$rate = $this->r->rateOn($e['person'], $e['date']);
				if ($e['status'] === 'approved' && !$this->r->isTimeOff($jobs[$e['job']] ?? null) && $rate['hasPay'] && !$rate['salary']) {
					$worked[] = $e;
				}
			}
			foreach (ReportService::overtimeWeeks($worked, $this->r->otChoices()) as $w) {
				$rate = $this->r->rateOn($w['person'], $w['lastDate']);
				$perHour = 0.5 * $rate['pay'] * (1 + $rate['taxPct']);
				foreach ($w['alloc'] as $jid => $h) {
					foreach ($labor as $k => $l) {
						if ($l['personId'] === $w['person'] && $l['jobId'] === $jid && $l['month'] === substr($w['lastDate'], 0, 7) && $w['lastDate'] >= $from && $w['lastDate'] <= $to) {
							$labor[$k]['ot'] += $h * $perHour;
							break;
						}
					}
				}
			}
		}
		foreach ($pending as $k => $h) {
			if (isset($labor[$k])) {
				$labor[$k]['pending'] = round($h, 2);
			}
		}
		$labor = array_values(array_map(fn ($l) => ['hours' => round($l['hours'], 2), 'cost' => $l['cost'] === null ? null : round($l['cost'], 2), 'ot' => $l['ot'] === null ? null : round($l['ot'], 2), 'pending' => $l['pending'] ?? 0.0] + $l, $labor));
		usort($labor, fn ($a, $b) => [$a['month'], $a['paidBy'], $a['person'], $a['job']] <=> [$b['month'], $b['paidBy'], $b['person'], $b['job']]);

		$materials = [];
		foreach ($this->r->receipts($from, $to) as $x) {
			$j = $x['job'] !== null ? ($jobs[$x['job']] ?? null) : null;
			if ($j === null || $j->getCompanyId() === null || (int)$j->getCompanyId() === $x['company']) {
				continue;
			}
			$materials[] = ['month' => substr((string)$x['date'], 0, 7), 'paidBy' => $code($x['company']), 'paidById' => $x['company'], 'for' => $code((int)$j->getCompanyId()), 'forId' => (int)$j->getCompanyId(),
				'jobId' => (int)$j->getId(), 'job' => $this->r->jobLabel($j), 'vendor' => $x['vendor'], 'date' => $x['date'], 'invoice' => $x['invoice'], 'amount' => round($x['amount'], 2)];
		}

		$equipment = [];
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'foreman_id', 'work_date', 'job_id', 'equipment')->from('cl_crew_days')
			->where($qb->expr()->gte('work_date', $qb->createNamedParameter($from)))
			->andWhere($qb->expr()->lte('work_date', $qb->createNamedParameter($to)))
			->andWhere($qb->expr()->isNotNull('equipment'))->orderBy('work_date');
		$res = $qb->executeQuery();
		while ($row = $res->fetch()) {
			$eq = trim((string)$row['equipment']);
			$j = $jobs[(int)$row['job_id']] ?? null;
			$f = $people[(int)$row['foreman_id']] ?? null;
			if ($eq === '' || $j === null || $f === null || $j->getCompanyId() === null) {
				continue;
			}
			$fc = EntryRules::payCompanyId($f, $j, (string)$row['work_date']);
			if ($fc === null || $fc === (int)$j->getCompanyId()) {
				continue;
			}
			$equipment[] = ['month' => substr((string)$row['work_date'], 0, 7), 'date' => $row['work_date'], 'crewOf' => $code($fc), 'for' => $code((int)$j->getCompanyId()),
				'foreman' => $f->getDisplayName(), 'jobId' => (int)$j->getId(), 'job' => $this->r->jobLabel($j), 'equipment' => $eq];
		}
		$res->closeCursor();

		// The bill: per month and direction (paid by → for), labor + overtime + materials.
		$bill = [];
		$key = fn ($m, $a, $b) => "$m|$a|$b";
		foreach ($labor as $l) {
			$k = $key($l['month'], $l['paidBy'], $l['for']);
			$bill[$k] ??= ['month' => $l['month'], 'paidBy' => $l['paidBy'], 'for' => $l['for'], 'hours' => 0.0, 'labor' => $withCost ? 0.0 : null, 'ot' => $withCost ? 0.0 : null, 'materials' => 0.0];
			$bill[$k]['hours'] += $l['hours'];
			if ($withCost) {
				$bill[$k]['labor'] += $l['cost'] ?? 0.0;
				$bill[$k]['ot'] += $l['ot'] ?? 0.0;
			}
		}
		foreach ($materials as $m) {
			$k = $key($m['month'], $m['paidBy'], $m['for']);
			$bill[$k] ??= ['month' => $m['month'], 'paidBy' => $m['paidBy'], 'for' => $m['for'], 'hours' => 0.0, 'labor' => $withCost ? 0.0 : null, 'ot' => $withCost ? 0.0 : null, 'materials' => 0.0];
			$bill[$k]['materials'] += $m['amount'];
		}
		$bill = array_values(array_map(fn ($b) => ['hours' => round($b['hours'], 2), 'labor' => $b['labor'] === null ? null : round($b['labor'], 2), 'ot' => $b['ot'] === null ? null : round($b['ot'], 2),
			'materials' => round($b['materials'], 2), 'total' => $b['labor'] === null ? null : round($b['labor'] + $b['ot'] + $b['materials'], 2)] + $b, $bill));
		usort($bill, fn ($a, $b) => [$a['month'], $a['paidBy'], $a['for']] <=> [$b['month'], $b['paidBy'], $b['for']]);
		$notes = ['Each line is work one company paid for on the other company’s jobs or overhead: the company it was for owes the company that paid, at cost.',
			'Hours: approved hours on the other company’s jobs by people that company doesn’t pay (crew sheets with helpers from the other company; people who work for both before the date both companies pay them). PTO and holiday aren’t billed.',
			'Materials: receipts and supplier invoices one company paid on the other company’s jobs.',
			'Equipment: what crew sheets list on the other company’s jobs; not priced yet (no equipment rates).'];
		if ($withCost) {
			$notes[] = 'Labor at each worker’s job cost per hour (Labor cost tab), plus overtime premium charged to those jobs.';
			$noRate = array_unique(array_map(fn ($l) => $l['person'], array_filter($labor, fn ($l) => $l['noRate'])));
			if ($noRate !== []) {
				$notes[] = 'No pay rate, so no labor cost: ' . implode(', ', $noRate) . '.';
			}
		}
		if (array_sum($pending) > 0) {
			$notes[] = round(array_sum($pending), 2) . ' hours not approved yet aren’t billed.';
		}
		return ['bill' => $bill, 'labor' => $labor, 'materials' => $materials, 'equipment' => $equipment, 'withCost' => $withCost, 'notes' => $notes];
	}

	// ---- PTO ---------------------------------------------------------------------------------

	/** The PTO tab's table for a year, by company, as a report. @return array<string, mixed> */
	public function pto(?int $companyId, int $year): array {
		$o = $this->pto->overview($year, $this->today());
		$cos = $this->r->companyMap();
		$rows = [];
		foreach ($o['rows'] as $x) {
			if ($companyId !== null && (int)$x['companyId'] !== $companyId) {
				continue;
			}
			$rows[] = ['company' => ($cos[(int)$x['companyId']] ?? null)?->getCode() ?? ''] + $x;
		}
		usort($rows, fn ($a, $b) => [$a['company'], $a['displayName']] <=> [$b['company'], $b['displayName']]);
		return ['year' => $year, 'rows' => $rows, 'notes' => ['PTO for ' . $year . ': hours for the year (usable from Jan 1), carried over, adjusted, used (PTO hours dated that year, approved or not), left. LWOP is apart. Time off asked for = requests from the phone, today on.']];
	}
}
