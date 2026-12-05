<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Service;

use OCA\CrewLedger\Db\Company;
use OCA\CrewLedger\Db\CompanyMapper;
use OCA\CrewLedger\Db\Job;
use OCA\CrewLedger\Db\JobMapper;
use OCP\App\IAppManager;
use OCP\Comments\ICommentsManager;
use OCP\IDBConnection;
use OCP\IURLGenerator;
use OCP\Server;
use Psr\Log\LoggerInterface;

/**
 * A Deck card for each quote, which stays the job's card once the quote is won.
 *
 * - Board: company setting "Deck boards" by type of work ("fab: …; mach: …", or one board).
 * - Stacks: company setting "Deck stacks": new quotes, won, lost (default Quoted, Won, Lost); added if missing.
 * - Title: "number · customer · description · $", kept up to date by CrewLedger.
 * - Moving a card into the won or lost stack is picked up by DeckListener.
 *
 * Cards and stacks are written through Deck's own mappers, so they don't depend on the acting
 * person's board rights, and CrewLedger's own moves don't fire Deck events back at itself.
 * Deck is optional: without it these calls do nothing.
 */
class DeckService {
	private const CARD = 'OCA\\Deck\\Db\\Card';
	private const CARD_MAPPER = 'OCA\\Deck\\Db\\CardMapper';
	private const STACK = 'OCA\\Deck\\Db\\Stack';
	private const STACK_MAPPER = 'OCA\\Deck\\Db\\StackMapper';
	public const DEFAULT_STACKS = ['Quoted', 'Won', 'Lost'];

	public function __construct(
		private IAppManager $apps,
		private IDBConnection $db,
		private CompanyMapper $companies,
		private JobMapper $jobs,
		private IURLGenerator $urls,
		private LoggerInterface $logger,
	) {
	}

	public function available(): bool {
		return $this->apps->isInstalled('deck') && class_exists(self::CARD_MAPPER);
	}

	/** @return array{0: string, 1: string, 2: string} new quotes, won, lost */
	public static function stackNames(Company $c): array {
		$names = array_values(array_filter(array_map('trim', explode(',', (string)$c->getDeckStacks())), fn ($n) => $n !== ''));
		if ($c->getDeckStacks() === null || trim((string)$c->getDeckStacks()) === '') {
			return self::DEFAULT_STACKS;
		}
		return count($names) === 3 ? [$names[0], $names[1], $names[2]] : $names;
	}

	/** "8866 · Acme · Steel catwalk · $12,500" (parts left out when empty). */
	public static function title(Job $job): string {
		$money = $job->getSoldValue() !== null && $job->getSoldValue() > 0
			? '$' . number_format((float)$job->getSoldValue(), 0) : null;
		$title = implode(' · ', array_filter([$job->getNumber(), $job->getCustomer(), $job->getDescription(), $money],
			fn ($p) => $p !== null && $p !== ''));
		return mb_substr($title, 0, 255);
	}

	// --- reading Deck --------------------------------------------------------------

	private function boardId(string $title): ?int {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')->from('deck_boards')
			->where($qb->expr()->eq('title', $qb->createNamedParameter($title)))
			->andWhere($qb->expr()->eq('deleted_at', $qb->createNamedParameter(0)))
			->andWhere($qb->expr()->eq('archived', $qb->createNamedParameter(false, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_BOOL)))
			->orderBy('id');
		$r = $qb->executeQuery();
		$id = $r->fetchOne();
		$r->closeCursor();
		return $id === false ? null : (int)$id;
	}

	/** @return array<string, int> lower-case stack title => id */
	private function stacks(int $boardId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'title')->from('deck_stacks')
			->where($qb->expr()->eq('board_id', $qb->createNamedParameter($boardId)))
			->andWhere($qb->expr()->eq('deleted_at', $qb->createNamedParameter(0)))
			->orderBy('order');
		$r = $qb->executeQuery();
		$out = [];
		while ($row = $r->fetch()) {
			$out[mb_strtolower(trim((string)$row['title']))] ??= (int)$row['id'];
		}
		$r->closeCursor();
		return $out;
	}

	/** @return array{stackId: int, boardId: int}|null */
	public function cardPlace(int $cardId): ?array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('c.stack_id', 's.board_id')->from('deck_cards', 'c')
			->join('c', 'deck_stacks', 's', $qb->expr()->eq('s.id', 'c.stack_id'))
			->where($qb->expr()->eq('c.id', $qb->createNamedParameter($cardId)))
			->andWhere($qb->expr()->eq('c.deleted_at', $qb->createNamedParameter(0)));
		$r = $qb->executeQuery();
		$row = $r->fetch();
		$r->closeCursor();
		return $row ? ['stackId' => (int)$row['stack_id'], 'boardId' => (int)$row['board_id']] : null;
	}

	public function stackTitle(int $stackId): ?string {
		$qb = $this->db->getQueryBuilder();
		$qb->select('title')->from('deck_stacks')->where($qb->expr()->eq('id', $qb->createNamedParameter($stackId)));
		$r = $qb->executeQuery();
		$t = $r->fetchOne();
		$r->closeCursor();
		return $t === false ? null : (string)$t;
	}

	/** Which of the company's three stacks a stack is: quoted, won, lost, or null. */
	public function stackRole(Company $c, int $stackId): ?string {
		$t = $this->stackTitle($stackId);
		if ($t === null) {
			return null;
		}
		[$q, $w, $l] = array_map('mb_strtolower', self::stackNames($c));
		return match (mb_strtolower(trim($t))) {
			$w => 'won',
			$l => 'lost',
			$q => 'quoted',
			default => null,
		};
	}

	// --- writing Deck --------------------------------------------------------------

	/**
	 * Make the job's card if it has none (or its card was deleted), else bring its title up to date
	 * and put it in the stack that matches the job's status.
	 *
	 * @return list<string> notes
	 */
	public function ensureCard(Job $job, string $uid): array {
		if (!$this->available() || !in_array($job->getKind(), ['quote', 'job'], true)) {
			return [];
		}
		$c = $this->companies->getById((int)$job->getCompanyId());
		if ($c === null) {
			return [];
		}
		$boards = JobFolders::pick(JobFolders::parseMap((string)$c->getDeckBoards()) ?? [], $job->getWorkType());
		if ($boards === []) {
			return ['No Deck card: set “Deck boards” for ' . $c->getCode() . ' on the Companies tab.'];
		}
		try {
			$boardId = $this->boardId($boards[0]);
			if ($boardId === null) {
				return ['No Deck card: there’s no Deck board called “' . $boards[0] . '”.'];
			}
			$role = match (true) {
				$job->getKind() === 'job', $job->getStatus() === 'won' => 1,
				$job->getStatus() === 'lost' => 2,
				default => 0,
			};
			// All three stacks exist from the first card, so there's a Won stack to drag to.
			$ids = array_map(fn (string $t) => $this->stack($boardId, $t), self::stackNames($c));
			$stackId = $ids[$role];
			$mapper = Server::get(self::CARD_MAPPER);
			$card = null;
			if ($job->getDeckCardId()) {
				try {
					$card = $mapper->find((int)$job->getDeckCardId(), false);
					if ($card->getDeletedAt()) {
						$card = null;
					}
				} catch (\Throwable) {
					$card = null;
				}
			}
			if ($card === null) {
				$cls = self::CARD;
				$card = new $cls();
				$card->setTitle(self::title($job));
				$card->setDescription($this->description($job));
				$card->setStackId($stackId);
				$card->setType('plain');
				$card->setOrder(999);
				$card->setOwner($uid);
				$card->setCreatedAt(time());
				$card->setLastModified(time());
				$card = $mapper->insert($card);
				$job->setDeckCardId((int)$card->getId());
				$this->jobs->update($job);
				return [];
			}
			$changed = false;
			if ($card->getTitle() !== self::title($job)) {
				$card->setTitle(self::title($job));
				$changed = true;
			}
			// Follow CrewLedger's status, but only out of the company's own stacks; a card the
			// office parked elsewhere (e.g. "On hold") is left where it is until it's won or lost.
			$current = $this->stackRole($c, (int)$card->getStackId());
			$want = ['quoted', 'won', 'lost'][$role];
			if ($current !== $want && ($current !== null || $want !== 'quoted')) {
				$card->setStackId($stackId);
				$changed = true;
			}
			if ($changed) {
				$card->setLastModified(time());
				$mapper->update($card);
			}
			return [];
		} catch (\Throwable $e) {
			$this->logger->warning('CrewLedger could not update the Deck card for ' . $job->getNumber(), ['exception' => $e]);
			return ['Deck card not updated: ' . $e->getMessage()];
		}
	}

	/** The stack's id on the board, adding the stack at the end if it's missing. */
	private function stack(int $boardId, string $title): int {
		$stacks = $this->stacks($boardId);
		$key = mb_strtolower(trim($title));
		if (isset($stacks[$key])) {
			return $stacks[$key];
		}
		$cls = self::STACK;
		$s = new $cls();
		$s->setTitle($title);
		$s->setBoardId($boardId);
		$s->setOrder(count($stacks) + 1);
		$s->setLastModified(time());
		return (int)Server::get(self::STACK_MAPPER)->insert($s)->getId();
	}

	private function description(Job $job): string {
		$url = $this->urls->linkToRouteAbsolute('crewledger.page.office') . '#quotes';
		return "Made by CrewLedger for {$job->getNumber()}. The title is kept up to date by CrewLedger.\n\n"
			. "Move this card to the won stack to make the job (approvers and quote follow-up only).\n\n"
			. "[Open in CrewLedger]({$url})";
	}

	/** Leave a comment on a card, e.g. why a move to Won didn't make the job. */
	public function comment(int $cardId, string $uid, string $message): void {
		try {
			$cm = Server::get(ICommentsManager::class);
			$comment = $cm->create('users', $uid, 'deckCard', (string)$cardId);
			$comment->setMessage(mb_substr($message, 0, 1000));
			$comment->setVerb('comment');
			$cm->save($comment);
		} catch (\Throwable $e) {
			$this->logger->warning('CrewLedger could not comment on Deck card ' . $cardId, ['exception' => $e]);
		}
	}
}
