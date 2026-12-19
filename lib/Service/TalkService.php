<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Service;

use OCA\CrewLedger\Db\Company;
use OCA\CrewLedger\Db\CompanyMapper;
use OCA\CrewLedger\Db\Job;
use OCA\CrewLedger\Db\JobMapper;
use OCA\CrewLedger\Db\PersonMapper;
use OCP\App\IAppManager;
use OCP\Constants;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\Server;
use OCP\Share\IManager as IShareManager;
use OCP\Share\IShare;
use Psr\Log\LoggerInterface;

/**
 * Talk conversations for jobs.
 *
 * Each job can have one Talk conversation. Everyone in the company's crew group is in it,
 * and the job's crew-side folder(s) (see JobFolders) are shared into it for photos, drawings
 * and scope. Closed jobs become read-only. Talk is optional: when it isn't installed, these calls do nothing.
 *
 * Talk has no public API for adding groups or making conversations read-only, so this uses
 * Talk's own services, looked up by name and wrapped so a Talk change can't break time entry.
 */
class TalkService {
	private const ROOM_SERVICE = 'OCA\\Talk\\Service\\RoomService';
	private const PARTICIPANT_SERVICE = 'OCA\\Talk\\Service\\ParticipantService';
	private const MANAGER = 'OCA\\Talk\\Manager';
	private const CHAT_MANAGER = 'OCA\\Talk\\Chat\\ChatManager';
	private const TYPE_GROUP = 2;
	private const READ_WRITE = 0;
	private const READ_ONLY = 1;
	private const OWNER = 1;
	/** The quote folder's subfolder shared into a quote's chat. */
	public const QUOTE_SHARED = 'Pictures';
	private const MODERATOR = 2;

	public function __construct(
		private IAppManager $apps,
		private IGroupManager $groups,
		private IUserManager $users,
		private IRootFolder $root,
		private IShareManager $shares,
		private IURLGenerator $urls,
		private CompanyMapper $companies,
		private JobMapper $jobs,
		private PersonMapper $people,
		private JobFolders $folders,
		private LoggerInterface $logger,
	) {
	}

	public function available(): bool {
		return $this->apps->isEnabledForUser('spreed') && class_exists(self::ROOM_SERVICE);
	}

	public function roomUrl(?string $token): ?string {
		return $token ? $this->urls->linkToRouteAbsolute('spreed.Page.showCall', ['token' => $token]) : null;
	}

	/** Conversation name: "8861 · Acme · HX-100 qty 36". */
	public static function roomName(Job $job): string {
		$name = implode(' · ', array_filter([$job->getNumber(), $job->getCustomer(), $job->getDescription()]));
		return mb_substr($name, 0, 250);
	}

	public static function defaultGroupId(Company $c): string {
		return 'crewledger-' . strtolower((string)$c->getCode());
	}

	/**
	 * The company's crew group: every active person paid by the company who has a login.
	 * Kept in step with the People list, so Talk adds and removes people automatically.
	 */
	public function syncCrewGroup(Company $c): ?IGroup {
		$gid = $c->getCrewGroup() ?: self::defaultGroupId($c);
		$group = $this->groups->get($gid) ?? $this->groups->createGroup($gid);
		if ($group === null) {
			return null;
		}
		if ($group->getDisplayName() === $gid && $c->getCode()) {
			$group->setDisplayName($c->getCode() . ' crew');
		}
		$want = [];
		foreach ($this->people->findWhere(['company_id' => $c->getId(), 'active' => true]) as $p) {
			if ($p->getUid() !== null && $this->users->userExists($p->getUid())) {
				$want[$p->getUid()] = true;
			}
		}
		foreach ($group->getUsers() as $u) {
			if (!isset($want[$u->getUID()])) {
				$group->removeUser($u);
			}
			unset($want[$u->getUID()]);
		}
		foreach (array_keys($want) as $uid) {
			$user = $this->users->get($uid);
			if ($user !== null) {
				$group->addUser($user);
			}
		}
		return $group;
	}

	public function syncAllCrewGroups(): void {
		foreach ($this->companies->findWhere([]) as $c) {
			try {
				$this->syncCrewGroup($c);
			} catch (\Throwable $e) {
				$this->logger->warning('CrewLedger could not sync crew group for ' . $c->getCode(), ['exception' => $e]);
			}
		}
	}

	/**
	 * Create the job's conversation and folder if missing, or bring the name and status up to date.
	 *
	 * @return array{job: ?Job, errors: list<string>}
	 */
	public function ensureJobRoom(Job $job, string $uid): array {
		if (!$this->available()) {
			return ['job' => null, 'errors' => ['Talk isn’t installed or enabled on this server.']];
		}
		$company = $this->companies->getById((int)$job->getCompanyId());
		$owner = $this->users->get($uid);
		if ($company === null || $owner === null) {
			return ['job' => null, 'errors' => ['Unknown company or user.']];
		}
		try {
			$room = $this->room($job->getTalkToken()) ?? $this->leftOver($job, $uid);
			if ($room === null) {
				$room = Server::get(self::ROOM_SERVICE)->createConversation(self::TYPE_GROUP, self::roomName($job), $owner);
			}
			if ($job->getTalkToken() !== $room->getToken()) {
				// Saved straight away, so a later failure can't leave a conversation no job points at.
				$job->setTalkToken($room->getToken());
				$job = $this->jobs->update($job);
			}
			// Talk won't share a folder into a read-only conversation: lock a closed job's chat last.
			$this->refreshRoom($job, $room, false);
			// A chat that began as a quote chat may not have the person setting up the job in it yet.
			$this->ensureMember($room, $owner);

			$participants = Server::get(self::PARTICIPANT_SERVICE);
			$group = $this->syncCrewGroup($company);
			if ($group !== null) {
				$participants->addGroup($room, $group);
			}
			// Approvers moderate every job conversation.
			$mods = [];
			foreach ($this->people->findWhere(['is_approver' => true, 'active' => true]) as $p) {
				if ($p->getUid() !== null && $p->getUid() !== $uid && ($u = $this->users->get($p->getUid())) !== null) {
					$mods[] = ['actorType' => 'users', 'actorId' => $u->getUID(), 'displayName' => $u->getDisplayName(), 'participantType' => self::MODERATOR];
				}
			}
			if ($mods !== []) {
				$existing = array_map(fn ($pt) => $pt->getAttendee()->getActorId(), $participants->getParticipantsForRoom($room));
				$mods = array_values(array_filter($mods, fn ($m) => !in_array($m['actorId'], $existing, true)));
				if ($mods !== []) {
					$participants->addUsers($room, $mods, $owner);
				}
			}

			// The crew-side folder(s) from the company settings, never a private copy.
			$crew = $this->folders->ensureCrewFolders($company, $job, $uid);
			if ($crew['paths'] === []) {
				$this->refreshRoom($job, $room);
				$job = $this->jobs->update($job);
				return ['job' => $job, 'errors' => $crew['errors'] ?: ['No crew folder to share into the chat.']];
			}
			$job->setCrewFolders(implode("\n", $crew['paths']));
			$home = $this->root->getUserFolder($uid);
			foreach ($crew['paths'] as $p) {
				$f = $home->get($p);
				if ($f instanceof Folder) {
					$this->shareIntoRoom($f, $room->getToken(), $uid);
				}
			}
			$this->refreshRoom($job, $room);
			$job = $this->jobs->update($job);
			return ['job' => $job, 'errors' => []];
		} catch (\Throwable $e) {
			$this->logger->error('CrewLedger could not set up the Talk conversation for job ' . $job->getNumber(), ['exception' => $e]);
			return ['job' => null, 'errors' => ['Talk couldn’t set up this conversation: ' . $e->getMessage()]];
		}
	}

	/**
	 * Point a job at a conversation that already exists (e.g. one moved over from Teams).
	 *
	 * @return list<string> errors
	 */
	public function linkRoom(Job $job, string $token, string $uid): array {
		if (!$this->available()) {
			return ['Talk isn’t installed or enabled on this server.'];
		}
		$token = trim($token);
		if (!preg_match('/^[a-z0-9]{4,64}$/i', $token)) {
			return ['That isn’t a Talk conversation link or token.'];
		}
		try {
			$room = Server::get(self::MANAGER)->getRoomForUserByToken($token, $uid);
		} catch (\Throwable) {
			return ['You aren’t in that conversation, or it doesn’t exist.'];
		}
		$job->setTalkToken($room->getToken());
		$this->jobs->update($job);
		return $this->ensureJobRoom($job, $uid)['errors'];
	}

	/** Keep the name, description and read-only state in step with the job. Safe to call often. */
	public function jobChanged(Job $job): void {
		if (!$job->getTalkToken() || !$this->available()) {
			return;
		}
		try {
			$room = $this->room($job->getTalkToken());
			if ($room === null) {
				return;
			}
			if ($job->getKind() === 'quote') {
				// A quote's chat: its name follows the quote, locked when lost; once won it is the job's.
				if ($job->getStatus() === 'won') {
					return;
				}
				$svc = Server::get(self::ROOM_SERVICE);
				$name = mb_substr(self::roomName($job) . ' (quote)', 0, 250);
				if ($room->getName() !== $name) {
					$svc->setName($room, $name);
				}
				$svc->setReadOnly($room, $job->getStatus() === 'lost' ? self::READ_ONLY : self::READ_WRITE);
				return;
			}
			$this->refreshRoom($job, $room);
		} catch (\Throwable $e) {
			$this->logger->warning('CrewLedger could not update the Talk conversation for job ' . $job->getNumber(), ['exception' => $e]);
		}
	}

	private function room(?string $token): ?object {
		if (!$token) {
			return null;
		}
		try {
			return Server::get(self::MANAGER)->getRoomByToken($token);
		} catch (\Throwable) {
			return null;
		}
	}

	/** Add someone to a conversation as a moderator if they aren't in it. */
	private function ensureMember(object $room, \OCP\IUser $user): void {
		$participants = Server::get(self::PARTICIPANT_SERVICE);
		try {
			$participants->getParticipant($room, $user->getUID(), false);
		} catch (\Throwable) {
			$participants->addUsers($room, [['actorType' => 'users', 'actorId' => $user->getUID(), 'displayName' => $user->getDisplayName(), 'participantType' => self::MODERATOR]]);
		}
	}

	/**
	 * A quote's chat (0.4.3): made by whoever starts the quote (a foreman from the phone, or the office),
	 * with the company's approvers and the estimator as moderators. The quote folder's “Pictures”
	 * subfolder is shared in, so photos and notes reach the estimator; the estimate and prices stay in the
	 * office. When the quote is won this chat becomes the job's chat; when lost it is locked.
	 *
	 * @param string $folderUid someone who can see the quote folder (the starter may not)
	 * @return array{quote: ?Job, errors: list<string>}
	 */
	public function ensureQuoteRoom(Job $quote, string $starterUid, ?string $folderUid): array {
		if (!$this->available()) {
			return ['quote' => null, 'errors' => ['Talk isn’t installed or enabled on this server.']];
		}
		$starter = $this->users->get($starterUid);
		if ($starter === null) {
			return ['quote' => null, 'errors' => ['Unknown user.']];
		}
		try {
			$room = $this->room($quote->getTalkToken());
			$svc = Server::get(self::ROOM_SERVICE);
			if ($room === null) {
				$room = $svc->createConversation(self::TYPE_GROUP, mb_substr(self::roomName($quote) . ' (quote)', 0, 250), $starter);
				$quote->setTalkToken($room->getToken());
				$quote = $this->jobs->update($quote);
			}
			$svc->setDescription($room, 'Quote ' . $quote->getNumber() . '. Photos and notes for the estimate go in the shared “' . self::QUOTE_SHARED
				. '” folder. Prices and the estimate stay with the office.');
			$this->ensureMember($room, $starter);
			$want = [];
			foreach ($this->people->findWhere(['is_approver' => true, 'active' => true]) as $p) {
				if ($p->getUid() !== null && ($p->getCompanyId() === $quote->getCompanyId() || $p->getMultiCompany())) {
					$want[$p->getUid()] = true;
				}
			}
			if ($quote->getEstimatorId() !== null && ($est = $this->people->getById((int)$quote->getEstimatorId())) !== null && $est->getUid() !== null) {
				$want[$est->getUid()] = true;
			}
			if ($folderUid !== null) {
				$want[$folderUid] = true;
			}
			foreach (array_keys($want) as $u) {
				if (($user = $this->users->get((string)$u)) !== null) {
					$this->ensureMember($room, $user);
				}
			}
			$errors = [];
			if ($quote->getFolderPath() && $folderUid !== null) {
				$home = $this->root->getUserFolder($folderUid);
				$folder = $home->get((string)$quote->getFolderPath());
				if ($folder instanceof Folder) {
					$shared = $folder->nodeExists(self::QUOTE_SHARED) ? $folder->get(self::QUOTE_SHARED) : $folder->newFolder(self::QUOTE_SHARED);
					if ($shared instanceof Folder) {
						$this->shareIntoRoom($shared, $room->getToken(), $folderUid);
					}
				}
			} else {
				$errors[] = 'The quote has no folder yet, so no folder is shared into its chat.';
			}
			$svc->setReadOnly($room, $quote->getStatus() === 'lost' ? self::READ_ONLY : self::READ_WRITE);
			return ['quote' => $quote, 'errors' => $errors];
		} catch (\Throwable $e) {
			$this->logger->error('CrewLedger could not set up the Talk conversation for quote ' . $quote->getNumber(), ['exception' => $e]);
			return ['quote' => null, 'errors' => ['Talk couldn’t set up this conversation: ' . $e->getMessage()]];
		}
	}

	/** Lock a lost quote's chat, or open it again. */
	public function setQuoteRoomOpen(Job $quote, bool $open): void {
		if (!$this->available() || $quote->getTalkToken() === null) {
			return;
		}
		try {
			$room = $this->room($quote->getTalkToken());
			if ($room !== null && $this->jobs->findOneWhere(['kind' => 'job', 'talk_token' => $quote->getTalkToken()]) === null) {
				Server::get(self::ROOM_SERVICE)->setReadOnly($room, $open ? self::READ_WRITE : self::READ_ONLY);
			}
		} catch (\Throwable $e) {
			$this->logger->warning('CrewLedger could not lock the chat of quote ' . $quote->getNumber(), ['exception' => $e]);
		}
	}

	/**
	 * A conversation this user owns with exactly this job's name that no job points at: one left over
	 * when setting up the chat failed part way (0.4.2 did that for closed jobs). Reused instead of making
	 * another.
	 */
	private function leftOver(Job $job, string $uid): ?object {
		$name = self::roomName($job);
		try {
			foreach (Server::get(self::MANAGER)->getRoomsForUser($uid) as $room) {
				if ($room->getName() !== $name || $room->getType() !== self::TYPE_GROUP
					|| $this->jobs->findOneWhere(['talk_token' => $room->getToken()]) !== null) {
					continue;
				}
				$p = Server::get(self::PARTICIPANT_SERVICE)->getParticipant($room, $uid, false);
				if ($p->getAttendee()->getParticipantType() === self::OWNER) {
					return $room;
				}
			}
		} catch (\Throwable) {
		}
		return null;
	}

	private function refreshRoom(Job $job, object $room, bool $lock = true): void {
		$svc = Server::get(self::ROOM_SERVICE);
		$name = self::roomName($job);
		if ($room->getName() !== $name) {
			$svc->setName($room, $name);
		}
		$closed = $job->getStatus() !== 'open';
		$desc = $closed
			? 'Closed job. Ask the office to reopen it to keep talking here.'
			: trim(implode("\n", array_filter([
				$job->getCustomer() ? 'Customer: ' . $job->getCustomer() : null,
				$job->getSiteState() ? 'Site: ' . $job->getSitePlace() . ', ' . $job->getSiteState() : null,
				'Photos, drawings and scope go in the shared “' . JobFolders::crewName($job) . '” folder.',
			])));
		$svc->setDescription($room, mb_substr($desc, 0, 2000));
		$svc->setReadOnly($room, $closed && $lock ? self::READ_ONLY : self::READ_WRITE);
	}

	/**
	 * Post a message in a conversation as this person (added to it first if needed).
	 */
	public function postAs(?string $token, string $uid, string $text): bool {
		if (!$this->available() || !$token || ($user = $this->users->get($uid)) === null) {
			return false;
		}
		try {
			$room = $this->room($token);
			if ($room === null) {
				return false;
			}
			$this->ensureMember($room, $user);
			$participant = Server::get(self::PARTICIPANT_SERVICE)->getParticipant($room, $uid, false);
			Server::get(self::CHAT_MANAGER)->sendMessage($room, $participant, 'users', $uid, mb_substr($text, 0, 30000), new \DateTime());
			return true;
		} catch (\Throwable $e) {
			$this->logger->warning('CrewLedger could not post in a Talk conversation', ['exception' => $e]);
			return false;
		}
	}

	/** The quote's shared Pictures folder, as the person who can see the quote folder (made if missing). */
	public function quotePictures(Job $quote, string $folderUid): ?Folder {
		if (!$quote->getFolderPath()) {
			return null;
		}
		try {
			$folder = $this->root->getUserFolder($folderUid)->get((string)$quote->getFolderPath());
			if (!$folder instanceof Folder) {
				return null;
			}
			$pics = $folder->nodeExists(self::QUOTE_SHARED) ? $folder->get(self::QUOTE_SHARED) : $folder->newFolder(self::QUOTE_SHARED);
			return $pics instanceof Folder ? $pics : null;
		} catch (\Throwable) {
			return null;
		}
	}

	/** Share one file into a conversation: it shows in the chat as a picture or file. */
	public function shareFileInto(\OCP\Files\File $file, string $token, string $uid): bool {
		try {
			$share = $this->shares->newShare();
			$share->setNode($file);
			$share->setShareType(IShare::TYPE_ROOM);
			$share->setSharedWith($token);
			$share->setSharedBy($uid);
			$share->setPermissions(Constants::PERMISSION_READ);
			$this->shares->createShare($share);
			return true;
		} catch (\Throwable $e) {
			$this->logger->warning('CrewLedger could not share a photo into a Talk conversation', ['exception' => $e]);
			return false;
		}
	}

	private function shareIntoRoom(Folder $folder, string $token, string $uid): void {
		foreach ($this->shares->getSharesBy($uid, IShare::TYPE_ROOM, $folder, false, -1) as $s) {
			if ($s->getSharedWith() === $token) {
				return;
			}
		}
		$share = $this->shares->newShare();
		$share->setNode($folder);
		$share->setShareType(IShare::TYPE_ROOM);
		$share->setSharedWith($token);
		$share->setSharedBy($uid);
		$share->setPermissions(Constants::PERMISSION_ALL & ~Constants::PERMISSION_SHARE);
		$this->shares->createShare($share);
	}
}
