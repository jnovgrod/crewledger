<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Service;

use OCA\CrewLedger\Db\Audit;
use OCA\CrewLedger\Db\AuditMapper;
use OCA\CrewLedger\Db\Company;
use OCA\CrewLedger\Db\CompanyMapper;
use OCA\CrewLedger\Db\Entry;
use OCA\CrewLedger\Db\EntryMapper;
use OCA\CrewLedger\Db\Job;
use OCA\CrewLedger\Db\JobMapper;
use OCA\CrewLedger\Db\Period;
use OCA\CrewLedger\Db\PeriodMapper;
use OCA\CrewLedger\Db\Person;
use OCA\CrewLedger\Db\PersonMapper;
use OCA\CrewLedger\Export\OdsWriter;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;

/**
 * Reviewing time for a pay period, approving it, and closing the period into a payroll sheet.
 */
class ApprovalService {
	public const LONG_DAY = 12.0;
	public const OT_WEEK = 40.0;

	public function __construct(
		private CompanyMapper $companies,
		private PersonMapper $people,
		private JobMapper $jobs,
		private EntryMapper $entries,
		private PeriodMapper $periods,
		private AuditMapper $audit,
		private EntryService $entryService,
		private CrewService $crew,
		private TalkService $talk,
		private DeckService $deck,
		private IRootFolder $root,
		private ITimeFactory $time,
		private ?string $userId,
		private SignoffService $signoff,
		private PwService $pw,
		private PayRateService $rates,
		private ReportSheets $sheets,
		private OfficeCorrectionService $corrections,
		private ILockingProvider $locks,
	) {
	}

	/**
	 * Recent pay periods for a company, newest first.
	 *
	 * @return list<array{start: string, end: string, status: string, filePath: ?string}>
	 */
	public function periodList(Company $c, int $count = 8): array {
		$days = EntryRules::companyDays($c);
		$start = EntryRules::companyPeriodStart($this->entryService->today(), $c);
		$out = [];
		for ($i = 0; $i < $count; $i++) {
			$end = (new \DateTimeImmutable($start))->modify('+' . ($days - 1) . ' days')->format('Y-m-d');
			$p = $this->period($c, $start);
			$out[] = ['start' => $start, 'end' => $end, 'status' => $p?->getStatus() ?? 'open', 'filePath' => self::displayPath($p?->getFilePath())];
			$start = (new \DateTimeImmutable($start))->modify("-$days days")->format('Y-m-d');
		}
		return $out;
	}

	private function period(Company $c, string $start): ?Period {
		/** @var ?Period $p */
		$p = $this->periods->findOneWhere(['company_id' => $c->getId(), 'start_date' => $start]);
		return $p;
	}

	private function endOf(Company $c, string $start): string {
		return (new \DateTimeImmutable($start))->modify('+' . (EntryRules::companyDays($c) - 1) . ' days')->format('Y-m-d');
	}

	/** Stored paths are full ("/uid/files/CrewLedger/…"); show the part inside the user's Files. */
	public static function displayPath(?string $path): ?string {
		return $path === null ? null : (string)preg_replace('#^/[^/]+/files/#', '', $path);
	}

	/** @return list<Person> people paid by this company: its own, plus people from other companies who work for both */
	private function payees(Company $c): array {
		$own = $this->people->findWhere(['company_id' => $c->getId()], 'last_name');
		foreach ($this->people->findWhere(['multi_company' => true], 'last_name') as $p) {
			if ($p->getCompanyId() !== $c->getId()) {
				$own[] = $p;
			}
		}
		return $own;
	}

	/** @param list<Entry> $entries @return array<int, Job> */
	private function jobsFor(array $entries): array {
		$jobs = [];
		foreach ($entries as $e) {
			$jobs[$e->getJobId()] ??= $this->jobs->getById($e->getJobId());
		}
		return array_filter($jobs);
	}

	/**
	 * Everything the approvals screen needs for one company and pay period.
	 *
	 * @return array<string, mixed>
	 */
	/**
	 * The entries this company pays for in a period (someone who works for both companies is paid by
	 * each for its own work: only this company's share).
	 *
	 * @return array{0: list<Person>, 1: list<Entry>, 2: array<int, Job>}
	 */
	private function payEntries(Company $c, string $start, string $end): array {
		$people = $this->payees($c);
		$byId = [];
		foreach ($people as $p) {
			$byId[$p->getId()] = $p;
		}
		$entries = $this->entries->findForPeople(array_keys($byId), $start, $end);
		$jobs = $this->jobsFor($entries);
		$entries = array_values(array_filter($entries, fn (Entry $e) => EntryRules::payCompanyId($byId[$e->getPersonId()], $jobs[$e->getJobId()] ?? null, $e->getWorkDate()) === $c->getId()));
		return [$people, $entries, $jobs];
	}

	public function review(Company $c, string $start): array {
		$end = $this->endOf($c, $start);
		[$people, $entries, $jobs] = $this->payEntries($c, $start, $end);

		$dayTotals = [];
		foreach ($entries as $e) {
			$k = $e->getPersonId() . '|' . $e->getWorkDate();
			$dayTotals[$k] = ($dayTotals[$k] ?? 0) + (float)$e->getHours();
		}

		$crewInfo = $this->crew->info(array_values(array_filter(array_map(fn (Entry $e) => $e->getCrewDayId(), $entries))));
		$sheetsPerDay = [];
		foreach ($entries as $e) {
			if ($e->getCrewDayId() !== null) {
				// Lines of one sheet count as one sheet.
				$sheetsPerDay[$e->getPersonId() . '|' . $e->getWorkDate()][$crewInfo[$e->getCrewDayId()]['sheetId'] ?? $e->getCrewDayId()] = true;
			}
		}

		// Office corrections (0.7.4): marked on the entry; removed ones listed under the person.
		$changed = $this->corrections->latestFor(array_map(fn (Entry $e) => (int)$e->getId(), $entries));
		$removed = $this->corrections->removedFor(array_map(fn ($p) => (int)$p->getId(), $people), $start, $end);
		$rows = [];
		foreach ($people as $p) {
			$hasTime = (bool)array_filter($entries, fn (Entry $e) => $e->getPersonId() === $p->getId());
			$visiting = $p->getCompanyId() !== $c->getId();
			if (((!$p->getActive() || !$p->getOnPayroll()) || $visiting) && !$hasTime) {
				continue;
			}
			$mine = array_values(array_filter($entries, fn (Entry $e) => $e->getPersonId() === $p->getId()));
			$list = [];
			foreach ($mine as $e) {
				$job = $jobs[$e->getJobId()] ?? null;
				$row = $e->jsonSerialize();
				$row['job'] = $job?->jsonSerialize();
				$row['jobWhat'] = JobName::what($job, $job ? $this->entryService->company((int)$job->getCompanyId())?->getCode() : null);
				$quote = $e->getQuoteId() !== null ? $this->jobs->getById((int)$e->getQuoteId()) : null;
				$row['quoteNumber'] = $quote?->getNumber();
				$key = $e->getPersonId() . '|' . $e->getWorkDate();
				$row['flags'] = $this->flags($e, $job, $dayTotals[$key]);
				if ($p->getUid() !== null && $p->getUid() === $this->userId) {
					$row['flags'][] = 'Your own time';
				}
				$row['crew'] = $e->getCrewDayId() !== null ? ($crewInfo[$e->getCrewDayId()] ?? null) : null;
				$row['officeChange'] = $changed[(int)$e->getId()] ?? null;
				if ($e->getCrewDayId() !== null && count($sheetsPerDay[$key] ?? []) > 1) {
					$row['flags'][] = 'On ' . count($sheetsPerDay[$key]) . ' crew sheets this day';
				}
				$list[] = $row;
			}
			$pay = self::payFor($mine, $jobs);
			$personFlags = [];
			if ($mine === [] && $p->getOnPayroll() && $p->getActive()) {
				$personFlags[] = 'No time entered this period';
			}
			if ($p->getMultiCompany()) {
				$personFlags[] = 'Works for both companies: this sheet has only ' . $c->getCode() . '’s hours; overtime here counts them alone';
			}
			$rows[] = [
				'person' => $p->jsonSerialize(),
				'entries' => $list,
				'totals' => $pay,
				'flags' => $personFlags,
				'removed' => array_values(array_filter($removed, fn ($r) => $r['personId'] === (int)$p->getId())),
			];
		}
		// Crew sheets in this period, each approved or sent back as one (0.7.1).
		$sheets = [];
		foreach ($rows as $r) {
			foreach ($r['entries'] as $row) {
				if ($row['crew'] === null) {
					continue;
				}
				$k = (string)$row['crew']['sheetId'];
				$sheets[$k] ??= ['sheetId' => (int)$k, 'foreman' => $row['crew']['foreman'], 'date' => $row['workDate'], 'jobs' => [], 'jobLabels' => [], 'people' => [],
					'hours' => 0.0, 'entryIds' => [], 'statuses' => [], 'flags' => [], 'reviewNote' => null];
				$sheets[$k]['jobs'][$row['job']['number'] ?? '?'] = true;
				$sheets[$k]['jobLabels'][trim(($row['job']['number'] ?? '?') . ' ' . $row['jobWhat'])] = $row['job']['id'] ?? null;
				$sheets[$k]['people'][$r['person']['displayName'] ?? '?'] = true;
				$sheets[$k]['hours'] += (float)$row['hours'];
				$sheets[$k]['entryIds'][] = (int)$row['id'];
				$sheets[$k]['statuses'][(string)$row['status']] = true;
				foreach ($row['flags'] as $f) {
					$sheets[$k]['flags'][$f] = true;
				}
				$sheets[$k]['reviewNote'] ??= $row['reviewNote'] ?? null;
			}
		}
		$sheets = array_values(array_map(function ($x) {
			$st = array_keys($x['statuses']);
			$x['status'] = count($st) === 1 ? $st[0] : (in_array('sent_back', $st, true) ? 'sent_back' : (in_array('pending_reopen', $st, true) ? 'pending_reopen' : 'submitted'));
			$x['jobs'] = array_keys($x['jobs']);
			$x['jobIds'] = array_values($x['jobLabels']); // same order as the labels (0.8.13)
			$x['jobLabels'] = array_map('strval', array_keys($x['jobLabels']));
			$x['people'] = array_keys($x['people']);
			$x['flags'] = array_keys($x['flags']);
			$x['hours'] = round($x['hours'], 2);
			unset($x['statuses']);
			return $x;
		}, $sheets));
		usort($sheets, fn ($a, $b) => [$a['date'], (string)$a['foreman']] <=> [$b['date'], (string)$b['foreman']]);
		$period = $this->period($c, $start);
		// Time off booked for days still to come (0.8.1): in this period, and after it.
		$today = $this->entryService->today();
		$toCome = [];
		foreach ($rows as $r) {
			foreach ($r['entries'] as $row) {
				if ($row['workDate'] > $today && ($row['job']['kind'] ?? '') === 'timeoff') {
					$toCome[] = ($r['person']['displayName'] ?? '?') . ' ' . $row['workDate'] . ' ' . PtoService::shown($row['job']['number']) . ' ' . (float)$row['hours'] . ' h';
				}
			}
		}
		return [
			'toCome' => $toCome,
			'ahead' => $this->ahead($c, max($end, $today)),
			'sheets' => $sheets,
			'company' => $c->jsonSerialize(),
			'start' => $start,
			'end' => $end,
			'status' => $period?->getStatus() ?? 'open',
			'filePath' => self::displayPath($period?->getFilePath()),
			'signoff' => $this->signoffInfo($c, $start, $end, $period),
			'people' => $rows,
			'counts' => [
				'submitted' => count(array_filter($entries, fn (Entry $e) => $e->getStatus() === 'submitted')),
				'approved' => count(array_filter($entries, fn (Entry $e) => $e->getStatus() === 'approved')),
				'sentBack' => count(array_filter($entries, fn (Entry $e) => $e->getStatus() === 'sent_back')),
				'pending' => count(array_filter($entries, fn (Entry $e) => $e->getStatus() === 'pending_reopen')),
			],
		];
	}

	/**
	 * Time off already entered for days after a date (0.8.1), so the office can see and correct it before
	 * its pay period comes up. It's approved with its pay period.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function ahead(Company $c, string $after): array {
		$people = [];
		foreach ($this->people->findWhere(['company_id' => $c->getId()], 'last_name') as $p) {
			$people[(int)$p->getId()] = $p;
		}
		$out = [];
		foreach ($this->entries->findForPeople(array_keys($people), (new \DateTimeImmutable($after))->modify('+1 day')->format('Y-m-d'), EntryRules::timeOffUntil($this->entryService->today())) as $e) {
			$job = $this->jobs->getById((int)$e->getJobId());
			$out[] = $e->jsonSerialize() + ['job' => $job?->jsonSerialize(), 'person' => $people[(int)$e->getPersonId()]->jsonSerialize()];
		}
		usort($out, fn ($a, $b) => [$a['workDate'], $a['person']['displayName']] <=> [$b['workDate'], $b['person']['displayName']]);
		return $out;
	}

	/** @return list<string> */
	private function flags(Entry $e, ?Job $job, float $dayTotal): array {
		$f = [];
		if ($e->getStatus() === 'pending_reopen') {
			$tags = ['added' => 'added work', 'warranty' => 'warranty or callback', 'rework' => 'rework'];
			$f[] = 'Closed job' . ($e->getTag() ? ' · ' . ($tags[$e->getTag()] ?? $e->getTag()) : '');
		}
		if ($dayTotal > self::LONG_DAY) {
			$f[] = 'Long day: ' . rtrim(rtrim(number_format($dayTotal, 2), '0'), '.') . ' h';
		}
		if ($job !== null && $job->getKind() === 'quote' && $job->getStatus() !== 'open') {
			$f[] = 'Quote is ' . $job->getStatus();
		}
		return $f;
	}

	/**
	 * Pay totals. Overtime is hours worked over 40 in a Monday–Sunday week; PTO, holiday and unpaid time off don't count
	 * toward it. Total is paid hours; unpaid time off is kept apart (0.4.6).
	 *
	 * @param list<Entry> $entries one person's entries
	 * @param array<int, Job> $jobs
	 * @return array{regular: float, overtime: float, vacation: float, holiday: float, total: float, unpaid: float, unpaidDays: int, byState: array<string, array{shop: float, site: float}>}
	 */
	public static function payFor(array $entries, array $jobs): array {
		$weeks = [];
		$vac = $hol = $unpaid = 0.0;
		$byState = $dayOff = [];
		foreach ($entries as $e) {
			$job = $jobs[$e->getJobId()] ?? null;
			$h = (float)$e->getHours();
			$bucket = PtoService::bucket($job);
			if ($bucket !== null) {
				// PTO (VAC) and holiday are paid; unpaid time off (UNP) is listed but not paid.
				if ($bucket === 'holiday') {
					$hol += $h;
				} elseif ($bucket === 'unpaid') {
					$unpaid += $h;
					if ($h == 0.0) {
						$dayOff[(string)$e->getWorkDate()] = true; // a day off without pay entered with 0 hours
					}
				} else {
					$vac += $h;
				}
				continue;
			}
			$w = EntryRules::weekStart($e->getWorkDate());
			$weeks[$w] = ($weeks[$w] ?? 0) + $h;
			$st = $e->getLocState() ?: '—';
			$byState[$st] ??= ['shop' => 0.0, 'site' => 0.0];
			$byState[$st][$e->getLocation() === 'site' ? 'site' : 'shop'] += $h;
		}
		$reg = $ot = 0.0;
		foreach ($weeks as $hours) {
			$reg += min($hours, self::OT_WEEK);
			$ot += max(0, $hours - self::OT_WEEK);
		}
		ksort($byState);
		return ['regular' => $reg, 'overtime' => $ot, 'vacation' => $vac, 'holiday' => $hol, 'total' => $reg + $ot + $vac + $hol, 'unpaid' => $unpaid, 'unpaidDays' => count($dayOff), 'byState' => $byState];
	}

	private function editable(Entry $e): ?string {
		$person = $this->people->getById($e->getPersonId());
		$payer = $person ? EntryRules::payCompanyId($person, $this->jobs->getById($e->getJobId()), $e->getWorkDate()) : null;
		$company = $payer !== null ? $this->companies->getById($payer) : null;
		if ($this->entryService->isPeriodClosed($company, $e->getWorkDate())) {
			return 'That pay period is closed. Reopen it first.';
		}
		return null;
	}

	/**
	 * The entries to act on for one picked entry: itself, or every entry on its crew sheet
	 * (0.7.1: crew sheets are approved, sent back and un-approved as one).
	 *
	 * @return array{0: list<Entry>, 1: ?string} [entries, "foreman's crew sheet on date" or null]
	 */
	private function group(Entry $e): array {
		if ($e->getCrewDayId() === null) {
			return [[$e], null];
		}
		$out = [];
		foreach ($this->crew->sheetEntryIds((int)$e->getCrewDayId()) as $id) {
			$x = $this->entries->getById($id);
			if ($x !== null) {
				$out[] = $x;
			}
		}
		$info = $this->crew->info([(int)$e->getCrewDayId()])[(int)$e->getCrewDayId()] ?? null;
		return [$out ?: [$e], ($info['foreman'] ?? 'The foreman') . '’s crew sheet for ' . $e->getWorkDate()];
	}

	/**
	 * @param list<int> $ids
	 * @return array{approved: int, skipped: list<string>}
	 */
	public function approve(array $ids, string $uid, array $revisions = []): array {
		$n = 0;
		$skipped = [];
		$done = [];
		foreach ($ids as $id) {
			if (isset($done[(int)$id])) {
				continue;
			}
			/** @var ?Entry $e */
			$e = $this->entries->getById((int)$id);
			if ($e === null) {
				continue;
			}
			[$group, $sheet] = $this->group($e);
			foreach ($group as $x) {
				$done[(int)$x->getId()] = true;
			}
			// All or nothing: a sheet with a line that can't be approved stays as it is.
			$why = null;
			foreach ($group as $x) {
				if (!in_array($x->getStatus(), ['submitted', 'approved'], true)) {
					$why = $sheet === null ? "#{$x->getId()} is " . str_replace('_', ' ', (string)$x->getStatus())
						: 'a line on it is ' . str_replace(['pending_reopen', 'sent_back', '_'], ['held on a closed job', 'sent back', ' '], (string)$x->getStatus());
					break;
				}
				if ($x->getStatus() === 'submitted' && ($err = $this->editable($x))) {
					$why = $err;
					break;
				}
				// CL-003: optimistic concurrency.
				if (isset($revisions[(int)$x->getId()]) && (int)$revisions[(int)$x->getId()] !== (int)$x->getRevision()) {
					$why = 'entry #' . $x->getId() . ' was changed since you loaded it; please reload';
					break;
				}
			}
			if ($why !== null) {
				$skipped[] = $sheet === null ? $why : $sheet . ' wasn’t approved: ' . $why . '.';
				continue;
			}
			foreach ($group as $x) {
				if ($x->getStatus() !== 'submitted') {
					continue;
				}
				$x->setStatus('approved');
				$x->setReviewNote(null);
				$x->setReviewedBy($uid);
				$x->setReviewedAt($this->time->getTime());
				$x->setRevision(((int)$x->getRevision()) + 1);
				$this->entries->update($x);
				$this->log('entry', $x->getId(), 'approve', $sheet, $uid);
				$n++;
			}
		}
		return ['approved' => $n, 'skipped' => array_values(array_unique($skipped))];
	}

	/** @return list<string> errors */
	public function sendBack(int $id, string $note, string $uid, ?int $revision = null): array {
		$note = trim($note);
		if ($note === '') {
			return ['Say what needs fixing.'];
		}
		/** @var ?Entry $e */
		$e = $this->entries->getById($id);
		if ($e === null) {
			return ['That entry no longer exists.'];
		}
		// CL-003: optimistic concurrency.
		if ($revision !== null && $revision !== (int)$e->getRevision()) {
			return ['This entry was changed since you loaded it. Please reload and try again.'];
		}
		[$group, $sheet] = $this->group($e);
		foreach ($group as $x) {
			if ($err = $this->editable($x)) {
				return [$sheet === null ? $err : $sheet . ' has a line in a closed pay period. ' . $err];
			}
		}
		foreach ($group as $x) {
			if ($x->getStatus() === 'pending_reopen') {
				continue;
			}
			$x->setStatus('sent_back');
			$x->setReviewNote(mb_substr($note, 0, 500));
			$x->setReviewedBy($uid);
			$x->setReviewedAt($this->time->getTime());
			$x->setRevision(((int)$x->getRevision()) + 1);
			$this->entries->update($x);
			$this->log('entry', (int)$x->getId(), 'send_back', $note, $uid);
		}
		return [];
	}

	/**
	 * Undo an approval so the entry (or its whole crew sheet) can be sent back or fixed.
	 *
	 * @return list<string> errors
	 */
	public function unapprove(int $id, string $uid, ?int $revision = null): array {
		/** @var ?Entry $e */
		$e = $this->entries->getById($id);
		if ($e === null || $e->getStatus() !== 'approved') {
			return ['Only approved entries can be un-approved.'];
		}
		// CL-003: optimistic concurrency.
		if ($revision !== null && $revision !== (int)$e->getRevision()) {
			return ['This entry was changed since you loaded it. Please reload and try again.'];
		}
		[$group, $sheet] = $this->group($e);
		foreach ($group as $x) {
			if ($x->getStatus() === 'approved' && ($err = $this->editable($x))) {
				return [$sheet === null ? $err : $sheet . ' has a line in a closed pay period. ' . $err];
			}
		}
		foreach ($group as $x) {
			if ($x->getStatus() !== 'approved') {
				continue;
			}
			$x->setStatus('submitted');
			$x->setReviewedBy(null);
			$x->setReviewedAt(null);
			$x->setRevision(((int)$x->getRevision()) + 1);
			$this->entries->update($x);
			$this->log('entry', (int)$x->getId(), 'unapprove', $sheet, $uid);
		}
		return [];
	}

	/**
	 * Reopen a closed job: it shows in pickers again and held hours become normal submitted hours.
	 */
	public function reopenJob(int $jobId, string $uid): int {
		/** @var ?Job $job */
		$job = $this->jobs->getById($jobId);
		if ($job === null) {
			return 0;
		}
		$before = $job->getStatus();
		$job->setStatus('open');
		$job->setClosedAt(null);
		$job = $this->jobs->update($job);
		$this->talk->jobChanged($job);
		$this->deck->jobStatusChanged($job, $before);
		$n = 0;
		foreach ($this->entries->findWhere(['job_id' => $jobId, 'status' => 'pending_reopen']) as $e) {
			$e->setStatus('submitted');
			$this->entries->update($e);
			$n++;
		}
		$this->log('job', $jobId, 'reopen', "$n held entries released", $uid);
		return $n;
	}

	/**
	 * The sales rep sign-off sheet for the period: hours on the rep's jobs, and once closed the sheet
	 * and whether it's signed (0.4.6).
	 *
	 * @return ?array<string, mixed> null when the company has no sales rep jobs with hours in the period
	 */
	private function signoffInfo(Company $c, string $start, string $end, ?Period $p): ?array {
		$rows = $this->signoff->rows($c, $start, $end);
		if ($rows === [] && !$p?->getSignoffPath()) {
			return null;
		}
		return [
			'repName' => SignoffService::repName($c),
			'hours' => round(array_sum(array_column($rows, 'hours')), 2),
			'jobs' => array_values(array_unique(array_column($rows, 'job'))),
			'path' => self::displayPath($p?->getSignoffPath()),
			'signedAt' => $p?->getSignoffSignedAt(),
			'signedBy' => $p?->getSignoffSignedBy(),
			'scanPath' => self::displayPath($p?->getSignoffScanPath()),
		];
	}

	public function periodRow(Company $c, string $start): ?Period {
		return $this->period($c, $start);
	}

	/**
	 * @return array{errors: list<string>, filePath: ?string}
	 */
	public function close(Company $c, string $start, string $uid, bool $early = false): array {
		if (!EntryRules::isPeriodStart($start, $c)) {
			return ['errors' => ['That isn’t the first day of one of this company’s pay periods.'], 'filePath' => null];
		}
		if ($start > $this->entryService->today()) {
			return ['errors' => ['That pay period hasn’t started yet.'], 'filePath' => null];
		}
		$lock = 'crewledger/close/' . $c->getId() . '/' . $start;
		try {
			$this->locks->acquireLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
		} catch (LockedException) {
			return ['errors' => ['This pay period is already being closed.'], 'filePath' => null];
		}
		try {
			return $this->doClose($c, $start, $uid, $early);
		} finally {
			$this->locks->releaseLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}

	/** Period close, under exclusive lock. */
	private function doClose(Company $c, string $start, string $uid, bool $early): array {
		$review = $this->review($c, $start);
		if ($review['status'] === 'closed') {
			return ['errors' => ['This pay period is already closed.'], 'filePath' => null];
		}
		$open = $review['counts']['submitted'] + $review['counts']['sentBack'] + $review['counts']['pending'];
		if ($open > 0) {
			return ['errors' => ["$open entries still need approval before this period can close."], 'filePath' => null];
		}
		$end = $review['end'];
		// Closing before the period's last day is over has to be confirmed (decided 2026-12-20, 0.7.4).
		$today = $this->entryService->today();
		if (!$early && $today <= $end) {
			$days = (int)(new \DateTimeImmutable($today))->diff(new \DateTimeImmutable($end))->format('%a') + 1;
			return ['errors' => ["This pay period runs until {$end}, " . ($days === 1 ? 'today' : "{$days} more days counting today") . '. ' . ($review['toCome'] !== [] ? 'Time off still to come will be on this payroll sheet: ' . implode('; ', $review['toCome']) . '. ' : '') . 'Close it anyway?'], 'filePath' => null, 'early' => true];
		}
		// Company codes are limited to letters, numbers, - and _ on save; strip anything else here too.
		$code = (string)preg_replace('/[^A-Za-z0-9_-]/', '', (string)$c->getCode()) ?: 'company';
		$name = "{$code} payroll {$start} to {$end}.ods";
		// Payroll sheets go to the payroll reports folder › company › year (decided 2026-12-19, 0.7.2);
		// without one the closer's own Files › CrewLedger/Payroll, as before, with a note.
		$folder = null;
		$folderNote = null;
		$pf = $this->sheets->payrollFolder($uid);
		if ($pf['folder'] !== null) {
			try {
				$folder = $pf['folder'];
				foreach ([$code, substr($start, 0, 4)] as $part) {
					$node = $folder->nodeExists($part) ? $folder->get($part) : $folder->newFolder($part);
					if (!$node instanceof Folder) {
						throw new \RuntimeException("“{$part}” in the payroll reports folder isn’t a folder");
					}
					$folder = $node;
				}
			} catch (\Throwable $ex) {
				$folder = null;
				$folderNote = $ex instanceof \RuntimeException ? $ex->getMessage() : 'the payroll reports folder couldn’t take the file';
			}
		} else {
			$folderNote = $pf['note'];
		}
		if ($folder === null) {
			try {
				$folder = $this->folder($uid, 'CrewLedger/Payroll');
			} catch (\RuntimeException $ex) {
				return ['errors' => [$ex->getMessage()], 'filePath' => null];
			}
		}
		// Prevailing-wage check (05): site hours on prevailing jobs against the jobs' rates. It shows pay,
		// so it's only worked out when the person closing sees pay rates.
		[, $payEntries] = $this->payEntries($c, $start, $end);
		$pwRows = $this->pw->checkEntries($payEntries);
		$seesRates = $this->rates->canSee($uid);
		$content = $this->sheet($c, $review, $pwRows, $seesRates)->toString();
		if ($folder->nodeExists($name)) {
			$folder->get($name)->putContent($content);
		} else {
			$folder->newFile($name, $content);
		}
		$path = $folder->getPath() . '/' . $name;
		$signoffPath = $this->signoff->writeAtClose($c, $start, $end, $folder);

		$p = $this->period($c, $start);
		$isNew = $p === null;
		$p ??= new Period();
		$p->setCompanyId($c->getId());
		$p->setStartDate($start);
		$p->setEndDate($end);
		$p->setStatus('closed');
		$p->setClosedAt($this->time->getTime());
		$p->setFilePath($path);
		$p->setSignoffPath($signoffPath);
		$p->setSignoffSignedAt(null);
		$p->setSignoffSignedBy(null);
		$p->setSignoffScanPath(null);
		$p = $isNew ? $this->periods->insert($p) : $this->periods->update($p);
		$this->log('period', $p->getId(), 'close', null, $uid, $path);
		return ['errors' => [], 'filePath' => self::displayPath($path),
			'note' => $folderNote === null ? null : 'Saved in your own Files › CrewLedger/Payroll: ' . $folderNote . '.'];
	}

	/**
	 * @return list<string> errors
	 */
	public function reopen(Company $c, string $start, string $reason, string $uid): array {
		$reason = (string)EntryRules::cleanText($reason, 500);
		if ($reason === '') {
			return ['Give a reason for reopening.'];
		}
		if (!EntryRules::isPeriodStart($start, $c)) {
			return ['That isn’t the first day of one of this company’s pay periods.'];
		}
		$p = $this->period($c, $start);
		if ($p === null || $p->getStatus() !== 'closed') {
			return ['This pay period isn’t closed.'];
		}
		$old = $p->getFilePath();
		if ($old) {
			try {
				// The sheet lives in the Files of whoever closed the period, which may not be this approver.
				$node = $this->root->get($old);
				$replaced = preg_replace('/\.ods$/', ' (replaced ' . $this->entryService->today() . ').ods', $node->getName());
				$node = $node->move($node->getParent()->getPath() . '/' . $replaced);
				$p->setFilePath($node->getPath());
			} catch (NotFoundException|NotPermittedException) {
				// the sheet was moved or deleted; nothing to mark
			}
		}
		$this->signoff->atReopen($p, $this->entryService->today(), $uid);
		$p->setStatus('reopened');
		$this->periods->update($p);
		$this->log('period', $p->getId(), 'reopen', $reason, $uid, $old);
		return [];
	}

	/**
	 * The approver's own folder for payroll sheets. Refuses folders shared in from someone else,
	 * so payroll never lands in another person's storage.
	 *
	 * @throws \RuntimeException
	 */
	private function folder(string $uid, string $path): Folder {
		$folder = $this->root->getUserFolder($uid);
		foreach (explode('/', $path) as $part) {
			$node = $folder->nodeExists($part) ? $folder->get($part) : $folder->newFolder($part);
			if (!$node instanceof Folder || $node->isShared() || $node->getOwner()?->getUID() !== $uid) {
				throw new \RuntimeException("Your “{$part}” folder is shared from someone else or isn’t a folder. Rename it in Files, then close again.");
			}
			$folder = $node;
		}
		return $folder;
	}

	/** @param array<string, mixed> $review */
	public function sheet(Company $c, array $review, array $pwRows = [], bool $seesRates = false): OdsWriter {
		$b = fn ($v) => ['v' => $v, 'b' => true];
		$title = "{$c->getName()} payroll · {$review['start']} to {$review['end']}";
		$pay = [[$b($title)], [], array_map($b, ['Name', 'Pay type', 'Regular', 'Overtime', 'PTO', 'Holiday', 'Total', 'LWOP (unpaid)'])];
		$state = [[$b($title)], [], array_map($b, ['Name', 'State', 'Shop hours', 'Site hours', 'Total'])];
		$detail = [array_map($b, ['Name', 'Date', 'Job', 'What', 'Hours', 'Where', 'Town', 'State', 'Work done', 'Approved by', 'Office change'])];
		$removedRows = [];
		$hasSalaried = false;
		$sum = ['regular' => 0.0, 'overtime' => 0.0, 'vacation' => 0.0, 'holiday' => 0.0, 'total' => 0.0, 'unpaid' => 0.0];
		foreach ($review['people'] as $row) {
			$p = $row['person'];
			if ($row['entries'] === [] || !$p['onPayroll']) {
				continue;
			}
			$t = $row['totals'];
			if (($p['payType'] ?? '') === 'salary') {
				// Salaried: paid their salary, so no hours (decided 2026-12-20, 0.7.4); time off still shows.
				$hasSalaried = true;
				$pay[] = [$p['displayName'], 'Salary', '–', '–', $t['vacation'] ?: '–', $t['holiday'] ?: '–', '–', self::unpaidText($t)];
				foreach (['vacation', 'holiday', 'unpaid'] as $k) {
					$sum[$k] += $t[$k];
				}
			} else {
				$pay[] = [$p['displayName'], $p['payType'] ? ucfirst($p['payType']) : '', $t['regular'], $t['overtime'], $t['vacation'], $t['holiday'], $t['total'], self::unpaidText($t)];
				foreach ($sum as $k => $v) {
					$sum[$k] += $t[$k];
				}
			}
			foreach ($t['byState'] as $st => $h) {
				$state[] = [$p['displayName'], $st, $h['shop'], $h['site'], $h['shop'] + $h['site']];
			}
			foreach ($row['entries'] as $e) {
				$detail[] = [$p['displayName'], $e['workDate'], trim(PtoService::shown($e['job']['number'] ?? '') . (($e['quoteNumber'] ?? null) && ($e['job']['kind'] ?? '') === 'overhead' ? ' · ' . $e['quoteNumber'] : '')), $e['jobWhat'], (float)$e['hours'],
					$e['location'], $e['locPlace'], $e['locState'], $e['note'], $e['reviewedBy'],
					($e['officeChange'] ?? null) ? self::changeText($e['officeChange']) : ''];
			}
			foreach ($row['removed'] ?? [] as $r) {
				$removedRows[] = [$p['displayName'], $r['workDate'], $r['before']['job'] ?? '', '', (float)($r['before']['hours'] ?? 0), $r['before']['location'] ?? '', '', '', $r['before']['note'] ?? '', '', self::changeText($r)];
			}
		}
		if ($removedRows !== []) {
			$detail[] = [];
			$detail[] = [$b('Removed by the office (not counted)')];
			$detail = array_merge($detail, $removedRows);
		}
		$pay[] = [$b('Total'), '', $b($sum['regular']), $b($sum['overtime']), $b($sum['vacation']), $b($sum['holiday']), $b($sum['total']), $sum['unpaid'] ? $b($sum['unpaid']) : ''];
		$pay[] = [];
		$pay[] = ['Overtime is hours worked over 40 in a Monday–Sunday week. PTO (vacation or sick), holiday and LWOP (time off without pay) are not counted toward overtime.'];
		$pay[] = ['Total is paid hours. LWOP is listed for the record and not included in Total.'];
		if ($hasSalaried) {
			$pay[] = ['Salaried people are paid their salary: no hours are shown, and the hour totals are hourly people only. Their PTO, holiday and LWOP still show.'];
		}
		$state[] = [];
		$state[] = ['Hours worked by the state where the work was done (PTO, holiday and LWOP not included), for workers’ comp and withholding.'];
		$w = new OdsWriter();
		$w->addSheet('Payroll', $pay, ['5cm', '2.5cm', '2.5cm', '2.5cm', '2.5cm', '2.5cm', '2.5cm', '3.5cm']);
		$w->addSheet('By state', $state, ['5cm', '2cm', '3cm', '3cm', '3cm']);
		$w->addSheet('Detail', $detail, ['4.5cm', '2.5cm', '2.5cm', '4.5cm', '2cm', '2cm', '3cm', '1.5cm', '9cm', '2.5cm', '9cm']);
		if ($pwRows !== []) {
			$pw = [[$b($title . ' · prevailing wage')], []];
			if ($seesRates) {
				$pw[] = array_map($b, ['Name', 'Job', 'Classification', 'Site hours', 'Required / h (base + fringe)', 'Paid / h (pay + benefits)', 'Short / h', 'Extra owed', 'Notes']);
				$owed = 0.0;
				foreach ($pwRows as $r) {
					$pw[] = [$r['person'], $r['job'], $r['classification'] ?? '', $r['hours'], $r['required'] ?? '', $r['paid'] ?? '', $r['short'] ?? '', $r['owed'] ?: '', implode('; ', $r['notes'])];
					$owed += $r['owed'];
				}
				$pw[] = [$b('Total extra owed'), '', '', '', '', '', '', $b(round($owed, 2)), ''];
				$pw[] = [];
				$pw[] = ['Site hours on prevailing-wage jobs. Pay above the base rate counts toward fringe; any shortfall below base + fringe is extra cash owed for those hours. Overtime premiums aren’t included here.'];
			} else {
				$pw[] = array_map($b, ['Name', 'Job', 'Classification', 'Site hours', 'Notes']);
				foreach ($pwRows as $r) {
					$pw[] = [$r['person'], $r['job'], $r['classification'] ?? '', $r['hours'], ''];
				}
				$pw[] = [];
				$pw[] = ['The pay check against prevailing-wage rates is left out: this period was closed by someone who doesn’t see pay rates.'];
			}
			$w->addSheet('Prevailing wage', $pw, ['4.5cm', '2.5cm', '3.5cm', '2.5cm', '4cm', '4cm', '2.5cm', '2.5cm', '8cm']);
		}
		return $w;
	}

	/** @param array<string, mixed> $c an office change */
	/** LWOP on the payroll sheet: its hours, and the days entered with 0 hours. @param array<string, mixed> $t */
	private static function unpaidText(array $t): float|string {
		$n = (int)($t['unpaidDays'] ?? 0);
		$days = $n === 0 ? '' : $n . ($n === 1 ? ' day' : ' days');
		return $t['unpaid'] && $days !== '' ? (float)$t['unpaid'] . ' h + ' . $days : ($t['unpaid'] ?: $days);
	}

	private static function changeText(array $c): string {
		$what = ['add' => 'Added', 'change' => 'Changed', 'remove' => 'Removed'][$c['action']] ?? 'Changed';
		return $what . ' by ' . ($c['changedByName'] ?? $c['changedBy']) . ' ' . date('Y-m-d', (int)$c['changedAt']) . ': ' . $c['reason']
			. ($c['seenAt'] ? ' (seen ' . date('Y-m-d', (int)$c['seenAt']) . ')' : ' (not seen yet)');
	}

	private function log(string $entity, int $id, string $action, ?string $reason, string $uid, ?string $data = null): void {
		$a = new Audit();
		$a->setEntity($entity);
		$a->setEntityId($id);
		$a->setAction($action);
		$a->setReason($reason);
		$a->setUid($uid);
		$a->setData($data);
		$a->setCreatedAt($this->time->getTime());
		$this->audit->insert($a);
	}
}
