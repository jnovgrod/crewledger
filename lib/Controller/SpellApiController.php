<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Controller;

use OCA\CrewLedger\AppInfo\Application;
use OCA\CrewLedger\Db\CompanyMapper;
use OCA\CrewLedger\Db\JobMapper;
use OCA\CrewLedger\Db\PersonMapper;
use OCA\CrewLedger\Db\SupplierMapper;
use OCA\CrewLedger\Service\EntryService;
use OCA\CrewLedger\Service\SetupService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;
use OCP\IRequest;

/**
 * The spell checker's shared shop words (0.8.1). Anyone in CrewLedger can add a word; the office can
 * take one off. Names CrewLedger already knows (people, customers, job site towns, and suppliers for the
 * office) count as spelled right without being on the list.
 */
class SpellApiController extends OCSController {
	private const MAX_WORDS = 5000;

	public function __construct(
		IRequest $request,
		private EntryService $entries,
		private SetupService $setup,
		private PersonMapper $people,
		private JobMapper $jobs,
		private CompanyMapper $companies,
		private SupplierMapper $suppliers,
		private IDBConnection $db,
		private ITimeFactory $time,
		private ?string $userId,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	private function allowed(): bool {
		return $this->userId !== null && ($this->entries->personForUser($this->userId) !== null || $this->setup->canOpenOffice($this->userId));
	}

	/** @return list<array<string, mixed>> */
	private function words(): array {
		$qb = $this->db->getQueryBuilder();
		$r = $qb->select('word', 'added_by', 'added_at')->from('cl_spell_words')->orderBy('word')->executeQuery();
		$rows = $r->fetchAll();
		$r->closeCursor();
		return array_map(fn ($x) => ['word' => (string)$x['word'], 'by' => $x['added_by'], 'at' => (int)$x['added_at']], $rows);
	}

	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/spell')]
	public function get(): DataResponse {
		if (!$this->allowed()) {
			return new DataResponse(['message' => 'You are not set up in CrewLedger yet.'], Http::STATUS_FORBIDDEN);
		}
		$office = $this->setup->canOffice($this->userId);
		$text = [];
		foreach ($this->people->findWhere([]) as $p) {
			$text[] = $p->getFirstName() . ' ' . $p->getLastName() . ' ' . $p->getDisplayName();
		}
		foreach ($this->jobs->findWhere([]) as $j) {
			$text[] = $j->getCustomer() . ' ' . $j->getSitePlace() . ' ' . $j->getSiteCounty();
		}
		foreach ($this->companies->findWhere([]) as $c) {
			$text[] = $c->getName() . ' ' . $c->getCode() . ' ' . $c->getShopPlace();
		}
		foreach ($office ? $this->suppliers->findWhere([]) : [] as $s) {
			$text[] = $s->getName() . ' ' . $s->getContact();
		}
		preg_match_all('/\p{L}[\p{L}\'’]+/u', implode(' ', $text), $m);
		$names = array_values(array_unique(array_map('mb_strtolower', $m[0])));
		sort($names);
		$words = $this->words();
		return new DataResponse(['words' => $office ? $words : array_map(fn ($w) => ['word' => $w['word']], $words), 'names' => $names, 'canRemove' => $office]);
	}

	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/spell-word')]
	public function add(string $word): DataResponse {
		if (!$this->allowed()) {
			return new DataResponse(['message' => 'You are not set up in CrewLedger yet.'], Http::STATUS_FORBIDDEN);
		}
		$word = mb_strtolower(trim(str_replace('’', "'", $word)));
		if (!preg_match("/^\p{L}[\p{L}'-]{1,39}$/u", $word)) {
			return new DataResponse(['errors' => ['One word, letters only.']], Http::STATUS_UNPROCESSABLE_ENTITY);
		}
		$have = array_column($this->words(), 'word');
		if (count($have) >= self::MAX_WORDS) {
			return new DataResponse(['errors' => ['The shop word list is full.']], Http::STATUS_UNPROCESSABLE_ENTITY);
		}
		if (!in_array($word, $have, true)) {
			$qb = $this->db->getQueryBuilder();
			$qb->insert('cl_spell_words')->values(['word' => $qb->createNamedParameter($word), 'added_by' => $qb->createNamedParameter($this->userId), 'added_at' => $qb->createNamedParameter($this->time->getTime())])->executeStatement();
		}
		return new DataResponse(['errors' => [], 'word' => $word]);
	}

	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-spell-remove')]
	public function remove(string $word): DataResponse {
		if (!$this->setup->canOffice($this->userId)) {
			return new DataResponse(['message' => 'Office only.'], Http::STATUS_FORBIDDEN);
		}
		$qb = $this->db->getQueryBuilder();
		$n = $qb->delete('cl_spell_words')->where($qb->expr()->eq('word', $qb->createNamedParameter(mb_strtolower(trim($word)))))->executeStatement();
		return new DataResponse(['errors' => $n > 0 ? [] : ['That word isn’t on the list.']], $n > 0 ? Http::STATUS_OK : Http::STATUS_UNPROCESSABLE_ENTITY);
	}
}
