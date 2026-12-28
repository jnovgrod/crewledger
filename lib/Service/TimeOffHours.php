<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Service;

use OCA\CrewLedger\Db\Entry;
use OCA\CrewLedger\Db\EntryMapper;
use OCA\CrewLedger\Db\Job;
use OCA\CrewLedger\Db\JobMapper;
use OCA\CrewLedger\Db\Person;
use OCA\CrewLedger\Db\TimeOffMapper;
use OCP\IDBConnection;

/**
 * Hours from a time-off request (0.8.1): after asking for time off the person can enter the hours in
 * one go, as PTO or LWOP, on the days they pick. They're ordinary time-off entries the person can
 * change until they're approved with their pay period. Cancelling the request can take them off again.
 */
class TimeOffHours {
	public function __construct(
		private EntryService $entryService,
		private EntryMapper $entries,
		private JobMapper $jobs,
		private TimeOffMapper $requests,
		private PtoService $pto,
		private IDBConnection $db,
	) {
	}

	/**
	 * All of the days go in or none do.
	 *
	 * @param list<string> $dates
	 * @return array{added: int, errors: list<string>, notes: list<string>}
	 */
	public function enter(Person $p, string $uid, int $requestId, string $kind, float $hours, array $dates): array {
		$fail = fn (string ...$e) => ['added' => 0, 'errors' => array_values(array_unique($e)), 'notes' => []];
		$t = $this->requests->getById($requestId);
		if ($t === null || $t->getPersonId() !== $p->getId() || $t->getStatus() !== 'requested') {
			return $fail('That time-off request isn’t there any more.');
		}
		$number = ['pto' => PtoService::PTO_CODE, 'unpaid' => PtoService::UNPAID_CODE][$kind] ?? null;
		/** @var ?Job $job */
		$job = $number === null ? null : $this->jobs->findOneWhere(['company_id' => $p->getCompanyId(), 'kind' => 'timeoff', 'number' => $number]);
		if ($job === null) {
			return $fail('Pick PTO or LWOP.');
		}
		$dates = array_values(array_unique(array_map('strval', $dates)));
		sort($dates);
		if ($dates === []) {
			return $fail('Pick at least one day.');
		}
		foreach ($dates as $d) {
			if (!EntryRules::isDate($d) || $d < (string)$t->getStartDate() || $d > (string)$t->getEndDate()) {
				return $fail('Those days aren’t in the request.');
			}
		}
		$note = (string)$t->getReason();
		$last = null;
		$this->db->beginTransaction();
		try {
			// CL-005: duplicate check moved inside the transaction so two concurrent
			// requests can’t both pass before either commits.
			$taken = [];
			foreach ($this->entries->findForPerson((int)$p->getId(), $dates[0], end($dates)) as $e) {
				if ($this->jobs->getById((int)$e->getJobId())?->getKind() === 'timeoff') {
					$taken[(string)$e->getWorkDate()] = true;
				}
			}
			foreach ($dates as $d) {
				if (isset($taken[$d])) {
					$this->db->rollBack();
					return $fail("Time off is already entered on {$d}.");
				}
			}
			foreach ($dates as $d) {
				$r = $this->entryService->create($p, $uid, $d, (int)$job->getId(), $hours, $note, 'shop', null);
				if ($r['errors'] !== []) {
					$this->db->rollBack();
					return $fail(...array_map(fn ($x) => "{$d}: {$x}", $r['errors']));
				}
				$last = $r['entry'];
				$last->setTimeoffId($requestId);
				$this->entries->update($last);
			}
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
		return ['added' => count($dates), 'errors' => [], 'notes' => $this->pto->notesAfterSave($p, $last)];
	}

	/** @return list<Entry> */
	private function of(int $requestId): array {
		return $this->entries->findWhere(['timeoff_id' => $requestId], 'work_date');
	}

	/** Hours entered from each request, for the phone's list. @param list<int> $ids @return array<int, float> */
	public function totals(array $ids): array {
		$out = [];
		foreach ($ids as $id) {
			$out[$id] = round(array_sum(array_map(fn (Entry $e) => (float)$e->getHours(), $this->of($id))), 2);
		}
		return $out;
	}

	/** Days entered from each request: LWOP can be 0 hours, so the total alone doesn't say. @param list<int> $ids @return array<int, int> */
	public function days(array $ids): array {
		return array_combine($ids, array_map(fn (int $id) => count($this->of($id)), $ids));
	}

	/**
	 * Take a cancelled request's hours off again. Approved ones (and closed pay periods) stay: the office
	 * changes those.
	 *
	 * @return array{removed: float, kept: float}
	 */
	public function remove(Person $p, int $requestId, string $uid): array {
		$out = ['removed' => 0.0, 'kept' => 0.0];
		foreach ($this->of($requestId) as $e) {
			$h = (float)$e->getHours();
			// CL-002: if the entry’s job was changed from time-off to a work job,
			// the timeoff_id link should already be cleared (see EntryService::update).
			// Guard here too: never delete an entry whose current job is not time-off.
			$job = $this->jobs->getById((int)$e->getJobId());
			if ($job !== null && $job->getKind() !== 'timeoff') {
				$out['kept'] += $h;
				continue;
			}
			$out[$this->entryService->delete($p, (int)$e->getId(), $uid) ? 'removed' : 'kept'] += $h;
		}
		return $out;
	}
}
