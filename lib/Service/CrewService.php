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

/**
 * Foreman crew sheets: one job, one day, several people.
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

	/** @return list<array<string, mixed>> the foreman's sheets for a day, with crew and job */
	public function sheetsFor(Person $foreman, string $date): array {
		$out = [];
		foreach ($this->days->findWhere(['foreman_id' => $foreman->getId(), 'work_date' => $date], 'id') as $d) {
			$out[] = $this->serialize($d);
		}
		return $out;
	}

	/** @return array<string, mixed> */
	private function serialize(CrewDay $d): array {
		$row = $d->jsonSerialize();
		$row['equipment'] = json_decode((string)$d->getEquipment(), true) ?: [];
		$row['job'] = $this->jobs->getById($d->getJobId())?->jsonSerialize();
		$row['members'] = [];
		foreach ($this->entries->findWhere(['crew_day_id' => $d->getId()], 'id') as $e) {
			$p = $this->people->getById($e->getPersonId());
			$row['members'][] = [
				'personId' => $e->getPersonId(), 'displayName' => $p?->getDisplayName(), 'hours' => (float)$e->getHours(),
				'status' => $e->getStatus(), 'reviewNote' => $e->getReviewNote(), 'entryId' => $e->getId(),
			];
		}
		$row['locked'] = (bool)array_filter($row['members'], fn ($m) => $m['status'] === 'approved');
		return $row;
	}

	/**
	 * Create or replace a crew sheet.
	 *
	 * @param array<string, mixed> $data
	 * @return array{sheet: ?array<string, mixed>, errors: list<string>, warnings: list<string>}
	 */
	public function save(Person $foreman, string $uid, array $data): array {
		$fail = fn (array $errors) => ['sheet' => null, 'errors' => $errors, 'warnings' => []];
		$date = (string)($data['date'] ?? '');
		/** @var ?Job $job */
		$job = isset($data['jobId']) ? $this->jobs->getById((int)$data['jobId']) : null;
		$location = (string)($data['location'] ?? 'site');
		$note = (string)EntryRules::cleanText(is_string($data['note'] ?? null) ? $data['note'] : '', 100000);
		$tag = $data['tag'] ?? null;

		$sheet = null;
		$before = null;
		if (!empty($data['id'])) {
			/** @var ?CrewDay $sheet */
			$sheet = $this->days->getById((int)$data['id']);
			if ($sheet === null || $sheet->getForemanId() !== $foreman->getId()) {
				return $fail(['That crew sheet isn’t yours to change.']);
			}
			$old = $this->entries->findWhere(['crew_day_id' => $sheet->getId()]);
			$before = $this->serialize($sheet);
			if (array_filter($old, fn (Entry $e) => $e->getStatus() === 'approved')) {
				return $fail(['Part of this sheet is already approved. Ask the office to change it.']);
			}
		}

		if ($sheet === null && $job !== null) {
			$same = $this->days->findOneWhere(['foreman_id' => $foreman->getId(), 'job_id' => $job->getId(), 'work_date' => $date]);
			if ($same !== null) {
				return $fail(['You already have a sheet for ' . $job->getNumber() . ' that day. Open it to make changes.']);
			}
		}

		$members = [];
		foreach ((array)($data['members'] ?? []) as $m) {
			$pid = (int)($m['personId'] ?? 0);
			$h = (float)($m['hours'] ?? 0);
			if ($pid === 0 || $h == 0.0) {
				continue;
			}
			if (isset($members[$pid])) {
				return $fail(['Someone is on this sheet twice.']);
			}
			$members[$pid] = $h;
		}
		if ($members === []) {
			return $fail(['Add at least one person with hours.']);
		}

		$errors = [];
		$people = [];
		$today = $this->entryService->today();
		foreach ($members as $pid => $h) {
			/** @var ?Person $p */
			$p = $this->people->getById($pid);
			if ($p === null || !$p->getActive() || (!$p->getCanBeCrew() && !$p->getIsForeman())) {
				$errors[] = 'Someone on this sheet isn’t set up to be on a crew. Ask the office.';
				continue;
			}
			$people[$pid] = $p;
			$closed = $this->entryService->isPeriodClosed($this->entryService->company($p->getCompanyId()), $date);
			foreach (EntryRules::validate($job, $date, $h, $note, $location, $tag, $today, $closed, $p->getCompanyId()) as $err) {
				$errors[] = in_array($err, ['Hours must be more than 0 and at most 24.', 'Hours must be in quarter hours.', 'That pay period is closed.'], true)
					? $p->getDisplayName() . ': ' . lcfirst($err) : $err;
			}
		}
		$errors = array_values(array_unique($errors));
		if ($errors !== []) {
			return $fail($errors);
		}

		$now = $this->time->getTime();
		$isNew = $sheet === null;
		$sheet ??= new CrewDay();
		$sheet->setForemanId($foreman->getId());
		$sheet->setWorkDate($date);
		$sheet->setJobId($job->getId());
		$sheet->setLocation($location);
		$sheet->setNote($note);
		$sheet->setLunch(filter_var($data['lunch'] ?? true, FILTER_VALIDATE_BOOLEAN));
		$sheet->setWeatherDelay(filter_var($data['weatherDelay'] ?? false, FILTER_VALIDATE_BOOLEAN));
		$sheet->setEquipment(json_encode(self::cleanEquipment((array)($data['equipment'] ?? []))) ?: '[]');
		$sheet->setExtraNote(EntryRules::cleanText(is_string($data['extraNote'] ?? null) ? $data['extraNote'] : null, 1000));
		$sheet->setEnteredBy($uid);
		$sheet->setUpdatedAt($now);
		if ($isNew) {
			$sheet->setCreatedAt($now);
			$sheet = $this->days->insert($sheet);
		} else {
			$sheet = $this->days->update($sheet);
			foreach ($this->entries->findWhere(['crew_day_id' => $sheet->getId()]) as $e) {
				$this->entries->delete($e);
			}
		}

		foreach ($members as $pid => $h) {
			$p = $people[$pid];
			[$place, $state] = EntryRules::resolveLocation($location, $job, $this->entryService->company($p->getCompanyId()));
			$e = new Entry();
			$e->setPersonId($pid);
			$e->setWorkDate($date);
			$e->setJobId($job->getId());
			$e->setHours($h);
			$e->setNote($note);
			$e->setLocation($location);
			$e->setLocPlace($place);
			$e->setLocState($state);
			$e->setStatus(EntryRules::initialStatus($job));
			$e->setTag(EntryRules::isClosedJob($job) ? $tag : null);
			$e->setCrewDayId($sheet->getId());
			$e->setEnteredBy($uid);
			$e->setCreatedAt($now);
			$e->setUpdatedAt($now);
			$this->entries->insert($e);
		}
		$this->log($sheet->getId(), $isNew ? 'create' : 'update', $uid, $isNew ? null : (json_encode($before) ?: null));
		return ['sheet' => $this->serialize($sheet), 'errors' => [], 'warnings' => $this->duplicates($sheet, $people)];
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
				if ($e->getCrewDayId() === $sheet->getId()) {
					continue;
				}
				$job = $this->jobs->getById($e->getJobId());
				$where = $job ? $job->getNumber() : 'another job';
				if ($e->getCrewDayId() !== null) {
					$other = $this->days->getById($e->getCrewDayId());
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
		/** @var ?CrewDay $sheet */
		$sheet = $this->days->getById($id);
		if ($sheet === null || $sheet->getForemanId() !== $foreman->getId()) {
			return ['That crew sheet isn’t yours to remove.'];
		}
		$list = $this->entries->findWhere(['crew_day_id' => $id]);
		if (array_filter($list, fn (Entry $e) => $e->getStatus() === 'approved')) {
			return ['Part of this sheet is already approved. Ask the office to change it.'];
		}
		foreach ($list as $e) {
			$this->entries->delete($e);
		}
		$this->days->delete($sheet);
		$this->log($id, 'delete', $uid, json_encode($sheet->jsonSerialize()) ?: null);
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

	/** @return array<int, array{foreman: ?string, sheetId: int}> crew day id => info, for approvals */
	public function info(array $ids): array {
		$out = [];
		foreach (array_unique($ids) as $id) {
			$d = $this->days->getById((int)$id);
			if ($d !== null) {
				$out[(int)$id] = [
					'sheetId' => $d->getId(),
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
