<?php

declare(strict_types=1);

namespace OCA\CrewLedger\AppInfo;

use OCA\CrewLedger\Listener\DeckCardListener;
use OCA\CrewLedger\Listener\ReceiptOcrListener;
use OCP\TaskProcessing\Events\TaskFailedEvent;
use OCP\TaskProcessing\Events\TaskSuccessfulEvent;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;

class Application extends App implements IBootstrap {
	public const APP_ID = 'crewledger';

	public function __construct() {
		parent::__construct(self::APP_ID);
	}

	public function register(IRegistrationContext $context): void {
		// Deck is optional; when it isn't installed this event never fires.
		$context->registerEventListener('OCA\\Deck\\Event\\CardUpdatedEvent', DeckCardListener::class);
		// Text read from receipt pictures, when the server offers it (Nextcloud Assistant).
		$context->registerEventListener(TaskSuccessfulEvent::class, ReceiptOcrListener::class);
		$context->registerEventListener(TaskFailedEvent::class, ReceiptOcrListener::class);
	}

	public function boot(IBootContext $context): void {
	}
}
