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
use OCP\IGroupManager;
use OCP\IUserManager;

/**
 * Office setup: companies, people and jobs. Used by the office page and by occ crewledger:import.
 */
class SetupService {
	/** field => type ('s' string, 'i' int, 'b' bool) */
	public const FIELDS = [
		'company' => [
			'code' => 's', 'name' => 's', 'shopPlace' => 's', 'shopState' => 's',
			'payPeriodDays' => 'i', 'payPeriodAnchor' => 's',
			'crewGroup' => 's', 'jobsFolder' => 's', 'talkAuto' => 'b',
			'quotePrefix' => 's', 'quotesFolder' => 's', 'estimateTemplate' => 's', 'quoteSubfolders' => 's',
			'jobNumbering' => 's', 'salesRefPrefix' => 's', 'quoteDigits' => 'i', 'crewFolders' => 's', 'deckBoards' => 's', 'deckStacks' => 's',
		],
		'person' => [
			'uid' => 's', 'email' => 's', 'firstName' => 's', 'lastName' => 's', 'displayName' => 's', 'tag' => 's',
			'companyId' => 'i', 'role' => 's', 'isForeman' => 'b', 'payType' => 's', 'onPayroll' => 'b',
			'entryMode' => 's', 'canBeCrew' => 'b', 'isApprover' => 'b', 'active' => 'b', 'quoteFollowup' => 'b',
		],
		'job' => [
			'companyId' => 'i', 'number' => 's', 'kind' => 's', 'status' => 's', 'customer' => 's', 'description' => 's',
			'sitePlace' => 's', 'siteState' => 's', 'salesRef' => 's', 'salesRep' => 'b', 'pinned' => 'b', 'prevailing' => 'b', 'notes' => 's',
			'dueDate' => 's', 'estimatorId' => 'i', 'workType' => 's', 'followupDate' => 's', 'followupNotes' => 's',
		],
	];

	/** Longest text each field may hold (matches the database columns). */
	private const MAX = [
		'company' => ['code' => 16, 'name' => 128, 'shopPlace' => 128, 'shopState' => 2, 'payPeriodAnchor' => 10, 'crewGroup' => 64, 'jobsFolder' => 255,
			'quotePrefix' => 4, 'quotesFolder' => 255, 'estimateTemplate' => 512, 'quoteSubfolders' => 255,
			'salesRefPrefix' => 8, 'crewFolders' => 512, 'deckBoards' => 512, 'deckStacks' => 255],
		'person' => ['uid' => 64, 'email' => 255, 'firstName' => 64, 'lastName' => 64, 'displayName' => 128, 'tag' => 16, 'role' => 64, 'payType' => 32, 'entryMode' => 8],
		'job' => ['number' => 32, 'kind' => 16, 'status' => 16, 'customer' => 128, 'description' => 255, 'sitePlace' => 128, 'siteState' => 2, 'salesRef' => 32, 'notes' => 2000, 'dueDate' => 10, 'workType' => 16, 'followupDate' => 10, 'followupNotes' => 4000],
	];

	private const ENUMS = [
		'person.entryMode' => ['self', 'crew', 'none'],
		'person.payType' => ['hourly', 'salary', ''],
		'job.kind' => ['job', 'standing', 'quote', 'overhead', 'timeoff'],
		'job.status' => ['open', 'closed', 'won', 'lost'],
		'job.workType' => ['fab', 'mach', 'mix', 'field'],
		'company.jobNumbering' => ['serial', 'yearly'],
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
	) {
	}

	/**
	 * Office access: anyone marked approver, or a Nextcloud admin (needed before any people exist).
	 */
	public function canManage(?string $uid): bool {
		if ($uid === null) {
			return false;
		}
		if ($this->groups->isAdmin($uid)) {
			return true;
		}
		$p = $this->people->findOneWhere(['uid' => $uid, 'active' => true]);
		return $p !== null && (bool)$p->getIsApprover();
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

	/** Office page: approvers and admins see everything; the follow-up role sees the Quotes tab only. */
	public function canOpenOffice(?string $uid): bool {
		return $this->canManage($uid) || $this->followUpCompany($uid) !== null;
	}

	/** @return list<array{id: int, displayName: ?string, companyId: ?int, active: ?bool}> names only, for pickers */
	public function peopleNames(): array {
		return array_map(fn (Person $p) => ['id' => (int)$p->getId(), 'displayName' => $p->getDisplayName(), 'companyId' => $p->getCompanyId(), 'active' => $p->getActive()],
			$this->people->findWhere([], 'last_name'));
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
		if (!$this->talk->available()) {
			return [];
		}
		$notes = [];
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
					$notes = $r['errors'];
				} else {
					$this->talk->jobChanged($e);
				}
			}
		} catch (\Throwable $ex) {
			$notes[] = 'Talk: ' . $ex->getMessage();
		}
		return $notes;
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
			if ($e->getShopState() !== null && !preg_match('/^[A-Z]{2}$/', $e->getShopState())) {
				$errors[] = 'Shop state must be two letters, e.g. MD.';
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
			if ($e->getEstimatorId() !== null && $this->people->getById($e->getEstimatorId()) === null) {
				$errors[] = 'Pick the estimator from the People list.';
			}
			if (($e->getSitePlace() === null) !== ($e->getSiteState() === null)) {
				$errors[] = 'Give the job site both a town and a state, or leave both empty.';
			}
		}
		return $errors;
	}

	/**
	 * Load a setup file. Companies are matched by code, people by email or name, jobs by company + number.
	 *
	 * @param array<string, mixed> $data
	 * @return array{companies: int, people: int, jobs: int, notes: list<string>, errors: list<string>}
	 */
	public function import(array $data, string $byUid): array {
		$res = ['companies' => 0, 'people' => 0, 'jobs' => 0, 'notes' => [], 'errors' => []];
		$codes = [];
		foreach ($this->companies->findWhere([]) as $c) {
			$codes[$c->getCode()] = $c->getId();
		}
		foreach ($data['companies'] ?? [] as $c) {
			$row = isset($c['code']) ? $this->companies->findOneWhere(['code' => $c['code']]) : null;
			$r = $this->save('company', ['id' => $row?->getId()] + $c, $byUid);
			if ($r['errors']) {
				$res['errors'][] = ($c['code'] ?? '?') . ': ' . implode(' ', $r['errors']);
				continue;
			}
			$codes[$r['row']['code']] = $r['row']['id'];
			$res['companies']++;
		}
		foreach ($data['people'] ?? [] as $p) {
			$p['companyId'] = $codes[$p['company'] ?? ''] ?? null;
			$name = $p['displayName'] ?? trim(($p['firstName'] ?? '') . ' ' . ($p['lastName'] ?? ''));
			$row = !empty($p['email'])
				? $this->people->findOneWhere(['email' => $p['email']])
				: $this->people->findOneWhere(['display_name' => $name]);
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
		foreach ($data['jobs'] ?? [] as $j) {
			$j['companyId'] = $codes[$j['company'] ?? ''] ?? null;
			$row = ($j['companyId'] !== null && isset($j['number']))
				? $this->jobs->findOneWhere(['company_id' => $j['companyId'], 'number' => $j['number']]) : null;
			$r = $this->save('job', ['id' => $row?->getId()] + $j, $byUid);
			if ($r['errors']) {
				$res['errors'][] = ($j['number'] ?? '?') . ': ' . implode(' ', $r['errors']);
				continue;
			}
			$res['jobs']++;
		}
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
