<?php

declare(strict_types=1);

namespace OCA\CrewLedger\BackgroundJob;

use OCA\CrewLedger\Db\JobMapper;
use OCA\CrewLedger\Service\WonService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;
use OCP\IUserManager;
use OCP\IUserSession;

/**
 * The slower Won steps (folder move, estimate, crew folder, chat, card) for a quote won from Deck,
 * run as the person who moved the card so their folder access applies.
 */
class FinishWon extends QueuedJob {
	public function __construct(
		ITimeFactory $time,
		private JobMapper $jobs,
		private WonService $won,
		private IUserManager $users,
		private IUserSession $session,
	) {
		parent::__construct($time);
	}

	protected function run($argument): void {
		$job = $this->jobs->getById((int)($argument['jobId'] ?? 0));
		$user = $this->users->get((string)($argument['uid'] ?? ''));
		if ($job === null || $user === null) {
			return;
		}
		$this->session->setVolatileActiveUser($user);
		try {
			$this->won->finish($job, $user->getUID());
		} finally {
			$this->session->setVolatileActiveUser(null);
		}
	}
}
