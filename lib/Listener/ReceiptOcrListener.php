<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Listener;

use OCA\CrewLedger\Service\ReceiptService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\TaskProcessing\Events\TaskFailedEvent;
use OCP\TaskProcessing\Events\TaskSuccessfulEvent;

/**
 * The server finished reading a receipt's picture (Nextcloud Assistant OCR): fill in what's empty.
 *
 * @template-implements IEventListener<Event>
 */
class ReceiptOcrListener implements IEventListener {
	public function __construct(
		private ReceiptService $receipts,
	) {
	}

	public function handle(Event $event): void {
		if (!$event instanceof TaskSuccessfulEvent && !$event instanceof TaskFailedEvent) {
			return;
		}
		$task = $event->getTask();
		if ($task->getAppId() !== 'crewledger' || !preg_match('/^receipt:(\d+)$/', (string)$task->getCustomId(), $m)) {
			return;
		}
		try {
			$text = null;
			if ($event instanceof TaskSuccessfulEvent) {
				$out = $task->getOutput()['output'] ?? null;
				$text = is_array($out) ? implode("\n", array_map('strval', $out)) : (is_string($out) ? $out : null);
			}
			$this->receipts->ocrDone((int)$m[1], $text);
		} catch (\Throwable) {
			// Reading the text is a help, never required.
		}
	}
}
