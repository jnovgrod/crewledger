<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Service;

use OCA\CrewLedger\Db\Audit;
use OCA\CrewLedger\Db\AuditMapper;
use OCA\CrewLedger\Db\Company;
use OCA\CrewLedger\Db\CompanyMapper;
use OCA\CrewLedger\Db\Person;
use OCA\CrewLedger\Db\PersonMapper;
use OCA\CrewLedger\Db\TimeOff;
use OCA\CrewLedger\Db\TimeOffMapper;
use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IUserManager;
use OCP\Server;
use Psr\Log\LoggerInterface;

/**
 * Time-off requests from the phone (04, 0.4.5): the days and why, posted by the person in their
 * company's time-off chat (company setting "Time off chat") so everyone sees who is off when.
 * Requests are noted, not approved. Cancelling posts that they're not off after all.
 */
class TimeOffService {
	private const MANAGER = 'OCA\\Talk\\Manager';
	private const PARTICIPANT_SERVICE = 'OCA\\Talk\\Service\\ParticipantService';
	private const CHAT_MANAGER = 'OCA\\Talk\\Chat\\ChatManager';
	private const USER = 3;
	private const MAX_DAYS = 90;
	private const PAST_DAYS = 14;

	public function __construct(
		private TimeOffMapper $requests,
		private PersonMapper $people,
		private CompanyMapper $companies,
		private AuditMapper $audit,
		private IUserManager $users,
		private IAppManager $apps,
		private ITimeFactory $time,
		private LoggerInterface $logger,
	) {
	}

	private function today(): string {
		return $this->time->getDateTime()->format('Y-m-d');
	}

	/** "Mon Dec 22" or "Mon Dec 22 – Fri Dec 26" (the year when it isn't this year). */
	public function span(string $from, string $to): string {
		$year = substr($this->today(), 0, 4);
		$fmt = fn (string $d) => (new \DateTimeImmutable($d))->format(substr($d, 0, 4) === $year ? 'D M j' : 'D M j, Y');
		return $from === $to ? $fmt($from) : $fmt($from) . ' – ' . $fmt($to);
	}

	/**
	 * The company's time-off chat: the setting holds the chat's link, its token, or its exact name.
	 */
	public function chat(?Company $c, string $uid): ?object {
		$v = trim((string)$c?->getTimeoffChat());
		if ($v === '' || !$this->apps->isEnabledForUser('spreed')) {
			return null;
		}
		$mgr = Server::get(self::MANAGER);
		$token = preg_match('~/call/([a-z0-9]+)~i', $v, $m) ? $m[1] : (preg_match('/^[a-z0-9]{4,32}$/i', $v) ? $v : null);
		if ($token !== null) {
			try {
				return $mgr->getRoomByToken($token);
			} catch (\Throwable) {
			}
		}
		// By name, among the chats of the person and of the company's approvers.
		$who = [$uid];
		foreach ($this->people->findWhere(['is_approver' => true, 'active' => true], 'id') as $p) {
			if ($p->getUid() !== null && ($c === null || $p->getCompanyId() === $c->getId())) {
				$who[] = $p->getUid();
			}
		}
		foreach (array_unique($who) as $u) {
			try {
				foreach ($mgr->getRoomsForUser($u) as $room) {
					if (strcasecmp(trim((string)$room->getName()), $v) === 0) {
						return $room;
					}
				}
			} catch (\Throwable) {
			}
		}
		return null;
	}

	/** Post as the person, adding them to the chat if they aren't in it. Returns the message id. */
	private function post(object $room, string $uid, string $text): ?int {
		$user = $this->users->get($uid);
		if ($user === null) {
			return null;
		}
		$ps = Server::get(self::PARTICIPANT_SERVICE);
		try {
			$participant = $ps->getParticipant($room, $uid, false);
		} catch (\Throwable) {
			$ps->addUsers($room, [['actorType' => 'users', 'actorId' => $uid, 'displayName' => $user->getDisplayName(), 'participantType' => self::USER]]);
			$participant = $ps->getParticipant($room, $uid, false);
		}
		$comment = Server::get(self::CHAT_MANAGER)->sendMessage($room, $participant, 'users', $uid, $text, $this->time->getDateTime());
		return (int)$comment->getId();
	}

	/**
	 * @return array{request: ?array<string, mixed>, errors: list<string>, notes: list<string>}
	 */
	public function request(Person $p, string $uid, string $from, ?string $to, string $reason): array {
		$to = $to === null || trim($to) === '' ? $from : $to;
		$reason = trim($reason);
		$errors = [];
		if (!EntryRules::isDate($from) || !EntryRules::isDate($to)) {
			$errors[] = 'Pick the day (or first and last day) off.';
		} elseif ($to < $from) {
			$errors[] = 'The last day is before the first day.';
		} else {
			$days = (int)(new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->days + 1;
			if ($days > self::MAX_DAYS) {
				$errors[] = 'That’s more than ' . self::MAX_DAYS . ' days; talk to the office.';
			}
			$earliest = (new \DateTimeImmutable($this->today()))->modify('-' . self::PAST_DAYS . ' days')->format('Y-m-d');
			if ($to < $earliest) {
				$errors[] = 'That was more than two weeks ago.';
			}
		}
		if ($reason === '') {
			$errors[] = 'Give a reason (everyone in the time-off chat sees it).';
		}
		if ($errors !== []) {
			return ['request' => null, 'errors' => $errors, 'notes' => []];
		}
		$c = $p->getCompanyId() !== null ? $this->companies->getById((int)$p->getCompanyId()) : null;
		$t = new TimeOff();
		$t->setPersonId((int)$p->getId());
		$t->setCompanyId($c?->getId());
		$t->setStartDate($from);
		$t->setEndDate($to);
		$t->setReason(mb_substr($reason, 0, 500));
		$t->setStatus('requested');
		$t->setCreatedBy($uid);
		$now = $this->time->getTime();
		$t->setCreatedAt($now);
		$t->setUpdatedAt($now);
		$t = $this->requests->insert($t);
		$notes = [];
		$room = null;
		try {
			$room = $this->chat($c, $uid);
			if ($room !== null) {
				$t->setTalkToken($room->getToken());
				$t->setMessageId($this->post($room, $uid, 'Off ' . $this->span($from, $to) . ' — ' . $reason));
				$t = $this->requests->update($t);
			}
		} catch (\Throwable $e) {
			$this->logger->warning('CrewLedger could not post a time-off request', ['exception' => $e]);
			$room = null;
		}
		if ($room === null) {
			$notes[] = 'Saved, but it isn’t in a chat: the office hasn’t set ' . ($c?->getCode() ?? 'your company') . '’s “Time off chat”. Tell the office.';
		}
		$this->log((int)$t->getId(), 'create', $uid, $t->jsonSerialize());
		return ['request' => $this->row($t, $p), 'errors' => [], 'notes' => $notes];
	}

	/** @return list<string> errors */
	public function cancel(int $id, ?Person $p, string $uid, bool $office): array {
		$t = $this->requests->getById($id);
		if ($t === null || (!$office && ($p === null || $t->getPersonId() !== $p->getId()))) {
			return ['Unknown request.'];
		}
		if ($t->getStatus() === 'cancelled') {
			return [];
		}
		$t->setStatus('cancelled');
		$t->setUpdatedAt($this->time->getTime());
		$this->requests->update($t);
		try {
			if ($t->getTalkToken()) {
				$room = Server::get(self::MANAGER)->getRoomByToken((string)$t->getTalkToken());
				$who = $this->people->getById((int)$t->getPersonId());
				$text = ($office && $who?->getUid() !== $uid ? ($who?->getDisplayName() ?? 'Someone') . ' is not off ' : 'Not off ')
					. $this->span((string)$t->getStartDate(), (string)$t->getEndDate()) . ' after all.';
				$this->post($room, $uid, $text);
			}
		} catch (\Throwable $e) {
			$this->logger->warning('CrewLedger could not post a time-off cancellation', ['exception' => $e]);
		}
		$this->log($id, 'cancel', $uid, []);
		return [];
	}

	/** @return array<string, mixed> */
	private function row(TimeOff $t, ?Person $p = null): array {
		$p ??= $this->people->getById((int)$t->getPersonId());
		return $t->jsonSerialize() + ['personName' => $p?->getDisplayName(), 'span' => $this->span((string)$t->getStartDate(), (string)$t->getEndDate())];
	}

	/**
	 * The person's own requests (recent and coming), and who else in their company is off from today on.
	 *
	 * @return array{mine: list<array<string, mixed>>, upcoming: list<array<string, mixed>>, chatSet: bool}
	 */
	public function overview(Person $p): array {
		$today = $this->today();
		$since = (new \DateTimeImmutable($today))->modify('-60 days')->format('Y-m-d');
		$mine = array_values(array_filter($this->requests->findWhere(['person_id' => (int)$p->getId()], 'start_date'), fn ($t) => $t->getEndDate() >= $since));
		usort($mine, fn ($a, $b) => strcmp((string)$b->getStartDate(), (string)$a->getStartDate()));
		$upcoming = [];
		$people = [];
		foreach ($this->people->findWhere([]) as $x) {
			$people[(int)$x->getId()] = $x;
		}
		foreach ($this->requests->findWhere(['status' => 'requested', 'company_id' => $p->getCompanyId()], 'start_date') as $t) {
			if ($t->getEndDate() >= $today) {
				$upcoming[] = array_intersect_key($this->row($t, $people[(int)$t->getPersonId()] ?? null), array_flip(['id', 'personName', 'span', 'startDate', 'endDate', 'personId']));
			}
		}
		$c = $p->getCompanyId() !== null ? $this->companies->getById((int)$p->getCompanyId()) : null;
		return [
			'mine' => array_map(fn ($t) => $this->row($t, $p), $mine),
			'upcoming' => $upcoming,
			'chatSet' => trim((string)$c?->getTimeoffChat()) !== '',
		];
	}

	private function log(int $id, string $action, string $uid, array $data): void {
		$a = new Audit();
		$a->setEntity('timeoff');
		$a->setEntityId($id);
		$a->setAction($action);
		$a->setUid($uid);
		$a->setData(json_encode($data) ?: null);
		$a->setCreatedAt($this->time->getTime());
		$this->audit->insert($a);
	}
}
