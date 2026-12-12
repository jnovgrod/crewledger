<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Service;

use OCA\CrewLedger\Db\Audit;
use OCA\CrewLedger\Db\AuditMapper;
use OCA\CrewLedger\Db\CompanyMapper;
use OCA\CrewLedger\Db\CompClass;
use OCA\CrewLedger\Db\CompClassMapper;
use OCA\CrewLedger\Db\Enrollment;
use OCA\CrewLedger\Db\EnrollmentMapper;
use OCA\CrewLedger\Db\InsPlan;
use OCA\CrewLedger\Db\InsPlanMapper;
use OCA\CrewLedger\Db\InsRate;
use OCA\CrewLedger\Db\InsRateMapper;
use OCA\CrewLedger\Db\Person;
use OCA\CrewLedger\Db\PersonMapper;
use OCA\CrewLedger\Db\TaxRate;
use OCA\CrewLedger\Db\TaxRateMapper;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;

/**
 * Labor cost set-up (0.4.9; Labor cost tab, only people who see pay rates): workers' comp classes and
 * rates, health / dental / vision plans with tier premiums and who is on them, and employer payroll
 * tax figures. The arithmetic per worker is in BenefitService::compute.
 *
 * Payroll taxes are worked out on each worker's yearly wages: Social Security and Medicare, federal
 * unemployment (FUTA, after the full state credit), state unemployment at the company's own rate on
 * the state's wage base, and Maryland FAMLI (from 2027) where the company enters an employer rate.
 * Public federal figures are built in for the years known and can be overridden for any year.
 */
class LaborCostService {
	/** Built-in federal figures: rate % and wage base (null = no cap). Public; override on the Taxes view. */
	public const FEDERAL = [
		2026 => ['ss' => [6.2, 184500.0], 'medicare' => [1.45, null], 'futa' => [0.6, 7000.0]],
		2027 => ['ss' => [6.2, 192300.0], 'medicare' => [1.45, null], 'futa' => [0.6, 7000.0]],
	];
	/** State unemployment wage bases (2026), used until a company types another. */
	public const STATE_SUI_BASE = ['MD' => 8500.0, 'VA' => 8000.0, 'WV' => 9500.0, 'PA' => 10000.0, 'DC' => 9000.0];
	public const TAX_LABELS = [
		'ss' => 'Social Security',
		'medicare' => 'Medicare',
		'futa' => 'Federal unemployment (FUTA)',
		'sui' => 'State unemployment',
		'famli' => 'Maryland FAMLI (employer share)',
	];
	public const PLAN_KINDS = ['health' => 'Health', 'dental' => 'Dental', 'vision' => 'Vision'];
	public const TIERS = ['single' => 'Employee only', 'spouse' => 'Employee + spouse', 'children' => 'Employee + child(ren)', 'family' => 'Family'];
	public const SPLITS = ['pct' => 'Company pays a % of the premium', 'employee' => 'Employee pays a set $ a month; company pays the rest'];

	public function __construct(
		private CompClassMapper $classes,
		private InsPlanMapper $plans,
		private InsRateMapper $rates,
		private EnrollmentMapper $enrollments,
		private TaxRateMapper $taxes,
		private CompanyMapper $companies,
		private PersonMapper $people,
		private AuditMapper $audit,
		private ITimeFactory $time,
		private IDBConnection $db,
	) {
	}

	/**
	 * Latest row per key on or before a date (ties: higher id).
	 *
	 * @template T of object
	 * @param list<T> $list
	 * @param callable(T): string $key
	 * @return array<string, T>
	 */
	public static function latest(array $list, string $date, callable $key): array {
		$best = [];
		foreach ($list as $r) {
			$from = (string)$r->getEffectiveFrom();
			if ($from > $date) {
				continue;
			}
			$k = $key($r);
			if (!isset($best[$k]) || $from > (string)$best[$k]->getEffectiveFrom()
				|| ($from === (string)$best[$k]->getEffectiveFrom() && (int)$r->getId() > (int)$best[$k]->getId())) {
				$best[$k] = $r;
			}
		}
		return $best;
	}

	/** The company's monthly share of a tier's premium. */
	public static function companyShare(string $split, float $premium, float $value): float {
		return $split === 'pct' ? round($premium * $value / 100, 2) : round(max(0.0, $premium - $value), 2);
	}

	// ---- workers' comp -------------------------------------------------------------------------

	/** @return array<string, CompClass> code (upper case) => class in force */
	public function classesOn(int $companyId, string $date): array {
		return self::latest($this->classes->findWhere(['company_id' => $companyId], 'effective_from'), $date, fn (CompClass $c) => mb_strtoupper((string)$c->getCode()));
	}

	/**
	 * Share of a person's hours on site over the 12 months before the date (shop vs site from every
	 * time entry), or null with no hours.
	 */
	public function siteShareFromHours(int $personId, string $date): ?float {
		$from = (new \DateTimeImmutable($date))->modify('-365 days')->format('Y-m-d');
		$qb = $this->db->getQueryBuilder();
		$qb->select('e.location')->selectAlias($qb->func()->sum('e.hours'), 'h')->from('cl_entries', 'e')
			->innerJoin('e', 'cl_jobs', 'j', 'j.id = e.job_id')
			->where($qb->expr()->eq('e.person_id', $qb->createNamedParameter($personId)))
			->andWhere($qb->expr()->gte('e.work_date', $qb->createNamedParameter($from)))
			->andWhere($qb->expr()->lte('e.work_date', $qb->createNamedParameter($date)))
			->andWhere($qb->expr()->notIn('j.number', $qb->createNamedParameter(['VAC', 'HOL', 'UNP'], \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_STR_ARRAY)))
			->groupBy('e.location');
		$r = $qb->executeQuery();
		$site = 0.0;
		$all = 0.0;
		while ($row = $r->fetch()) {
			$all += (float)$row['h'];
			if ($row['location'] === 'site') {
				$site += (float)$row['h'];
			}
		}
		$r->closeCursor();
		return $all > 0 ? $site / $all : null;
	}

	/**
	 * The comp lines for a person: shop class and field class, each with its share of wages.
	 *
	 * @return array{lines: list<array{label: string, rate: float, share: float}>, notes: list<string>, siteShare: ?float, siteFrom: string}
	 */
	public function compFor(Person $p, string $date): array {
		$shop = mb_strtoupper(trim((string)$p->getCompShop()));
		$field = mb_strtoupper(trim((string)$p->getCompField()));
		$notes = [];
		if ($shop === '' && $field === '') {
			return ['lines' => [], 'notes' => ['No workers’ comp class picked for this person.'], 'siteShare' => null, 'siteFrom' => 'none'];
		}
		$typed = $p->getSiteShare();
		if ($typed !== null && $typed !== '') {
			$site = max(0.0, min(100.0, (float)$typed)) / 100;
			$src = 'typed';
		} elseif (($h = $this->siteShareFromHours((int)$p->getId(), $date)) !== null) {
			$site = $h;
			$src = 'hours';
		} else {
			$site = $shop === '' ? 1.0 : 0.0;
			$src = 'default';
		}
		if ($shop === '') {
			$site = 1.0;
		}
		if ($field === '') {
			$site = 0.0;
		}
		$on = $this->classesOn((int)$p->getCompanyId(), $date);
		$lines = [];
		foreach ([[$shop, 1 - $site, 'shop'], [$field, $site, 'field']] as [$code, $share, $where]) {
			if ($code === '' || $share <= 0) {
				continue;
			}
			$c = $on[$code] ?? null;
			if ($c === null) {
				$notes[] = "Comp class $code has no rate at this company on this date.";
				continue;
			}
			$desc = trim((string)$c->getDescription());
			$lines[] = ['label' => "Workers’ comp $code" . ($desc !== '' ? " ($desc)" : '') . ", $where " . round($share * 100) . '%', 'rate' => (float)$c->getRate(), 'share' => $share];
		}
		return ['lines' => $lines, 'notes' => $notes, 'siteShare' => round($site * 100, 1), 'siteFrom' => $src];
	}

	// ---- insurance ---------------------------------------------------------------------------

	/**
	 * The plans a person is on, with the company's monthly share, and which kinds are covered by a
	 * plan entry (waived counts: typed benefit lines of that kind are then not used).
	 *
	 * @return array{lines: list<array{label: string, kind: string, monthly: float, premium: float, employee: float}>, kinds: list<string>, notes: list<string>}
	 */
	public function insuranceFor(int $personId, string $date): array {
		$on = self::latest($this->enrollments->findWhere(['person_id' => $personId], 'effective_from'), $date, fn (Enrollment $e) => (string)$e->getKind());
		$lines = [];
		$notes = [];
		foreach ($on as $kind => $e) {
			if ($e->getTier() === 'waived' || !$e->getPlanId()) {
				continue;
			}
			$plan = $this->plans->getById((int)$e->getPlanId());
			if ($plan === null) {
				continue;
			}
			$tier = (string)$e->getTier();
			$r = self::latest($this->rates->findWhere(['plan_id' => (int)$plan->getId()], 'effective_from'), $date, fn (InsRate $x) => (string)$x->getTier())[$tier] ?? null;
			if ($r === null) {
				$notes[] = $e->getPremium() !== null && $e->getPremium() !== ''
					? "{$plan->getName()}: enter the " . (self::TIERS[$tier] ?? $tier) . ' tier on the plan (Insurance plans) for the company’s share; this person’s own premium is used for the amount.'
					: "{$plan->getName()}: no premium entered for " . (self::TIERS[$tier] ?? $tier) . ' on this date.';
				continue;
			}
			// The person's own premium (0.5.1) replaces the tier's; the plan's split applies to it.
			$own = $e->getPremium() !== null && $e->getPremium() !== '' ? (float)$e->getPremium() : null;
			$premium = $own ?? (float)$r->getPremium();
			$share = self::companyShare((string)$plan->getSplit(), $premium, (float)$r->getValue());
			$lines[] = ['label' => $plan->getName() . ' · ' . (self::TIERS[$tier] ?? $tier) . ($own !== null ? ' (own premium)' : ''), 'kind' => $kind, 'monthly' => $share, 'premium' => $premium, 'employee' => round($premium - $share, 2), 'own' => $own !== null];
		}
		return ['lines' => $lines, 'kinds' => array_keys($on), 'notes' => $notes];
	}

	// ---- taxes -------------------------------------------------------------------------------

	/**
	 * Employer payroll tax figures for a company and year.
	 *
	 * @return array{lines: list<array{kind: string, label: string, rate: float, base: ?float, source: string}>, notes: list<string>}
	 */
	public function taxesFor(int $companyId, int $year): array {
		$rows = $this->taxes->findWhere([], 'year');
		$notes = [];
		$lines = [];
		$known = array_keys(self::FEDERAL);
		$fy = $year;
		if (!isset(self::FEDERAL[$fy])) {
			$fy = max(array_filter($known, fn ($y) => $y <= $year) ?: [min($known)]);
		}
		foreach (['ss', 'medicare', 'futa'] as $k) {
			$over = null;
			foreach ($rows as $r) {
				if ($r->getCompanyId() === null && $r->getKind() === $k && (int)$r->getYear() === $year) {
					$over = $r;
				}
			}
			if ($over !== null) {
				$lines[] = ['kind' => $k, 'label' => self::TAX_LABELS[$k], 'rate' => (float)$over->getRate(), 'base' => $over->getWageBase() === null || $over->getWageBase() === '' ? null : (float)$over->getWageBase(), 'source' => "typed for $year"];
			} else {
				[$rate, $base] = self::FEDERAL[$fy][$k];
				$lines[] = ['kind' => $k, 'label' => self::TAX_LABELS[$k], 'rate' => $rate, 'base' => $base, 'source' => $fy === $year ? "built in for $year" : "built in for $fy (no $year figures yet)"];
			}
		}
		$c = $this->companies->getById($companyId);
		$state = mb_strtoupper(trim((string)$c?->getShopState()));
		foreach (['sui', 'famli'] as $k) {
			$best = null;
			foreach ($rows as $r) {
				if ((int)$r->getCompanyId() === $companyId && $r->getKind() === $k && (int)$r->getYear() <= $year
					&& ($best === null || (int)$r->getYear() > (int)$best->getYear() || ((int)$r->getYear() === (int)$best->getYear() && (int)$r->getId() > (int)$best->getId()))) {
					$best = $r;
				}
			}
			if ($best === null) {
				if ($k === 'sui') {
					$notes[] = 'State unemployment rate not entered for ' . ($c?->getCode() ?? 'this company') . " ($year): Labor cost › Taxes and company costs.";
				} elseif ($state === 'MD' && $year >= 2027) {
					$notes[] = 'Maryland FAMLI starts Jan 1, 2027: employers with 15 or more employees pay up to half of 0.9%; under 15, enter 0.';
				}
				continue;
			}
			$base = $best->getWageBase() !== null && $best->getWageBase() !== '' ? (float)$best->getWageBase()
				: ($k === 'sui' ? (self::STATE_SUI_BASE[(string)($best->getState() ?: $state)] ?? null) : (self::FEDERAL[$fy]['ss'][1] ?? null));
			$label = self::TAX_LABELS[$k] . ($k === 'sui' && ($best->getState() ?: $state) !== '' ? ' (' . ($best->getState() ?: $state) . ')' : '');
			$lines[] = ['kind' => $k, 'label' => $label, 'rate' => (float)$best->getRate(), 'base' => $base, 'source' => (int)$best->getYear() === $year ? "typed for $year" : "typed for {$best->getYear()} (no $year rate yet)"];
		}
		return ['lines' => $lines, 'notes' => $notes];
	}

	// ---- set-up lists for the office ---------------------------------------------------------

	/** @return array<string, mixed> everything set up for one company */
	public function companySetup(int $companyId, string $date): array {
		$c = $this->companies->getById($companyId);
		$classes = $this->classes->findWhere(['company_id' => $companyId], 'effective_from');
		usort($classes, fn ($a, $b) => [(string)$a->getCode(), (string)$b->getEffectiveFrom(), (int)$b->getId()] <=> [(string)$b->getCode(), (string)$a->getEffectiveFrom(), (int)$a->getId()]);
		$on = $this->classesOn($companyId, $date);
		$plans = [];
		foreach ($this->plans->findWhere(['company_id' => $companyId], 'id') as $p) {
			$rs = $this->rates->findWhere(['plan_id' => (int)$p->getId()], 'effective_from');
			$now = self::latest($rs, $date, fn (InsRate $x) => (string)$x->getTier());
			usort($rs, fn ($a, $b) => [(string)$b->getEffectiveFrom(), (int)$b->getId()] <=> [(string)$a->getEffectiveFrom(), (int)$a->getId()]);
			$plans[] = $p->jsonSerialize() + [
				'kindLabel' => self::PLAN_KINDS[$p->getKind()] ?? $p->getKind(),
				'splitLabel' => self::SPLITS[$p->getSplit()] ?? $p->getSplit(),
				'now' => array_map(fn (InsRate $r) => $r->jsonSerialize() + ['company' => self::companyShare((string)$p->getSplit(), (float)$r->getPremium(), (float)$r->getValue())], array_values(array_filter(array_map(fn ($t) => $now[$t] ?? null, array_keys(self::TIERS))))),
				'history' => array_map(fn (InsRate $r) => $r->jsonSerialize(), $rs),
				'enrolled' => count(array_filter($this->allEnrolledOn($date), fn (Enrollment $e) => (int)$e->getPlanId() === (int)$p->getId())),
			];
		}
		$year = (int)substr($date, 0, 4);
		$taxRows = array_values(array_filter($this->taxes->findWhere([], 'year'), fn (TaxRate $t) => $t->getCompanyId() === null || (int)$t->getCompanyId() === $companyId));
		usort($taxRows, fn ($a, $b) => [(int)$b->getYear(), (string)$a->getKind()] <=> [(int)$a->getYear(), (string)$b->getKind()]);
		return [
			'company' => $c ? ['id' => (int)$c->getId(), 'code' => $c->getCode(), 'name' => $c->getName(), 'state' => $c->getShopState(), 'holidayHours' => $c->getHolidayHours(), 'paidHours' => $c->getPaidHours()] : null,
			'classes' => array_map(fn (CompClass $x) => $x->jsonSerialize() + ['current' => isset($on[mb_strtoupper((string)$x->getCode())]) && (int)$on[mb_strtoupper((string)$x->getCode())]->getId() === (int)$x->getId()], $classes),
			'plans' => $plans,
			'taxes' => $this->taxesFor($companyId, $year) + ['year' => $year],
			'taxRows' => array_map(fn (TaxRate $t) => $t->jsonSerialize() + ['label' => self::TAX_LABELS[$t->getKind()] ?? $t->getKind()], $taxRows),
			'stateBase' => self::STATE_SUI_BASE[mb_strtoupper((string)$c?->getShopState())] ?? null,
			'tiers' => self::TIERS,
			'planKinds' => self::PLAN_KINDS,
			'splits' => self::SPLITS,
		];
	}

	/** @return list<Enrollment> */
	private function allEnrolledOn(string $date): array {
		$out = [];
		$by = [];
		foreach ($this->enrollments->findWhere([], 'effective_from') as $e) {
			$by[(int)$e->getPersonId()][] = $e;
		}
		foreach ($by as $list) {
			foreach (self::latest($list, $date, fn (Enrollment $e) => (string)$e->getKind()) as $e) {
				if ($e->getTier() !== 'waived') {
					$out[] = $e;
				}
			}
		}
		return $out;
	}

	/** @return list<array<string, mixed>> a person's plan entries, newest first */
	public function enrollmentsOf(int $personId): array {
		$list = $this->enrollments->findWhere(['person_id' => $personId], 'effective_from');
		usort($list, fn ($a, $b) => [(string)$b->getEffectiveFrom(), (int)$b->getId()] <=> [(string)$a->getEffectiveFrom(), (int)$a->getId()]);
		return array_map(function (Enrollment $e) {
			$p = $e->getPlanId() ? $this->plans->getById((int)$e->getPlanId()) : null;
			return $e->jsonSerialize() + ['planName' => $p?->getName(), 'tierLabel' => $e->getTier() === 'waived' ? 'Waived (not on a plan)' : (self::TIERS[$e->getTier()] ?? $e->getTier()), 'kindLabel' => self::PLAN_KINDS[$e->getKind()] ?? $e->getKind()];
		}, $list);
	}

	/** @return array<string, mixed> for the backup */
	public function export(): array {
		$j = fn (array $l) => array_map(fn ($x) => $x->jsonSerialize(), $l);
		return [
			'compClasses' => $j($this->classes->findWhere([], 'id')),
			'insurancePlans' => $j($this->plans->findWhere([], 'id')),
			'insuranceRates' => $j($this->rates->findWhere([], 'id')),
			'enrollments' => $j($this->enrollments->findWhere([], 'id')),
			'taxRates' => $j($this->taxes->findWhere([], 'id')),
		];
	}

	// ---- saving ------------------------------------------------------------------------------

	private static function num(mixed $v): string {
		return str_replace([',', '$', '%', ' '], '', trim(is_scalar($v) ? (string)$v : ''));
	}

	private static function isNum(string $v, float $max, int $dec = 4): bool {
		return preg_match('/^\d{1,9}(\.\d{1,' . $dec . '})?$/', $v) === 1 && (float)$v <= $max;
	}

	/**
	 * @param array<string, mixed> $d
	 * @return array{row: ?array<string, mixed>, errors: list<string>}
	 */
	public function save(string $what, array $d, string $uid): array {
		$mappers = ['class' => [$this->classes, CompClass::class], 'plan' => [$this->plans, InsPlan::class], 'rate' => [$this->rates, InsRate::class], 'enrollment' => [$this->enrollments, Enrollment::class], 'tax' => [$this->taxes, TaxRate::class]];
		if (!isset($mappers[$what])) {
			return ['row' => null, 'errors' => ['Unknown kind of line.']];
		}
		[$mapper, $cls] = $mappers[$what];
		$id = !empty($d['id']) ? (int)$d['id'] : null;
		$e = $id ? $mapper->getById($id) : new $cls();
		if ($e === null) {
			return ['row' => null, 'errors' => ['Unknown line.']];
		}
		$before = $id ? $e->jsonSerialize() : null;
		$errors = [];
		$date = function () use ($d, $e, &$errors): void {
			$from = trim((string)($d['effectiveFrom'] ?? $e->getEffectiveFrom() ?? ''));
			if (!EntryRules::isDate($from)) {
				$errors[] = 'Pick the date it starts.';
			}
			$e->setEffectiveFrom($from);
		};
		$company = function () use ($d, $e, &$errors): void {
			if ($e->getCompanyId() === null) {
				$c = $this->companies->getById((int)($d['companyId'] ?? 0));
				$c === null ? $errors[] = 'Unknown company.' : $e->setCompanyId((int)$c->getId());
			}
		};
		switch ($what) {
			case 'class':
				$company();
				$code = mb_strtoupper(trim((string)($d['code'] ?? $e->getCode() ?? '')));
				if (!preg_match('/^[A-Z0-9][A-Z0-9.\-]{0,15}$/', $code)) {
					$errors[] = 'Class code: letters and digits, e.g. 5040.';
				}
				$e->setCode($code);
				$e->setDescription(EntryRules::cleanText(is_scalar($d['description'] ?? null) ? (string)$d['description'] : $e->getDescription(), 128));
				$rate = self::num($d['rate'] ?? $e->getRate());
				if (!self::isNum($rate, 100)) {
					$errors[] = 'Rate: dollars per $100 of payroll, e.g. 8.42.';
				}
				$e->setRate($rate);
				$date();
				break;
			case 'plan':
				$company();
				$kind = (string)($d['kind'] ?? $e->getKind() ?? '');
				if (!isset(self::PLAN_KINDS[$kind])) {
					$errors[] = 'Health, dental or vision?';
				}
				$e->setKind($kind);
				$name = EntryRules::cleanText(is_scalar($d['name'] ?? null) ? (string)$d['name'] : $e->getName(), 64);
				if ($name === null) {
					$errors[] = 'Give the plan a name.';
				}
				$e->setName($name);
				$split = (string)($d['split'] ?? $e->getSplit() ?? '');
				if (!isset(self::SPLITS[$split])) {
					$errors[] = 'How is the premium split?';
				}
				$e->setSplit($split);
				$e->setActive(array_key_exists('active', $d) ? (bool)$d['active'] : ($e->getActive() ?? true));
				break;
			case 'rate':
				$plan = $this->plans->getById((int)($d['planId'] ?? $e->getPlanId() ?? 0));
				if ($plan === null) {
					$errors[] = 'Unknown plan.';
				} else {
					$e->setPlanId((int)$plan->getId());
				}
				$tier = (string)($d['tier'] ?? $e->getTier() ?? '');
				if (!isset(self::TIERS[$tier])) {
					$errors[] = 'Pick the tier.';
				}
				$e->setTier($tier);
				$prem = self::num($d['premium'] ?? $e->getPremium());
				if (!self::isNum($prem, 20000, 2)) {
					$errors[] = 'Premium: the total a month in dollars, e.g. 1450.00.';
				}
				$e->setPremium($prem);
				$val = self::num($d['value'] ?? $e->getValue());
				$pct = $plan !== null && $plan->getSplit() === 'pct';
				if (!self::isNum($val, $pct ? 100 : 20000, 2) || (!$pct && (float)$val > (float)$prem)) {
					$errors[] = $pct ? 'Company share: a percent from 0 to 100.' : 'Employee pays: dollars a month, no more than the premium.';
				}
				$e->setValue($val);
				$date();
				break;
			case 'enrollment':
				if ($e->getPersonId() === null) {
					$p = $this->people->getById((int)($d['personId'] ?? 0));
					$p === null ? $errors[] = 'Unknown person.' : $e->setPersonId((int)$p->getId());
				}
				$tier = (string)($d['tier'] ?? $e->getTier() ?? '');
				if ($tier !== 'waived' && !isset(self::TIERS[$tier])) {
					$errors[] = 'Pick the tier, or waived.';
				}
				$e->setTier($tier);
				if ($tier === 'waived') {
					$kind = (string)($d['kind'] ?? $e->getKind() ?? '');
					if (!isset(self::PLAN_KINDS[$kind])) {
						$errors[] = 'Health, dental or vision?';
					}
					$e->setKind($kind);
					$e->setPlanId(null);
				} else {
					$plan = $this->plans->getById((int)($d['planId'] ?? $e->getPlanId() ?? 0));
					$person = $e->getPersonId() ? $this->people->getById((int)$e->getPersonId()) : null;
					if ($plan === null) {
						$errors[] = 'Pick the plan.';
					} else {
						if ($person !== null && (int)$plan->getCompanyId() !== (int)$person->getCompanyId()) {
							$errors[] = 'That plan belongs to the other company.';
						}
						$e->setPlanId((int)$plan->getId());
						$e->setKind((string)$plan->getKind());
					}
					// This person's own monthly premium (0.5.1; premiums priced per person, e.g. by age).
					// Empty = the plan's tier premium.
					if (array_key_exists('premium', $d)) {
						$prem = trim((string)$d['premium']) === '' ? null : self::num($d['premium']);
						if ($prem !== null && (!self::isNum($prem, 20000) || (float)$prem <= 0)) {
							$errors[] = 'This person’s premium: dollars a month, e.g. 612.40 (or leave it empty for the tier’s premium).';
						}
						$e->setPremium($prem);
					}
				}
				if ($tier === 'waived') {
					$e->setPremium(null);
				}
				$date();
				break;
			case 'tax':
				$kind = (string)($d['kind'] ?? $e->getKind() ?? '');
				if (!isset(self::TAX_LABELS[$kind])) {
					$errors[] = 'Which tax?';
				}
				$e->setKind($kind);
				if (in_array($kind, ['sui', 'famli'], true)) {
					$company();
					$c = $this->companies->getById((int)$e->getCompanyId());
					$st = mb_strtoupper(trim((string)($d['state'] ?? $e->getState() ?? $c?->getShopState() ?? '')));
					$e->setState($st !== '' ? substr($st, 0, 2) : null);
				} else {
					$e->setCompanyId(null);
					$e->setState(null);
				}
				$year = (int)($d['year'] ?? $e->getYear() ?? 0);
				if ($year < 2020 || $year > 2100) {
					$errors[] = 'Which year?';
				}
				$e->setYear($year);
				$rate = self::num($d['rate'] ?? $e->getRate());
				if (!self::isNum($rate, 20)) {
					$errors[] = 'Rate: a percent, e.g. 2.6.';
				}
				$e->setRate($rate);
				$base = self::num($d['wageBase'] ?? $e->getWageBase());
				if ($base !== '' && !self::isNum($base, 10000000, 2)) {
					$errors[] = 'Wage base: dollars a year per worker, or empty for none.';
				}
				$e->setWageBase($base === '' ? null : $base);
				if ($errors === []) {
					foreach ($this->taxes->findWhere(['year' => $year, 'kind' => $kind], 'id') as $o) {
						if ((int)$o->getId() !== (int)$id && (int)$o->getCompanyId() === (int)$e->getCompanyId()) {
							$errors[] = 'There’s already a ' . self::TAX_LABELS[$kind] . " line for $year: change that one.";
						}
					}
				}
				break;
		}
		if (in_array($what, ['class', 'plan', 'tax'], true) && array_key_exists('note', $d)) {
			$e->setNote(EntryRules::cleanText(is_scalar($d['note']) ? (string)$d['note'] : null, 500));
		}
		if ($errors !== []) {
			return ['row' => null, 'errors' => array_values(array_unique($errors))];
		}
		$now = $this->time->getTime();
		$e->setUpdatedBy($uid);
		$e->setUpdatedAt($now);
		if ($id) {
			$e = $mapper->update($e);
		} else {
			$e->setCreatedBy($uid);
			$e->setCreatedAt($now);
			$e = $mapper->insert($e);
		}
		$this->log($what, (int)$e->getId(), $id ? 'update' : 'create', $uid, $before === null ? $e->jsonSerialize() : ['before' => $before, 'after' => $e->jsonSerialize()]);
		return ['row' => $e->jsonSerialize(), 'errors' => []];
	}

	/** @return list<string> errors */
	public function remove(string $what, int $id, string $uid): array {
		$m = ['class' => $this->classes, 'plan' => $this->plans, 'rate' => $this->rates, 'enrollment' => $this->enrollments, 'tax' => $this->taxes][$what] ?? null;
		$e = $m?->getById($id);
		if ($e === null) {
			return ['Unknown line.'];
		}
		if ($what === 'plan') {
			if ($this->enrollments->findWhere(['plan_id' => $id]) !== []) {
				return ['People have been on this plan: untick Active instead, so their history stays.'];
			}
			foreach ($this->rates->findWhere(['plan_id' => $id]) as $r) {
				$this->log('rate', (int)$r->getId(), 'remove', $uid, $r->jsonSerialize());
				$this->rates->delete($r);
			}
		}
		$this->log($what, $id, 'remove', $uid, $e->jsonSerialize());
		$m->delete($e);
		return [];
	}

	private function log(string $what, int $id, string $action, string $uid, array $data): void {
		$a = new Audit();
		$a->setEntity('labor_' . $what);
		$a->setEntityId($id);
		$a->setAction($action);
		$a->setUid($uid);
		$a->setData(json_encode($data) ?: null);
		$a->setCreatedAt($this->time->getTime());
		$this->audit->insert($a);
	}
}
