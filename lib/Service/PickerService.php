<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Service;

use OCA\CrewLedger\Db\CompanyMapper;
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
		private CompanyMapper $companies,
		private EntryService $entryService,
	) {
	}

	/**
	 * @return array<string, list<array<string, mixed>>> section key => jobs
	 */
	public function forPerson(Person $person, string $today, string $query = ''): array {
		$companyId = $person->getCompanyId();
		$query = trim($query);
		// Office-only fields (internal notes) are left out of what crews see.
		$cos = [];
		foreach ($this->companies->findWhere([]) as $c) {
			$cos[(int)$c->getId()] = $c;
		}
		// Each company's Quoting code asks "which quote?" on the phone.
		$quoting = [];
		foreach ($cos as $c) {
			if (($q = $this->entryService->quotingJob($c)) !== null) {
				$quoting[(int)$q->getId()] = true;
			}
		}
		// No money on the phone: sold value and estimate totals stay in the office.
		$hidden = EntryService::OFFICE_ONLY;
		$map = fn (array $list) => array_values(array_map(fn (Job $j) => array_diff_key($j->jsonSerialize(), $hidden)
			+ ['companyCode' => ($cos[(int)$j->getCompanyId()] ?? null)?->getCode(), 'reference' => JobCode::reference($j, $cos[(int)$j->getCompanyId()] ?? null),
				'quoting' => isset($quoting[(int)$j->getId()]),
				// Closed in the last week: time still goes in as usual until this day (0.7.1).
				'closingUntil' => EntryRules::inCloseGrace($j, $today) ? EntryRules::closeGraceUntil($j) : null], $list));
		$multi = (bool)$person->getMultiCompany();

		if (strcasecmp($query, 'LWOP') === 0) {
			$query = PtoService::UNPAID_CODE; // shown as LWOP since 0.8.1
		}
		// "AB Shop", as overhead codes are shown since 0.8.4: that company's Shop.
		$ofCompany = null;
		foreach ($cos as $c) {
			if (preg_match('/^' . preg_quote((string)$c->getCode(), '/') . '\s+(\S.*)$/i', $query, $m)) {
				[$ofCompany, $words] = [(int)$c->getId(), $m[1]];
			}
		}
		if ($query !== '') {
			$open = $this->jobs->search($query, ['open'], 60);
			$closed = $this->jobs->search($query, ['closed'], 20);
			if ($ofCompany !== null && $open === [] && $closed === []) {
				$its = fn (string $status) => array_values(array_filter($this->jobs->search($words, [$status], 60), fn (Job $j) => (int)$j->getCompanyId() === $ofCompany));
				[$open, $closed] = [$its('open'), $its('closed')];
			}
			if ($open === [] && $closed === [] && JobCode::stripReference($query) !== $query) {
				// A full reference typed as crews write it (99-095-PM-12) finds its job.
				$open = $this->jobs->search(JobCode::stripReference($query), ['open'], 60);
				$closed = $this->jobs->search(JobCode::stripReference($query), ['closed'], 20);
			}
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
			foreach ($closed as $i => $j) {
				if (EntryRules::inCloseGrace($j, $today)) {
					$open[] = $j;
					unset($closed[$i]);
				}
			}
			return [
				'active' => $map(array_filter($open, fn (Job $j) => in_array($j->getKind(), ['job', 'standing', 'overhead', 'timeoff'], true))),
				'quotes' => $map(array_filter($open, fn (Job $j) => $j->getKind() === 'quote')),
				'closed' => $map(array_filter($closed, fn (Job $j) => in_array($j->getKind(), ['job', 'standing'], true))),
			];
		}

		if ($multi) {
			// Works for every company: all companies' open jobs and overhead; vacation and holiday only the employer's.
			$own = array_values(array_filter($this->jobs->findWhere(['status' => 'open'], 'number'),
				fn (Job $j) => $j->getKind() !== 'timeoff' || $j->getCompanyId() === $companyId));
			usort($own, fn (Job $a, Job $b) => [$a->getCompanyId() !== $companyId, $a->getNumber()] <=> [$b->getCompanyId() !== $companyId, $b->getNumber()]);
		} else {
			$own = $companyId === null ? [] : $this->jobs->findWhere(['company_id' => $companyId, 'status' => 'open'], 'number');
		}
		// Jobs closed in the last week still show with the open ones.
		foreach ($this->jobs->findWhere(['status' => 'closed'], 'number') as $j) {
			if (in_array($j->getKind(), ['job', 'standing'], true) && EntryRules::inCloseGrace($j, $today)
				&& ($multi || $j->getCompanyId() === $companyId)) {
				$own[] = $j;
			}
		}
		$since = (new \DateTimeImmutable($today))->modify('-14 days')->format('Y-m-d');
		$recentIds = $this->entries->recentJobIds($person->getId(), $since, 8, $today);
		$recent = [];
		foreach ($recentIds as $id) {
			/** @var ?Job $j */
			$j = $this->jobs->getById($id);
			if ($j !== null && ($j->getStatus() === 'open' || EntryRules::inCloseGrace($j, $today)) && !$j->getPinned()) {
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
