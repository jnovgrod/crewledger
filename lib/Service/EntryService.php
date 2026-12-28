<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Service;

use OCA\CrewLedger\Db\Audit;
use OCA\CrewLedger\Db\AuditMapper;
use OCA\CrewLedger\Db\Company;
use OCA\CrewLedger\Db\CompanyMapper;
use OCA\CrewLedger\Db\CrewDayMapper;
use OCA\CrewLedger\Db\Entry;
use OCA\CrewLedger\Db\EntryMapper;
use OCA\CrewLedger\Db\Job;
use OCA\CrewLedger\Db\JobMapper;
use OCA\CrewLedger\Db\PeriodMapper;
use OCA\CrewLedger\Db\Person;
use OCA\CrewLedger\Db\PersonMapper;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDateTimeZone;

class EntryService {
	public function __construct(
		private PersonMapper $people,
		private CompanyMapper $companies,
		private JobMapper $jobs,
		private EntryMapper $entries,
		private PeriodMapper $periods,
		private AuditMapper $audit,
		private ITimeFactory $time,
		private IDateTimeZone $tz,
		private ?string $userId,
		private CrewDayMapper $crewDays,
	) {
	}

	/** @return list<string> dates of this foreman's crew sheets that have time sent back */
	public function crewSentBackDates(Person $foreman): array {
		$dates = [];
		foreach ($this->entries->findWhere(['status' => 'sent_back']) as $e) {
			if ($e->getCrewDayId() === null) {
				continue;
			}
			$d = $this->crewDays->getById($e->getCrewDayId());
			if ($d !== null && $d->getForemanId() === $foreman->getId()) {
				$dates[] = $d->getWorkDate();
			}
		}
		$dates = array_values(array_unique($dates));
		sort($dates);
		return $dates;
	}

	public function today(): string {
		// The user's own time zone, so a late shift doesn't land on tomorrow.
		return $this->time->getDateTime('now', $this->tz->getTimeZone(false, $this->userId))->format('Y-m-d');
	}

	public function personForUser(string $uid): ?Person {
		/** @var ?Person $p */
		$p = $this->people->findOneWhere(['uid' => $uid, 'active' => true]);
		return $p;
	}

	public function company(?int $id): ?Company {
		/** @var ?Company $c */
		$c = $id === null ? null : $this->companies->getById($id);
		return $c;
	}

	public function job(int $id): ?Job {
		/** @var ?Job $j */
		$j = $this->jobs->getById($id);
		return $j;
	}

	/** Job fields that stay in the office: notes, the office folder and every money figure. */
	public const OFFICE_ONLY = ['notes' => true, 'folderPath' => true, 'soldValue' => true, 'targetMargin' => true, 'budgetHours' => true, 'estimateTotals' => true, 'wonSteps' => true,
		// 0.5.0 / 0.5.1: the typed sold-value note, the customer's PO and the unit price stay in the office too
		'budgetNote' => true, 'customerPo' => true, 'unitPrice' => true,
		// 0.6.0: a quote's dollar value
		'quoteValue' => true, 'quoteEstValue' => true, 'quoteEstMtime' => true];

	/**
	 * The company's Quoting overhead code: the one set on the company (e.g. 0099), or else its open
	 * overhead code named “Quoting”.
	 */
	public function quotingJob(?Company $c): ?Job {
		if ($c === null) {
			return null;
		}
		$code = trim((string)$c->getQuotingCode());
		if ($code !== '') {
			/** @var ?Job $j */
			$j = $this->jobs->findOneWhere(['company_id' => (int)$c->getId(), 'number' => $code, 'kind' => 'overhead']);
			return $j;
		}
		foreach ($this->jobs->findWhere(['company_id' => (int)$c->getId(), 'kind' => 'overhead', 'status' => 'open'], 'number') as $j) {
			if (strcasecmp(trim((string)$j->getDescription()), 'Quoting') === 0) {
				return $j;
			}
		}
		return null;
	}

	/**
	 * Time on a quote is quoting overhead with the quote named (02): it goes on the company's Quoting code
	 * and keeps the quote, and moves to the job if the quote is won. Time on a quote already won goes to
	 * its job. Without a Quoting code it stays on the quote, as before 0.4.3.
	 *
	 * @return array{0: Job, 1: ?int} the job the hours go on, and the quote
	 */
	public function forQuote(Job $job): array {
		if ($job->getKind() !== 'quote') {
			return [$job, null];
		}
		if ($job->getStatus() === 'won' && $job->getWonJobId()) {
			$won = $this->job((int)$job->getWonJobId());
			if ($won !== null) {
				return [$won, (int)$job->getId()];
			}
		}
		$q = $this->quotingJob($this->company($job->getCompanyId()));
		return $q !== null ? [$q, (int)$job->getId()] : [$job, null];
	}

	/** Self entry is for people set to enter their own time, and for foremen logging time off a crew sheet. */
	public static function canSelfEnter(Person $p): bool {
		return $p->getEntryMode() === 'self' || (bool)$p->getIsForeman();
	}

	public function isPeriodClosed(?Company $company, string $date): bool {
		if ($company === null) {
			return false;
		}
		if (!EntryRules::isDate($date)) {
			return false;
		}
		$start = EntryRules::companyPeriodStart($date, $company);
		$p = $this->periods->findOneWhere(['company_id' => $company->getId(), 'start_date' => $start]);
		return $p !== null && $p->getStatus() === 'closed';
	}

	/**
	 * @return array{entry: ?Entry, errors: list<string>}
	 */
	public function create(Person $person, string $enteredBy, string $workDate, int $jobId, float $hours, string $note, string $location, ?string $tag, array $where = []): array {
		if (!self::canSelfEnter($person)) {
			return ['entry' => null, 'errors' => ['Your time is entered by your foreman.']];
		}
		$job = $this->job($jobId);
		$employer = $this->company($person->getCompanyId());
		$payer = $this->company(EntryRules::payCompanyId($person, $job, $workDate));
		$errors = EntryRules::validate($job, $workDate, $hours, $note, $location, $tag, $this->today(), $this->isPeriodClosed($payer, $workDate), $person->getCompanyId(), (bool)$person->getMultiCompany(), $where['siteState'] ?? null);
		if ($errors !== []) {
			return ['entry' => null, 'errors' => $errors];
		}
		[$place, $state] = $this->place($location, $job, $employer, $where);
		[$job, $quoteId] = $this->forQuote($job);
		$now = $this->time->getTime();
		$e = new Entry();
		$e->setPersonId($person->getId());
		$e->setWorkDate($workDate);
		$e->setJobId($job->getId());
		$e->setQuoteId($quoteId);
		$e->setHours($hours);
		$e->setNote((string)EntryRules::cleanText($note, EntryRules::MAX_NOTE));
		$e->setLocation($location);
		$e->setLocPlace($place);
		$e->setLocState($state);
		$e->setStatus(EntryRules::initialStatus($job));
		$e->setTag(EntryRules::isClosedJob($job) ? $tag : null);
		$e->setEnteredBy($enteredBy);
		$e->setCreatedAt($now);
		$e->setUpdatedAt($now);
		$e->setRevision(1);
		$e = $this->entries->insert($e);
		$this->log('entry', $e->getId(), 'create', null, $enteredBy);
		return ['entry' => $e, 'errors' => []];
	}

	/**
	 * Change one of the person's own entries. Approved entries are locked; a sent-back entry goes back to submitted.
	 *
	 * @return array{entry: ?Entry, errors: list<string>}
	 */
	public function update(Person $person, int $entryId, string $uid, string $workDate, int $jobId, float $hours, string $note, string $location, ?string $tag, array $where = [], ?int $revision = null): array {
		/** @var ?Entry $e */
		$e = $this->entries->getById($entryId);
		if ($e === null || $e->getPersonId() !== $person->getId()) {
			return ['entry' => null, 'errors' => ['That entry isn’t yours to change.']];
		}
		if ($e->getStatus() === 'approved') {
			return ['entry' => null, 'errors' => ['This entry is approved. Ask the office if it needs changing.']];
		}
		// CL-003: optimistic concurrency – reject stale writes.
		if ($revision !== null && $revision !== (int)$e->getRevision()) {
			return ['entry' => null, 'errors' => ['This entry was changed by someone else. Please reload and try again.'], 'stale' => $e];
		}
		if ($e->getCrewDayId() !== null) {
			return ['entry' => null, 'errors' => ['This came from a foreman’s crew sheet. Ask your foreman to change it.']];
		}
		$employer = $this->company($person->getCompanyId());
		if ($this->isPeriodClosed($this->company(EntryRules::payCompanyId($person, $this->job($e->getJobId()), $e->getWorkDate())), $e->getWorkDate())) {
			return ['entry' => null, 'errors' => ['That pay period is closed.']];
		}
		$job = $this->job($jobId);
		$errors = EntryRules::validate($job, $workDate, $hours, $note, $location, $tag, $this->today(), $this->isPeriodClosed($this->company(EntryRules::payCompanyId($person, $job, $workDate)), $workDate), $person->getCompanyId(), (bool)$person->getMultiCompany(), $where['siteState'] ?? null);
		if ($errors !== []) {
			return ['entry' => null, 'errors' => $errors];
		}
		$before = json_encode($e->jsonSerialize()) ?: null;
		[$place, $state] = $this->place($location, $job, $employer, $where);
		[$job, $quoteId] = $this->forQuote($job);
		if ($quoteId === null && $job->getId() === $e->getJobId()) {
			$quoteId = $e->getQuoteId(); // hours moved to a won job keep their quote
		}
		$e->setWorkDate($workDate);
		$e->setJobId($job->getId());
		$e->setQuoteId($quoteId);
		$e->setHours($hours);
		$e->setNote((string)EntryRules::cleanText($note, EntryRules::MAX_NOTE));
		$e->setLocation($location);
		$e->setLocPlace($place);
		$e->setLocState($state);
		$e->setStatus(EntryRules::initialStatus($job));
		$e->setTag(EntryRules::isClosedJob($job) ? $tag : null);
		// CL-002: if the entry moved from a time-off code to a work job, break the
		// link so cancelling the leave request won't delete working time.
		if ($e->getTimeoffId() !== null && $job->getKind() !== 'timeoff') {
			$e->setTimeoffId(null);
		}
		$e->setUpdatedAt($this->time->getTime());
		$e->setRevision(((int)$e->getRevision()) + 1);
		$e = $this->entries->update($e);
		$this->log('entry', $e->getId(), 'update', null, $uid, $before);
		return ['entry' => $e, 'errors' => []];
	}

	/**
	 * Delete an entry the person still controls (not yet approved).
	 */
	public function delete(Person $person, int $entryId, string $uid, ?int $revision = null): bool {
		/** @var ?Entry $e */
		$e = $this->entries->getById($entryId);
		if ($e === null || $e->getPersonId() !== $person->getId() || $e->getStatus() === 'approved' || $e->getCrewDayId() !== null) {
			return false;
		}
		// CL-003: optimistic concurrency.
		if ($revision !== null && $revision !== (int)$e->getRevision()) {
			return false;
		}
		if ($this->isPeriodClosed($this->company(EntryRules::payCompanyId($person, $this->job($e->getJobId()), $e->getWorkDate())), $e->getWorkDate())) {
			return false;
		}
		$this->entries->delete($e);
		$this->log('entry', $entryId, 'delete', null, $uid, json_encode($e->jsonSerialize()) ?: null);
		return true;
	}

	/** @return list<string> dates that have entries sent back to this person */
	public function sentBackDates(Person $person): array {
		$own = array_filter($this->entries->findWhere(['person_id' => $person->getId(), 'status' => 'sent_back'], 'work_date'), fn (Entry $e) => $e->getCrewDayId() === null);
		$dates = array_map(fn (Entry $e) => $e->getWorkDate(), $own);
		return array_values(array_unique($dates));
	}

	/**
	 * @return list<array<string, mixed>> entries with job info attached
	 */
	public function listForPerson(Person $person, string $from, string $to): array {
		$out = [];
		$jobCache = [];
		foreach ($this->entries->findForPerson($person->getId(), $from, $to) as $e) {
			$jid = $e->getJobId();
			$jobCache[$jid] ??= $this->job($jid);
			$row = $e->jsonSerialize();
			$row['job'] = $jobCache[$jid]?->jsonSerialize();
			if ($e->getQuoteId() !== null && ($jobCache[$jid]?->getKind() ?? '') === 'overhead') {
				// Quoting time shows (and edits) as the quote it was for.
				$qid = (int)$e->getQuoteId();
				$jobCache[$qid] ??= $this->job($qid);
				$row['job'] = $jobCache[$qid]?->jsonSerialize() ?? $row['job'];
			}
			if (is_array($row['job'])) {
				$row['job'] = array_diff_key($row['job'], self::OFFICE_ONLY);
				// 0.8.0: the company code, so the phone can tell one company's codes from the other's
				$row['job']['companyCode'] = $this->company((int)$row['job']['companyId'])?->getCode();
			}
			$out[] = $row;
		}
		return $out;
	}

	/** Every company's shop, for "where the work was done". @return list<array{id: int, code: string, name: string, place: ?string, state: string}> */
	public function shops(): array {
		$out = [];
		foreach ($this->companies->findWhere([], 'code') as $c) {
			if (($c->getShopState() ?? '') !== '') {
				$out[] = ['id' => (int)$c->getId(), 'code' => (string)$c->getCode(), 'name' => (string)$c->getName(), 'place' => $c->getShopPlace(), 'state' => (string)$c->getShopState(),
					'localities' => JobCode::names($c->getLocalityCodes())];
			}
		}
		return $out;
	}

	/**
	 * Town and state for an entry: the job site (typed on the phone when the job has none, and then
	 * kept on the job), the employer's shop, or another company's shop picked on the phone.
	 *
	 * @param array{shopCompanyId?: ?int, sitePlace?: ?string, siteState?: ?string, siteCounty?: ?string} $where
	 * @return array{0: ?string, 1: ?string}
	 */
	public function place(string $location, Job $job, ?Company $employer, array $where): array {
		$shop = !empty($where['shopCompanyId']) ? $this->company((int)$where['shopCompanyId']) : null;
		[$place, $state] = EntryRules::resolveLocation($location, $job, $employer, $shop, $where['sitePlace'] ?? null, $where['siteState'] ?? null);
		if ($location === 'site' && ($job->getSiteState() ?? '') === '' && $state !== null) {
			// Asked once: the typed site is kept on the job for the next entry and for prevailing wage.
			$job->setSitePlace($place);
			$job->setSiteState($state);
			$county = EntryRules::cleanText($where['siteCounty'] ?? null, 64);
			if ($county !== null && $county !== '' && ($job->getSiteCounty() ?? '') === '') {
				$job->setSiteCounty($county);
			}
			$this->jobs->update($job);
		}
		return [$place, $state];
	}

	private function log(string $entity, int $id, string $action, ?string $reason, ?string $uid, ?string $data = null): void {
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
