<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Service;

use OCA\CrewLedger\Db\CompanyMapper;
use OCA\CrewLedger\Db\Job;
use OCA\CrewLedger\Db\JobMapper;
use OCA\CrewLedger\Db\Person;
use OCA\CrewLedger\Db\PersonMapper;
use OCP\IUserManager;

/**
 * Quotes started from the phone by people allowed to (a per-person setting, e.g. foremen). They give the
 * customer, what's wanted and where; CrewLedger gives the next quote number, makes the quote folder and
 * estimate in Estimating (as someone in the office, since the starter usually can't see Estimating), a
 * Deck card, and a quote chat with the office in it and the quote's Pictures folder shared in.
 * The starter never sees prices, the estimate or the Estimating folder.
 */
class FieldQuoteService {
	/** What the phone shows of a quote. */
	private const SHOWN = ['id', 'companyId', 'number', 'status', 'customer', 'description', 'sitePlace', 'siteState', 'siteCounty', 'workType', 'talkToken', 'createdAt', 'wonJobId'];

	public function __construct(
		private QuoteService $quotes,
		private DeckService $deck,
		private TalkService $talk,
		private JobMapper $jobs,
		private CompanyMapper $companies,
		private PersonMapper $people,
		private IUserManager $users,
	) {
	}

	/** @return array<string, mixed> */
	public static function shown(Job $q, ?string $companyCode = null, ?string $wonJobNumber = null): array {
		return array_intersect_key($q->jsonSerialize(), array_flip(self::SHOWN)) + ['companyCode' => $companyCode, 'wonJobNumber' => $wonJobNumber];
	}

	/** @return list<int> companies this person may start quotes for */
	public function companiesFor(Person $p): array {
		if (!$p->getStartQuotes()) {
			return [];
		}
		if ($p->getMultiCompany()) {
			return array_map(fn ($c) => (int)$c->getId(), $this->companies->findWhere([], 'code'));
		}
		return $p->getCompanyId() !== null ? [(int)$p->getCompanyId()] : [];
	}

	/** @return array{companies: list<array<string, mixed>>, quotes: list<array<string, mixed>>} */
	public function mine(Person $p): array {
		$cos = [];
		foreach ($this->companies->findWhere([], 'code') as $c) {
			$cos[(int)$c->getId()] = $c;
		}
		$out = [];
		foreach ($this->jobs->findWhere(['kind' => 'quote', 'started_by' => (int)$p->getId()], 'number') as $q) {
			$won = $q->getWonJobId() ? $this->jobs->getById((int)$q->getWonJobId()) : null;
			$out[] = self::shown($q, ($cos[(int)$q->getCompanyId()] ?? null)?->getCode(), $won?->getNumber());
		}
		usort($out, fn ($a, $b) => ($b['createdAt'] ?? 0) <=> ($a['createdAt'] ?? 0));
		return [
			'companies' => array_values(array_map(fn ($id) => ['id' => $id, 'code' => $cos[$id]->getCode(), 'name' => $cos[$id]->getName()],
				array_filter($this->companiesFor($p), fn ($id) => isset($cos[$id])))),
			'quotes' => $out,
		];
	}

	/**
	 * Someone in the office who can make the quote folder: the company's approvers first.
	 */
	private function officeUid(int $companyId): ?string {
		$any = null;
		foreach ($this->people->findWhere(['is_approver' => true, 'active' => true], 'id') as $p) {
			if ($p->getUid() === null || $this->users->get($p->getUid()) === null) {
				continue;
			}
			if ($p->getCompanyId() === $companyId) {
				return $p->getUid();
			}
			$any ??= $p->getUid();
		}
		return $any;
	}

	/**
	 * @param array<string, mixed> $data companyId, customer, description, sitePlace, siteState, siteCounty, workType, notes
	 * @return array{quote: ?array<string, mixed>, notes: list<string>, errors: list<string>}
	 */
	public function start(Person $p, string $uid, array $data): array {
		$allowed = $this->companiesFor($p);
		if ($allowed === []) {
			return ['quote' => null, 'notes' => [], 'errors' => ['You aren’t set up to start quotes. Ask the office.']];
		}
		$companyId = isset($data['companyId']) && $data['companyId'] !== '' && $data['companyId'] !== null ? (int)$data['companyId'] : (count($allowed) === 1 ? $allowed[0] : 0);
		if (!in_array($companyId, $allowed, true)) {
			return ['quote' => null, 'notes' => [], 'errors' => ['Pick the company the quote is for.']];
		}
		if (trim((string)($data['description'] ?? '')) === '') {
			return ['quote' => null, 'notes' => [], 'errors' => ['Say what the customer wants.']];
		}
		$office = $this->officeUid($companyId);
		if ($office === null) {
			return ['quote' => null, 'notes' => [], 'errors' => ['No one in the office has a linked account yet, so the quote can’t be filed. Ask the office.']];
		}
		$fromPhone = 'Started from the phone by ' . $p->getDisplayName() . '.';
		$notes = trim((string)($data['notes'] ?? ''));
		$r = $this->quotes->create([
			'companyId' => $companyId,
			'customer' => trim((string)($data['customer'] ?? '')),
			'description' => trim((string)$data['description']),
			'sitePlace' => trim((string)($data['sitePlace'] ?? '')) ?: null,
			'siteState' => strtoupper(trim((string)($data['siteState'] ?? ''))) ?: null,
			'workType' => in_array($data['workType'] ?? '', ['fab', 'mach', 'mix', 'field'], true) ? $data['workType'] : null,
			'notes' => $notes === '' ? $fromPhone : $fromPhone . "\n" . $notes,
		], $office);
		if ($r['errors'] !== [] || $r['row'] === null) {
			return ['quote' => null, 'notes' => [], 'errors' => $r['errors'] ?: ['The quote couldn’t be saved.']];
		}
		$q = $this->jobs->getById((int)$r['row']['id']);
		$q->setStartedBy((int)$p->getId());
		$q = $this->jobs->update($q);
		$out = [];
		if ($this->deck->available()) {
			// Card problems are the office's to fix; the starter isn't shown them.
			$this->deck->ensureCard($q, $office);
		}
		$chat = $this->talk->ensureQuoteRoom($this->jobs->getById((int)$q->getId()) ?? $q, $uid, $office);
		if ($chat['quote'] === null) {
			$out[] = 'The quote ' . $q->getNumber() . ' is saved; its chat couldn’t be made (' . implode(' ', $chat['errors']) . '). The office can make it.';
		}
		$q = $this->jobs->getById((int)$q->getId()) ?? $q;
		return ['quote' => self::shown($q, $this->companies->getById($companyId)?->getCode()), 'notes' => $out, 'errors' => []];
	}
}
