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
 * and the job's "Crew" folder is shared into it for photos, drawings and scope. Closed jobs
 * become read-only. Talk is optional: when it isn't installed, these calls do nothing.
 *
 * Talk has no public API for adding groups or making conversations read-only, so this uses
 * Talk's own services, looked up by name and wrapped so a Talk change can't break time entry.
 */
class TalkService {
	private const ROOM_SERVICE = 'OCA\\Talk\\Service\\RoomService';
	private const PARTICIPANT_SERVICE = 'OCA\\Talk\\Service\\ParticipantService';
	private const MANAGER = 'OCA\\Talk\\Manager';
	private const TYPE_GROUP = 2;
	private const READ_WRITE = 0;
	private const READ_ONLY = 1;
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
		private LoggerInterface $logger,
	) {
	}

	public function available(): bool {
		return $this->apps->isEnabledForUser('spreed') && class_exists(self::ROOM_SERVICE);
	}

	public function roomUrl(?string $token): ?string {
		return $token ? $this->urls->linkToRouteAbsolute('spreed.Page.showCall', ['token' => $token]) : null;
	}

	/** Conversation name: "8861 · IMSC · HE10108rA qty 36". */
	public static function roomName(Job $job): string {
		$name = implode(' · ', array_filter([$job->getNumber(), $job->getCustomer(), $job->getDescription()]));
		return mb_substr($name, 0, 250);
	}

	/** Folder name for a job: "8861 IMSC", with characters Files doesn't allow removed. */
	public static function folderName(Job $job): string {
		$name = trim($job->getNumber() . ' ' . ($job->getCustomer() ?? ''));
		$name = (string)preg_replace('#[\\\\/:*?"<>|\x00-\x1F]+#', ' ', $name);
		$name = (string)preg_replace('/\.{2,}/', ' ', $name);
		$name = trim((string)preg_replace('/\s+/', ' ', $name), ' .');
		return mb_substr($name !== '' ? $name : 'job', 0, 120);
	}

	/** The subfolder shared into the chat: "8861 IMSC - Crew". */
	public static function crewFolderName(Job $job): string {
		return self::folderName($job) . ' - Crew';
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
			$room = $this->room($job->getTalkToken());
			if ($room === null) {
				$room = Server::get(self::ROOM_SERVICE)->createConversation(self::TYPE_GROUP, self::roomName($job), $owner);
				$job->setTalkToken($room->getToken());
			}
			$this->refreshRoom($job, $room);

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

			$folder = $this->jobFolder($company, $job, $uid);
			// Named with the job so it's recognisable in everyone's Talk folder.
			$crewName = self::crewFolderName($job);
			$crew = $folder->nodeExists($crewName) ? $folder->get($crewName) : $folder->newFolder($crewName);
			if ($crew instanceof Folder) {
				$this->shareIntoRoom($crew, $room->getToken(), $uid);
			}
			$job->setFolderPath($this->root->getUserFolder($uid)->getRelativePath($folder->getPath()));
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
			if ($room !== null) {
				$this->refreshRoom($job, $room);
			}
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

	private function refreshRoom(Job $job, object $room): void {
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
				'Photos, drawings and scope go in the shared “' . self::crewFolderName($job) . '” folder.',
			])));
		$svc->setDescription($room, mb_substr($desc, 0, 2000));
		$svc->setReadOnly($room, $closed ? self::READ_ONLY : self::READ_WRITE);
	}

	/** "<jobs folder>/<number customer>", created in the acting approver's Files. */
	private function jobFolder(Company $c, Job $job, string $uid): Folder {
		$base = trim((string)($c->getJobsFolder() ?: 'CrewLedger Jobs/' . $c->getCode()), '/');
		$folder = $this->root->getUserFolder($uid);
		if ($job->getFolderPath()) {
			try {
				$existing = $folder->get($job->getFolderPath());
				if ($existing instanceof Folder) {
					return $existing;
				}
			} catch (\Throwable) {
				// moved or deleted: make it again below
			}
		}
		foreach (array_merge(explode('/', $base), [self::folderName($job)]) as $part) {
			$part = trim($part);
			if ($part === '' || $part === '.' || $part === '..') {
				continue;
			}
			$next = $folder->nodeExists($part) ? $folder->get($part) : $folder->newFolder($part);
			if (!$next instanceof Folder) {
				throw new \RuntimeException("“{$part}” exists but isn’t a folder.");
			}
			$folder = $next;
		}
		return $folder;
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
