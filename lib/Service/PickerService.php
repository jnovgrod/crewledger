<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Service;

use OCA\CrewLedger\Db\EntryMapper;
use OCA\CrewLedger\Db\Job;
use OCA\CrewLedger\Db\JobMapper;
use OCA\CrewLedger\Db\Person;

/**
 * Builds the grouped job list shown in the phone job picker.
 */
class PickerService {
	public function __construct(
		private JobMapper $jobs,
		private EntryMapper $entries,
	) {
	}

	/**
	 * @return array<string, list<array<string, mixed>>> section key => jobs
	 */
	public function forPerson(Person $person, string $today, string $query = ''): array {
		$companyId = $person->getCompanyId();
		$query = trim($query);
		// Office-only fields (internal notes) are left out of what crews see.
		$map = fn (array $list) => array_values(array_map(fn (Job $j) => array_diff_key($j->jsonSerialize(), ['notes' => true, 'folderPath' => true]), $list));

		if ($query !== '') {
			$open = $this->jobs->search($query, ['open'], 60);
			$closed = $this->jobs->search($query, ['closed'], 20);
			// A won quote's number finds its job ("L26-0412" → 8699).
			$seen = array_flip(array_map(fn (Job $j) => $j->getId(), array_merge($open, $closed)));
			foreach ($this->jobs->search($query, ['won'], 20) as $q) {
				$j = $q->getWonJobId() ? $this->jobs->getById((int)$q->getWonJobId()) : null;
				if ($j !== null && !isset($seen[$j->getId()])) {
					$seen[$j->getId()] = true;
					if ($j->getStatus() === 'open') {
						$open[] = $j;
					} else {
						$closed[] = $j;
					}
				}
			}
			return [
				'active' => $map(array_filter($open, fn (Job $j) => in_array($j->getKind(), ['job', 'standing', 'overhead', 'timeoff'], true))),
				'quotes' => $map(array_filter($open, fn (Job $j) => $j->getKind() === 'quote')),
				'closed' => $map(array_filter($closed, fn (Job $j) => in_array($j->getKind(), ['job', 'standing'], true))),
			];
		}

		$own = $companyId === null ? [] : $this->jobs->findWhere(['company_id' => $companyId, 'status' => 'open'], 'number');
		$since = (new \DateTimeImmutable($today))->modify('-14 days')->format('Y-m-d');
		$recentIds = $this->entries->recentJobIds($person->getId(), $since);
		$recent = [];
		foreach ($recentIds as $id) {
			/** @var ?Job $j */
			$j = $this->jobs->getById($id);
			if ($j !== null && $j->getStatus() === 'open' && !$j->getPinned()) {
				$recent[] = $j;
			}
		}
		$recentSet = array_flip(array_map(fn (Job $j) => $j->getId(), $recent));

		return [
			'pinned' => $map(array_filter($own, fn (Job $j) => (bool)$j->getPinned())),
			'recent' => $map($recent),
			'active' => $map(array_filter($own, fn (Job $j) => in_array($j->getKind(), ['job', 'standing'], true) && !isset($recentSet[$j->getId()]))),
			'overhead' => $map(array_filter($own, fn (Job $j) => in_array($j->getKind(), ['overhead', 'timeoff'], true) && !$j->getPinned())),
			'quotes' => $map(array_filter($own, fn (Job $j) => $j->getKind() === 'quote')),
		];
	}
}
