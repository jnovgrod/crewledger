<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Service;

use OCA\CrewLedger\Db\Audit;
use OCA\CrewLedger\Db\AuditMapper;
use OCA\CrewLedger\Db\CompanyMapper;
use OCA\CrewLedger\Db\CrewDay;
use OCA\CrewLedger\Db\CrewDayMapper;
use OCA\CrewLedger\Db\Entry;
use OCA\CrewLedger\Db\EntryMapper;
use OCA\CrewLedger\Db\Job;
use OCA\CrewLedger\Db\JobMapper;
use OCA\CrewLedger\Db\Person;
use OCA\CrewLedger\Db\PersonMapper;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;

/**
 * Foreman crew sheets: one crew, one day, one or more lines (job, work done, where, hours per person).
 */
class CrewService {
	public function __construct(
		private CrewDayMapper $days,
		private EntryMapper $entries,
		private PersonMapper $people,
		private JobMapper $jobs,
		private CompanyMapper $companies,
		private AuditMapper $audit,
		private EntryService $entryService,
		private ITimeFactory $time,
		private IDBConnection $db,
	) {
	}

	/**
	 * Everyone who can go on a crew sheet, the foreman's own company first.
	 *
	 * @return list<array{id: int, displayName: string, company: ?string, isForeman: bool}>
	 */
	public function crewPeople(Person $foreman): array {
		$codes = [];
		foreach ($this->companies->findWhere([]) as $c) {
			$codes[$c->getId()] = $c->getCode();
		}
		$out = [];
		foreach ($this->people->findWhere(['active' => true], 'last_name') as $p) {
			if (!$p->getCanBeCrew() && !$p->getIsForeman()) {
				continue;
			}
			$out[] = [
				'id' => $p->getId(),
				'displayName' => $p->getDisplayName(),
				'company' => $codes[$p->getCompanyId()] ?? null,
				'own' => $p->getCompanyId() === $foreman->getCompanyId(),
				'isForeman' => (bool)$p->getIsForeman(),
			];
		}
		usort($out, fn ($a, $b) => [$b['own'], $a['displayName']] <=> [$a['own'], $b['displayName']]);
		return $out;
	}

	/** Lines of one sheet share sheet_id (the first line's id); an older single-job sheet has none. */
	public static function sheetKey(CrewDay $d): int {
		return (int)($d->getSheetId() ?? $d->getId());
	}

	/** @return list<CrewDay> the lines of the foreman's sheet with this key, first line first */
	private function lines(Person $foreman, int $key): array {
		$out = [];
		$first = $this->days->getById($key);
		if ($first === null) {
			// The sheet's first line was taken off: its other lines still carry its id.
			$first = $this->days->findWhere(['sheet_id' => $key], 'id')[0] ?? null;
		}
		if ($first === null || $first->getForemanId() !== $foreman->getId()) {
			return [];
		}
		foreach ($this->days->findWhere(['foreman_id' => $foreman->getId(), 'work_date' => $first->getWorkDate()], 'id') as $d) {
			if (self::sheetKey($d) === $key) {
				$out[] = $d;
			}
		}
		return $out;
	}

	/** @return list<array<string, mixed>> the foreman's sheets for a day, each with its lines */
	public function sheetsFor(Person $foreman, string $date): array {
		$groups = [];
		foreach ($this->days->findWhere(['foreman_id' => $foreman->getId(), 'work_date' => $date], 'id') as $d) {
			$groups[self::sheetKey($d)][] = $d;
		}
		return array_values(array_map(fn (array $lines) => $this->serializeSheet($lines), $groups));
	}

	/**
	 * @param list<CrewDay> $lines
	 * @return array<string, mixed>
	 */
	private function serializeSheet(array $lines): array {
		$first = $lines[0];
		$rows = array_map(fn (CrewDay $d) => $this->serialize($d), $lines);
		$crew = [];
		foreach ($rows as $r) {
			foreach ($r['members'] as $m) {
				$crew[$m['personId']] ??= ['personId' => $m['personId'], 'displayName' => $m['displayName'], 'hours' => 0.0];
				$crew[$m['personId']]['hours'] += $m['hours'];
			}
		}
		return [
			'id' => self::sheetKey($first),
			'workDate' => $first->getWorkDate(),
			'lunch' => (bool)$first->getLunch(),
			'weatherDelay' => (bool)$first->getWeatherDelay(),
			'equipment' => json_decode((string)$first->getEquipment(), true) ?: [],
			'extraNote' => $first->getExtraNote(),
			'lines' => $rows,
			'crew' => array_values($crew),
			'locked' => (bool)array_filter($rows, fn ($r) => $r['locked']),
		];
	}

	/** @return array<string, mixed> one line */
	private function serialize(CrewDay $d): array {
		$row = $d->jsonSerialize();
		$row['equipment'] = json_decode((string)$d->getEquipment(), true) ?: [];
		$row['job'] = ($j = $this->jobs->getById($d->getJobId())) !== null ? array_diff_key($j->jsonSerialize(), EntryService::OFFICE_ONLY)
			+ ['companyCode' => $this->entryService->company((int)$j->getCompanyId())?->getCode()] : null;
		$row['members'] = [];
		foreach ($this->entries->findWhere(['crew_day_id' => $d->getId()], 'id') as $e) {
			$p = $this->people->getById($e->getPersonId());
			$row['members'][] = [
				'personId' => $e->getPersonId(), 'displayName' => $p?->getDisplayName(), 'hours' => (float)$e->getHours(),
				'status' => $e->getStatus(), 'reviewNote' => $e->getReviewNote(), 'entryId' => $e->getId(),
			];
			// Where the line was worked, as recorded (town and state).
			$row['locPlace'] = $e->getLocPlace();
			$row['locState'] = $e->getLocState();
		}
		$row['locked'] = (bool)array_filter($row['members'], fn ($m) => $m['status'] === 'approved');
		return $row;
	}

	/**
	 * Create or replace a crew sheet: one crew, one day, one or more lines. Each line has its own job,
	 * work done, where, and hours per person (lines may share a job). All lines are saved or none.
	 *
	 * Data: id (the sheet, to change it), date, lunch, weatherDelay, equipment, extraNote, and lines:
	 * [{id?, jobId, location (shop|site), shopCompanyId?, sitePlace?, siteState?, note, tag?, members: [{personId, hours}]}].
	 * A sheet sent the old way (jobId, location, note, members at the top) is one line.
	 *
	 * @param array<string, mixed> $data
	 * @return array{sheet: ?array<string, mixed>, errors: list<string>, warnings: list<string>}
	 */
	public function save(Person $foreman, string $uid, array $data): array {
		$fail = fn (array $errors) => ['sheet' => null, 'errors' => array_values(array_unique($errors)), 'warnings' => []];
		$date = (string)($data['date'] ?? '');
		$lineData = is_array($data['lines'] ?? null) ? array_values($data['lines']) : [[
			'id' => null, 'jobId' => $data['jobId'] ?? null, 'location' => $data['location'] ?? 'site', 'note' => $data['note'] ?? '',
			'tag' => $data['tag'] ?? null, 'members' => $data['members'] ?? [],
		]];
		if ($lineData === []) {
			return $fail(['Add at least one line.']);
		}
		if (count($lineData) > 20) {
			return $fail(['A crew sheet can have at most 20 lines.']);
		}

		$existing = [];
		if (!empty($data['id'])) {
			$existing = $this->lines($foreman, (int)$data['id']);
			if ($existing === []) {
				return $fail(['That crew sheet isn’t yours to change.']);
			}
			if ($existing[0]->getWorkDate() !== $date) {
				return $fail(['A crew sheet can’t move to another day. Make a new one.']);
			}
			foreach ($existing as $d) {
				if (array_filter($this->entries->findWhere(['crew_day_id' => $d->getId()]), fn (Entry $e) => $e->getStatus() === 'approved')) {
					return $fail(['Part of this sheet is already approved. Ask the office to change it.']);
				}
			}
		}
		$byId = [];
		foreach ($existing as $d) {
			$byId[(int)$d->getId()] = $d;
		}

		$errors = [];
		$today = $this->entryService->today();
		if ($date > $today) {
			// time off ahead of time goes in on My day or from the office, never on a crew sheet (0.8.1)
			return $fail(['Time can’t be logged for a future day.']);
		}
		$people = [];
		$dayHours = [];
		$plan = [];
		foreach ($lineData as $i => $l) {
			$l = is_array($l) ? $l : [];
			$label = count($lineData) > 1 ? 'Line ' . ($i + 1) . ': ' : '';
			$lineId = !empty($l['id']) ? (int)$l['id'] : null;
			if ($lineId !== null && !isset($byId[$lineId])) {
				return $fail([$label . 'that line isn’t on this sheet.']);
			}
			/** @var ?Job $job */
			$job = isset($l['jobId']) ? $this->jobs->getById((int)$l['jobId']) : null;
			$location = (string)($l['location'] ?? 'site');
			$note = (string)EntryRules::cleanText(is_string($l['note'] ?? null) ? $l['note'] : '', 100000);
			$tag = $l['tag'] ?? null;
			$where = [
				'shopCompanyId' => !empty($l['shopCompanyId']) ? (int)$l['shopCompanyId'] : null,
				'sitePlace' => is_string($l['sitePlace'] ?? null) ? $l['sitePlace'] : null,
				'siteState' => is_string($l['siteState'] ?? null) ? $l['siteState'] : null,
				'siteCounty' => is_string($l['siteCounty'] ?? null) ? $l['siteCounty'] : null,
			];
			$members = [];
			foreach ((array)($l['members'] ?? []) as $m) {
				$pid = (int)($m['personId'] ?? 0);
				$h = (float)($m['hours'] ?? 0);
				// 0 counts only when it's typed on a line for time off without pay.
				if ($pid === 0 || ($h == 0.0 && !(PtoService::bucket($job) === 'unpaid' && is_numeric($m['hours'] ?? null)))) {
					continue;
				}
				if (isset($members[$pid])) {
					return $fail([$label . 'someone is on this line twice.']);
				}
				$members[$pid] = $h;
			}
			if ($members === []) {
				$errors[] = $label . 'give at least one person hours.';
				continue;
			}
			foreach ($members as $pid => $h) {
				/** @var ?Person $p */
				$p = $people[$pid] ?? $this->people->getById($pid);
				if ($p === null || !$p->getActive() || (!$p->getCanBeCrew() && !$p->getIsForeman())) {
					$errors[] = 'Someone on this sheet isn’t set up to be on a crew. Ask the office.';
					continue;
				}
				$people[$pid] = $p;
				$dayHours[$pid] = ($dayHours[$pid] ?? 0) + $h;
				$closed = $this->entryService->isPeriodClosed($this->entryService->company(EntryRules::payCompanyId($p, $job, $date)), $date);
				foreach (EntryRules::validate($job, $date, $h, $note, $location, $tag, $today, $closed, $p->getCompanyId(), (bool)$p->getMultiCompany(), $where['siteState']) as $err) {
					$errors[] = $label . (in_array($err, ['Hours must be more than 0 and at most 24.', 'Hours must be from 0 to 24.', 'Hours must be in quarter hours.', 'That pay period is closed.'], true)
						? $p->getDisplayName() . ': ' . lcfirst($err) : $err);
				}
			}
			$plan[] = ['id' => $lineId, 'job' => $job, 'location' => $location, 'note' => $note, 'tag' => $tag, 'where' => $where, 'members' => $members];
		}
		foreach ($dayHours as $pid => $h) {
			if ($h > EntryRules::MAX_HOURS_PER_ENTRY) {
				$errors[] = $people[$pid]->getDisplayName() . ' has more than 24 h on this sheet.';
			}
		}
		if ($errors !== []) {
			return $fail($errors);
		}

		$now = $this->time->getTime();
		$isNew = $existing === [];
		$before = $isNew ? null : $this->serializeSheet($existing);
		$lunch = filter_var($data['lunch'] ?? true, FILTER_VALIDATE_BOOLEAN);
		$weather = filter_var($data['weatherDelay'] ?? false, FILTER_VALIDATE_BOOLEAN);
		$equipment = json_encode(self::cleanEquipment((array)($data['equipment'] ?? []))) ?: '[]';
		$extra = EntryRules::cleanText(is_string($data['extraNote'] ?? null) ? $data['extraNote'] : null, 1000);

		$this->db->beginTransaction();
		try {
			$key = $isNew ? null : self::sheetKey($existing[0]);
			$kept = [];
			foreach ($plan as $l) {
				$line = $l['id'] !== null ? $byId[$l['id']] : new CrewDay();
				$line->setForemanId($foreman->getId());
				$line->setWorkDate($date);
				$line->setJobId($l['job']->getId());
				$line->setLocation($l['location']);
				$line->setNote($l['note']);
				$line->setLunch($lunch);
				$line->setWeatherDelay($weather);
				$line->setEquipment($equipment);
				$line->setExtraNote($extra);
				$line->setEnteredBy($uid);
				$line->setUpdatedAt($now);
				$line->setSheetId($key);
				if ($l['id'] === null) {
					$line->setCreatedAt($now);
					$line = $this->days->insert($line);
					if ($key === null) {
						// The first line's id is the sheet's.
						$key = (int)$line->getId();
						$line->setSheetId($key);
						$line = $this->days->update($line);
					}
				} else {
					$line = $this->days->update($line);
					foreach ($this->entries->findWhere(['crew_day_id' => $line->getId()]) as $e) {
						$this->entries->delete($e);
					}
				}
				$kept[(int)$line->getId()] = true;
				foreach ($l['members'] as $pid => $h) {
					$p = $people[$pid];
					[$place, $state] = $this->entryService->place($l['location'], $l['job'], $this->entryService->company($p->getCompanyId()), $l['where']);
					[$entryJob, $quoteId] = $this->entryService->forQuote($l['job']);
					$e = new Entry();
					$e->setPersonId($pid);
					$e->setWorkDate($date);
					$e->setJobId($entryJob->getId());
					$e->setQuoteId($quoteId);
					$e->setHours($h);
					$e->setNote($l['note']);
					$e->setLocation($l['location']);
					$e->setLocPlace($place);
					$e->setLocState($state);
					$e->setStatus(EntryRules::initialStatus($l['job']));
					$e->setTag(EntryRules::isClosedJob($l['job']) ? $l['tag'] : null);
					$e->setCrewDayId($line->getId());
					$e->setEnteredBy($uid);
					$e->setCreatedAt($now);
					$e->setUpdatedAt($now);
					$this->entries->insert($e);
				}
			}
			// Lines taken off the sheet go, with their hours (none of them approved, checked above).
			foreach ($existing as $d) {
				if (!isset($kept[(int)$d->getId()])) {
					foreach ($this->entries->findWhere(['crew_day_id' => $d->getId()]) as $e) {
						$this->entries->delete($e);
					}
					$this->days->delete($d);
				}
			}
			$this->db->commit();
		} catch (\Throwable $ex) {
			$this->db->rollBack();
			throw $ex;
		}
		$lines = $this->lines($foreman, (int)$key);
		$this->log((int)$key, $isNew ? 'create' : 'update', $uid, $isNew ? null : (json_encode($before) ?: null));
		return ['sheet' => $this->serializeSheet($lines), 'errors' => [], 'warnings' => $this->duplicates($lines[0], $people)];
	}

	/**
	 * People on this sheet who also have other time that day.
	 *
	 * @param array<int, Person> $people
	 * @return list<string>
	 */
	public function duplicates(CrewDay $sheet, array $people): array {
		$warn = [];
		foreach ($people as $pid => $p) {
			foreach ($this->entries->findWhere(['person_id' => $pid, 'work_date' => $sheet->getWorkDate()]) as $e) {
				$other = $e->getCrewDayId() !== null ? $this->days->getById($e->getCrewDayId()) : null;
				if ($other !== null && self::sheetKey($other) === self::sheetKey($sheet)) {
					continue;
				}
				$job = $this->jobs->getById($e->getJobId());
				$where = $job ? $job->getNumber() : 'another job';
				if ($e->getCrewDayId() !== null) {
					if ($other !== null && $other->getForemanId() === $sheet->getForemanId()) {
						$whose = 'your other';
					} else {
						$by = $other ? $this->people->getById($other->getForemanId())?->getDisplayName() : null;
						$whose = $by ? "{$by}’s" : 'another';
					}
					$warn[] = "{$p->getDisplayName()} is also on {$whose} sheet for {$where} (" . (float)$e->getHours() . ' h).';
				} else {
					$warn[] = "{$p->getDisplayName()} also logged " . (float)$e->getHours() . " h on {$where} that day.";
				}
			}
		}
		return array_values(array_unique($warn));
	}

	/** @return list<string> errors */
	public function delete(Person $foreman, int $id, string $uid): array {
		$lines = $this->lines($foreman, $id);
		if ($lines === []) {
			// An id of a later line removes its whole sheet too.
			$d = $this->days->getById($id);
			$lines = $d !== null ? $this->lines($foreman, self::sheetKey($d)) : [];
		}
		if ($lines === []) {
			return ['That crew sheet isn’t yours to remove.'];
		}
		foreach ($lines as $d) {
			if (array_filter($this->entries->findWhere(['crew_day_id' => $d->getId()]), fn (Entry $e) => $e->getStatus() === 'approved')) {
				return ['Part of this sheet is already approved. Ask the office to change it.'];
			}
		}
		$before = json_encode($this->serializeSheet($lines)) ?: null;
		foreach ($lines as $d) {
			foreach ($this->entries->findWhere(['crew_day_id' => $d->getId()]) as $e) {
				$this->entries->delete($e);
			}
			$this->days->delete($d);
		}
		$this->log(self::sheetKey($lines[0]), 'delete', $uid, $before);
		return [];
	}

	/**
	 * @param array<mixed> $items
	 * @return list<array{name: string, kind: string, hours: ?float}>
	 */
	public static function cleanEquipment(array $items): array {
		$out = [];
		foreach ($items as $it) {
			if (!is_array($it)) {
				continue;
			}
			$name = (string)EntryRules::cleanText(is_string($it['name'] ?? null) ? $it['name'] : '', 80);
			if ($name === '') {
				continue;
			}
			$hours = isset($it['hours']) && is_numeric($it['hours']) ? min(24.0, max(0.0, (float)$it['hours'])) : null;
			$out[] = ['name' => mb_substr($name, 0, 80), 'kind' => ($it['kind'] ?? '') === 'rental' ? 'rental' : 'owned', 'hours' => $hours];
		}
		return array_slice($out, 0, 20);
	}

	/**
	 * Every time entry on the crew sheet that this crew line belongs to (0.7.1: a sheet is approved
	 * or sent back as one).
	 *
	 * @return list<int> entry ids
	 */
	public function sheetEntryIds(int $crewDayId): array {
		$d = $this->days->getById($crewDayId);
		if ($d === null) {
			return [];
		}
		$key = self::sheetKey($d);
		$ids = [];
		foreach ($this->days->findWhere(['foreman_id' => $d->getForemanId(), 'work_date' => $d->getWorkDate()], 'id') as $line) {
			if (self::sheetKey($line) !== $key) {
				continue;
			}
			foreach ($this->entries->findWhere(['crew_day_id' => (int)$line->getId()], 'id') as $e) {
				$ids[] = (int)$e->getId();
			}
		}
		return $ids;
	}

	/** @return array<int, array{foreman: ?string, sheetId: int}> crew day id => info, for approvals */
	public function info(array $ids): array {
		$out = [];
		foreach (array_unique($ids) as $id) {
			$d = $this->days->getById((int)$id);
			if ($d !== null) {
				$out[(int)$id] = [
					'sheetId' => self::sheetKey($d),
					'foreman' => $this->people->getById($d->getForemanId())?->getDisplayName(),
					'lunch' => (bool)$d->getLunch(),
					'weatherDelay' => (bool)$d->getWeatherDelay(),
					'equipment' => json_decode((string)$d->getEquipment(), true) ?: [],
					'extraNote' => $d->getExtraNote(),
				];
			}
		}
		return $out;
	}

	private function log(int $id, string $action, string $uid, ?string $data = null): void {
		$a = new Audit();
		$a->setEntity('crew_day');
		$a->setEntityId($id);
		$a->setAction($action);
		$a->setUid($uid);
		$a->setData($data);
		$a->setCreatedAt($this->time->getTime());
		$this->audit->insert($a);
	}
}
