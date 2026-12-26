<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Service;

use OCA\CrewLedger\Db\Audit;
use OCA\CrewLedger\Db\AuditMapper;
use OCA\CrewLedger\Db\Entry;
use OCA\CrewLedger\Db\EntryMapper;
use OCA\CrewLedger\Db\Job;
use OCA\CrewLedger\Db\JobMapper;
use OCA\CrewLedger\Db\Person;
use OCA\CrewLedger\Db\PersonMapper;
use OCA\CrewLedger\Db\PtoLine;
use OCA\CrewLedger\Db\PtoLineMapper;
use OCA\CrewLedger\Db\TimeOffMapper;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * PTO (0.4.6, 04): one balance per person per calendar year covering vacation and sick time.
 * The office enters the year's hours (all usable from Jan 1), plus carryover only when the person
 * asks, plus adjustments. Hours used are the person's VAC hours that year (any status: entered is
 * used). Going over is allowed; the person is told how many hours they have left.
 * LWOP (code UNP) is time off without pay: tracked, not paid, not taken from PTO, not counted toward overtime.
 */
class PtoService {
	public const PTO_CODE = 'VAC';
	public const HOLIDAY_CODE = 'HOL';
	public const UNPAID_CODE = 'UNP';
	public const KINDS = ['allowance' => 'Hours for the year', 'carryover' => 'Carried over', 'adjust' => 'Adjustment'];
	private const MAX_HOURS = 2000.0;

	public function __construct(
		private PtoLineMapper $lines,
		private EntryMapper $entries,
		private JobMapper $jobs,
		private PersonMapper $people,
		private TimeOffMapper $timeOff,
		private AuditMapper $audit,
		private ITimeFactory $time,
		private IDBConnection $db,
	) {
	}

	/** A job or code number as people see it: UNP shows as LWOP (0.8.1); the code itself stays UNP. */
	public static function shown(?string $number): string {
		return strtoupper((string)$number) === self::UNPAID_CODE ? 'LWOP' : (string)$number;
	}

	/** Which time-off bucket a code is in: pto, holiday, unpaid, or null for work codes. */
	public static function bucket(?Job $job): ?string {
		if ($job === null || $job->getKind() !== 'timeoff') {
			return null;
		}
		return match (strtoupper((string)$job->getNumber())) {
			self::HOLIDAY_CODE => 'holiday',
			self::UNPAID_CODE => 'unpaid',
			default => 'pto',
		};
	}

	/**
	 * The arithmetic, kept pure for the unit tests.
	 *
	 * @param list<array{kind: string, hours: float}> $lines
	 * @param list<array{hours: float, approved: bool}> $used PTO hours entered in the year
	 * @return array{allowance: float, carryover: float, adjust: float, given: float, used: float, usedApproved: float, left: float, over: bool}
	 */
	public static function summarize(array $lines, array $used): array {
		$s = ['allowance' => 0.0, 'carryover' => 0.0, 'adjust' => 0.0];
		foreach ($lines as $l) {
			$k = isset($s[$l['kind']]) ? $l['kind'] : 'adjust';
			$s[$k] += (float)$l['hours'];
		}
		$given = $s['allowance'] + $s['carryover'] + $s['adjust'];
		$u = $ua = 0.0;
		foreach ($used as $x) {
			$u += (float)$x['hours'];
			if ($x['approved']) {
				$ua += (float)$x['hours'];
			}
		}
		$r = fn (float $v) => round($v, 2);
		return ['allowance' => $r($s['allowance']), 'carryover' => $r($s['carryover']), 'adjust' => $r($s['adjust']), 'given' => $r($given),
			'used' => $r($u), 'usedApproved' => $r($ua), 'left' => $r($given - $u), 'over' => $given - $u < -0.001];
	}

	/** What the person is told after saving PTO hours. */
	public static function noteFor(int $year, array $sum, bool $hasLines): string {
		$h = fn (float $v) => rtrim(rtrim(number_format(abs($v), 2, '.', ''), '0'), '.') . ' h';
		if (!$hasLines) {
			return "No PTO hours are entered for you for {$year} yet; the office adds them. You've used " . $h($sum['used']) . " so far.";
		}
		if ($sum['over']) {
			return "PTO for {$year}: you have 0 h left; this puts you " . $h($sum['left']) . ' over your ' . $h($sum['given']) . '.';
		}
		return "PTO left for {$year}: " . $h($sum['left']) . ' of ' . $h($sum['given']) . '.';
	}

	/** @return array<string, list<Job>> code => that code's time-off jobs (every company) */
	private function codes(): array {
		$out = [];
		foreach ($this->jobs->findWhere(['kind' => 'timeoff']) as $j) {
			$b = self::bucket($j);
			$out[$b][] = $j;
		}
		return $out;
	}

	/**
	 * Hours used in a year, by bucket, for some people.
	 *
	 * @param list<int>|null $personIds null = everyone
	 * @return array<int, array{pto: list<array{hours: float, approved: bool}>, unpaid: float, holiday: float}>
	 */
	private function usedIn(int $year, ?array $personIds): array {
		$bucketOf = [];
		foreach ($this->codes() as $b => $list) {
			foreach ($list as $j) {
				$bucketOf[(int)$j->getId()] = $b;
			}
		}
		$out = [];
		if ($bucketOf === []) {
			return $out;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('person_id', 'job_id', 'hours', 'status', 'work_date')->from('cl_entries')
			->where($qb->expr()->in('job_id', $qb->createNamedParameter(array_keys($bucketOf), IQueryBuilder::PARAM_INT_ARRAY)))
			->andWhere($qb->expr()->gte('work_date', $qb->createNamedParameter(sprintf('%04d-01-01', $year))))
			->andWhere($qb->expr()->lte('work_date', $qb->createNamedParameter(sprintf('%04d-12-31', $year))));
		if ($personIds !== null) {
			$qb->andWhere($qb->expr()->in('person_id', $qb->createNamedParameter($personIds === [] ? [0] : $personIds, IQueryBuilder::PARAM_INT_ARRAY)));
		}
		$res = $qb->executeQuery();
		while ($row = $res->fetch()) {
			$pid = (int)$row['person_id'];
			$out[$pid] ??= ['pto' => [], 'unpaid' => 0.0, 'holiday' => 0.0];
			$b = $bucketOf[(int)$row['job_id']];
			if ($b === 'pto') {
				$out[$pid]['pto'][] = ['hours' => (float)$row['hours'], 'approved' => $row['status'] === 'approved', 'date' => (string)$row['work_date']];
			} else {
				$out[$pid][$b] += (float)$row['hours'];
			}
		}
		$res->closeCursor();
		return $out;
	}

	/** @return list<PtoLine> */
	private function linesFor(int $personId, int $year): array {
		return $this->lines->findWhere(['person_id' => $personId, 'year' => $year], 'id');
	}

	/**
	 * One person's year: totals, the lines that make it up, unpaid hours.
	 *
	 * @return array<string, mixed>
	 */
	public function balance(Person $p, int $year): array {
		$lines = $this->linesFor((int)$p->getId(), $year);
		$used = $this->usedIn($year, [(int)$p->getId()])[(int)$p->getId()] ?? ['pto' => [], 'unpaid' => 0.0, 'holiday' => 0.0];
		$sum = self::summarize(array_map(fn (PtoLine $l) => ['kind' => (string)$l->getKind(), 'hours' => (float)$l->getHours()], $lines), $used['pto']);
		return $sum + [
			'year' => $year,
			// 0.8.1: PTO booked for days still to come (already in used)
			'booked' => round(array_sum(array_map(fn ($x) => $x['date'] > $this->time->getDateTime()->format('Y-m-d') ? $x['hours'] : 0.0, $used['pto'])), 2),
			'hasLines' => $lines !== [],
			'unpaid' => round($used['unpaid'], 2),
			'holiday' => round($used['holiday'], 2),
			'lines' => array_map(fn (PtoLine $l) => $this->lineRow($l), $lines),
		];
	}

	/** @return array<string, mixed> */
	private function lineRow(PtoLine $l): array {
		return ['id' => $l->getId(), 'kind' => $l->getKind(), 'kindLabel' => self::KINDS[$l->getKind()] ?? $l->getKind(), 'hours' => (float)$l->getHours(),
			'note' => $l->getNote(), 'createdBy' => $l->getCreatedBy(), 'createdAt' => $l->getCreatedAt()];
	}

	/**
	 * The phone's view: this year (and next, once it has hours), with the requests coming up.
	 *
	 * @return array<string, mixed>
	 */
	public function forPhone(Person $p, string $today): array {
		$year = (int)substr($today, 0, 4);
		$years = [$this->strip($this->balance($p, $year))];
		$next = $this->balance($p, $year + 1);
		if ($next['hasLines'] || $next['used'] > 0) {
			$years[] = $this->strip($next);
		}
		return ['years' => $years];
	}

	/** The phone gets the totals, not who entered what. */
	private function strip(array $b): array {
		$b['lines'] = array_map(fn ($l) => ['kindLabel' => $l['kindLabel'], 'hours' => $l['hours'], 'note' => $l['note']], $b['lines']);
		return $b;
	}

	/**
	 * The office's table: everyone on payroll (and anyone with PTO hours or PTO used) for a year.
	 *
	 * @return array{year: int, rows: list<array<string, mixed>>}
	 */
	public function overview(int $year, string $today): array {
		$people = $this->people->findWhere([], 'last_name');
		$lines = [];
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('cl_pto')->where($qb->expr()->in('year', $qb->createNamedParameter([$year - 1, $year], IQueryBuilder::PARAM_INT_ARRAY)));
		$res = $qb->executeQuery();
		while ($row = $res->fetch()) {
			$lines[(int)$row['year']][(int)$row['person_id']][] = ['kind' => (string)$row['kind'], 'hours' => (float)$row['hours']];
		}
		$res->closeCursor();
		$used = $this->usedIn($year, null);
		$lastUsed = $this->usedIn($year - 1, null);
		// Upcoming time-off requests (0.4.5), from today on.
		$ahead = [];
		foreach ($this->timeOff->findWhere(['status' => 'requested'], 'start_date') as $t) {
			if ((string)$t->getEndDate() >= $today && substr((string)$t->getStartDate(), 0, 4) <= (string)$year && substr((string)$t->getEndDate(), 0, 4) >= (string)$year) {
				$f = fn (string $d) => (new \DateTimeImmutable($d))->format('M j');
				$ahead[(int)$t->getPersonId()][] = $t->getStartDate() === $t->getEndDate() ? $f((string)$t->getStartDate()) : $f((string)$t->getStartDate()) . ' – ' . $f((string)$t->getEndDate());
			}
		}
		$rows = [];
		foreach ($people as $p) {
			$pid = (int)$p->getId();
			$u = $used[$pid] ?? ['pto' => [], 'unpaid' => 0.0, 'holiday' => 0.0];
			$mine = $lines[$year][$pid] ?? [];
			if (!$p->getOnPayroll() && $mine === [] && $u['pto'] === [] && $u['unpaid'] == 0.0) {
				continue;
			}
			if (!$p->getActive() && $mine === [] && $u['pto'] === [] && $u['unpaid'] == 0.0) {
				continue;
			}
			$sum = self::summarize($mine, $u['pto']);
			$last = self::summarize($lines[$year - 1][$pid] ?? [], ($lastUsed[$pid] ?? ['pto' => []])['pto']);
			$rows[] = ['personId' => $pid, 'displayName' => $p->getDisplayName(), 'companyId' => $p->getCompanyId(), 'active' => $p->getActive()]
				+ $sum + ['hasLines' => $mine !== [], 'unpaid' => round($u['unpaid'], 2), 'ahead' => $ahead[$pid] ?? [],
					'lastYearLeft' => ($lines[$year - 1][$pid] ?? []) !== [] ? $last['left'] : null];
		}
		return ['year' => $year, 'rows' => $rows];
	}

	/**
	 * Add hours for a person's year.
	 *
	 * @return array{errors: list<string>, balance: ?array<string, mixed>}
	 */
	public function addLine(int $personId, int $year, string $kind, mixed $hours, ?string $note, string $uid): array {
		/** @var ?Person $p */
		$p = $this->people->getById($personId);
		$errors = [];
		if ($p === null) {
			$errors[] = 'Pick a person.';
		}
		if ($year < 2000 || $year > 2100) {
			$errors[] = 'Pick a year.';
		}
		if (!isset(self::KINDS[$kind])) {
			$errors[] = 'Pick what the hours are.';
		}
		$h = is_numeric($hours) ? (float)$hours : null;
		if ($h === null || abs($h) > self::MAX_HOURS || round($h * 4) !== $h * 4.0) {
			$errors[] = 'Hours must be a number in quarter hours (up to ' . (int)self::MAX_HOURS . ').';
		} elseif ($h == 0.0) {
			$errors[] = 'Hours can’t be 0.';
		} elseif ($h < 0 && $kind !== 'adjust') {
			$errors[] = 'Only an adjustment can take hours away.';
		}
		$note = EntryRules::cleanText($note, 500);
		if ($errors !== []) {
			return ['errors' => $errors, 'balance' => null];
		}
		$l = new PtoLine();
		$l->setPersonId($personId);
		$l->setYear($year);
		$l->setKind($kind);
		$l->setHours(number_format((float)$h, 2, '.', ''));
		$l->setNote($note);
		$l->setCreatedBy($uid);
		$l->setCreatedAt($this->time->getTime());
		$l = $this->lines->insert($l);
		$this->log((int)$l->getId(), 'create', $uid, $l->jsonSerialize());
		return ['errors' => [], 'balance' => $this->balance($p, $year)];
	}

	/**
	 * Take back a line entered by mistake. The line is kept in the log.
	 *
	 * @return array{errors: list<string>, balance: ?array<string, mixed>}
	 */
	public function removeLine(int $id, string $uid): array {
		/** @var ?PtoLine $l */
		$l = $this->lines->getById($id);
		if ($l === null) {
			return ['errors' => ['That line is already gone.'], 'balance' => null];
		}
		$this->log($id, 'remove', $uid, $l->jsonSerialize());
		$this->lines->delete($l);
		$p = $this->people->getById((int)$l->getPersonId());
		return ['errors' => [], 'balance' => $p === null ? null : $this->balance($p, (int)$l->getYear())];
	}

	/**
	 * After the person saves time: a note about PTO left, if the hours were PTO.
	 *
	 * @return list<string>
	 */
	public function notesAfterSave(Person $p, ?Entry $e): array {
		if ($e === null) {
			return [];
		}
		$job = $this->jobs->getById((int)$e->getJobId());
		if (self::bucket($job) !== 'pto') {
			return [];
		}
		$year = (int)substr((string)$e->getWorkDate(), 0, 4);
		$b = $this->balance($p, $year);
		return [self::noteFor($year, $b, $b['hasLines'])];
	}

	/**
	 * Every company with the PTO code (VAC) gets the unpaid code (UNP) next to it, once.
	 * Also renames a VAC code still called just "Vacation" to say it's PTO.
	 *
	 * @return int companies that got the code
	 */
	public static function addUnpaidCodes(IDBConnection $db, int $now): int {
		$qb = $db->getQueryBuilder();
		$qb->select('company_id', 'number', 'id', 'description')->from('cl_jobs')->where($qb->expr()->eq('kind', $qb->createNamedParameter('timeoff')));
		$res = $qb->executeQuery();
		$have = [];
		$vac = [];
		while ($row = $res->fetch()) {
			$num = strtoupper((string)$row['number']);
			$have[(int)$row['company_id']][$num] = true;
			if ($num === self::PTO_CODE) {
				$vac[(int)$row['company_id']] = $row;
			}
		}
		$res->closeCursor();
		$n = 0;
		foreach ($vac as $cid => $row) {
			if (trim((string)$row['description']) === 'Vacation') {
				$u = $db->getQueryBuilder();
				$u->update('cl_jobs')->set('description', $u->createNamedParameter('PTO (vacation or sick)'))
					->where($u->expr()->eq('id', $u->createNamedParameter((int)$row['id'], IQueryBuilder::PARAM_INT)))->executeStatement();
			}
			if (isset($have[$cid][self::UNPAID_CODE])) {
				continue;
			}
			$i = $db->getQueryBuilder();
			$i->insert('cl_jobs')->values([
				'company_id' => $i->createNamedParameter($cid, IQueryBuilder::PARAM_INT),
				'number' => $i->createNamedParameter(self::UNPAID_CODE),
				'kind' => $i->createNamedParameter('timeoff'),
				'status' => $i->createNamedParameter('open'),
				'description' => $i->createNamedParameter('Time off without pay'),
				'pinned' => $i->createNamedParameter(false, IQueryBuilder::PARAM_BOOL),
				'prevailing' => $i->createNamedParameter(false, IQueryBuilder::PARAM_BOOL),
				'created_at' => $i->createNamedParameter($now, IQueryBuilder::PARAM_INT),
			])->executeStatement();
			$n++;
		}
		return $n;
	}

	public function ensureUnpaidCodes(): int {
		return self::addUnpaidCodes($this->db, $this->time->getTime());
	}

	private function log(int $id, string $action, string $uid, array $data): void {
		$a = new Audit();
		$a->setEntity('pto');
		$a->setEntityId($id);
		$a->setAction($action);
		$a->setUid($uid);
		$a->setData(json_encode($data) ?: null);
		$a->setCreatedAt($this->time->getTime());
		$this->audit->insert($a);
	}
}
