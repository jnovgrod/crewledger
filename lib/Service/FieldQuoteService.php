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
	private const SHOWN = ['id', 'companyId', 'number', 'status', 'customer', 'quoteContact', 'quoteContactPhone', 'description', 'sitePlace', 'siteState', 'siteCounty', 'workType', 'talkToken', 'createdAt', 'wonJobId'];

	/** Photos per upload, and the picture types taken. */
	public const MAX_PHOTOS = 20;
	private const PHOTO_TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/heic' => 'heic', 'image/heif' => 'heic', 'image/webp' => 'webp'];

	public function __construct(
		private QuoteService $quotes,
		private DeckService $deck,
		private TalkService $talk,
		private JobMapper $jobs,
		private CompanyMapper $companies,
		private PersonMapper $people,
		private IUserManager $users,
		private ReceiptService $uploads,
		private \OCP\AppFramework\Utility\ITimeFactory $time,
	) {
	}

	/** @return array<string, mixed> */
	public static function shown(Job $q, ?string $companyCode = null, ?string $wonJobNumber = null): array {
		return array_intersect_key($q->jsonSerialize(), array_flip(self::SHOWN)) + ['companyCode' => $companyCode, 'wonJobNumber' => $wonJobNumber];
	}

	/** @return list<int> companies this person may start quotes for */
	public function companiesFor(Person $p): array {
		// Foremen (crew leaders) can always start quotes (0.7.1); others when ticked.
		if (!$p->getStartQuotes() && !$p->getIsForeman()) {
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
		if (trim((string)($data['customer'] ?? '')) === '') {
			return ['quote' => null, 'notes' => [], 'errors' => ['Who is it for? Enter the customer.']];
		}
		if (trim((string)($data['description'] ?? '')) === '') {
			return ['quote' => null, 'notes' => [], 'errors' => ['Say what the customer wants.']];
		}
		$contact = trim((string)($data['quoteContact'] ?? ''));
		$phone = trim((string)($data['quoteContactPhone'] ?? ''));
		if (mb_strlen($contact) > 128 || mb_strlen($phone) > 32) {
			return ['quote' => null, 'notes' => [], 'errors' => ['The contact’s name or phone is too long.']];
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
			'quoteContact' => $contact === '' ? null : $contact,
			'quoteContactPhone' => $phone === '' ? null : $phone,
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
		if ($q->getTalkToken()) {
			// What was asked goes into the chat, so the office and the crew talk about it there.
			$this->talk->postAs($q->getTalkToken(), $uid, implode("\n", array_filter([
				'New quote ' . $q->getNumber() . ' for ' . $q->getCustomer() . '.',
				$contact !== '' ? 'Contact: ' . $contact . ($phone !== '' ? ', ' . $phone : '') : null,
				'Wants: ' . $q->getDescription(),
				$q->getSitePlace() || $q->getSiteState() ? 'Site: ' . trim(($q->getSitePlace() ?? '') . ', ' . ($q->getSiteState() ?? ''), ' ,') : null,
				$notes !== '' ? 'Notes: ' . $notes : null,
			])));
		}
		return ['quote' => self::shown($q, $this->companies->getById($companyId)?->getCode()), 'notes' => $out, 'errors' => []];
	}

	/**
	 * Photos from the phone for a quote this person started (or could start): saved in the quote's
	 * Pictures folder and posted in the quote chat.
	 *
	 * @param list<string> $tokens upload tokens (each photo sent in pieces first)
	 * @return array{added: int, errors: list<string>}
	 */
	public function addPhotos(Person $p, string $uid, int $quoteId, array $tokens, string $caption = ''): array {
		$q = $this->jobs->getById($quoteId);
		if ($q === null || $q->getKind() !== 'quote') {
			return ['added' => 0, 'errors' => ['Unknown quote.']];
		}
		if ((int)$q->getStartedBy() !== (int)$p->getId() && !in_array((int)$q->getCompanyId(), $this->companiesFor($p), true)) {
			return ['added' => 0, 'errors' => ['You can add photos only to quotes you can start.']];
		}
		if ($q->getStatus() !== 'open') {
			return ['added' => 0, 'errors' => ['This quote is no longer open.']];
		}
		if ($tokens === [] || count($tokens) > self::MAX_PHOTOS) {
			return ['added' => 0, 'errors' => ['Add 1 to ' . self::MAX_PHOTOS . ' photos at a time.']];
		}
		$office = $this->officeUid((int)$q->getCompanyId());
		$pics = $office === null ? null : $this->talk->quotePictures($q, $office);
		if ($pics === null) {
			return ['added' => 0, 'errors' => ['The quote has no folder yet, so the photos can’t be filed. Ask the office.']];
		}
		$finfo = new \finfo(FILEINFO_MIME_TYPE);
		$stamp = $this->time->getDateTime()->format('Y-m-d His');
		$who = preg_replace('/[^\p{L}\p{N} ._-]+/u', '', (string)$p->getDisplayName()) ?: 'photo';
		$files = [];
		$errors = [];
		foreach (array_values($tokens) as $i => $token) {
			$data = $this->uploads->takeUpload($uid, (string)$token);
			if ($data === null) {
				$errors[] = 'Photo ' . ($i + 1) . ' didn’t arrive; send it again.';
				continue;
			}
			$ext = self::PHOTO_TYPES[(string)$finfo->buffer($data)] ?? null;
			if ($ext === null) {
				$errors[] = 'Photo ' . ($i + 1) . ' isn’t a picture.';
				continue;
			}
			$name = $q->getNumber() . ' ' . $stamp . ' ' . $who . ' ' . ($i + 1) . '.' . $ext;
			for ($n = 2; $pics->nodeExists($name); $n++) {
				$name = $q->getNumber() . ' ' . $stamp . ' ' . $who . ' ' . ($i + 1) . ' (' . $n . ').' . $ext;
			}
			$files[] = $pics->newFile($name, $data);
		}
		if ($files === []) {
			return ['added' => 0, 'errors' => $errors ?: ['No photos were added.']];
		}
		if ($q->getTalkToken()) {
			$caption = trim(mb_substr($caption, 0, 1000));
			$this->talk->postAs($q->getTalkToken(), $uid, count($files) . ' photo' . (count($files) === 1 ? '' : 's') . ' for ' . $q->getNumber() . ($caption !== '' ? ': ' . $caption : '.'));
			foreach ($files as $f) {
				$this->talk->shareFileInto($f, (string)$q->getTalkToken(), $office);
			}
		}
		return ['added' => count($files), 'errors' => $errors];
	}
}
