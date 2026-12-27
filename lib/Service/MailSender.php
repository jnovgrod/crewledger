<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Service;

use OCP\EventDispatcher\IEventDispatcher;
use OCP\Mail\Provider\Address;
use OCP\Mail\Provider\Attachment;
use OCP\Mail\Provider\IManager;
use OCP\Mail\Provider\IMessageSend;
use OCP\Mail\Provider\IService;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Sends an email from the person's own mailbox, as connected in Nextcloud's Mail app (0.8.2).
 * CrewLedger never sees the mailbox password.
 *
 * The Mail app doesn't report a refused message: it leaves it in its outbox and returns as if all
 * went well, and may try again later by itself. So "sent" here means the Mail app announced that
 * the mail server took it. Anything that surely didn't go is taken out of the Mail app's outbox, so
 * it can't go out later on its own next to a second try.
 */
class MailSender {
	private const SENT_EVENT = 'OCA\\Mail\\Events\\MessageSentEvent';
	private const OUTBOX = 'OCA\\Mail\\Service\\OutboxService';
	// OCA\Mail\Db\LocalMessage::STATUS_…
	private const NO_SENT_FOLDER = 1;
	private const SERVER_REFUSED = 10;
	private const COPY_FAILED = 11;
	private const ERROR = 13;

	public function __construct(
		private IManager $mail,
		private IEventDispatcher $events,
		private ContainerInterface $container,
		private LoggerInterface $logger,
	) {
	}

	/** Whether the server has an app that can send mail for people. */
	public function available(): bool {
		return $this->mail->has();
	}

	/** @return list<array{id: string, address: string, label: string}> the person's mailboxes that can send */
	public function accounts(string $uid): array {
		$out = [];
		foreach ($this->mail->services($uid) as $provider => $services) {
			foreach ($services as $s) {
				$address = trim((string)$s->getPrimaryAddress()->getAddress());
				if ($s instanceof IMessageSend && $s->capable('MessageSend') && $address !== '') {
					$out[] = ['id' => $provider . ':' . $s->id(), 'address' => $address, 'label' => $s->getLabel()];
				}
			}
		}
		return $out;
	}

	/**
	 * @param list<string> $to
	 * @param list<array{name: string, type: string, data: string}> $more drawings and the like, after the first file
	 * @return array{state: string, note: ?string} state: sent, failed (didn't go) or unclear
	 */
	public function send(string $uid, string $accountId, array $to, string $subject, string $body, string $fileName, string $fileType, string $data, array $more = []): array {
		[$provider, $id] = explode(':', $accountId, 2) + [1 => ''];
		$service = $this->mail->findServiceById($uid, $id, $provider);
		if (!$service instanceof IService || !$service instanceof IMessageSend) {
			return ['state' => 'failed', 'note' => 'That mailbox isn’t connected in Nextcloud’s Mail app any more.'];
		}
		$m = $service->initiateMessage();
		$m->setFrom($service->getPrimaryAddress());
		$m->setTo(...array_map(fn ($a) => new Address($a), $to));
		$m->setSubject($subject);
		$m->setBodyPlain($body);
		$m->setAttachments(new Attachment($data, $fileName, $fileType), ...array_map(fn ($x) => new Attachment($x['data'], $x['name'], $x['type']), $more));

		$watched = class_exists(self::SENT_EVENT);
		$taken = false;
		$listen = function (object $e) use (&$taken, $subject): void {
			if (method_exists($e, 'getLocalMessage') && $e->getLocalMessage()->getSubject() === $subject) {
				$taken = true;
			}
		};
		$before = array_keys($this->outbox($uid));
		$error = null;
		if ($watched) {
			$this->events->addListener(self::SENT_EVENT, $listen);
		}
		try {
			$service->sendMessage($m);
		} catch (\Throwable $e) {
			$error = $e;
			$this->logger->warning('CrewLedger: the Mail app couldn’t send “' . $subject . '”', ['exception' => $e]);
		} finally {
			if ($watched) {
				$this->events->removeListener(self::SENT_EVENT, $listen);
			}
		}
		$left = null;
		foreach ($this->outbox($uid) as $k => $x) {
			if (!in_array($k, $before, true) && $x->getSubject() === $subject) {
				$left = $x;
			}
		}
		$status = $left === null ? null : (int)$left->getStatus();
		if ($taken) {
			if ($left === null) {
				return ['state' => 'sent', 'note' => null];
			}
			// It went. The Mail app itself retries the copy for the Sent folder; anything else left would go out twice.
			if ($status !== self::COPY_FAILED) {
				$this->drop($uid, $left);
			}
			return ['state' => 'sent', 'note' => 'It went out, but the copy for your Sent folder hasn’t saved yet.'];
		}
		if (!$watched) {
			return $error === null ? ['state' => 'unclear', 'note' => 'It was handed to your mail app, which doesn’t say whether it went. Look in your Sent folder.']
				: ['state' => 'failed', 'note' => 'Your mail app couldn’t send it.'];
		}
		if ($left !== null && $status === self::ERROR) {
			$refused = method_exists($left, 'getRejectedRecipients') ? (array)$left->getRejectedRecipients() : [];
			if ($refused === []) {
				return ['state' => 'unclear', 'note' => 'The mail server answered with an error, most often because of a wrong address. Check the address, and look in your Sent folder before sending again. Mail › Outbox has the details.'];
			}
			$this->drop($uid, $left);
			return ['state' => 'failed', 'note' => 'The mail server refused ' . implode(', ', $refused) . '. Check the address.'];
		}
		if ($left !== null && !$this->drop($uid, $left)) {
			return ['state' => 'unclear', 'note' => 'It didn’t go yet, and it’s waiting in Mail › Outbox, which may still send it. Look there before sending again.'];
		}
		return ['state' => 'failed', 'note' => match (true) {
			$status === self::NO_SENT_FOLDER => 'Your mailbox has no Sent folder picked. In Nextcloud’s Mail app, open the account’s settings, pick one under the default folders, and send again.',
			$status === self::SERVER_REFUSED => 'The mail server didn’t take it. Check that you can send from Nextcloud’s Mail app, then send again.',
			default => 'Nextcloud’s Mail app couldn’t reach your mailbox. Check that Mail still opens it, then send again.',
		}];
	}

	/** @return array<int, object> the Mail app's messages waiting to go, by id */
	private function outbox(string $uid): array {
		if (!class_exists(self::OUTBOX)) {
			return [];
		}
		try {
			$out = [];
			foreach ($this->container->get(self::OUTBOX)->getMessages($uid) as $m) {
				$out[(int)$m->getId()] = $m;
			}
			return $out;
		} catch (\Throwable $e) {
			$this->logger->warning('CrewLedger couldn’t look in the Mail app’s outbox', ['exception' => $e]);
			return [];
		}
	}

	private function drop(string $uid, object $message): bool {
		try {
			$this->container->get(self::OUTBOX)->deleteMessage($uid, $message);
			return true;
		} catch (\Throwable $e) {
			$this->logger->warning('CrewLedger couldn’t take a message out of the Mail app’s outbox', ['exception' => $e]);
			return false;
		}
	}
}
