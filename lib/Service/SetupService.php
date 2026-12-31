<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Service;

use OCA\CrewLedger\Db\Audit;
use OCA\CrewLedger\Db\AuditMapper;
use OCA\CrewLedger\Db\Company;
use OCA\CrewLedger\Db\CompanyMapper;
use OCA\CrewLedger\Db\Job;
use OCA\CrewLedger\Db\JobMapper;
use OCA\CrewLedger\Db\Person;
use OCA\CrewLedger\Db\PersonMapper;
use OCP\AppFramework\Db\Entity;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\IRootFolder;
use OCP\IGroupManager;
use OCP\IUserManager;

/**
 * Office setup: companies, people and jobs. Used by the office page and by occ crewledger:import.
 */
class SetupService {
	/** Standing jobs' office folders sit here inside the company's jobs folder (no year). */
	public const STANDING = 'Standing';

	/** field => type ('s' string, 'i' int, 'b' bool) */
	public const FIELDS = [
		'company' => [
			'code' => 's', 'name' => 's', 'shopPlace' => 's', 'shopState' => 's',
			'payPeriodDays' => 'i', 'payPeriodAnchor' => 's',
			'crewGroup' => 's', 'jobsFolder' => 's', 'talkAuto' => 'b',
			'quotePrefix' => 's', 'quotesFolder' => 's', 'estimateTemplate' => 's', 'quoteSubfolders' => 's',
			'jobNumbering' => 's', 'salesRefPrefix' => 's', 'quoteDigits' => 'i', 'crewFolders' => 's', 'deckBoards' => 's', 'deckStacks' => 's',
			'lostCardDays' => 'i', 'jobCodes' => 's', 'stateCodes' => 's', 'localityCodes' => 's', 'quotingCode' => 's', 'receiptsFolder' => 's', 'cards' => 's', 'timeoffChat' => 's', 'salesRepName' => 's',
			'poAddress' => 's', 'poLogo' => 's', 'poTerms' => 's', 'poTaxExempt' => 's', 'purchasingFolder' => 's',
			'holidayHours' => 's', 'paidHours' => 's',
		],
		'person' => [
			'uid' => 's', 'email' => 's', 'firstName' => 's', 'lastName' => 's', 'displayName' => 's', 'tag' => 's',
			'companyId' => 'i', 'role' => 's', 'isForeman' => 'b', 'payType' => 's', 'onPayroll' => 'b',
			'entryMode' => 's', 'canBeCrew' => 'b', 'isApprover' => 'b', 'isTcApprover' => 'b', 'isPayrollMgr' => 'b', 'isAdministrator' => 'b', 'active' => 'b', 'quoteFollowup' => 'b', 'multiCompany' => 'b', 'multiCompanyFrom' => 's', 'startQuotes' => 'b', 'officeStaff' => 'b', 'pwClass' => 's',
			'expectedHours' => 's', 'supervisor' => 'b', 'compShop' => 's', 'compField' => 's', 'siteShare' => 's',
		],
		'job' => [
			'companyId' => 'i', 'number' => 's', 'kind' => 's', 'status' => 's', 'customer' => 's', 'description' => 's',
			'sitePlace' => 's', 'siteState' => 's', 'salesRef' => 's', 'salesRep' => 'b', 'pinned' => 'b', 'prevailing' => 'b', 'notes' => 's',
			'dueDate' => 's', 'estimatorId' => 'i', 'workType' => 's', 'followupDate' => 's', 'followupNotes' => 's',
			'folderPath' => 's', 'crewFolders' => 's', 'jobCode' => 's', 'siteCounty' => 's',
			'pwDetermination' => 's', 'pwDeterminationDate' => 's', 'pwContract' => 's', 'pwPrime' => 's', 'pwOtRule' => 's',
			'customerPo' => 's', 'partNumber' => 's', 'partRev' => 's', 'qty' => 's', 'unitPrice' => 's', 'shipDate' => 's', 'partialShipment' => 's', 'whereNote' => 's', 'dueNote' => 's',
			'quoteDate' => 's', 'quoteValue' => 's', 'quoteContact' => 's', 'quoteContactPhone' => 's',
		],
	];

	/** Longest text each field may hold (matches the database columns). */
	private const MAX = [
		'company' => ['code' => 16, 'name' => 128, 'shopPlace' => 128, 'shopState' => 2, 'payPeriodAnchor' => 10, 'crewGroup' => 64, 'jobsFolder' => 255,
			'quotePrefix' => 4, 'quotesFolder' => 255, 'estimateTemplate' => 512, 'quoteSubfolders' => 255,
			'salesRefPrefix' => 8, 'crewFolders' => 512, 'deckBoards' => 512, 'deckStacks' => 255, 'jobCodes' => 1000, 'stateCodes' => 1000, 'localityCodes' => 1000, 'quotingCode' => 32, 'receiptsFolder' => 255, 'cards' => 1000, 'timeoffChat' => 255, 'salesRepName' => 128,
			'poAddress' => 1000, 'poLogo' => 512, 'poTerms' => 20000, 'poTaxExempt' => 1000, 'purchasingFolder' => 255, 'holidayHours' => 8, 'paidHours' => 8],
		'person' => ['multiCompanyFrom' => 10, 'uid' => 64, 'email' => 255, 'firstName' => 64, 'lastName' => 64, 'displayName' => 128, 'tag' => 16, 'role' => 64, 'payType' => 32, 'entryMode' => 8, 'pwClass' => 64, 'expectedHours' => 8, 'compShop' => 16, 'compField' => 16, 'siteShare' => 6],
		'job' => ['number' => 32, 'kind' => 16, 'status' => 16, 'customer' => 128, 'description' => 255, 'sitePlace' => 128, 'siteState' => 2, 'salesRef' => 32, 'notes' => 2000, 'dueDate' => 10, 'workType' => 16, 'followupDate' => 10, 'followupNotes' => 4000, 'folderPath' => 1000, 'crewFolders' => 4000, 'jobCode' => 8, 'siteCounty' => 64, 'pwDetermination' => 64, 'pwDeterminationDate' => 10, 'pwContract' => 64, 'pwPrime' => 128, 'pwOtRule' => 16,
			'customerPo' => 64, 'partNumber' => 255, 'partRev' => 16, 'qty' => 16, 'unitPrice' => 16, 'shipDate' => 10, 'partialShipment' => 500, 'whereNote' => 255, 'dueNote' => 64, 'quoteDate' => 10, 'quoteValue' => 16, 'quoteContact' => 128, 'quoteContactPhone' => 32],
	];

	private const ENUMS = [
		'person.entryMode' => ['self', 'crew', 'none'],
		'person.payType' => ['hourly', 'salary', ''],
		'job.kind' => ['job', 'standing', 'quote', 'overhead', 'timeoff'],
		'job.status' => ['open', 'closed', 'won', 'lost'],
		'job.workType' => ['fab', 'mach', 'mix', 'field'],
		'company.jobNumbering' => ['serial', 'yearly'],
		'job.pwOtRule' => ['weekly40', 'daily8', ''],
	];

	public function __construct(
		private CompanyMapper $companies,
		private PersonMapper $people,
		private JobMapper $jobs,
		private AuditMapper $audit,
		private IUserManager $users,
		private IGroupManager $groups,
		private ITimeFactory $time,
		private TalkService $talk,
		private DeckService $deck,
		private IRootFolder $root,
		private SupplierService $suppliers,
		private \OCA\CrewLedger\Db\EntryMapper $entries,
		private \OCA\CrewLedger\Db\PeriodMapper $periods,
	) {
	}

	/**
	 * Office access: anyone with any of the three roles, or a Nextcloud admin (needed before any people exist).
	 */
	public function canManage(?string $uid): bool {
		if ($uid === null) {
			return false;
		}
		if ($this->groups->isAdmin($uid)) {
			return true;
		}
		$p = $this->people->findOneWhere(['uid' => $uid, 'active' => true]);
		return $p !== null && ((bool)$p->getIsTcApprover() || (bool)$p->getIsPayrollMgr() || (bool)$p->getIsAdministrator());
	}

	/** Approves timecards: review, approve, send back, office corrections. */
	public function canApproveTime(?string $uid): bool {
		if ($uid === null) {
			return false;
		}
		if ($this->groups->isAdmin($uid)) {
			return true;
		}
		$p = $this->people->findOneWhere(['uid' => $uid, 'active' => true]);
		return $p !== null && (bool)$p->getIsTcApprover();
	}

	/** Manages payroll: close/reopen periods, signoffs, PTO rates, pay reports. */
	public function canPayroll(?string $uid): bool {
		if ($uid === null) {
			return false;
		}
		if ($this->groups->isAdmin($uid)) {
			return true;
		}
		$p = $this->people->findOneWhere(['uid' => $uid, 'active' => true]);
		return $p !== null && (bool)$p->getIsPayrollMgr();
	}

	/** Administers people, companies, import/export, counters, chat sync. */
	public function canAdmin(?string $uid): bool {
		if ($uid === null) {
			return false;
		}
		if ($this->groups->isAdmin($uid)) {
			return true;
		}
		$p = $this->people->findOneWhere(['uid' => $uid, 'active' => true]);
		return $p !== null && (bool)$p->getIsAdministrator();
	}

	/**
	 * Quote follow-up role: the company whose quotes this person follows up, or null.
	 * A per-person setting, separate from approver rights.
	 */
	public function followUpCompany(?string $uid): ?int {
		if ($uid === null) {
			return null;
		}
		$p = $this->people->findOneWhere(['uid' => $uid, 'active' => true]);
		return $p !== null && $p->getQuoteFollowup() ? (int)$p->getCompanyId() : null;
	}

	/**
	 * Office staff (0.7.1): jobs, quotes, purchasing, receipts, reports without pay and the
	 * QuickBooks tab; never time, approvals, payroll, people, PTO, pay rates or labor cost.
	 */
	public function isOfficeStaff(?string $uid): bool {
		if ($uid === null) {
			return false;
		}
		$p = $this->people->findOneWhere(['uid' => $uid, 'active' => true]);
		return $p !== null && (bool)$p->getOfficeStaff();
	}

	/** Jobs, quotes, purchasing, receipts and QuickBooks: approvers, admins and office staff. */
	public function canOffice(?string $uid): bool {
		return $this->canManage($uid) || $this->isOfficeStaff($uid);
	}

	/** Office page: approvers and admins see everything; office staff their tabs; the follow-up role the Quotes tab only. */
	public function canOpenOffice(?string $uid): bool {
		return $this->canOffice($uid) || $this->followUpCompany($uid) !== null;
	}

	/** @return list<array{id: int, displayName: ?string, companyId: ?int, active: ?bool}> names only, for pickers */
	public function peopleNames(): array {
		return array_map(fn (Person $p) => ['id' => (int)$p->getId(), 'displayName' => $p->getDisplayName(), 'companyId' => $p->getCompanyId(), 'active' => $p->getActive()],
			$this->people->findWhere([], 'last_name'));
	}

	public function person(int $id): ?Person {
		/** @var ?Person $p */
		$p = $this->people->getById($id);
		return $p;
	}

	public function personForUid(string $uid): ?Person {
		/** @var ?Person $p */
		$p = $this->people->findOneWhere(['uid' => $uid, 'active' => true]);
		return $p;
	}

	/** @return array<string, list<array<string, mixed>>> */
	public function all(): array {
		$ser = fn (array $l) => array_map(fn (Entity $e) => $e->jsonSerialize(), $l);
		return [
			'companies' => $ser($this->companies->findWhere([], 'code')),
			'people' => $ser($this->people->findWhere([], 'last_name')),
			'jobs' => $ser($this->jobs->findWhere([], 'number')),
		];
	}

	/** @return list<array{uid: string, displayName: string, email: ?string}> */
	public function accounts(?string $forUid = null): array {
		$showEmail = $forUid !== null && $this->groups->isAdmin($forUid);
		$out = [];
		foreach ($this->users->search('', 500) as $u) {
			$out[] = ['uid' => $u->getUID(), 'displayName' => $u->getDisplayName(), 'email' => $showEmail ? $u->getEMailAddress() : null];
		}
		usort($out, fn ($a, $b) => strcasecmp($a['displayName'], $b['displayName']));
		return $out;
	}

	/**
	 * Create (no id) or update one row.
	 *
	 * @param array<string, mixed> $data
	 * @return array{row: ?array<string, mixed>, errors: list<string>}
	 */
	public function save(string $kind, array $data, string $byUid): array {
		[$mapper, $entity] = match ($kind) {
			'company' => [$this->companies, new Company()],
			'person' => [$this->people, new Person()],
			'job' => [$this->jobs, new Job()],
			default => [null, null],
		};
		if ($mapper === null) {
			return ['row' => null, 'errors' => ['Unknown record type.']];
		}
		$id = isset($data['id']) ? (int)$data['id'] : null;
		if ($id !== null) {
			$entity = $mapper->getById($id);
			if ($entity === null) {
				return ['row' => null, 'errors' => ['That record no longer exists.']];
			}
		} else {
			$this->defaults($kind, $entity);
		}
		$before = $id !== null ? $entity->jsonSerialize() : null;
		$this->apply($kind, $entity, $data);
		$errors = $this->check($kind, $entity);
		if ($errors !== []) {
			return ['row' => null, 'errors' => $errors];
		}
		if ($entity instanceof Job && $entity->getKind() === 'quote') {
			self::lostDates($entity, $before['status'] ?? null, $this->time->getTime());
		} elseif ($entity instanceof Job) {
			self::closedDate($entity, $before === null ? null : ($before['status'] ?? null), $this->time->getDateTime()->format('Y-m-d'));
		}
		$entity = $id === null ? $mapper->insert($entity) : $mapper->update($entity);
		$this->log($kind, $entity->getId(), $id === null ? 'create' : 'update', $byUid, $before);
		$notes = $this->afterSave($kind, $entity, $before, $byUid);
		return ['row' => $entity->jsonSerialize(), 'errors' => [], 'notes' => $notes];
	}

	/**
	 * Check a new row without saving it.
	 *
	 * @param array<string, mixed> $data
	 * @return list<string> errors
	 */
	public function validate(string $kind, array $data): array {
		$entity = match ($kind) {
			'company' => new Company(),
			'person' => new Person(),
			'job' => new Job(),
			default => null,
		};
		if ($entity === null) {
			return ['Unknown record type.'];
		}
		$this->defaults($kind, $entity);
		$this->apply($kind, $entity, $data);
		return $this->check($kind, $entity);
	}

	/**
	 * Keep Talk in step: crew groups follow the People list, and jobs get or update their conversation.
	 *
	 * @param array<string, mixed>|null $before
	 * @return list<string>
	 */
	private function afterSave(string $kind, Entity $e, ?array $before, string $byUid): array {
		$notes = [];
		if ($e instanceof Job && $before !== null) {
			// Closing a job archives its Deck card; reopening it brings the card back.
			$notes = $this->deck->jobStatusChanged($e, $before['status'] ?? null);
			if (($before['status'] ?? null) !== 'closed' && ($until = EntryRules::closeGraceUntil($e)) !== null && in_array($e->getKind(), ['job', 'standing'], true)) {
				$notes[] = 'Hours not in yet can still go on ' . $e->getNumber() . ' as usual until ' . $until . '; after that they wait until it’s reopened.';
			}
			// A corrected site follows into the hours worked there (0.7.1).
			if ((($before['sitePlace'] ?? null) !== $e->getSitePlace() || ($before['siteState'] ?? null) !== $e->getSiteState()) && ($e->getSiteState() ?? '') !== '') {
				$notes = array_merge($notes, $this->siteChanged($e, $before, $byUid));
			}
		}
		if (!$this->talk->available()) {
			return $notes;
		}
		try {
			if ($e instanceof Company) {
				$this->talk->syncCrewGroup($e);
			} elseif ($e instanceof Person) {
				foreach (array_unique(array_filter([$e->getCompanyId(), $before['companyId'] ?? null])) as $cid) {
					$c = $this->companies->getById((int)$cid);
					if ($c !== null) {
						$this->talk->syncCrewGroup($c);
					}
				}
			} elseif ($e instanceof Job) {
				$company = $this->companies->getById((int)$e->getCompanyId());
				$wantsRoom = $company !== null && $company->getTalkAuto() && $e->getTalkToken() === null
					&& $e->getStatus() === 'open' && in_array($e->getKind(), ['job', 'standing'], true) && $byUid !== 'occ';
				if ($wantsRoom) {
					$r = $this->talk->ensureJobRoom($e, $byUid);
					$notes = array_merge($notes, $r['errors']);
				} else {
					$this->talk->jobChanged($e);
				}
			}
		} catch (\Throwable $ex) {
			$notes[] = 'Talk: ' . $ex->getMessage();
		}
		return $notes;
	}

	/**
	 * The job's site town or state was corrected: every hour recorded as worked at the job site
	 * takes the new place and state, in closed pay periods too (decided 12-19: "change them, and
	 * list them"); hours in closed periods are listed, since their payroll sheet went out with the
	 * old place. Shop hours aren't touched. Logged per job.
	 *
	 * @param array<string, mixed> $before
	 * @return list<string> notes for the office
	 */
	private function siteChanged(Job $job, array $before, string $byUid, string $action = 'entries'): array {
		$changed = 0;
		$closed = [];
		$closedCache = [];
		foreach ($this->entries->findWhere(['job_id' => (int)$job->getId(), 'location' => 'site'], 'work_date') as $en) {
			if ($en->getLocPlace() === $job->getSitePlace() && $en->getLocState() === $job->getSiteState()) {
				continue;
			}
			$old = trim(($en->getLocPlace() ?? '') . ', ' . ($en->getLocState() ?? ''), ' ,');
			$en->setLocPlace($job->getSitePlace());
			$en->setLocState($job->getSiteState());
			$en->setUpdatedAt($this->time->getTime());
			$this->entries->update($en);
			$changed++;
			$person = $this->people->getById((int)$en->getPersonId());
			$payer = $person !== null ? $this->companies->getById(EntryRules::payCompanyId($person, $job, (string)$en->getWorkDate())) : null;
			if ($payer !== null) {
				$start = EntryRules::companyPeriodStart((string)$en->getWorkDate(), $payer);
				$key = $payer->getId() . '|' . $start;
				$closedCache[$key] ??= ($this->periods->findOneWhere(['company_id' => $payer->getId(), 'start_date' => $start])?->getStatus() === 'closed');
				if ($closedCache[$key]) {
					$closed[$payer->getCode() . ' pay period from ' . $start][] = ($person?->getDisplayName() ?? '?') . ' ' . $en->getWorkDate() . ' ' . (float)$en->getHours() . ' h (was ' . ($old ?: 'blank') . ')';
				}
			}
		}
		if ($changed === 0) {
			return [];
		}
		$this->log('job_site', (int)$job->getId(), $action, $byUid, ['from' => [$before['sitePlace'] ?? null, $before['siteState'] ?? null],
			'to' => [$job->getSitePlace(), $job->getSiteState()], 'entries' => $changed, 'closedPeriods' => $closed]);
		$notes = [$changed . ' site hour' . ($changed === 1 ? '' : 's') . ' on ' . $job->getNumber() . ' now show the new site (' . trim(($job->getSitePlace() ?? '') . ', ' . ($job->getSiteState() ?? ''), ' ,') . ').'];
		foreach ($closed as $period => $lines) {
			$notes[] = 'Already closed — ' . $period . ', its payroll sheet went out with the old place: ' . implode('; ', $lines) . '.';
		}
		return $notes;
	}

	/**
	 * Site hours whose saved place or state isn't their job's site (0.7.2): hours entered before a
	 * job's site was corrected, before 0.7.1 updated them. Also jobs whose state isn't a US state.
	 * Only jobs with a site state set are matched; a job without one can't be compared.
	 *
	 * @return array{jobs: list<array<string, mixed>>, badStates: list<array<string, mixed>>}
	 */
	public function siteMismatches(): array {
		$codes = [];
		foreach ($this->companies->findWhere([]) as $c) {
			$codes[(int)$c->getId()] = (string)$c->getCode();
		}
		$jobs = [];
		$byJob = [];
		foreach ($this->entries->findWhere(['location' => 'site'], 'work_date') as $en) {
			$jid = (int)$en->getJobId();
			if (!array_key_exists($jid, $jobs)) {
				$jobs[$jid] = $this->jobs->getById($jid);
			}
			$job = $jobs[$jid];
			if ($job === null || ($job->getSiteState() ?? '') === '') {
				continue;
			}
			if ($en->getLocPlace() === $job->getSitePlace() && $en->getLocState() === $job->getSiteState()) {
				continue;
			}
			$old = trim(($en->getLocPlace() ?? '') . ', ' . ($en->getLocState() ?? ''), ' ,') ?: 'blank';
			$row = &$byJob[$jid];
			$row ??= ['jobId' => $jid, 'company' => $codes[(int)$job->getCompanyId()] ?? '', 'number' => $job->getNumber(), 'customer' => $job->getCustomer(),
				'site' => trim(($job->getSitePlace() ?? '') . ', ' . $job->getSiteState(), ' ,'), 'siteOk' => UsStates::valid($job->getSiteState()),
				'entries' => 0, 'hours' => 0.0, 'was' => [], 'from' => null, 'to' => null, 'closed' => []];
			$row['entries']++;
			$row['hours'] += (float)$en->getHours();
			$row['was'][$old] = ($row['was'][$old] ?? 0) + (float)$en->getHours();
			$d = (string)$en->getWorkDate();
			$row['from'] = $row['from'] === null || $d < $row['from'] ? $d : $row['from'];
			$row['to'] = $row['to'] === null || $d > $row['to'] ? $d : $row['to'];
			$person = $this->people->getById((int)$en->getPersonId());
			$payer = $person !== null ? $this->companies->getById(EntryRules::payCompanyId($person, $job, $d)) : null;
			if ($payer !== null) {
				$start = EntryRules::companyPeriodStart($d, $payer);
				if ($this->periods->findOneWhere(['company_id' => $payer->getId(), 'start_date' => $start])?->getStatus() === 'closed') {
					$row['closed'][$payer->getCode() . ' ' . $start] = ['company' => $payer->getCode(), 'companyId' => (int)$payer->getId(), 'start' => $start];
				}
			}
			unset($row);
		}
		$out = [];
		foreach ($byJob as $r) {
			$r['hours'] = round($r['hours'], 2);
			$was = [];
			foreach ($r['was'] as $k => $h) {
				$was[] = ['place' => $k, 'hours' => round($h, 2)];
			}
			$r['was'] = $was;
			$r['closed'] = array_values($r['closed']);
			$out[] = $r;
		}
		usort($out, fn ($a, $b) => [$a['company'], $a['number']] <=> [$b['company'], $b['number']]);
		$bad = [];
		foreach ($this->jobs->findWhere([]) as $j) {
			if (($j->getSiteState() ?? '') !== '' && !UsStates::valid($j->getSiteState())) {
				$bad[] = ['jobId' => (int)$j->getId(), 'company' => $codes[(int)$j->getCompanyId()] ?? '', 'number' => $j->getNumber(), 'kind' => $j->getKind(),
					'customer' => $j->getCustomer(), 'site' => trim(($j->getSitePlace() ?? '') . ', ' . $j->getSiteState(), ' ,')];
			}
		}
		return ['jobs' => $out, 'badStates' => $bad];
	}

	/**
	 * Fix all (0.7.2): the listed jobs' site hours take the job's site. A job whose own state isn't
	 * a US state is skipped: fix the job first.
	 *
	 * @param list<int> $jobIds
	 * @return array{fixed: int, notes: list<string>}
	 */
	public function fixSiteHours(array $jobIds, string $byUid): array {
		$fixed = 0;
		$notes = [];
		foreach (array_unique(array_map('intval', $jobIds)) as $id) {
			$job = $this->jobs->getById($id);
			if ($job === null || ($job->getSiteState() ?? '') === '') {
				continue;
			}
			if (!UsStates::valid($job->getSiteState())) {
				$notes[] = $job->getNumber() . ' skipped: its own state “' . $job->getSiteState() . '” isn’t a US state. Correct the job first (Jobs tab).';
				continue;
			}
			$n = $this->siteChanged($job, ['sitePlace' => null, 'siteState' => null], $byUid, 'entries_fixed');
			if ($n !== []) {
				$fixed++;
				$notes = array_merge($notes, $n);
			}
		}
		return ['fixed' => $fixed, 'notes' => $notes];
	}

	private function defaults(string $kind, Entity $e): void {
		if ($e instanceof Person) {
			$e->setEntryMode('self');
			$e->setOnPayroll(true);
			$e->setActive(true);
			$e->setIsForeman(false);
			$e->setCanBeCrew(false);
			$e->setIsApprover(false);
			$e->setQuoteFollowup(false);
			$e->setOfficeStaff(false);
		} elseif ($e instanceof Job) {
			$e->setKind('job');
			$e->setStatus('open');
			$e->setPinned(false);
			$e->setPrevailing(false);
			$e->setSalesRep(false);
			$e->setCreatedAt($this->time->getTime());
		} elseif ($e instanceof Company) {
			$e->setPayPeriodDays(7);
			$e->setTalkAuto(false);
		}
	}

	/** @param array<string, mixed> $data */
	private function apply(string $kind, Entity $e, array $data): void {
		foreach (self::FIELDS[$kind] as $field => $type) {
			if (!array_key_exists($field, $data)) {
				continue;
			}
			$v = $data[$field];
			if ($type === 's') {
				if (is_array($v) || is_object($v)) {
					$v = null;
				}
				// Over-long text is caught in check() rather than cut silently.
				$v = EntryRules::cleanText($v === null ? null : (string)$v, 100000);
			} elseif ($type === 'i') {
				$v = ($v === null || $v === '') ? null : (int)$v;
			} else {
				$v = filter_var($v, FILTER_VALIDATE_BOOLEAN);
			}
			$e->{'set' . ucfirst($field)}($v);
		}
		if ($e instanceof Person && $e->getDisplayName() === null) {
			$e->setDisplayName(trim(($e->getFirstName() ?? '') . ' ' . ($e->getLastName() ?? '')) ?: null);
		}
		if ($e instanceof Job && array_key_exists('crewFolders', $data)) {
			$list = self::folderList($e->getCrewFolders());
			$e->setCrewFolders($list === [] ? null : implode("\n", $list));
		}
		if ($e instanceof Job && $e->getFolderPath() !== null) {
			$f = trim($e->getFolderPath(), " /");
			$e->setFolderPath($f === '' ? null : $f);
		}
		if ($e instanceof Job && $e->getNumber() !== null && $e->getKind() !== 'quote') {
			$e->setNumber(strtoupper($e->getNumber()));
		}
		if ($e instanceof Job && $e->getJobCode() !== null) {
			$code = strtoupper(trim($e->getJobCode()));
			$e->setJobCode($code === '' ? null : $code);
		}
		if ($e instanceof Job && $e->getSiteState() !== null) {
			$e->setSiteState(strtoupper($e->getSiteState()));
		}
		if ($e instanceof Company && $e->getShopState() !== null) {
			$e->setShopState(strtoupper($e->getShopState()));
		}
		if ($e instanceof Company && $e->getCode() !== null) {
			$e->setCode(strtoupper($e->getCode()));
		}
		if ($e instanceof Company && $e->getQuotePrefix() !== null) {
			$e->setQuotePrefix(strtoupper($e->getQuotePrefix()));
		}
		if ($e instanceof Company && $e->getSalesRefPrefix() !== null) {
			$e->setSalesRefPrefix(strtoupper($e->getSalesRefPrefix()));
		}
	}

	/** @return list<string> */
	private function check(string $kind, Entity $e): array {
		$errors = [];
		if ($e instanceof Job && ($e->getSiteState() ?? '') !== '' && !UsStates::valid($e->getSiteState())) {
			$errors[] = 'Pick the job site’s state from the list (“' . $e->getSiteState() . '” isn’t a US state).';
		}
		foreach (self::MAX[$kind] as $field => $max) {
			$v = $e->{'get' . ucfirst($field)}();
			if (is_string($v) && mb_strlen($v) > $max) {
				$errors[] = "{$field} is too long (at most {$max} characters).";
			}
		}
		foreach (self::ENUMS as $key => $allowed) {
			[$k, $field] = explode('.', $key);
			if ($k !== $kind) {
				continue;
			}
			$v = $e->{'get' . ucfirst($field)}();
			if ($v !== null && !in_array($v, $allowed, true)) {
				$errors[] = "“{$v}” isn’t a valid {$field}.";
			}
		}
		if ($e instanceof Person && ($e->getMultiCompanyFrom() ?? '') !== '' && !EntryRules::isDate((string)$e->getMultiCompanyFrom())) {
			$errors[] = 'The date each company starts paying must be a date (YYYY-MM-DD), or empty for “now”.';
		}
		if ($e instanceof Company && $e->getReceiptsFolder() !== null && $e->getReceiptsFolder() !== '' && !QuoteService::safePath($e->getReceiptsFolder())) {
			$errors[] = 'The receipts folder can’t contain .. or \\ : * ? " < > |';
		}
		// 0.4.8: hours used to spread benefit costs (holidays paid per year, paid hours per year, a person's expected hours worked).
		foreach (['holidayHours' => [0, 400, 'Holiday hours per year'], 'paidHours' => [500, 3000, 'Paid hours per year'], 'expectedHours' => [100, 3000, 'Expected hours worked per year']] as $f => [$lo, $hi, $label]) {
			if (($f === 'expectedHours' && $e instanceof Person) || ($f !== 'expectedHours' && $e instanceof Company)) {
				$v = trim((string)$e->{'get' . ucfirst($f)}());
				if ($v !== '' && (!is_numeric($v) || (float)$v < $lo || (float)$v > $hi)) {
					$errors[] = "{$label}: a number from {$lo} to {$hi}.";
				}
			}
		}
		// 0.4.9: workers' comp classes (codes) and the share of hours on site (empty = from hours worked).
		if ($e instanceof Person) {
			foreach (['compShop' => 'Shop comp class', 'compField' => 'Field comp class'] as $f => $label) {
				$v = mb_strtoupper(trim((string)$e->{'get' . ucfirst($f)}()));
				$e->{'set' . ucfirst($f)}($v === '' ? null : $v);
				if ($v !== '' && !preg_match('/^[A-Z0-9][A-Z0-9.\-]{0,15}$/', $v)) {
					$errors[] = "{$label}: a class code such as 5040.";
				}
			}
			$v = trim((string)$e->getSiteShare());
			if ($v === '') {
				$e->setSiteShare(null);
			} elseif (!is_numeric($v) || (float)$v < 0 || (float)$v > 100) {
				$errors[] = 'Share of hours on site: a percent from 0 to 100, or empty to use hours worked.';
			}
		}
		if ($e instanceof Company) {
			foreach (['purchasingFolder' => 'The purchasing folder', 'poLogo' => 'The logo file'] as $f => $label) {
				$v = (string)$e->{'get' . ucfirst($f)}();
				if ($v !== '' && !QuoteService::safePath($v)) {
					$errors[] = $label . ' can’t contain .. or \\ : * ? " < > |';
				}
			}
			$logo = strtolower((string)$e->getPoLogo());
			if ($logo !== '' && !preg_match('/\.(jpe?g|png)$/', $logo)) {
				$errors[] = 'The logo must be a .jpg or .png file in your Files.';
			}
		}
		if ($e instanceof Company) {
			if ($e->getCrewGroup() !== null && !preg_match('/^[A-Za-z0-9 ._@-]{1,64}$/', $e->getCrewGroup())) {
				$errors[] = 'The crew group name can only use letters, numbers, spaces and . _ @ -';
			}
			if ($e->getJobsFolder() !== null && (str_contains($e->getJobsFolder(), '..') || preg_match('#[\\\\:*?"<>|]#', $e->getJobsFolder()))) {
				$errors[] = 'The job folder location can’t contain .. or \\ : * ? " < > |';
			}
			foreach (['quotesFolder' => 'quotes folder', 'estimateTemplate' => 'estimate template'] as $f => $label) {
				$v = $e->{'get' . ucfirst($f)}();
				if ($v !== null && !QuoteService::safePath($v)) {
					$errors[] = "The {$label} location can’t contain .. or \\ : * ? \" < > |";
				}
			}
			if ($e->getQuoteSubfolders() !== null && QuoteService::subfolderNames($e->getQuoteSubfolders()) === null) {
				$errors[] = 'Quote subfolders are names separated by commas, without / \\ : * ? " < > |';
			}
			if ($e->getLostCardDays() !== null && ($e->getLostCardDays() < 0 || $e->getLostCardDays() > 3650)) {
				$errors[] = 'Archive lost cards after: a number of days from 0 (never) to 3650.';
			}
			if ($e->getQuoteDigits() !== null && ($e->getQuoteDigits() < 3 || $e->getQuoteDigits() > 6)) {
				$errors[] = 'Quote number digits must be 3 to 6.';
			}
			if ($e->getSalesRefPrefix() !== null && !preg_match('/^[A-Z]{1,8}$/', $e->getSalesRefPrefix())) {
				$errors[] = 'The sales rep job prefix must be letters only, e.g. SP.';
			}
			if ($e->getCrewFolders() !== null && JobFolders::parseMap($e->getCrewFolders()) === null) {
				$errors[] = 'Crew folders: folder names, or “fab: folder; mach: folder”, without .. \\ : * ? " < > |';
			}
			if ($e->getDeckBoards() !== null && JobFolders::parseMap($e->getDeckBoards()) === null) {
				$errors[] = 'Deck boards: a board name, or “fab: board; mach: board”.';
			}
			if ($e->getDeckStacks() !== null && count(DeckService::stackNames($e)) !== 3) {
				$errors[] = 'Deck stacks: three names separated by commas — new quotes, won, lost.';
			}
			if ($e->getQuotePrefix() !== null && !preg_match('/^[A-Z]{1,4}$/', $e->getQuotePrefix())) {
				$errors[] = 'The quote letter must be 1 to 4 letters, e.g. L.';
			}
			if (!$e->getCode() || !$e->getName()) {
				$errors[] = 'A company needs a short code and a name.';
			} elseif (!preg_match('/^[A-Z0-9_-]{1,16}$/', $e->getCode())) {
				$errors[] = 'The short code can only use letters, numbers, - and _.';
			}
			if ($e->getShopState() !== null && !UsStates::valid($e->getShopState())) {
				$errors[] = 'Pick the shop’s state from the list (“' . $e->getShopState() . '” isn’t a US state).';
			}
			if (!in_array((int)$e->getPayPeriodDays(), [7, 14], true)) {
				$errors[] = 'Pay period must be weekly or every 2 weeks.';
			}
			if ($e->getPayPeriodAnchor() === null) {
				$errors[] = 'Enter the first day of any pay period, so the app knows where periods start.';
			}
			$dup = $e->getCode() ? $this->companies->findOneWhere(['code' => $e->getCode()]) : null;
			if ($dup !== null && $dup->getId() !== $e->getId()) {
				$errors[] = 'Another company already uses that code.';
			}
			if ($e->getPayPeriodAnchor() !== null && !EntryRules::isDate($e->getPayPeriodAnchor())) {
				$errors[] = 'Pay period start must be a date.';
			}
			if ($e->getPayPeriodAnchor() !== null && EntryRules::isDate($e->getPayPeriodAnchor())) {
				$dow = (int)(new \DateTimeImmutable($e->getPayPeriodAnchor()))->format('N');
				if ($dow !== 1) {
					$errors[] = 'The pay period anchor must fall on a Monday (overtime is calculated per Monday-Sunday week).';
				}
			}
		}
		if ($e instanceof Person) {
			if (!$e->getFirstName() || !$e->getLastName()) {
				$errors[] = 'A person needs a first and last name.';
			}
			if ($e->getCompanyId() === null || $this->companies->getById($e->getCompanyId()) === null) {
				$errors[] = 'Pick the company that pays this person.';
			}
			if ($e->getUid() !== null) {
				if ($this->users->get($e->getUid()) === null) {
					$errors[] = 'That Nextcloud account doesn’t exist.';
				}
				$dup = $this->people->findOneWhere(['uid' => $e->getUid()]);
				if ($dup !== null && $dup->getId() !== $e->getId()) {
					$errors[] = 'That Nextcloud account is already linked to ' . $dup->getDisplayName() . '.';
				}
			}
		}
		if ($e instanceof Job) {
			if (!$e->getNumber()) {
				$errors[] = 'A job needs a number.';
			} elseif (!JobNumbers::validNumber((string)$e->getNumber())) {
				$errors[] = 'A job or quote number can only use letters, digits, - and . (no spaces); “' . $e->getNumber() . '” can’t be used.';
			}
			if ($e->getJobCode() !== null) {
				$co = $e->getCompanyId() !== null ? $this->companies->getById((int)$e->getCompanyId()) : null;
				$codes = JobCode::codes($co?->getJobCodes());
				if (!preg_match('/^[A-Z]{1,8}$/', $e->getJobCode())) {
					$errors[] = 'The job code is letters only, e.g. PM.';
				} elseif ($codes !== [] && !isset($codes[$e->getJobCode()])) {
					$errors[] = 'Job code ' . $e->getJobCode() . ' isn’t one of ' . $co->getCode() . '’s: ' . implode(', ', array_keys($codes)) . '.';
				}
			}
			if ($e->getFolderPath() !== null && !QuoteService::safePath($e->getFolderPath())) {
				$errors[] = 'The office folder can’t contain .. or \\ : * ? " < > |';
			}
			foreach (self::folderList($e->getCrewFolders()) as $cf) {
				if (!QuoteService::safePath($cf)) {
					$errors[] = 'A crew folder can’t contain .. or \\ : * ? " < > |';
					break;
				}
			}
			if ($e->getCompanyId() === null || $this->companies->getById($e->getCompanyId()) === null) {
				$errors[] = 'Pick the company this job belongs to.';
			}
			if ($e->getNumber() && $e->getCompanyId() !== null) {
				$dup = $this->jobs->findOneWhere(['company_id' => $e->getCompanyId(), 'number' => $e->getNumber()]);
				if ($dup !== null && $dup->getId() !== $e->getId()) {
					$errors[] = 'That company already has job ' . $e->getNumber() . '.';
				}
			}
			if ($e->getSiteState() !== null && !preg_match('/^[A-Z]{2}$/', $e->getSiteState())) {
				$errors[] = 'Job site state must be two letters, e.g. VA.';
			}
			if ($e->getDueDate() !== null && !EntryRules::isDate($e->getDueDate())) {
				$errors[] = 'Due date must be a date.';
			}
			if ($e->getFollowupDate() !== null && !EntryRules::isDate($e->getFollowupDate())) {
				$errors[] = 'Follow-up date must be a date.';
			}
			if (($e->getShipDate() ?? '') !== '' && !EntryRules::isDate((string)$e->getShipDate())) {
				$errors[] = 'Ship date must be a date.';
			}
			if (($e->getQuoteDate() ?? '') !== '' && !EntryRules::isDate((string)$e->getQuoteDate())) {
				$errors[] = 'Quote date must be a date.';
			}
			// Quantity, unit price (0.5.1) and quoted value (0.6.0): plain numbers; "$1,250.00" is read as 1250.00.
			foreach (['qty' => 'Quantity', 'unitPrice' => 'Unit price', 'quoteValue' => 'Quoted value'] as $f => $label) {
				$get = 'get' . ucfirst($f);
				$v = $e->$get();
				if ($v === null || $v === '') {
					continue;
				}
				$n = str_replace([',', '$', ' '], '', (string)$v);
				if (!is_numeric($n) || (float)$n < 0 || (float)$n > 99999999) {
					$errors[] = "$label must be a number, e.g. 12 or 1250.00.";
				} else {
					$set = 'set' . ucfirst($f);
					$e->$set((string)(0 + $n));
				}
			}
			if ($e->getEstimatorId() !== null && $this->people->getById($e->getEstimatorId()) === null) {
				$errors[] = 'Pick the estimator from the People list.';
			}
			if (($e->getSitePlace() === null) !== ($e->getSiteState() === null)) {
				$errors[] = 'Give the job site both a town and a state, or leave both empty.';
			}
		}
		return $errors;
	}

	/** A crew-folder list ("a\nb", "a; b" or a list) as clean paths. @return list<string> */
	public static function folderList(mixed $v): array {
		if ($v === null) {
			return [];
		}
		$items = is_array($v) ? $v : preg_split('/[\n;]+/', (string)$v);
		$out = [];
		foreach ($items ?: [] as $p) {
			$p = trim((string)$p, " /\t\r");
			if ($p !== '') {
				$out[] = $p;
			}
		}
		return array_values(array_unique($out));
	}

	/** Type of work as typed in a setup file: fab / mach / mix / field, or the words. */
	public static function workType(?string $v): ?string {
		$v = mb_strtolower(trim((string)$v));
		return match (true) {
			$v === '' => null,
			in_array($v, ['fab', 'fabrication', 'f'], true) => 'fab',
			in_array($v, ['mach', 'machining', 'mch', 'm'], true) => 'mach',
			in_array($v, ['mix', 'fab and machining', 'fab & machining', 'fab/mach'], true) => 'mix',
			in_array($v, ['field', 'erection', 'millwright'], true) => 'field',
			default => $v,
		};
	}

	/**
	 * Keep a job's "closed on" in step with its status (0.5.0). A job closed here gets today's date;
	 * one loaded already closed from a setup file keeps no date (reports use its last activity).
	 * Reopening clears it.
	 */
	public static function closedDate(Job $j, ?string $before, string $today): void {
		if ($j->getStatus() === 'closed') {
			if ($before !== null && $before !== 'closed' && ($j->getClosedAt() ?? '') === '') {
				$j->setClosedAt($today);
			}
		} elseif ($j->getClosedAt() !== null) {
			$j->setClosedAt(null);
		}
	}

	/**
	 * Sold value and hour budget from a setup file (0.5.1; the S/O log's Total and EST HRS).
	 * Sold value: the customer's order is what was sold, so it replaces a value read from the
	 * estimate at Won (the estimate's figure stays in its saved totals). A value typed
	 * in CrewLedger (Jobs tab › Sold value and budget, logged as job_budget) is kept unless Overwrite.
	 * Hour budget: only fills an empty one. Changes are logged as job_budget "load".
	 *
	 * @param array{soldValue: mixed, budgetHours: mixed} $money
	 * @param list<string> $changes
	 */
	private function loadSold(Job $job, array $money, string $label, bool $overwrite, string $byUid, array &$changes): void {
		$num = function ($v): ?float {
			if ($v === null || $v === '' || is_bool($v) || is_array($v)) {
				return null;
			}
			$s = str_replace([',', '$', ' '], '', (string)$v);
			return is_numeric($s) && (float)$s >= 0 && (float)$s <= 100000000 ? round((float)$s, 2) : null;
		};
		$sold = $num($money['soldValue']);
		$hours = $num($money['budgetHours']);
		$before = ['soldValue' => $job->getSoldValue(), 'budgetHours' => $job->getBudgetHours()];
		$changed = false;
		if ($sold !== null && ($job->getSoldValue() === null || abs((float)$job->getSoldValue() - $sold) > 0.004)) {
			$typed = $this->audit->findOneWhere(['entity' => 'job_budget', 'entity_id' => (int)$job->getId(), 'action' => 'update']) !== null;
			if ($typed && !$overwrite && $job->getSoldValue() !== null) {
				$changes[] = "{$label}: soldValue was typed in CrewLedger (" . number_format((float)$job->getSoldValue(), 2) . '), the file has ' . number_format($sold, 2) . ' — kept CrewLedger’s.';
			} else {
				$job->setSoldValue($sold);
				$changed = true;
			}
		}
		if ($hours !== null && ($job->getBudgetHours() === null || $overwrite)) {
			$job->setBudgetHours($hours);
			$changed = true;
		}
		if ($changed) {
			$this->jobs->update($job);
			$a = new \OCA\CrewLedger\Db\Audit();
			$a->setEntity('job_budget');
			$a->setEntityId((int)$job->getId());
			$a->setAction('load');
			$a->setUid($byUid);
			$a->setData(json_encode(['before' => $before, 'after' => ['soldValue' => $job->getSoldValue(), 'budgetHours' => $job->getBudgetHours()]]) ?: null);
			$a->setCreatedAt($this->time->getTime());
			$this->audit->insert($a);
		}
	}

	/** Keep a quote's "lost since" in step with its status. */
	public static function lostDates(Job $q, ?string $before, int $now): void {
		if ($q->getStatus() === 'lost') {
			if ($before !== 'lost' && $q->getLostAt() === null) {
				$q->setLostAt($now);
			}
		} elseif ($q->getLostAt() !== null || $before === 'lost') {
			$q->setLostAt(null);
			$q->setWonSteps(WonService::withoutLostArchived($q->getWonSteps()));
		}
	}

	/**
	 * A safe reload: for a row CrewLedger already has, keep its values and drop from $data any field
	 * the file would change, listing it in $changes. Empty fields are filled from the file. With
	 * $overwrite the file wins, as before.
	 *
	 * @param array<string, mixed> $data
	 * @param list<string> $changes
	 * @return array<string, mixed>
	 */
	private static function samePaths(string $a, string $b): bool {
		$norm = fn (string $v) => implode("\n", array_map(fn ($p) => trim($p, " /"), explode("\n", trim($v))));
		return $norm($a) === $norm($b);
	}

	private function keepExisting(string $kind, ?Entity $row, array $data, string $label, bool $overwrite, array &$changes): array {
		if ($row === null || $overwrite) {
			return $data;
		}
		$probe = clone $row;
		$this->apply($kind, $probe, $data);
		$old = $row->jsonSerialize();
		$new = $probe->jsonSerialize();
		foreach (array_keys(self::FIELDS[$kind]) as $f) {
			if (!array_key_exists($f, $data) || !array_key_exists($f, $old)) {
				continue;
			}
			$a = $old[$f];
			$b = $new[$f];
			if ($a === $b || (is_numeric($a) && is_numeric($b) && (float)$a === (float)$b)) {
				continue;
			}
			if (is_string($a) && is_string($b) && in_array($f, ['folderPath', 'crewFolders'], true)
				&& self::samePaths($a, $b)) {
				continue; // "/AB Welding/x" and "AB Welding/x" are the same folder
			}
			if ($a === null || $a === '') {
				continue; // filling a blank is fine
			}
			if ($a === false && $b === true && !in_array($f, ['active', 'isApprover', 'isTcApprover', 'isPayrollMgr', 'isAdministrator'], true)) {
				continue; // an unticked setting is a blank too (0.4.2 kept “no” and lost “works for both companies”)
			}
			$show = fn ($v) => is_bool($v) ? ($v ? 'yes' : 'no') : ($v === null || $v === '' ? '(empty)' : '“' . mb_strimwidth((string)$v, 0, 60, '…') . '”');
			$changes[] = "{$label}: {$f} is {$show($a)} in CrewLedger, {$show($b)} in the file — kept CrewLedger’s.";
			unset($data[$f]);
		}
		return $data;
	}

	/** A setup-file person with only the old "isApprover": true gets the three roles it stood for (0.8.9). */
	public static function approverRoles(array $p): array {
		$roles = ['isTcApprover', 'isPayrollMgr', 'isAdministrator'];
		if (!array_key_exists('isApprover', $p) || !filter_var($p['isApprover'], FILTER_VALIDATE_BOOLEAN)) {
			return $p;
		}
		foreach ($roles as $r) {
			if (array_key_exists($r, $p)) {
				return $p;
			}
		}
		foreach ($roles as $r) {
			$p[$r] = true;
		}
		return $p;
	}

	/**
	 * Load a setup file. Companies are matched by code, people by email or name, jobs and quotes by
	 * company + number, so loading the same file again updates rows instead of adding them.
	 *
	 * Jobs may carry officeFolder, crewFolder (one path, several separated by ";" or a list) and
	 * deckCard (a Deck card id). A job number may name several S/Os sharing one folder
	 * ("1200-1204", "1276 1274A"); each becomes its own job linked to the same folders, and the
	 * Deck card goes to the first. Quotes (any number format, old or new) carry company, number,
	 * customer, description, workType, status (open / lost / won), folder, wonJob and deckCard.
	 *
	 * Loading never makes, moves, renames or deletes files or folders: folder links are stored as
	 * given, and any that can't be found are listed. Linked Deck cards are retitled and kept.
	 *
	 * @param array<string, mixed> $data
	 * Rows CrewLedger already has keep their values unless $overwrite: empty fields are filled from the
	 * file, and anything the file would change is listed in "changes" instead.
	 *
	 * @return array{companies: int, people: int, jobs: int, quotes: int, cards: int, suppliers: int, notes: list<string>, linkNotes: list<string>, changes: list<string>, errors: list<string>}
	 */
	public function import(array $data, string $byUid, bool $overwrite = false): array {
		$res = ['companies' => 0, 'people' => 0, 'jobs' => 0, 'quotes' => 0, 'cards' => 0, 'suppliers' => 0, 'notes' => [], 'linkNotes' => [], 'changes' => [], 'errors' => []];
		$codes = [];
		foreach ($this->companies->findWhere([]) as $c) {
			$codes[$c->getCode()] = $c->getId();
		}
		foreach ($data['companies'] ?? [] as $c) {
			$row = isset($c['code']) ? $this->companies->findOneWhere(['code' => strtoupper((string)$c['code'])]) : null;
			$c = $this->keepExisting('company', $row, $c, (string)($c['code'] ?? '?'), $overwrite, $res['changes']);
			$r = $this->save('company', ['id' => $row?->getId()] + $c, $byUid);
			if ($r['errors']) {
				$res['errors'][] = ($c['code'] ?? '?') . ': ' . implode(' ', $r['errors']);
				continue;
			}
			$codes[$r['row']['code']] = $r['row']['id'];
			$res['companies']++;
		}
		$codeOf = fn ($v) => $codes[strtoupper(trim((string)$v))] ?? null;
		// 0.4.7: the supplier list (names stay in the setup file, out of the app's code).
		if (is_array($data['suppliers'] ?? null)) {
			$sr = $this->suppliers->importSetup(array_values($data['suppliers']), $codes, $overwrite, $byUid === 'occ' ? 'occ' : $byUid);
			$res['suppliers'] = $sr['count'];
			array_push($res['errors'], ...$sr['errors']);
			array_push($res['changes'], ...$sr['changes']);
		}
		foreach ($data['people'] ?? [] as $p) {
			$p['companyId'] = $codeOf($p['company'] ?? '');
			$name = $p['displayName'] ?? trim(($p['firstName'] ?? '') . ' ' . ($p['lastName'] ?? ''));
			$row = !empty($p['email'])
				? $this->people->findOneWhere(['email' => $p['email']])
				: $this->people->findOneWhere(['display_name' => $name]);
			if ($row === null && trim((string)($p['firstName'] ?? '')) !== '' && trim((string)($p['lastName'] ?? '')) !== '') {
				// "Sam Smith (Sr.)" in the file is the "Sam Smith" already here: same first and last
				// name, and only one such person.
				$same = $this->people->findWhere(['first_name' => trim((string)$p['firstName']), 'last_name' => trim((string)$p['lastName'])]);
				if (count($same) === 1) {
					$row = $same[0];
				}
			}
			// Account links are never made from an email match (anyone can set their own email),
			// and an existing link is never replaced by a file. Links are set on the People tab.
			$fileUid = is_string($p['uid'] ?? null) && $p['uid'] !== '' ? $p['uid'] : null;
			unset($p['uid']);
			if ($fileUid !== null) {
				if ($row !== null && $row->getUid() !== null && $row->getUid() !== $fileUid) {
					$res['notes'][] = "{$name}: kept the account already linked ({$row->getUid()}), not {$fileUid}.";
				} elseif ($row === null || $row->getUid() === null) {
					$p['uid'] = $fileUid;
				}
			}
			// 0.8.9: a file from before the 0.8.7 role split ticks only "isApprover". Its approver had all
			// three of today's roles (the 0.8.7 upgrade gave them the same), so give all three. A file that
			// names any of the three (a backup download) is taken as it is, and "false" takes nothing away.
			$p = self::approverRoles($p);
			$p = $this->keepExisting('person', $row, $p, $name, $overwrite, $res['changes']);
			$r = $this->save('person', ['id' => $row?->getId()] + $p, $byUid);
			if ($r['errors']) {
				$res['errors'][] = $name . ': ' . implode(' ', $r['errors']);
				continue;
			}
			$res['people']++;
			if ($r['row']['uid'] === null && ($p['entryMode'] ?? 'self') !== 'none') {
				$res['notes'][] = $name . ' has no Nextcloud account linked yet. Link it on the People tab.';
			}
		}

		$folderSeen = [];
		$checkFolder = function (string $path, string $what) use (&$res, &$folderSeen, $byUid): void {
			if ($byUid === 'occ' || isset($folderSeen[$path])) {
				return;
			}
			$folderSeen[$path] = true;
			try {
				if (!$this->root->getUserFolder($byUid)->nodeExists($path)) {
					$res['linkNotes'][] = "{$what}: folder “{$path}” not found in your Files (link kept).";
				}
			} catch (\Throwable) {
			}
		};
		$linkCard = function (Job $j, mixed $card, string $what, array $share = []) use (&$res): void {
			if ($card === null || $card === '' || !is_numeric($card)) {
				return;
			}
			$n = $this->deck->linkCard($j, (int)$card, $share);
			if ($n === []) {
				$res['cards']++;
			} else {
				$res['linkNotes'][] = $what . ': ' . implode(' ', $n);
			}
		};

		// Jobs: a number may stand for several S/Os sharing one folder.
		$firstJob = []; // "companyId|as written" => first job
		foreach ($data['jobs'] ?? [] as $j) {
			$cid = $codeOf($j['company'] ?? '');
			$raw = (string)($j['number'] ?? '');
			$x = JobNumbers::expand($raw);
			if ($x['error'] !== null) {
				$res['errors'][] = ($raw ?: '?') . ': ' . $x['error'];
				continue;
			}
			$card = $j['deckCard'] ?? null;
			// Sold value and hour budget (0.5.1, from the S/O log): applied after the save, by their own rule.
			$money = ['soldValue' => $j['soldValue'] ?? null, 'budgetHours' => $j['budgetHours'] ?? null];
			unset($j['soldValue'], $j['budgetHours']);
			$office = isset($j['officeFolder']) ? trim((string)$j['officeFolder'], ' /') : null;
			$crew = array_key_exists('crewFolder', $j) ? self::folderList($j['crewFolder']) : null;
			unset($j['deckCard'], $j['officeFolder'], $j['crewFolder'], $j['number']);
			if ($office !== null) {
				$j['folderPath'] = $office === '' ? null : $office;
			}
			if ($crew !== null) {
				$j['crewFolders'] = $crew === [] ? null : implode("\n", $crew);
			}
			if (isset($j['workType'])) {
				$j['workType'] = self::workType((string)$j['workType']);
			}
			$j['companyId'] = $cid;
			foreach ($x['numbers'] as $i => $num) {
				$row = $cid !== null ? $this->jobs->findOneWhere(['company_id' => $cid, 'number' => $num]) : null;
				if ($row !== null && $row->getKind() === 'quote') {
					$res['errors'][] = "{$num}: that number is a quote; not loaded as a job.";
					continue;
				}
				$r = $this->save('job', ['id' => $row?->getId(), 'number' => $num] + $this->keepExisting('job', $row, $j, $num, $overwrite, $res['changes']), $byUid);
				if ($r['errors']) {
					$res['errors'][] = $num . ': ' . implode(' ', $r['errors']);
					continue;
				}
				$res['jobs']++;
				$job = $this->jobs->getById((int)$r['row']['id']);
				if ($job !== null) {
					$this->loadSold($job, $money, $num, $overwrite, $byUid, $res['changes']);
				}
				if ($i === 0 && $job !== null) {
					$firstJob[$cid . '|' . mb_strtoupper(trim($raw))] = $job;
					if ($job->getFolderPath()) {
						$checkFolder((string)$job->getFolderPath(), $num);
						$co = $this->companies->getById((int)$cid);
						$standing = $co !== null && $co->getJobsFolder() ? trim((string)$co->getJobsFolder(), '/') . '/' . self::STANDING . '/' : null;
						if ($job->getKind() === 'standing' && $standing !== null && !str_starts_with((string)$job->getFolderPath(), $standing)) {
							$res['linkNotes'][] = "{$num}: standing jobs’ office folders belong in “{$standing}” (link kept as given).";
						}
					}
					foreach (self::folderList($job->getCrewFolders()) as $cf) {
						$checkFolder($cf, $num);
					}
					$linkCard($job, $card, $num);
				}
			}
		}
		$findJob = function (?int $cid, string $raw) use (&$firstJob): ?Job {
			if ($cid === null || trim($raw) === '') {
				return null;
			}
			$key = $cid . '|' . mb_strtoupper(trim($raw));
			if (isset($firstJob[$key])) {
				return $firstJob[$key];
			}
			$x = JobNumbers::expand($raw);
			$num = $x['numbers'][0] ?? null;
			$j = $num !== null ? $this->jobs->findOneWhere(['company_id' => $cid, 'number' => $num]) : null;
			return $j !== null && $j->getKind() === 'job' ? $j : null;
		};

		// Quotes, in any number format.
		foreach ($data['quotes'] ?? [] as $q) {
			$cid = $codeOf($q['company'] ?? '');
			$num = strtoupper(trim((string)($q['number'] ?? '')));
			$status = mb_strtolower(trim((string)($q['status'] ?? 'open')));
			$status = str_starts_with($status, 'won') ? 'won' : (str_starts_with($status, 'lost') ? 'lost' : 'open');
			$wonJob = null;
			if ($status === 'won') {
				$wonJob = $findJob($cid, (string)($q['wonJob'] ?? ''));
				if ($wonJob === null) {
					$res['errors'][] = ($num ?: '?') . ': won, but its job “' . ($q['wonJob'] ?? '') . '” isn’t loaded; load the job first (Jobs). Quote not loaded.';
					continue;
				}
			}
			$row = ($cid !== null && $num !== '') ? $this->jobs->findOneWhere(['company_id' => $cid, 'number' => $num]) : null;
			if ($row !== null && $row->getKind() !== 'quote') {
				$res['errors'][] = "{$num}: that number is already a job; quote not loaded.";
				continue;
			}
			$fields = [];
			foreach (['customer', 'description', 'sitePlace', 'siteState', 'notes', 'dueDate', 'salesRef', 'salesRep', 'prevailing', 'followupDate', 'followupNotes', 'estimatorId', 'jobCode', 'siteCounty', 'quoteDate', 'quoteValue'] as $f) {
				if (array_key_exists($f, $q)) {
					$fields[$f] = $q[$f];
				}
			}
			if (array_key_exists('workType', $q)) {
				$fields['workType'] = self::workType((string)$q['workType']);
			}
			if (array_key_exists('folder', $q)) {
				$f = trim((string)$q['folder'], ' /');
				$fields['folderPath'] = $f === '' ? null : $f;
			}
			$qdata = $this->keepExisting('job', $row, ['companyId' => $cid, 'number' => $num, 'kind' => 'quote', 'status' => $status] + $fields, $num, $overwrite, $res['changes']);
			if ($row !== null && !$overwrite && $wonJob !== null && $row->getStatus() !== 'won') {
				$wonJob = null; // the quote stays as CrewLedger has it
			}
			$r = $this->save('job', ['id' => $row?->getId()] + $qdata, $byUid);
			if ($r['errors']) {
				$res['errors'][] = ($num ?: '?') . ': ' . implode(' ', $r['errors']);
				continue;
			}
			$res['quotes']++;
			$quote = $this->jobs->getById((int)$r['row']['id']);
			if ($quote === null) {
				continue;
			}
			if ($wonJob !== null && ($overwrite || !$quote->getWonJobId())) {
				$quote->setWonJobId((int)$wonJob->getId());
				$quote = $this->jobs->update($quote);
				// Every S/O in the job's range points back to the quote.
				foreach (JobNumbers::expand((string)($q['wonJob'] ?? ''))['numbers'] as $sn) {
					$sj = $this->jobs->findOneWhere(['company_id' => (int)$wonJob->getCompanyId(), 'number' => $sn]);
					if ($sj !== null && $sj->getKind() === 'job' && !$sj->getQuoteId()) {
						$sj->setQuoteId((int)$quote->getId());
						$this->jobs->update($sj);
					}
				}
			}
			if ($quote->getFolderPath()) {
				$checkFolder((string)$quote->getFolderPath(), $num);
			}
			$card = $q['deckCard'] ?? null;
			if ($card !== null && $card !== '' && is_numeric($card)) {
				// A lost quote's 30 days count from when its card last changed before CrewLedger.
				if ($status === 'lost' && ($row === null || $row->getStatus() !== 'lost' || $row->getLostAt() === null)) {
					$info = $this->deck->cardInfo((int)$card);
					if ($info !== null && $info['lastModified'] > 0) {
						$quote->setLostAt(min($info['lastModified'], $this->time->getTime()));
						$quote = $this->jobs->update($quote);
					}
				}
				$share = $wonJob !== null ? [(int)$wonJob->getId()] : [];
				if ($wonJob !== null && !$wonJob->getDeckCardId()) {
					// The job takes over its quote's card, as when a quote is won in CrewLedger.
					$n = $this->deck->linkCard($wonJob, (int)$card, [(int)$quote->getId()]);
					if ($n !== []) {
						$res['linkNotes'][] = $num . ': ' . implode(' ', $n);
					}
					$wonJob = $this->jobs->getById((int)$wonJob->getId()) ?? $wonJob;
				}
				if ($wonJob !== null && (int)$wonJob->getDeckCardId() === (int)$card) {
					// The job already holds this card: the quote just points to it.
					if ((int)$quote->getDeckCardId() !== (int)$card) {
						$quote->setDeckCardId((int)$card);
						$this->jobs->update($quote);
					}
					$res['cards']++;
				} else {
					$linkCard($quote, $card, $num, $share);
				}
			}
		}
		$res['linkNotes'] = array_values(array_unique($res['linkNotes']));
		$res['changes'] = array_values(array_unique($res['changes']));
		return $res;
	}

	private function log(string $entity, int $id, string $action, string $uid, ?array $before): void {
		$a = new Audit();
		$a->setEntity($entity);
		$a->setEntityId($id);
		$a->setAction($action);
		$a->setUid($uid);
		$a->setData($before === null ? null : (json_encode($before) ?: null));
		$a->setCreatedAt($this->time->getTime());
		$this->audit->insert($a);
	}
}
