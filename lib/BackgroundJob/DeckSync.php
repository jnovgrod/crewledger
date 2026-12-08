<?php

declare(strict_types=1);

namespace OCA\CrewLedger\BackgroundJob;

use OCA\CrewLedger\Db\JobMapper;
use OCA\CrewLedger\Service\DeckService;
use OCA\CrewLedger\Service\WonService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

/**
 * Hourly safety net for card moves Deck didn't report (e.g. CrewLedger disabled at the time).
 * An open quote whose card sits in the won or lost stack is flagged on the Quotes tab for the
 * office to confirm; it isn't won automatically, because who moved it isn't known.
 */
class DeckSync extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private JobMapper $jobs,
		private DeckService $deck,
		private WonService $won,
	) {
		parent::__construct($time);
		$this->setInterval(3600);
	}

	protected function run($argument): void {
		if (!$this->deck->available()) {
			return;
		}
		// Lost quotes' cards are archived after the company's number of days (default 30).
		$this->deck->archiveLostCards($this->time->getTime());
		foreach ($this->jobs->findWhere(['kind' => 'quote', 'status' => 'open']) as $q) {
			if (!$q->getDeckCardId()) {
				continue;
			}
			$place = $this->deck->cardPlace((int)$q->getDeckCardId());
			$c = $this->won->company($q);
			$role = ($place !== null && $c !== null) ? $this->deck->stackRole($c, $place['stackId']) : null;
			$flag = in_array($role, ['won', 'lost'], true) ? $role : null;
			$steps = json_decode((string)$q->getWonSteps(), true) ?: [];
			if (($steps['cardIn'] ?? null) !== $flag) {
				$steps['cardIn'] = $flag;
				$q->setWonSteps(json_encode($steps) ?: null);
				$this->jobs->update($q);
			}
		}
	}
}
