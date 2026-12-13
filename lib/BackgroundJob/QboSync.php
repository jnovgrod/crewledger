<?php

declare(strict_types=1);

namespace OCA\CrewLedger\BackgroundJob;

use OCA\CrewLedger\Service\QboClient;
use OCA\CrewLedger\Service\QboService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

/**
 * Hourly read from QuickBooks for every connected company (07, 0.7.0). It also keeps the sign-in
 * alive (QuickBooks drops it after 100 days unused) and adds new jobs when a company has that on.
 * Errors are kept on the connection and shown on the QuickBooks tab.
 */
class QboSync extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private QboClient $client,
		private QboService $qbo,
	) {
		parent::__construct($time);
		$this->setInterval(3600);
	}

	protected function run($argument): void {
		if (!$this->client->hasKeys()) {
			return;
		}
		foreach ($this->client->conns() as $c) {
			$this->qbo->sync((int)$c['company_id']);
		}
	}
}
