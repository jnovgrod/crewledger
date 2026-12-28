<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Service;

use OCA\CrewLedger\Db\Audit;
use OCA\CrewLedger\Db\AuditMapper;
use OCA\CrewLedger\Db\Entry;
use OCA\CrewLedger\Db\EntryMapper;
use OCA\CrewLedger\Db\JobMapper;
use OCA\CrewLedger\Db\OfficeChange;
use OCA\CrewLedger\Db\OfficeChangeMapper;
use OCA\CrewLedger\Db\Person;
use OCA\CrewLedger\Db\PersonMapper;
use OCP\AppFramework\Utility\ITimeFactory;

/**
 * Office corrections (decided 2026-12-20, 0.7.4): an approver adds, changes or removes anyone's hours,
 * crew-sheet lines included. A reason is required; the hours count as approved by whoever changed them;
 * the person sees each change on their phone with a Seen button (recorded, never holding up payroll);
 * the payroll sheet's Detail tab marks changed lines. Closed pay periods must be reopened first.
 * Callers check that the user is an approver.
 */
class OfficeCorrectionService {
	public const MAX_REASON = 255;
	/** Changes the phone shows: every one not seen yet, and seen ones from the last this-many days. */
	public const SHOW_DAYS = 30;

	public function __construct(
		private EntryService $es,
		private EntryMapper $entries,
		private OfficeChangeMapper $changes,
		private PersonMapper $people,
		private JobMapper $jobs,
		private AuditMapper $audit,
		private ITimeFactory $time,
	) {
	}

	/**
	 * Hours for someone, added by the office.
	 *
	 * @param array<string, mixed> $d workDate, jobId, hours, note, location (shop|site), sitePlace, siteState, siteCounty, reason
	 * @return array{entry: ?array<string, mixed>, errors: list<string>}
	 */
	public function add(int $personId, string $uid, array $d): array {
		$person = $this->people->getById($personId);
		if ($person === null) {
			return ['entry' => null, 'errors' => ['Unknown person.']];
		}
		$reason = $this->reason($d);
		$v = $this->values($person, null, $d);
		if ($reason === null && PtoService::bucket($this->jobs->getById($v['jobId'])) === 'unpaid') {
			$reason = 'LWOP, no reason given'; // adding time off without pay needs no explanation (0.8.4)
		}
		$errors = array_merge($reason === null ? ['Say why the office is adding these hours.'] : [], $v['errors']);
		if ($errors !== []) {
			return ['entry' => null, 'errors' => $errors];
		}
		$now = $this->time->getTime();
		$e = new Entry();
		$e->setPersonId((int)$person->getId());
		$this->apply($e, $v, $uid, $now);
		$e->setEnteredBy($uid);
		$e->setCreatedAt($now);
		$e = $this->entries->insert($e);
		$this->record($person, $e, 'add', null, $this->snap($e), (string)$reason, $uid, $now);
		return ['entry' => $e->jsonSerialize(), 'errors' => []];
	}

	/**
	 * Change any of an entry's date, job, hours, where or note. A crew-sheet line whose date, job or
	 * where changes is taken off the crew sheet (it no longer matches the sheet's line).
	 *
	 * @param array<string, mixed> $d as for add(); a missing key keeps what the entry has
	 * @return array{entry: ?array<string, mixed>, errors: list<string>}
	 */
	public function change(int $entryId, string $uid, array $d): array {
		$e = $this->entries->getById($entryId);
		$person = $e === null ? null : $this->people->getById((int)$e->getPersonId());
		if ($e === null || $person === null) {
			return ['entry' => null, 'errors' => ['That entry isn’t there any more.']];
		}
		$reason = $this->reason($d);
		$errors = $reason === null ? ['Say why the office is changing these hours.'] : [];
		if ($this->closedWhere($person, $e)) {
			$errors[] = 'Those hours are in a closed pay period. Reopen it first.';
		}
		$v = $this->values($person, $e, $d);
		$errors = array_merge($errors, $v['errors']);
		if ($errors !== []) {
			return ['entry' => null, 'errors' => $errors];
		}
		$before = $this->snap($e);
		$moved = $e->getCrewDayId() !== null
			&& ($v['workDate'] !== $e->getWorkDate() || $v['jobId'] !== (int)$e->getJobId() || $v['location'] !== $e->getLocation()
				|| $v['place'] !== $e->getLocPlace() || $v['state'] !== $e->getLocState());
		if ($moved) {
			$e->setCrewDayId(null);
		}
		$now = $this->time->getTime();
		$this->apply($e, $v, $uid, $now);
		$e->setRevision(((int)$e->getRevision()) + 1);
		$e = $this->entries->update($e);
		$after = $this->snap($e) + ($moved ? ['offCrewSheet' => true] : []);
		if ($before === $this->snap($e) && !$moved) {
			return ['entry' => null, 'errors' => ['Nothing changed.']];
		}
		$this->record($person, $e, 'change', $before, $after, (string)$reason, $uid, $now);
		return ['entry' => $e->jsonSerialize(), 'errors' => []];
	}

	/** @return list<string> errors */
	public function remove(int $entryId, string $uid, string $reason): array {
		$e = $this->entries->getById($entryId);
		$person = $e === null ? null : $this->people->getById((int)$e->getPersonId());
		if ($e === null || $person === null) {
			return ['That entry isn’t there any more.'];
		}
		$r = $this->reason(['reason' => $reason]);
		$errors = $r === null ? ['Say why the office is removing these hours.'] : [];
		if ($this->closedWhere($person, $e)) {
			$errors[] = 'Those hours are in a closed pay period. Reopen it first.';
		}
		if ($errors !== []) {
			return $errors;
		}
		$before = $this->snap($e);
		$this->entries->delete($e);
		$this->record($person, $e, 'remove', $before, null, (string)$r, $uid, $this->time->getTime());
		return [];
	}

	/**
	 * For the person's phone: every change not seen yet, and those seen in the last SHOW_DAYS days.
	 *
	 * @return list<array<string, mixed>> newest first
	 */
	public function forPerson(Person $p): array {
		$cut = $this->time->getTime() - self::SHOW_DAYS * 86400;
		$out = [];
		foreach ($this->changes->findWhere(['person_id' => (int)$p->getId()], 'changed_at') as $c) {
			if ($c->getSeenAt() === null || $c->getChangedAt() >= $cut) {
				$out[] = $this->row($c);
			}
		}
		return array_reverse($out);
	}

	public function seen(Person $p, int $id): bool {
		$c = $this->changes->getById($id);
		if ($c === null || $c->getPersonId() !== (int)$p->getId()) {
			return false;
		}
		if ($c->getSeenAt() === null) {
			$c->setSeenAt($this->time->getTime());
			$this->changes->update($c);
			$this->log((int)$c->getId(), 'seen', null, (string)$p->getUid());
		}
		return true;
	}

	/**
	 * The latest office change per entry, for approvals and the payroll sheet's Detail tab.
	 *
	 * @param list<int> $entryIds
	 * @return array<int, array<string, mixed>> entry id => change
	 */
	public function latestFor(array $entryIds): array {
		$want = array_flip($entryIds);
		$out = [];
		if ($want === []) {
			return $out;
		}
		foreach ($this->changes->findWhere([], 'changed_at') as $c) {
			$id = $c->getEntryId();
			if ($id !== null && isset($want[$id]) && $c->getAction() !== 'remove') {
				$out[$id] = $this->row($c);
			}
		}
		return $out;
	}

	/**
	 * Removed entries for these people and dates (they're gone from the hours, but the approver and the
	 * payroll sheet's Detail should still say so).
	 *
	 * @param list<int> $personIds
	 * @return list<array<string, mixed>>
	 */
	public function removedFor(array $personIds, string $from, string $to): array {
		$out = [];
		$want = array_flip($personIds);
		foreach ($this->changes->findWhere(['action' => 'remove'], 'changed_at') as $c) {
			$d = (string)$c->getWorkDate();
			if (isset($want[(int)$c->getPersonId()]) && $d >= $from && $d <= $to) {
				$out[] = $this->row($c);
			}
		}
		return $out;
	}

	/** @return array<string, mixed> */
	private function row(OfficeChange $c): array {
		$by = $this->people->findOneWhere(['uid' => (string)$c->getChangedBy()]);
		return $c->jsonSerialize() + ['changedByName' => $by?->getDisplayName() ?? $c->getChangedBy()];
	}

	/** @param array<string, mixed> $d */
	private function reason(array $d): ?string {
		$r = EntryRules::cleanText(is_scalar($d['reason'] ?? null) ? (string)$d['reason'] : '', self::MAX_REASON);
		return $r === null || mb_strlen($r) < 3 ? null : $r;
	}

	private function closedWhere(Person $person, Entry $e): bool {
		$job = $this->es->job((int)$e->getJobId());
		return $this->es->isPeriodClosed($this->es->company(EntryRules::payCompanyId($person, $job, (string)$e->getWorkDate())), (string)$e->getWorkDate());
	}

	/**
	 * The new values, checked as the phone checks them (date not in the future, quarter hours up to 24,
	 * a job the person may use, where, a note), plus: not into a closed pay period, not on a closed job.
	 *
	 * @param array<string, mixed> $d
	 * @return array{errors: list<string>, workDate: string, jobId: int, hours: float, note: string, location: string, place: ?string, state: ?string, quoteId: ?int}
	 */
	private function values(Person $person, ?Entry $e, array $d): array {
		$workDate = (string)($d['workDate'] ?? $e?->getWorkDate() ?? '');
		$jobId = (int)($d['jobId'] ?? $e?->getJobId() ?? 0);
		$hours = (float)($d['hours'] ?? $e?->getHours() ?? 0);
		$note = (string)($d['note'] ?? $e?->getNote() ?? '');
		$location = (string)($d['location'] ?? $e?->getLocation() ?? 'shop');
		$where = ['sitePlace' => $d['sitePlace'] ?? null, 'siteState' => $d['siteState'] ?? null, 'siteCounty' => $d['siteCounty'] ?? null];
		$job = $jobId > 0 ? $this->es->job($jobId) : null;
		$out = ['errors' => [], 'workDate' => $workDate, 'jobId' => $jobId, 'hours' => $hours, 'note' => $note, 'location' => $location, 'place' => null, 'state' => null, 'quoteId' => null];
		$today = $this->es->today();
		if ($job !== null && EntryRules::isClosedJob($job, $today)) {
			$out['errors'][] = 'Job ' . $job->getNumber() . ' is closed. Reopen it on the Jobs tab first.';
			return $out;
		}
		$payer = $this->es->company(EntryRules::payCompanyId($person, $job, $workDate));
		if (EntryRules::isDate($workDate) && $this->es->isPeriodClosed($payer, $workDate)) {
			$out['errors'][] = 'That date is in a closed pay period. Reopen it first.';
			return $out;
		}
		$out['errors'] = EntryRules::validate($job, $workDate, $hours, $note, $location, null, $today, false, $person->getCompanyId(), (bool)$person->getMultiCompany(), $where['siteState']);
		if ($out['errors'] !== [] || $job === null) {
			return $out;
		}
		$keepPlace = $e !== null && $location === $e->getLocation() && $jobId === (int)$e->getJobId() && ($where['siteState'] ?? '') === '';
		[$place, $state] = $keepPlace ? [$e->getLocPlace(), $e->getLocState()] : $this->es->place($location, $job, $this->es->company($person->getCompanyId()), $where);
		[$job2, $quoteId] = $this->es->forQuote($job);
		$out['jobId'] = (int)$job2->getId();
		$out['quoteId'] = $quoteId ?? ($e !== null && (int)$job2->getId() === (int)$e->getJobId() ? $e->getQuoteId() : null);
		$out['place'] = $place;
		$out['state'] = $state;
		return $out;
	}

	/** @param array<string, mixed> $v */
	private function apply(Entry $e, array $v, string $uid, int $now): void {
		$e->setWorkDate($v['workDate']);
		$e->setJobId($v['jobId']);
		$e->setQuoteId($v['quoteId']);
		$e->setHours($v['hours']);
		$e->setNote((string)EntryRules::cleanText($v['note'], EntryRules::MAX_NOTE));
		$e->setLocation($v['location']);
		$e->setLocPlace($v['place']);
		$e->setLocState($v['state']);
		// Approved by whoever changed it (decided 2026-12-20).
		$e->setStatus('approved');
		$e->setReviewNote(null);
		$e->setReviewedBy($uid);
		$e->setReviewedAt($now);
		$e->setUpdatedAt($now);
	}

	/** @return array<string, mixed> what the person sees: date, job, hours, where, note */
	private function snap(Entry $e): array {
		$job = $this->jobs->getById((int)$e->getJobId());
		return [
			'workDate' => $e->getWorkDate(),
			'job' => $job === null ? null : JobName::full($job, $this->es->company((int)$job->getCompanyId())?->getCode()),
			'hours' => (float)$e->getHours(),
			'location' => $e->getLocation(),
			'place' => trim(($e->getLocPlace() ?? '') . ', ' . ($e->getLocState() ?? ''), ' ,'),
			'note' => $e->getNote(),
			'crewSheet' => $e->getCrewDayId() !== null,
		];
	}

	/**
	 * @param ?array<string, mixed> $before
	 * @param ?array<string, mixed> $after
	 */
	private function record(Person $p, Entry $e, string $action, ?array $before, ?array $after, string $reason, string $uid, int $now): void {
		$c = new OfficeChange();
		$c->setPersonId((int)$p->getId());
		$c->setEntryId((int)$e->getId());
		$c->setAction($action);
		$c->setWorkDate((string)$e->getWorkDate());
		$c->setBeforeData($before === null ? null : (json_encode($before) ?: null));
		$c->setAfterData($after === null ? null : (json_encode($after) ?: null));
		$c->setReason($reason);
		$c->setChangedBy($uid);
		$c->setChangedAt($now);
		$c = $this->changes->insert($c);
		$a = new Audit();
		$a->setEntity('entry');
		$a->setEntityId((int)$e->getId());
		$a->setAction('office_' . $action);
		$a->setReason($reason);
		$a->setUid($uid);
		$a->setData(json_encode(['before' => $before, 'after' => $after, 'change' => (int)$c->getId()]) ?: null);
		$a->setCreatedAt($now);
		$this->audit->insert($a);
	}

	private function log(int $changeId, string $action, ?string $reason, string $uid): void {
		$a = new Audit();
		$a->setEntity('office_change');
		$a->setEntityId($changeId);
		$a->setAction($action);
		$a->setReason($reason);
		$a->setUid($uid);
		$a->setCreatedAt($this->time->getTime());
		$this->audit->insert($a);
	}
}
