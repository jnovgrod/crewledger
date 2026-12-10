<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Service;

use OCA\CrewLedger\Db\Audit;
use OCA\CrewLedger\Db\AuditMapper;
use OCA\CrewLedger\Db\Entry;
use OCA\CrewLedger\Db\EntryMapper;
use OCA\CrewLedger\Db\Job;
use OCA\CrewLedger\Db\JobMapper;
use OCA\CrewLedger\Db\PayRate;
use OCA\CrewLedger\Db\PayRateMapper;
use OCA\CrewLedger\Db\Person;
use OCA\CrewLedger\Db\PersonMapper;
use OCA\CrewLedger\Db\PwRate;
use OCA\CrewLedger\Db\PwRateMapper;
use OCP\AppFramework\Utility\ITimeFactory;

/**
 * Prevailing wage per job (0.4.6, 05): the job's wage determination details and its rates
 * (classification, base and fringe per hour, optionally from a date), entered on the job; another
 * job's rates can be copied in when the same determination comes up again. Each person has a default
 * classification. The check compares what a person is paid (pay rate + benefit value per hour, 04)
 * with base + fringe for their site hours on the job: pay above base counts toward fringe; any
 * shortfall is extra cash owed. Only site hours count. The rates are public; the check shows pay, so
 * only people who see pay rates get it.
 */
class PwService {
	public function __construct(
		private PwRateMapper $rates,
		private JobMapper $jobs,
		private PersonMapper $people,
		private EntryMapper $entries,
		private PayRateMapper $pay,
		private AuditMapper $audit,
		private ITimeFactory $time,
		private BenefitService $benefits,
	) {
	}

	/** @return array<string, mixed> */
	private function row(PwRate $r): array {
		return ['id' => $r->getId(), 'jobId' => $r->getJobId(), 'classification' => $r->getClassification(), 'base' => (float)$r->getBase(),
			'fringe' => (float)$r->getFringe(), 'total' => round((float)$r->getBase() + (float)$r->getFringe(), 2),
			'effectiveFrom' => $r->getEffectiveFrom(), 'note' => $r->getNote()];
	}

	/** @return list<array<string, mixed>> the job's rates, by classification then date */
	public function rates(int $jobId): array {
		$list = $this->rates->findWhere(['job_id' => $jobId], 'classification');
		usort($list, fn (PwRate $a, PwRate $b) => [strtolower((string)$a->getClassification()), (string)$a->getEffectiveFrom()] <=> [strtolower((string)$b->getClassification()), (string)$b->getEffectiveFrom()]);
		return array_map(fn (PwRate $r) => $this->row($r), $list);
	}

	/** @return list<array{id: int, number: ?string, customer: ?string, companyId: ?int, rates: int}> other prevailing jobs with rates, to copy from */
	public function jobsWithRates(int $exceptJobId): array {
		$count = [];
		foreach ($this->rates->findWhere([]) as $r) {
			$count[(int)$r->getJobId()] = ($count[(int)$r->getJobId()] ?? 0) + 1;
		}
		$out = [];
		foreach ($count as $jid => $n) {
			$j = $jid === $exceptJobId ? null : $this->jobs->getById($jid);
			if ($j !== null) {
				$out[] = ['id' => $jid, 'number' => $j->getNumber(), 'customer' => $j->getCustomer(), 'companyId' => $j->getCompanyId(),
					'determination' => $j->getPwDetermination(), 'rates' => $n];
			}
		}
		return $out;
	}

	/**
	 * @param array<string, mixed> $d id (to change), jobId, classification, base, fringe, effectiveFrom, note
	 * @return array{errors: list<string>, rates: list<array<string, mixed>>}
	 */
	public function save(array $d, string $uid): array {
		$id = !empty($d['id']) ? (int)$d['id'] : null;
		$r = $id === null ? new PwRate() : $this->rates->getById($id);
		if ($r === null) {
			return ['errors' => ['That rate is no longer there.'], 'rates' => []];
		}
		$jobId = $id === null ? (int)($d['jobId'] ?? 0) : (int)$r->getJobId();
		$job = $this->jobs->getById($jobId);
		$errors = [];
		if ($job === null || !in_array($job->getKind(), ['job', 'standing', 'quote'], true)) {
			$errors[] = 'Pick a job.';
		}
		$class = trim((string)EntryRules::cleanText(isset($d['classification']) ? (string)$d['classification'] : null, 64));
		if ($class === '') {
			$errors[] = 'Give the classification, e.g. Ironworker or Millwright.';
		}
		$base = self::money($d['base'] ?? null);
		if ($base === null || $base <= 0 || $base > 500) {
			$errors[] = 'Base rate per hour should be between $0 and $500.';
		}
		$fr = $d['fringe'] ?? null;
		$fringe = ($fr === null || trim((string)$fr) === '') ? 0.0 : self::money($fr);
		if ($fringe === null || $fringe < 0 || $fringe > 500) {
			$errors[] = 'Fringe per hour should be between $0 and $500 (or empty for none).';
		}
		$from = trim((string)($d['effectiveFrom'] ?? ''));
		if ($from !== '' && !EntryRules::isDate($from)) {
			$errors[] = 'The “from” date isn’t a date (leave it empty for the whole job).';
		}
		if ($errors === []) {
			foreach ($this->rates->findWhere(['job_id' => $jobId]) as $o) {
				if ($o->getId() !== $id && strcasecmp(trim((string)$o->getClassification()), $class) === 0 && (string)$o->getEffectiveFrom() === $from) {
					$errors[] = "There’s already a {$class} rate" . ($from === '' ? '' : " from {$from}") . ' on this job. Change that one.';
				}
			}
		}
		if ($errors !== []) {
			return ['errors' => $errors, 'rates' => []];
		}
		$before = $id === null ? null : $r->jsonSerialize();
		$r->setJobId($jobId);
		$r->setClassification($class);
		$r->setBase(number_format((float)$base, 2, '.', ''));
		$r->setFringe(number_format((float)$fringe, 2, '.', ''));
		$r->setEffectiveFrom($from === '' ? null : $from);
		$r->setNote(EntryRules::cleanText(isset($d['note']) ? (string)$d['note'] : null, 500));
		if ($id === null) {
			$r->setCreatedBy($uid);
			$r->setCreatedAt($this->time->getTime());
			$r = $this->rates->insert($r);
		} else {
			$r = $this->rates->update($r);
		}
		$this->log((int)$r->getId(), $id === null ? 'create' : 'update', $uid, ['before' => $before, 'after' => $r->jsonSerialize()]);
		return ['errors' => [], 'rates' => $this->rates($jobId)];
	}

	/** @return array{errors: list<string>, rates: list<array<string, mixed>>} */
	public function remove(int $id, string $uid): array {
		$r = $this->rates->getById($id);
		if ($r === null) {
			return ['errors' => ['That rate is already gone.'], 'rates' => []];
		}
		$this->log($id, 'remove', $uid, ['before' => $r->jsonSerialize()]);
		$this->rates->delete($r);
		return ['errors' => [], 'rates' => $this->rates((int)$r->getJobId())];
	}

	/**
	 * Copy another job's rates in (the same wage determination on a new job). Rates the job already
	 * has for the same classification and date are kept, not doubled.
	 *
	 * @return array{errors: list<string>, copied: int, rates: list<array<string, mixed>>}
	 */
	public function copyFrom(int $fromJobId, int $toJobId, string $uid): array {
		if ($fromJobId === $toJobId || $this->jobs->getById($toJobId) === null || $this->jobs->getById($fromJobId) === null) {
			return ['errors' => ['Pick another job to copy from.'], 'copied' => 0, 'rates' => []];
		}
		$have = [];
		foreach ($this->rates->findWhere(['job_id' => $toJobId]) as $o) {
			$have[strtolower(trim((string)$o->getClassification())) . '|' . $o->getEffectiveFrom()] = true;
		}
		$n = 0;
		foreach ($this->rates->findWhere(['job_id' => $fromJobId], 'id') as $src) {
			$k = strtolower(trim((string)$src->getClassification())) . '|' . $src->getEffectiveFrom();
			if (isset($have[$k])) {
				continue;
			}
			$c = new PwRate();
			$c->setJobId($toJobId);
			$c->setClassification($src->getClassification());
			$c->setBase($src->getBase());
			$c->setFringe($src->getFringe());
			$c->setEffectiveFrom($src->getEffectiveFrom());
			$c->setNote($src->getNote());
			$c->setCreatedBy($uid);
			$c->setCreatedAt($this->time->getTime());
			$c = $this->rates->insert($c);
			$this->log((int)$c->getId(), 'copy', $uid, ['fromJob' => $fromJobId, 'after' => $c->jsonSerialize()]);
			$n++;
		}
		return ['errors' => [], 'copied' => $n, 'rates' => $this->rates($toJobId)];
	}

	/**
	 * The job's rate for a classification on a date: the latest one starting on or before it
	 * (a rate with no date covers the whole job).
	 *
	 * @param list<PwRate> $list
	 */
	public static function rateFor(array $list, ?string $class, string $date): ?PwRate {
		$class = strtolower(trim((string)$class));
		if ($class === '') {
			return null;
		}
		$best = null;
		foreach ($list as $r) {
			if (strtolower(trim((string)$r->getClassification())) !== $class) {
				continue;
			}
			$from = (string)$r->getEffectiveFrom();
			if ($from !== '' && $from > $date) {
				continue;
			}
			if ($best === null || $from > (string)$best->getEffectiveFrom()) {
				$best = $r;
			}
		}
		return $best;
	}

	/**
	 * Extra cash owed per hour so pay + benefits reach base + fringe. Pay above base counts toward
	 * fringe; pay below base is also flagged (base itself must be paid in cash).
	 *
	 * @return array{required: float, paid: float, short: float, belowBase: bool}
	 */
	public static function shortfall(float $base, float $fringe, float $payPerHour, float $benefitPerHour): array {
		$required = round($base + $fringe, 2);
		$paid = round($payPerHour + $benefitPerHour, 2);
		$short = max(0.0, round($required - $paid, 2));
		// Base is cash: if pay is below base, at least the gap to base is owed even when benefits are high.
		$short = max($short, round(max(0.0, $base - $payPerHour), 2));
		return ['required' => $required, 'paid' => $paid, 'short' => $short, 'belowBase' => $payPerHour + 0.001 < $base];
	}

	/**
	 * Check site hours on prevailing-wage jobs against the jobs' rates.
	 *
	 * @param list<Entry> $entries
	 * @return list<array<string, mixed>> one row per person and job, with notes for anything missing
	 */
	public function checkEntries(array $entries): array {
		$jobs = [];
		$rates = [];
		$people = [];
		$pay = [];
		$rows = [];
		foreach ($entries as $e) {
			if ($e->getLocation() !== 'site') {
				continue;
			}
			$jid = (int)$e->getJobId();
			$jobs[$jid] ??= $this->jobs->getById($jid);
			$job = $jobs[$jid];
			if ($job === null || !$job->getPrevailing()) {
				continue;
			}
			$rates[$jid] ??= $this->rates->findWhere(['job_id' => $jid]);
			$pid = (int)$e->getPersonId();
			$people[$pid] ??= $this->people->getById($pid);
			$pay[$pid] ??= $this->pay->findWhere(['person_id' => $pid]);
			$p = $people[$pid];
			$k = $pid . '|' . $jid;
			$rows[$k] ??= ['personId' => $pid, 'person' => $p?->getDisplayName(), 'jobId' => $jid, 'job' => $job->getNumber(),
				'classification' => $p?->getPwClass(), 'hours' => 0.0, 'owed' => 0.0, 'required' => null, 'paid' => null, 'short' => null, 'notes' => []];
			$h = (float)$e->getHours();
			$rows[$k]['hours'] += $h;
			$date = (string)$e->getWorkDate();
			$rate = self::rateFor($rates[$jid], $p?->getPwClass(), $date);
			$payRate = PayRateService::onDate($pay[$pid], $date);
			if (trim((string)$p?->getPwClass()) === '') {
				$rows[$k]['notes']['class'] = 'No prevailing-wage classification on the person (People tab)';
				continue;
			}
			if ($rate === null) {
				$rows[$k]['notes']['rate'] = 'No ' . $p->getPwClass() . ' rate on this job for ' . $date;
				continue;
			}
			if ($payRate === null) {
				$rows[$k]['notes']['pay'] = 'No pay rate for ' . $date . ' (Pay rates tab)';
				continue;
			}
			$perHour = $payRate->getPayType() === 'salary' ? (float)$payRate->getAmount() / PayRateService::YEAR_HOURS : (float)$payRate->getAmount();
			// 0.4.8: the benefit calculator's fringe credit when the person has benefit lines, else the typed value.
			$fringe = $this->benefits->fringeFor($pid, $date) ?? (float)$payRate->getBenefitPerHour();
			$s = self::shortfall((float)$rate->getBase(), (float)$rate->getFringe(), $perHour, $fringe);
			$rows[$k]['required'] = $s['required'];
			$rows[$k]['paid'] = round($s['paid'], 2);
			$rows[$k]['short'] = max((float)$rows[$k]['short'], $s['short']);
			$rows[$k]['owed'] = round($rows[$k]['owed'] + $s['short'] * $h, 2);
			if ($s['belowBase']) {
				$rows[$k]['notes']['base'] = 'Pay is below the base rate';
			}
		}
		foreach ($rows as &$r) {
			$r['hours'] = round($r['hours'], 2);
			$r['notes'] = array_values($r['notes']);
		}
		unset($r);
		$out = array_values($rows);
		usort($out, fn ($a, $b) => [(string)$a['job'], (string)$a['person']] <=> [(string)$b['job'], (string)$b['person']]);
		return $out;
	}

	/**
	 * One job's check for a date range.
	 *
	 * @return array{from: string, to: string, rows: list<array<string, mixed>>, siteHours: float, otherHours: float}
	 */
	public function checkJob(int $jobId, string $from, string $to): array {
		$list = array_values(array_filter($this->entries->findWhere(['job_id' => $jobId], 'work_date'),
			fn (Entry $e) => (string)$e->getWorkDate() >= $from && (string)$e->getWorkDate() <= $to));
		$site = $other = 0.0;
		foreach ($list as $e) {
			if ($e->getLocation() === 'site') {
				$site += (float)$e->getHours();
			} else {
				$other += (float)$e->getHours();
			}
		}
		return ['from' => $from, 'to' => $to, 'rows' => $this->checkEntries($list), 'siteHours' => round($site, 2), 'otherHours' => round($other, 2)];
	}

	private static function money(mixed $v): ?float {
		if ($v === null) {
			return null;
		}
		$s = str_replace([',', '$', ' '], '', trim((string)$v));
		return is_numeric($s) ? round((float)$s, 2) : null;
	}

	private function log(int $id, string $action, string $uid, array $data): void {
		$a = new Audit();
		$a->setEntity('pw_rate');
		$a->setEntityId($id);
		$a->setAction($action);
		$a->setUid($uid);
		$a->setData(json_encode($data) ?: null);
		$a->setCreatedAt($this->time->getTime());
		$this->audit->insert($a);
	}
}
