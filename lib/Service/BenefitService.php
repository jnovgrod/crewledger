<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Service;

use OCA\CrewLedger\Db\Audit;
use OCA\CrewLedger\Db\AuditMapper;
use OCA\CrewLedger\Db\Benefit;
use OCA\CrewLedger\Db\BenefitMapper;
use OCA\CrewLedger\Db\CompanyMapper;
use OCA\CrewLedger\Db\PayRateMapper;
use OCA\CrewLedger\Db\Person;
use OCA\CrewLedger\Db\PersonMapper;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;

/**
 * Benefit value per hour (04, 05; 0.4.8). Seen and changed only by people who see pay rates.
 *
 * Fringe credit follows the Davis-Bacon annualization rule (29 CFR 5.25), which Maryland and
 * Virginia follow too: a year's employer cost of each bona fide benefit (health, dental and vision,
 * life and disability, retirement, other bona fide plans, and paid vacation, sick and holiday time)
 * is divided by the hours the person works in that year on all work, prevailing and private. Paid
 * time off and holidays are not hours worked. Employee contributions, payroll taxes, workers' comp
 * and things like trucks, phones and tools are not fringe: they go in the job cost per hour only.
 *
 * Hours worked are planned (paid hours − PTO − holidays, or a typed figure per person) and checked
 * against the hours actually entered in CrewLedger; if a person is on track to work fewer hours,
 * the credit per hour is too high and is flagged.
 */
class BenefitService {
	public const PERSON_KINDS = [
		'health' => 'Health insurance',
		'dental' => 'Dental / vision',
		'life' => 'Life / disability insurance',
		'retirement' => '401(k) / retirement',
		'other' => 'Other bona fide benefit',
	];
	public const COMPANY_KINDS = [
		'tax' => 'Employer payroll taxes',
		'comp' => 'Workers’ comp',
		'cost' => 'Other job cost (not fringe)',
	];
	public const METHODS = ['month' => '$ per month', 'year' => '$ per year', 'pct' => '% of wages', 'hour' => '$ per hour worked'];
	public const PAID_HOURS = 2080.0;
	/** Flag when hours on track fall this far below the plan. */
	public const SHORT_FLAG = 0.05;
	private const TIME_OFF_CODES = ['VAC', 'HOL', 'UNP'];

	/** @var array<string, ?float> */
	private array $memo = [];

	public function __construct(
		private BenefitMapper $lines,
		private PersonMapper $people,
		private CompanyMapper $companies,
		private PayRateMapper $payRates,
		private PtoService $pto,
		private AuditMapper $audit,
		private ITimeFactory $time,
		private IDBConnection $db,
	) {
	}

	/**
	 * The lines in force on a date: for each kind and name, the latest starting on or before it.
	 * A line with amount 0 means the benefit stopped.
	 *
	 * @param list<Benefit> $list
	 * @return list<Benefit>
	 */
	public static function inForce(array $list, string $date): array {
		$best = [];
		foreach ($list as $b) {
			if ((string)$b->getEffectiveFrom() > $date) {
				continue;
			}
			$k = $b->getKind() . '|' . mb_strtolower(trim((string)$b->getName()));
			if (!isset($best[$k]) || (string)$b->getEffectiveFrom() > (string)$best[$k]->getEffectiveFrom()
				|| ((string)$b->getEffectiveFrom() === (string)$best[$k]->getEffectiveFrom() && (int)$b->getId() > (int)$best[$k]->getId())) {
				$best[$k] = $b;
			}
		}
		return array_values(array_filter($best, fn (Benefit $b) => (float)$b->getAmount() != 0.0));
	}

	/**
	 * The arithmetic, kept apart so it can be checked by hand.
	 *
	 * @param array{payPerHour: float, paidHours: float, ptoHours: float, holidayHours: float, expectedHours: ?float,
	 *              person: list<array{kind: string, name: string, method: string, amount: float}>,
	 *              company: list<array{kind: string, name: string, method: string, amount: float}>} $in
	 * @return array<string, mixed>
	 */
	public static function compute(array $in): array {
		$pay = max(0.0, $in['payPerHour']);
		$paid = $in['paidHours'] > 0 ? $in['paidHours'] : self::PAID_HOURS;
		$planned = $paid - max(0.0, $in['ptoHours']) - max(0.0, $in['holidayHours']);
		$worked = $in['expectedHours'] !== null && $in['expectedHours'] > 0 ? $in['expectedHours'] : max(1.0, $planned);
		$wages = $pay * $paid;
		$annual = function (array $l) use ($wages, $worked): float {
			$a = (float)$l['amount'];
			return match ($l['method']) {
				'month' => $a * 12,
				'year' => $a,
				'pct' => $a / 100 * $wages,
				'hour' => $a * $worked,
				default => 0.0,
			};
		};
		$items = [];
		$fringe = 0.0;
		foreach ($in['person'] as $l) {
			$a = $annual($l);
			$items[] = ['label' => $l['name'], 'kind' => $l['kind'], 'annual' => round($a, 2), 'perHour' => round($a / $worked, 4), 'fringe' => true];
			$fringe += $a;
		}
		foreach ([['PTO (vacation and sick)', $in['ptoHours']], ['Paid holidays', $in['holidayHours']]] as [$label, $hrs]) {
			if ($hrs > 0 && $pay > 0) {
				$a = $hrs * $pay;
				$items[] = ['label' => $label, 'kind' => 'paid_time', 'annual' => round($a, 2), 'perHour' => round($a / $worked, 4), 'fringe' => true];
				$fringe += $a;
			}
		}
		$burden = 0.0;
		foreach ($in['company'] as $l) {
			$a = $annual($l);
			$items[] = ['label' => $l['name'], 'kind' => $l['kind'], 'annual' => round($a, 2), 'perHour' => round($a / $worked, 4), 'fringe' => false];
			$burden += $a;
		}
		$benefitsOnly = $fringe - ($in['ptoHours'] + $in['holidayHours']) * $pay * ($pay > 0 ? 1 : 0);
		return [
			'payPerHour' => round($pay, 4),
			'paidHours' => round($paid, 2),
			'ptoHours' => round($in['ptoHours'], 2),
			'holidayHours' => round($in['holidayHours'], 2),
			'workedHours' => round($worked, 2),
			'workedTyped' => $in['expectedHours'] !== null && $in['expectedHours'] > 0,
			'items' => $items,
			'fringeAnnual' => round($fringe, 2),
			'fringePerHour' => round($fringe / $worked, 2),
			'burdenAnnual' => round($burden, 2),
			'wagesAnnual' => round($wages, 2),
			// Wages already include PTO and holiday pay, so only the other benefits are added to them.
			'jobCostPerHour' => round(($wages + max(0.0, $benefitsOnly) + $burden) / $worked, 2),
		];
	}

	/**
	 * On track for the year: hours worked since $from (Jan 1, or the person's first day in CrewLedger
	 * if later) scaled to the whole year. Null until there are 60 days to go on.
	 */
	public static function onTrack(float $hoursSoFar, string $date, ?string $from = null): ?float {
		$d = new \DateTimeImmutable($date);
		$jan = new \DateTimeImmutable($d->format('Y') . '-01-01');
		$start = $from !== null && $from > $jan->format('Y-m-d') ? new \DateTimeImmutable($from) : $jan;
		if ($start > $d) {
			return null;
		}
		$days = (int)$start->diff($d)->days + 1;
		$inYear = (int)$d->format('L') ? 366 : 365;
		return $days < 60 ? null : round($hoursSoFar * $inYear / $days, 1);
	}

	/** The person's first time entry (any job), or null. */
	public function firstEntry(int $personId): ?string {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->min('work_date'))->from('cl_entries')->where($qb->expr()->eq('person_id', $qb->createNamedParameter($personId)));
		$r = $qb->executeQuery();
		$v = $r->fetchOne();
		$r->closeCursor();
		return $v ? (string)$v : null;
	}

	/** @return list<Benefit> */
	private function personLines(int $personId): array {
		return $this->lines->findWhere(['scope' => 'person', 'person_id' => $personId], 'effective_from');
	}

	/** @return list<Benefit> */
	private function companyLines(int $companyId): array {
		return $this->lines->findWhere(['scope' => 'company', 'company_id' => $companyId], 'effective_from');
	}

	/** Hours worked (not PTO, holiday or unpaid time off) between two dates, from CrewLedger's time entries. */
	public function hoursWorked(int $personId, string $from, string $to): float {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->sum('e.hours'))->from('cl_entries', 'e')->innerJoin('e', 'cl_jobs', 'j', 'j.id = e.job_id')
			->where($qb->expr()->eq('e.person_id', $qb->createNamedParameter($personId)))
			->andWhere($qb->expr()->gte('e.work_date', $qb->createNamedParameter($from)))
			->andWhere($qb->expr()->lte('e.work_date', $qb->createNamedParameter($to)))
			->andWhere($qb->expr()->notIn('j.number', $qb->createNamedParameter(self::TIME_OFF_CODES, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_STR_ARRAY)));
		$r = $qb->executeQuery();
		$v = (float)$r->fetchOne();
		$r->closeCursor();
		return $v;
	}

	/** Does this person use the calculator (has at least one benefit line)? */
	public function inUse(int $personId): bool {
		return $this->personLines($personId) !== [];
	}

	/**
	 * A person's benefit value per hour on a date, worked out from their lines; null when they have no
	 * benefit lines (the typed value on the pay rate is used then) or no pay rate on that date.
	 *
	 * @return ?array<string, mixed>
	 */
	public function forPerson(Person $p, string $date, bool $withActual = false): ?array {
		$pid = (int)$p->getId();
		$mine = $this->personLines($pid);
		if ($mine === []) {
			return null;
		}
		$rate = PayRateService::onDate($this->payRates->findWhere(['person_id' => $pid]), $date);
		$c = $this->companies->getById((int)$p->getCompanyId());
		$year = (int)substr($date, 0, 4);
		$ptoHours = (float)($this->pto->balance($p, $year)['given'] ?? 0.0);
		$pay = $rate === null ? 0.0 : ($rate->getPayType() === 'salary' ? (float)$rate->getAmount() / PayRateService::YEAR_HOURS : (float)$rate->getAmount());
		$conv = fn (array $list) => array_map(fn (Benefit $b) => ['kind' => (string)$b->getKind(), 'name' => (string)$b->getName(), 'method' => (string)$b->getMethod(), 'amount' => (float)$b->getAmount()], $list);
		$res = self::compute([
			'payPerHour' => $pay,
			'paidHours' => (float)($c?->getPaidHours() ?: self::PAID_HOURS),
			'ptoHours' => $ptoHours,
			'holidayHours' => (float)($c?->getHolidayHours() ?: 0),
			'expectedHours' => $p->getExpectedHours() !== null && $p->getExpectedHours() !== '' ? (float)$p->getExpectedHours() : null,
			'person' => $conv(self::inForce($mine, $date)),
			'company' => $c ? $conv(self::inForce($this->companyLines((int)$c->getId()), $date)) : [],
		]);
		$res['date'] = $date;
		$res['hasPay'] = $rate !== null;
		if ($withActual) {
			$first = $this->firstEntry($pid);
			$from = max(sprintf('%04d-01-01', $year), $first ?? sprintf('%04d-01-01', $year));
			$soFar = $this->hoursWorked($pid, $from, $date);
			$track = self::onTrack($soFar, $date, $from);
			$res['countedFrom'] = $from;
			$res['hoursSoFar'] = round($soFar, 2);
			$res['onTrack'] = $track;
			$res['short'] = $track !== null && $track < $res['workedHours'] * (1 - self::SHORT_FLAG);
			// What the credit would be at the hours on track (when lower than planned).
			$res['fringeAtTrack'] = $track !== null && $track > 0 && $track < $res['workedHours'] ? round($res['fringeAnnual'] / $track, 2) : null;
		}
		return $res;
	}

	/** Fringe credit per hour for the prevailing-wage check, or null to use the typed value. */
	public function fringeFor(int $personId, string $date): ?float {
		$k = $personId . '|' . $date;
		if (!array_key_exists($k, $this->memo)) {
			$p = $this->people->getById($personId);
			$r = $p === null ? null : $this->forPerson($p, $date);
			$this->memo[$k] = $r === null || !$r['hasPay'] ? null : (float)$r['fringePerHour'];
		}
		return $this->memo[$k];
	}

	/** @return array<string, mixed> */
	public static function lineRow(Benefit $b): array {
		$kinds = $b->getScope() === 'company' ? self::COMPANY_KINDS : self::PERSON_KINDS;
		return $b->jsonSerialize() + ['kindLabel' => $kinds[$b->getKind()] ?? $b->getKind(), 'methodLabel' => self::METHODS[$b->getMethod()] ?? $b->getMethod(), 'amount' => (float)$b->getAmount()];
	}

	/** @return list<array<string, mixed>> */
	public function linesFor(string $scope, int $id): array {
		$list = $scope === 'company' ? $this->companyLines($id) : $this->personLines($id);
		usort($list, fn ($a, $b) => [(string)$b->getEffectiveFrom(), (int)$b->getId()] <=> [(string)$a->getEffectiveFrom(), (int)$a->getId()]);
		return array_map(fn ($b) => self::lineRow($b), $list);
	}

	/** @return list<array<string, mixed>> every line, for the backup (only for people who see rates) */
	public function export(): array {
		return array_map(fn ($b) => self::lineRow($b), $this->lines->findWhere([], 'id'));
	}

	/**
	 * Add or change a line.
	 *
	 * @param array<string, mixed> $d id, scope (person | company), personId | companyId, kind, name, method, amount, effectiveFrom, note
	 * @return array{line: ?array<string, mixed>, errors: list<string>}
	 */
	public function save(array $d, string $uid): array {
		$id = !empty($d['id']) ? (int)$d['id'] : null;
		$b = $id ? $this->lines->getById($id) : new Benefit();
		if ($b === null) {
			return ['line' => null, 'errors' => ['Unknown line.']];
		}
		$before = $id ? $b->jsonSerialize() : null;
		$errors = [];
		if (!$id) {
			$scope = ($d['scope'] ?? '') === 'company' ? 'company' : 'person';
			$b->setScope($scope);
			if ($scope === 'person') {
				$p = $this->people->getById((int)($d['personId'] ?? 0));
				$p === null ? $errors[] = 'Unknown person.' : $b->setPersonId((int)$p->getId());
			} else {
				$c = $this->companies->getById((int)($d['companyId'] ?? 0));
				$c === null ? $errors[] = 'Unknown company.' : $b->setCompanyId((int)$c->getId());
			}
		}
		$kinds = $b->getScope() === 'company' ? self::COMPANY_KINDS : self::PERSON_KINDS;
		$kind = (string)($d['kind'] ?? $b->getKind() ?? '');
		if (!isset($kinds[$kind])) {
			$errors[] = 'Pick what kind of cost it is.';
		}
		$b->setKind($kind);
		$name = EntryRules::cleanText(is_scalar($d['name'] ?? null) ? (string)$d['name'] : null, 64) ?? ($kinds[$kind] ?? null);
		$b->setName($name);
		$method = (string)($d['method'] ?? $b->getMethod() ?? '');
		if (!isset(self::METHODS[$method])) {
			$errors[] = 'Per month, per year, % of wages or per hour?';
		}
		$b->setMethod($method);
		$amt = str_replace([',', '$', '%', ' '], '', trim((string)($d['amount'] ?? $b->getAmount() ?? '')));
		$max = ['month' => 20000, 'year' => 250000, 'pct' => 100, 'hour' => 200][$method] ?? 0;
		if (!preg_match('/^\d{1,7}(\.\d{1,4})?$/', $amt) || (float)$amt > $max) {
			$errors[] = $method === 'pct' ? 'Percent: a number from 0 to 100, e.g. 7.65.' : 'Amount: a number of dollars, e.g. 612.50 (0 = stopped from this date).';
		}
		$b->setAmount($amt === '' ? '0' : $amt);
		$from = trim((string)($d['effectiveFrom'] ?? $b->getEffectiveFrom() ?? ''));
		if (!EntryRules::isDate($from)) {
			$errors[] = 'Pick the date it starts.';
		}
		$b->setEffectiveFrom($from);
		if ($b->getScope() === 'person' && $kind === 'health' && $method === 'pct') {
			$errors[] = 'Health insurance: enter the company’s share in dollars per month or year.';
		}
		if (array_key_exists('note', $d)) {
			$b->setNote(EntryRules::cleanText(is_scalar($d['note']) ? (string)$d['note'] : null, 500));
		}
		if ($errors !== []) {
			return ['line' => null, 'errors' => array_values(array_unique($errors))];
		}
		$now = $this->time->getTime();
		$b->setUpdatedBy($uid);
		$b->setUpdatedAt($now);
		if ($id) {
			$b = $this->lines->update($b);
		} else {
			$b->setCreatedBy($uid);
			$b->setCreatedAt($now);
			$b = $this->lines->insert($b);
		}
		$this->memo = [];
		$this->log((int)$b->getId(), $id ? 'update' : 'create', $uid, $before === null ? $b->jsonSerialize() : ['before' => $before, 'after' => $b->jsonSerialize()]);
		return ['line' => self::lineRow($b), 'errors' => []];
	}

	/** @return list<string> errors */
	public function remove(int $id, string $uid): array {
		$b = $this->lines->getById($id);
		if ($b === null) {
			return ['Unknown line.'];
		}
		$this->log($id, 'remove', $uid, $b->jsonSerialize());
		$this->lines->delete($b);
		$this->memo = [];
		return [];
	}

	private function log(int $id, string $action, string $uid, array $data): void {
		$a = new Audit();
		$a->setEntity('benefit');
		$a->setEntityId($id);
		$a->setAction($action);
		$a->setUid($uid);
		$a->setData(json_encode($data) ?: null);
		$a->setCreatedAt($this->time->getTime());
		$this->audit->insert($a);
	}
}
