<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Service;

use OCA\CrewLedger\Db\Audit;
use OCA\CrewLedger\Db\AuditMapper;
use OCA\CrewLedger\Db\CompanyMapper;
use OCA\CrewLedger\Db\Email;
use OCA\CrewLedger\Db\EmailMapper;
use OCA\CrewLedger\Db\JobMapper;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception as DbException;
use OCP\IURLGenerator;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;

/**
 * Emails purchase orders and quote requests to suppliers (06; 0.8.2), from the mailbox of the person
 * sending. The person sees and can change the message first; the PDF attached is always the PO as it
 * stands; each email is kept with who sent it, to whom, when and what became of it.
 */
class SupplierMail {
	public const MAX_TO = 10;
	/** Drawings on one email (0.8.3). Many mail servers refuse over 25 MB, and files grow by a third on the way. */
	public const MAX_DRAWINGS = 20;
	public const MAX_BYTES = 15000000;

	public function __construct(
		private PurchasingService $purchasing,
		private SupplierService $suppliers,
		private PurchaseDocs $docs,
		private MailSender $sender,
		private EmailMapper $emails,
		private CompanyMapper $companies,
		private JobMapper $jobs,
		private AuditMapper $audit,
		private ILockingProvider $locks,
		private IURLGenerator $urls,
		private ITimeFactory $time,
		private JobDrawings $drawings,
	) {
	}

	/**
	 * "a@x.com; b@y.com" → addresses, or null when one of them isn't an address.
	 *
	 * @return ?list<string>
	 */
	public static function addresses(string $s): ?array {
		$out = [];
		foreach (preg_split('/[\s,;]+/', trim($s), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $a) {
			if (!filter_var($a, FILTER_VALIDATE_EMAIL)) {
				return null;
			}
			$out[mb_strtolower($a)] ??= $a;
		}
		return array_values($out);
	}

	/**
	 * The subject and message offered for a paper.
	 *
	 * @param array{kind: string, number: string, company: string, contact: ?string, me: string, needBy: ?string, quote?: ?string, cancelled?: bool, replaces?: ?string, lines?: int} $p
	 * @return array{0: string, 1: string}
	 */
	public static function wording(array $p): array {
		$hello = 'Hello' . (trim((string)$p['contact']) !== '' ? ' ' . trim((string)$p['contact']) : '') . ',';
		$bye = trim("Thank you,\n" . trim($p['me'] . "\n" . $p['company']));
		$need = $p['needBy'] ? PurchaseDocs::usDate($p['needBy']) : null;
		if ($p['kind'] === 'rfq') {
			$n = (int)($p['lines'] ?? 0);
			return ["Request for quote, {$p['number']}, {$p['company']}", implode("\n\n", array_filter([
				$hello,
				'Please quote the items on the attached request (' . $p['number'] . ', ' . $n . ($n === 1 ? ' line' : ' lines') . '): price, lead time and freight.',
				$need ? "We need them by {$need}." : null,
				$bye,
			]))];
		}
		if (!empty($p['cancelled'])) {
			return ["Cancelled: purchase order {$p['number']}, {$p['company']}", implode("\n\n", [
				$hello, "Purchase order {$p['number']} is cancelled. A copy marked cancelled is attached. Please don’t ship anything on it, and reply to confirm you have this.", $bye])];
		}
		$new = $p['replaces'] ?? null;
		return [($new ? 'Revised purchase order ' : 'Purchase order ') . "{$p['number']}, {$p['company']}", implode("\n\n", array_filter([
			$hello,
			$new ? "Attached is our revised purchase order {$p['number']}. It replaces the one sent on {$new}." : "Attached is our purchase order {$p['number']}.",
			trim(($p['quote'] ?? null ? "Your quote: {$p['quote']}\n" : '') . ($need ? "Needed by: {$need}" : '')) ?: null,
			'Please reply to confirm you have it and when it will ship.',
			$bye,
		]))];
	}

	/**
	 * What the paper is and the file to attach. A PO's PDF is made (again) when it's out of date.
	 *
	 * @return array<string, mixed>|string
	 */
	private function paper(string $kind, int $id, string $uid, bool $edited): array|string {
		if ($kind === 'po') {
			$po = $this->purchasing->getPo($id);
			if ($po === null) {
				return 'Unknown PO.';
			}
			$f = $this->purchasing->currentPdf($id, $uid);
			if (is_string($f)) {
				return $f;
			}
			$row = $this->purchasing->poRow($this->purchasing->getPo($id));
			return ['jobId' => (int)$row['jobId'], 'companyId' => (int)$row['companyId'], 'supplierId' => (int)$row['supplierId'], 'number' => (string)$row['number'], 'title' => 'PO ' . $row['number'],
				'needBy' => $row['needBy'], 'quote' => $row['supplierQuote'], 'cancelled' => $row['status'] === 'cancelled', 'lines' => count($row['lines']),
				'file' => $f, 'url' => $this->urls->linkToRoute('crewledger.PurchasingFile.poPdf', ['id' => $id]), 'edited' => false, 'emails' => $row['emails'], 'priceMissing' => $row['priceMissing']];
		}
		$r = $kind === 'rfq' ? $this->purchasing->getRfq($id) : null;
		if ($r === null) {
			return 'Unknown quote request.';
		}
		$job = $this->jobs->getById((int)$r->getJobId());
		$wasEdited = $this->purchasing->rfqEdited($r);
		if ($edited && $wasEdited) {
			$n = $this->purchasing->fileById((int)$r->getFileId());
			$f = $n === null ? 'The .odt isn’t where it was saved any more.' : ['id' => (int)$n->getId(), 'name' => $n->getName()];
		} else {
			$f = $this->purchasing->rfqPdf($r);
		}
		if (is_string($f)) {
			return $f;
		}
		$row = $this->purchasing->rfqRow($r);
		$ref = lcfirst($r->getRef() ?? ($job ? PurchaseDocs::ref($job) : ''));
		return ['jobId' => (int)$r->getJobId(), 'companyId' => (int)$r->getCompanyId(), 'supplierId' => (int)$r->getSupplierId(), 'number' => $ref, 'title' => 'quote request, ' . $ref,
			'needBy' => $r->getNeedBy(), 'lines' => count($row['lineList']), 'file' => $f,
			'url' => $this->urls->linkToRoute($edited && $wasEdited ? 'crewledger.PurchasingFile.rfq' : 'crewledger.PurchasingFile.rfqPdf', ['id' => $id]),
			'edited' => $wasEdited, 'emails' => $row['emails'], 'priceMissing' => false];
	}

	/** @return list<array<string, mixed>> */
	private function drawingsOf(int $jobId, string $uid): array {
		$job = $this->jobs->getById($jobId);
		return $job === null ? [] : $this->drawings->list($job, $uid);
	}

	/** @return array<string, mixed> everything the message form needs, or errors */
	public function draft(string $kind, int $id, string $uid, ?bool $edited = null): array {
		if ($edited === null) {
			$r = $kind === 'rfq' ? $this->purchasing->getRfq($id) : null;
			$edited = $r !== null && $this->purchasing->rfqEdited($r);
		}
		$p = $this->paper($kind, $id, $uid, $edited);
		if (is_string($p)) {
			return ['errors' => [$p]];
		}
		$s = $this->suppliers->get($p['supplierId']);
		$c = $this->companies->getById($p['companyId']);
		$accounts = $this->sender->accounts($uid);
		// The mailbox this person last sent this company's papers from.
		$last = $this->emails->findWhere(['created_by' => $uid, 'company_id' => $p['companyId']], 'id');
		$lastFrom = $last === [] ? null : end($last)->getFromAddr();
		$account = null;
		foreach ($accounts as $a) {
			$account = $account === null || $a['address'] === $lastFrom ? $a['id'] : $account;
		}
		$went = array_values(array_filter($p['emails'], fn ($e) => $e['state'] !== 'failed'));
		$replaces = null;
		foreach ($went as $e) {
			if ($e['state'] === 'sent' && $e['fileId'] !== $p['file']['id']) {
				$replaces = PurchaseDocs::usDate($this->purchasing->dayOf((int)$e['at']));
				break;
			}
		}
		[$subject, $body] = self::wording(['kind' => $kind, 'contact' => $s?->getContact(), 'company' => (string)$c?->getName(), 'me' => $this->docs->name($uid), 'replaces' => $replaces] + $p);
		return [
			'errors' => [], 'kind' => $kind, 'id' => $id, 'title' => $p['title'], 'supplierId' => $p['supplierId'], 'supplierName' => $s?->getName(), 'supplierEmail' => (string)$s?->getEmail(),
			'mailApp' => $this->sender->available(), 'accounts' => $accounts, 'account' => $account,
			'to' => (string)$s?->getEmail(), 'subject' => $subject, 'body' => $body,
			'file' => ['id' => $p['file']['id'], 'name' => $p['file']['name'], 'url' => $p['url'], 'made' => $p['file']['made'] ?? false],
			'edited' => $p['edited'], 'useEdited' => $edited && $p['edited'], 'priceMissing' => $p['priceMissing'],
			'drawings' => $this->drawingsOf($p['jobId'], $uid), 'maxBytes' => self::MAX_BYTES, 'maxDrawings' => self::MAX_DRAWINGS,
			'already' => array_values(array_filter($went, fn ($e) => $e['fileId'] === $p['file']['id'])),
		];
	}

	/**
	 * @param array<string, mixed> $d kind, id, account, to, subject, body, fileId (as shown), useEdited, again, saveAddress, token
	 * @return array{state: ?string, note: ?string, errors: list<string>, confirm?: bool}
	 */
	public function send(array $d, string $uid): array {
		$no = fn (string ...$e) => ['state' => null, 'note' => null, 'errors' => array_values($e)];
		$kind = ($d['kind'] ?? '') === 'rfq' ? 'rfq' : 'po';
		$id = (int)($d['id'] ?? 0);
		$text = fn (string $k) => is_scalar($d[$k] ?? null) ? (string)$d[$k] : '';
		$token = $text('token');
		if (!preg_match('/^[A-Za-z0-9-]{8,64}$/', $token)) {
			return $no('Reload the page and try again.');
		}
		$errors = [];
		$to = self::addresses($text('to'));
		if ($to === null) {
			$errors[] = 'One of the addresses doesn’t look right. Separate several with commas.';
		} elseif ($to === []) {
			$errors[] = 'Enter the supplier’s email address.';
		} elseif (count($to) > self::MAX_TO) {
			$errors[] = 'At most ' . self::MAX_TO . ' addresses.';
		}
		$subject = trim((string)preg_replace('/\s+/u', ' ', (string)EntryRules::cleanText($text('subject'), 250)));
		if ($subject === '') {
			$errors[] = 'Enter a subject.';
		}
		$body = str_replace("\r\n", "\n", (string)EntryRules::cleanText($text('body'), 20000));
		if ($body === '') {
			$errors[] = 'Write a message.';
		}
		$from = null;
		foreach ($this->sender->accounts($uid) as $a) {
			$from = $a['id'] === $text('account') ? $a : $from;
		}
		if ($from === null) {
			$errors[] = 'Pick the mailbox to send from. It has to be connected in Nextcloud’s Mail app.';
		}
		if ($errors !== []) {
			return $no(...$errors);
		}
		$lock = "crewledger/mail/{$kind}/{$id}";
		try {
			$this->locks->acquireLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
		} catch (LockedException) {
			return $no('Someone is sending this one right now. Look again in a moment.');
		}
		try {
			$p = $this->paper($kind, $id, $uid, !empty($d['useEdited']));
			if (is_string($p)) {
				return $no($p);
			}
			if ((int)($d['fileId'] ?? 0) !== $p['file']['id']) {
				return $no('It changed since you opened this message. Close the message and open it again, so you see what goes out.');
			}
			if (empty($d['again'])) {
				foreach ($p['emails'] as $e) {
					if ($e['state'] !== 'failed' && $e['fileId'] === $p['file']['id']) {
						return ['confirm' => true] + $no('This one was already emailed to ' . $e['to'] . '.');
					}
				}
			}
			$file = $this->purchasing->fileById($p['file']['id']);
			$data = $file?->getContent();
			if ($data === null || $data === '') {
				return $no('The file isn’t where it was saved any more.');
			}
			$job = $this->jobs->getById($p['jobId']);
			$more = [];
			$size = strlen($data);
			foreach (array_values(array_unique(array_map('intval', is_array($d['drawings'] ?? null) ? $d['drawings'] : []))) as $fid) {
				$f = $job !== null ? $this->drawings->get($job, $uid, $fid) : null;
				if ($f === null) {
					return $no('One of the drawings isn’t in the job’s folders any more. Close this message and open it again.');
				}
				$size += (int)$f->getSize();
				if (count($more) >= self::MAX_DRAWINGS || $size > self::MAX_BYTES) {
					return $no('That’s too much for one email: at most ' . self::MAX_DRAWINGS . ' drawings and ' . (int)(self::MAX_BYTES / 1000000) . ' MB in all. Leave some out, or send a link to the folder.');
				}
				$more[] = ['id' => $fid, 'name' => $f->getName(), 'type' => $f->getMimeType() ?: 'application/octet-stream', 'data' => $f->getContent()];
			}
			if (array_filter($more, fn ($x) => $x['data'] === '') !== []) {
				return $no('One of the drawings is empty.');
			}
			$e = new Email();
			$e->setAttached($more === [] ? null : (string)json_encode(array_map(fn ($x) => ['id' => $x['id'], 'name' => $x['name']], $more)));
			$e->setToken($token);
			$e->setKind($kind);
			$e->setRefId($id);
			$e->setCompanyId($p['companyId']);
			$e->setSupplierId($p['supplierId']);
			$e->setFromAddr($from['address']);
			$e->setToAddrs(implode(', ', $to));
			$e->setSubject($subject);
			$e->setBody($body);
			$e->setFileId($p['file']['id']);
			$e->setFileName(mb_substr($p['file']['name'], 0, 255));
			$e->setState('sending');
			$e->setCreatedBy($uid);
			$e->setCreatedAt($this->time->getTime());
			try {
				$e = $this->emails->insert($e);
			} catch (DbException $x) {
				if ($x->getReason() === DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
					return $no('This message was already sent. Close it and look at the list.');
				}
				throw $x;
			}
			$type = str_ends_with(mb_strtolower($p['file']['name']), '.odt') ? 'application/vnd.oasis.opendocument.text' : 'application/pdf';
			$r = $this->sender->send($uid, $from['id'], $to, $subject, $body, $p['file']['name'], $type, $data, $more);
			$e->setState($r['state']);
			$e->setNote($r['note']);
			$this->emails->update($e);
			$this->log($kind, $id, $uid, ['to' => $e->getToAddrs(), 'from' => $from['address'], 'file' => $p['file']['name'], 'drawings' => array_column($more, 'name'), 'state' => $r['state']]);
		} finally {
			$this->locks->releaseLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
		}
		if ($r['state'] !== 'failed' && !empty($d['saveAddress']) && count($to) === 1) {
			$this->suppliers->save(['id' => $p['supplierId'], 'email' => $to[0]], $uid);
		}
		return ['state' => $r['state'], 'note' => $r['note'], 'errors' => []];
	}

	private function log(string $entity, int $id, string $uid, array $data): void {
		$a = new Audit();
		$a->setEntity($entity);
		$a->setEntityId($id);
		$a->setAction('email');
		$a->setUid($uid);
		$a->setData(json_encode($data) ?: null);
		$a->setCreatedAt($this->time->getTime());
		$this->audit->insert($a);
	}
}
