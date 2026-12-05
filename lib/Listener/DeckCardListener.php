<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Listener;

use OCA\CrewLedger\BackgroundJob\FinishWon;
use OCA\CrewLedger\Db\Job;
use OCA\CrewLedger\Db\JobMapper;
use OCA\CrewLedger\Service\DeckService;
use OCA\CrewLedger\Service\SetupService;
use OCA\CrewLedger\Service\WonService;
use OCP\BackgroundJob\IJobList;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * Deck sends CardUpdatedEvent, with the card before and after, whenever a card is dragged to
 * another stack or edited. A CrewLedger card moved into the company's won stack makes the job;
 * into the lost stack marks the quote lost.
 *
 * The quick, all-or-nothing part (job number, link, hours) runs here, inside the person's Deck
 * request. The folder move, crew folder, chat and card title run from a queued background job,
 * so a big quote folder doesn't hold up Deck. Nothing here may throw: Deck has already saved the move.
 *
 * @template-implements IEventListener<Event>
 */
class DeckCardListener implements IEventListener {
	public function __construct(
		private JobMapper $jobs,
		private DeckService $deck,
		private WonService $won,
		private SetupService $setup,
		private IUserSession $session,
		private IJobList $jobList,
		private LoggerInterface $logger,
	) {
	}

	public function handle(Event $event): void {
		try {
			if (!method_exists($event, 'getCard') || !method_exists($event, 'getCardBefore')) {
				return;
			}
			$card = $event->getCard();
			$before = $event->getCardBefore();
			if ($before === null || (int)$before->getStackId() === (int)$card->getStackId()) {
				return; // not a move between stacks
			}
			$this->moved((int)$card->getId(), (int)$card->getStackId());
		} catch (\Throwable $e) {
			$this->logger->error('CrewLedger could not handle a Deck card move', ['exception' => $e]);
		}
	}

	public function moved(int $cardId, int $stackId): void {
		$linked = $this->jobs->findWhere(['deck_card_id' => $cardId]);
		if ($linked === []) {
			return;
		}
		// A won quote and its job share the card until the job takes it over; the quote is what's moved.
		$quote = null;
		foreach ($linked as $j) {
			if ($j->getKind() === 'quote') {
				$quote = $j;
			}
		}
		if ($quote === null) {
			return; // a job's card moved: nothing to do
		}
		$company = $this->won->company($quote);
		if ($company === null) {
			return;
		}
		$role = $this->deck->stackRole($company, $stackId);
		if ($role !== 'won' && $role !== 'lost') {
			return;
		}
		$uid = $this->session->getUser()?->getUID();
		$allowed = $uid !== null && ($this->setup->canManage($uid) || $this->setup->followUpCompany($uid) === $quote->getCompanyId());
		if (!$allowed) {
			$this->deck->comment($cardId, $uid ?? 'crewledger',
				'CrewLedger: only approvers and quote follow-up can mark ' . $quote->getNumber() . ' ' . $role
				. '. Nothing was changed; ask the office to mark it ' . $role . ' on the Quotes tab.');
			return;
		}
		if ($role === 'lost') {
			$err = $this->won->markLost($quote, $uid, 'deck');
			if ($err !== null) {
				$this->deck->comment($cardId, $uid, 'CrewLedger: ' . $err);
			}
			return;
		}
		if ($quote->getStatus() === 'won') {
			return;
		}
		$r = $this->won->markWon($quote, $uid, 'deck');
		if ($r['job'] === null) {
			$this->deck->comment($cardId, $uid, 'CrewLedger: ' . $quote->getNumber() . ' was not marked won. ' . implode(' ', $r['errors']));
			return;
		}
		$this->jobList->add(FinishWon::class, ['jobId' => (int)$r['job']->getId(), 'uid' => $uid]);
		$this->deck->comment($cardId, $uid, 'CrewLedger: won → job ' . $r['job']->getNumber()
			. '. Folder, crew folder and chat are being set up; check the Quotes tab in a few minutes.');
	}
}
