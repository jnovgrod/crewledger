<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Service;

use OCA\CrewLedger\Db\Audit;
use OCA\CrewLedger\Db\AuditMapper;
use OCA\CrewLedger\Db\Company;
use OCA\CrewLedger\Db\CompanyMapper;
use OCA\CrewLedger\Db\Email;
use OCA\CrewLedger\Db\EmailMapper;
use OCA\CrewLedger\Db\Job;
use OCA\CrewLedger\Db\JobMapper;
use OCA\CrewLedger\Db\Material;
use OCA\CrewLedger\Db\MaterialMapper;
use OCA\CrewLedger\Db\Person;
use OCA\CrewLedger\Db\PersonMapper;
use OCA\CrewLedger\Db\Po;
use OCA\CrewLedger\Db\PoDelivery;
use OCA\CrewLedger\Db\PoDeliveryMapper;
use OCA\CrewLedger\Db\PoLine;
use OCA\CrewLedger\Db\PoLineMapper;
use OCA\CrewLedger\Db\PoMapper;
use OCA\CrewLedger\Db\ReceiptMapper;
use OCA\CrewLedger\Db\Rfq;
use OCA\CrewLedger\Db\RfqMapper;
use OCA\CrewLedger\Db\Supplier;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception as DbException;
use OCP\IDateTimeZone;

/**
 * Purchasing (06; 0.4.7): a material list per job → quote requests to named suppliers (.odt) →
 * purchase orders (number = job + letter, PDF with the company's logo, terms, ship-to and
 * tax-exempt note, made by the office) → material received against the PO (office or phone, part
 * deliveries allowed) → supplier invoices and receipts linked to their PO, checked against it.
 */
class PurchasingService {
	public const SHIP = ['shop' => 'Our shop', 'site' => 'Job site', 'other' => 'Other address'];
	public const STATUS = ['open' => 'Open', 'closed' => 'Closed', 'cancelled' => 'Cancelled'];
	/** Invoice ≠ PO flag (decided 2026-12-10): off by more than 2 % or $50, whichever is larger. */
	public const FLAG_PCT = 0.02;
	public const FLAG_MIN = 50.0;

	public function __construct(
		private MaterialMapper $materials,
		private RfqMapper $rfqs,
		private PoMapper $pos,
		private PoLineMapper $lines,
		private PoDeliveryMapper $deliveries,
		private ReceiptMapper $receipts,
		private JobMapper $jobs,
		private CompanyMapper $companies,
		private PersonMapper $people,
		private SupplierService $suppliers,
		private PurchaseDocs $docs,
		private ReceiptService $receiptService,
		private AuditMapper $audit,
		private ITimeFactory $time,
		private EmailMapper $emails,
		private IDateTimeZone $tz,
		private SupplierTypes $types,
	) {
	}

	private function today(): string {
		return $this->dayOf($this->time->getTime());
	}

	/** The day of a moment where the person is (0.8.2): a paper made in the evening isn't dated tomorrow. */
	public function dayOf(int $at): string {
		return (new \DateTimeImmutable('@' . $at))->setTimezone($this->tz->getTimeZone())->format('Y-m-d');
	}

	/** "12", "1,234.5" → "1234.5"; empty → null; anything else → false. */
	public static function number(mixed $v, int $decimals = 3): string|false|null {
		$s = str_replace([',', ' ', '$'], '', trim((string)($v ?? '')));
		if ($s === '') {
			return null;
		}
		if (!preg_match('/^\d{1,9}(\.\d{1,' . $decimals . '})?$/', $s)) {
			return false;
		}
		return $s;
	}

	/** A → 1 … Z → 26, AA → 27: the letter part of a PO number. */
	public static function letters(int $seq): string {
		$s = '';
		while ($seq > 0) {
			$seq--;
			$s = chr(65 + $seq % 26) . $s;
			$seq = intdiv($seq, 26);
		}
		return $s;
	}

	public static function poNumber(string $job, int $seq): string {
		return $job . '-' . self::letters($seq);
	}

	/**
	 * Flag an invoice total that's off from the PO total. Over the PO is flagged at once; under it
	 * only once the PO is done (closed or everything received), since part invoices are normal.
	 */
	public static function flag(float $ordered, float $invoiced, bool $done): ?string {
		if ($ordered <= 0 || $invoiced <= 0) {
			return null;
		}
		$tol = max(self::FLAG_PCT * $ordered, self::FLAG_MIN);
		if ($invoiced > $ordered + $tol + 0.005) {
			return 'over';
		}
		if ($done && $invoiced < $ordered - $tol - 0.005) {
			return 'under';
		}
		return null;
	}

	public static function describe(Material $m): string {
		$main = trim((string)$m->getItem()) !== '' ? trim((string)$m->getItem()) : trim(implode(' ', array_filter([(string)$m->getShape(), (string)$m->getSize(), (string)$m->getGrade()])));
		$bits = array_filter([$main, $m->getLength() ? '× ' . $m->getLength() : null, $m->getParts() ? 'for ' . $m->getParts() . ' parts' : null]);
		return implode(' ', $bits) . ($m->getNote() ? ' — ' . $m->getNote() : '');
	}

	/** What can have a material list and quote requests: also an open quote, to price it with (0.8.3). */
	private function askable(?Job $j): bool {
		return $this->purchasable($j) || ($j !== null && $j->getKind() === 'quote' && $j->getStatus() === 'open');
	}

	private function purchasable(?Job $j): bool {
		return $j !== null && in_array($j->getKind(), ['job', 'standing', 'overhead'], true);
	}

	// --- material list ----------------------------------------------------------------------------

	/** @return array<string, mixed> */
	private function materialRow(Material $m, array $orderedOn = []): array {
		return array_diff_key($m->jsonSerialize(), ['estData' => 1]) + ['estText' => (json_decode((string)$m->getEstData(), true) ?: [])['text'] ?? null, 'description' => self::describe($m), 'orderedOn' => $orderedOn[(int)$m->getId()] ?? []];
	}

	/** @return list<array<string, mixed>> the job's list, with the POs each line is on */
	public function materials(int $jobId): array {
		$on = [];
		foreach ($this->pos->findWhere(['job_id' => $jobId]) as $po) {
			if ($po->getStatus() === 'cancelled') {
				continue;
			}
			foreach ($this->lines->findWhere(['po_id' => (int)$po->getId()]) as $l) {
				if ($l->getMaterialId()) {
					$on[(int)$l->getMaterialId()][] = $po->getNumber();
				}
			}
		}
		// Who has been asked for a price on each line (0.8.3).
		$asked = [];
		foreach ($this->rfqs->findWhere(['job_id' => $jobId], 'id') as $r) {
			$name = (string)$this->suppliers->get((int)$r->getSupplierId())?->getName();
			foreach (json_decode((string)$r->getLines(), true) ?: [] as $l) {
				if (!empty($l['materialId'])) {
					$asked[(int)$l['materialId']][$name] = $name;
				}
			}
		}
		$list = $this->materials->findWhere(['job_id' => $jobId]);
		usort($list, fn ($a, $b) => [(int)$a->getSort(), (int)$a->getId()] <=> [(int)$b->getSort(), (int)$b->getId()]);
		return array_map(fn ($m) => $this->materialRow($m, array_map(fn ($x) => array_values(array_unique($x)), $on)) + ['askedOf' => array_values($asked[(int)$m->getId()] ?? [])], $list);
	}

	/**
	 * @param array<string, mixed> $d jobId, shape, size, grade, length, qty, unit, weight, parts, note
	 * @return array{material: ?array<string, mixed>, errors: list<string>}
	 */
	public function saveMaterial(array $d, string $uid): array {
		$id = !empty($d['id']) ? (int)$d['id'] : null;
		$m = $id ? $this->materials->getById($id) : new Material();
		if ($m === null) {
			return ['material' => null, 'errors' => ['Unknown material line.']];
		}
		$errors = [];
		if (!$id) {
			$job = $this->jobs->getById((int)($d['jobId'] ?? 0));
			if (!$this->askable($job)) {
				return ['material' => null, 'errors' => ['Pick the job (or overhead code for stock).']];
			}
			$m->setJobId((int)$job->getId());
		}
		$before = $id ? $m->jsonSerialize() : null;
		foreach (['item' => 500, 'shape' => 64, 'size' => 128, 'grade' => 64, 'length' => 64, 'unit' => 16, 'note' => 500] as $f => $max) {
			if (array_key_exists($f, $d)) {
				$v = EntryRules::cleanText(is_scalar($d[$f]) ? (string)$d[$f] : null, 10000);
				if ($v !== null && mb_strlen($v) > $max) {
					$errors[] = ucfirst($f) . " is too long (at most {$max} characters).";
				}
				$m->{'set' . ucfirst($f)}($v);
			}
		}
		if (array_key_exists('qty', $d)) {
			$q = self::number($d['qty']);
			$q === false || $q === null || (float)$q <= 0 ? $errors[] = 'Quantity: a number above 0, e.g. 4 or 2.5.' : $m->setQty($q);
		} elseif (!$id) {
			$errors[] = 'Enter the quantity.';
		}
		if (array_key_exists('weight', $d)) {
			$w = self::number($d['weight'], 2);
			$w === false ? $errors[] = 'Weight: a number of pounds, e.g. 620.' : $m->setWeight($w);
		}
		if (array_key_exists('parts', $d)) {
			$p = trim((string)($d['parts'] ?? ''));
			if ($p !== '' && !preg_match('/^\d{1,6}$/', $p)) {
				$errors[] = 'Part count: a whole number.';
			} else {
				$m->setParts($p === '' ? null : (int)$p);
			}
		}
		if (array_key_exists('type', $d)) {
			$t = trim((string)($d['type'] ?? ''));
			$found = $this->types->find($t);
			$t !== '' && $found === null ? $errors[] = 'Unknown supplier type.' : $m->setType($found);
		} elseif (!$id) {
			$m->setType($this->types->guess(self::describe($m), 'material'));
		}
		if (trim((string)$m->getItem() . (string)$m->getShape() . (string)$m->getSize() . (string)$m->getNote()) === '') {
			$errors[] = 'Say what it is: shape and size (or a note).';
		}
		if ($m->getUnit() === null) {
			$m->setUnit('ea');
		}
		if ($errors !== []) {
			return ['material' => null, 'errors' => $errors];
		}
		$now = $this->time->getTime();
		$m->setUpdatedAt($now);
		if ($id) {
			$m = $this->materials->update($m);
		} else {
			$m->setCreatedBy($uid);
			$m->setCreatedAt($now);
			$m->setSort(count($this->materials->findWhere(['job_id' => (int)$m->getJobId()])) + 1);
			$m = $this->materials->insert($m);
		}
		$this->log('material', (int)$m->getId(), $id ? 'update' : 'create', $uid, $before === null ? [] : ['before' => $before]);
		return ['material' => $this->materialRow($m), 'errors' => []];
	}

	/**
	 * Lines pasted from a spreadsheet: shape, size, grade, length, qty, unit, weight, parts, note
	 * (tab- or comma-separated; a heading row starting “shape” is skipped).
	 *
	 * @return array{added: int, errors: list<string>}
	 */
	public function pasteMaterials(int $jobId, string $text, string $uid): array {
		$added = 0;
		$errors = [];
		$rows = preg_split('/\R/', trim($text)) ?: [];
		foreach (array_slice($rows, 0, 500) as $n => $row) {
			if (trim($row) === '') {
				continue;
			}
			$cells = array_map('trim', str_contains($row, "\t") ? explode("\t", $row) : str_getcsv($row, ',', '"', ''));
			if ($n === 0 && strtolower($cells[0] ?? '') === 'shape') {
				continue;
			}
			$d = ['jobId' => $jobId];
			foreach (['shape', 'size', 'grade', 'length', 'qty', 'unit', 'weight', 'parts', 'note'] as $i => $f) {
				$d[$f] = $cells[$i] ?? '';
			}
			if ($d['unit'] === '') {
				unset($d['unit']);
			}
			$r = $this->saveMaterial($d, $uid);
			if ($r['errors'] !== []) {
				$errors[] = 'Line ' . ($n + 1) . ': ' . implode(' ', $r['errors']);
			} else {
				$added++;
			}
		}
		return ['added' => $added, 'errors' => $errors];
	}

	/** @return list<string> errors */
	public function removeMaterial(int $id, string $uid): array {
		$m = $this->materials->getById($id);
		if ($m === null) {
			return ['Unknown material line.'];
		}
		foreach ($this->lines->findWhere(['material_id' => $id]) as $l) {
			$po = $this->pos->getById((int)$l->getPoId());
			if ($po !== null && $po->getStatus() !== 'cancelled') {
				return ['It’s on PO ' . $po->getNumber() . '; take it off the PO first.'];
			}
		}
		$this->log('material', $id, 'remove', $uid, ['material' => $m->jsonSerialize()]);
		$this->materials->delete($m);
		return [];
	}

	// --- quote requests ---------------------------------------------------------------------------

	private function shipAddress(string $shipTo, ?string $typed, Company $c, Job $job): string {
		$typed = trim((string)$typed);
		if ($typed !== '') {
			return $typed;
		}
		return $shipTo === 'site' ? PurchaseDocs::siteAddress($job) : PurchaseDocs::shopAddress($c);
	}

	/**
	 * One quote request (.odt) per supplier for the chosen material lines, filed with the job.
	 *
	 * @param array<string, mixed> $d jobId, supplierIds, materialIds, shipTo, shipAddress, needBy, note
	 * @return array{rfqs: list<array<string, mixed>>, errors: list<string>}
	 */
	public function makeRfqs(array $d, string $uid): array {
		$job = $this->jobs->getById((int)($d['jobId'] ?? 0));
		if (!$this->askable($job)) {
			return ['rfqs' => [], 'errors' => ['Pick the job.']];
		}
		$c = $this->companies->getById((int)$job->getCompanyId());
		$errors = [];
		$mats = [];
		foreach (is_array($d['materialIds'] ?? null) ? $d['materialIds'] : [] as $mid) {
			$m = $this->materials->getById((int)$mid);
			if ($m !== null && (int)$m->getJobId() === (int)$job->getId()) {
				$mats[] = $m;
			}
		}
		if ($mats === []) {
			$errors[] = 'Tick the material lines to ask about.';
		}
		$sups = [];
		foreach (is_array($d['supplierIds'] ?? null) ? $d['supplierIds'] : [] as $sid) {
			$s = $this->suppliers->get((int)$sid);
			if ($s === null || $s->getActive() === false) {
				$errors[] = 'Unknown supplier.';
			} elseif (!$this->suppliers->buysFor($s, (int)$c->getId())) {
				$errors[] = $s->getName() . ' isn’t ticked for ' . $c->getCode() . ' on the supplier list.';
			} else {
				$sups[(int)$s->getId()] = $s;
			}
		}
		if ($sups === []) {
			$errors[] = 'Pick the supplier (or suppliers) to ask.';
		}
		$shipTo = isset(self::SHIP[$d['shipTo'] ?? '']) ? (string)$d['shipTo'] : 'shop';
		$needBy = trim((string)($d['needBy'] ?? '')) ?: null;
		if ($needBy !== null && !EntryRules::isDate($needBy)) {
			$errors[] = 'Needed by must be a date.';
		}
		if ($errors !== []) {
			return ['rfqs' => [], 'errors' => array_values(array_unique($errors))];
		}
		$addr = $this->shipAddress($shipTo, $d['shipAddress'] ?? null, $c, $job);
		$note = EntryRules::cleanText(is_scalar($d['note'] ?? null) ? (string)$d['note'] : null, 2000);
		$lines = array_map(fn (Material $m) => [
			'materialId' => (int)$m->getId(),
			'qty' => PurchaseDocs::qty($m->getQty()),
			'unit' => (string)$m->getUnit(),
			'material' => trim((string)$m->getItem()) !== '' ? trim((string)$m->getItem()) : trim(implode(' ', array_filter([(string)$m->getShape(), (string)$m->getSize(), (string)$m->getGrade()]))),
			'length' => (string)$m->getLength(),
			'note' => trim(implode('; ', array_filter([$m->getParts() ? $m->getParts() . ' parts' : '', $m->getWeight() ? PurchaseDocs::qty($m->getWeight()) . ' lb' : '', (string)$m->getNote()]))),
		], $mats);
		$date = $this->today();
		$out = [];
		foreach ($sups as $s) {
			$odt = $this->docs->rfqOdt($c, $job, $s, $this->suppliers->account($s, (int)$c->getId()), $lines, $addr, $needBy, $note, $date, $uid);
			$f = $this->docs->file($c, $job, $job->getNumber() . ' RFQ ' . $s->getName() . ' ' . $date, 'odt', $odt, $uid, $date);
			if (is_string($f)) {
				$errors[] = $s->getName() . ': ' . $f;
				continue;
			}
			$r = new Rfq();
			$r->setCompanyId((int)$c->getId());
			$r->setJobId((int)$job->getId());
			$r->setSupplierId((int)$s->getId());
			$r->setRef(mb_substr(PurchaseDocs::ref($job), 0, 80));
			$r->setLines(json_encode($lines) ?: null);
			$r->setShipTo($shipTo);
			$r->setShipAddress($addr);
			$r->setNeedBy($needBy);
			$r->setNote($note);
			$r->setFileId($f['id']);
			$r->setFilePath($f['path']);
			// 0.8.2: the same request as a PDF, for emailing. Without it the .odt still stands.
			$p = $this->docs->file($c, $job, $job->getNumber() . ' RFQ ' . $s->getName() . ' ' . $date, 'pdf',
				$this->docs->rfqPdf($c, $job, $s, $this->suppliers->account($s, (int)$c->getId()), $lines, $addr, $needBy, $note, $date, $uid), $uid, $date);
			if (is_array($p)) {
				$r->setPdfId($p['id']);
				$r->setPdfPath($p['path']);
			}
			$r->setCreatedBy($uid);
			$r->setCreatedAt($this->time->getTime());
			$r->setUpdatedAt($this->time->getTime());
			$r = $this->rfqs->insert($r);
			$this->log('rfq', (int)$r->getId(), 'create', $uid, ['supplier' => $s->getName(), 'file' => $f['path']]);
			$out[] = $this->rfqRow($r);
		}
		// Asked for one type of thing: remember who sells it (0.8.3).
		$kinds = array_values(array_unique(array_filter(array_map(fn (Material $m) => $m->getType(), $mats))));
		if (!empty($d['remember']) && count($kinds) === 1) {
			foreach ($out as $row) {
				$this->suppliers->addType((int)$row['supplierId'], $kinds[0], $uid);
			}
		}
		return ['rfqs' => $out, 'errors' => $errors];
	}

	/** @return array<string, mixed> */
	public function rfqRow(Rfq $r): array {
		$s = $this->suppliers->get((int)$r->getSupplierId());
		$lines = json_decode((string)$r->getLines(), true);
		return $r->jsonSerialize() + ['supplierName' => $s?->getName(), 'lineList' => is_array($lines) ? $lines : [], 'emails' => $this->emailRows('rfq', (int)$r->getId())];
	}

	/**
	 * Emails sent to the supplier with this PO or quote request, newest first (0.8.2).
	 *
	 * @return list<array<string, mixed>>
	 */
	public function emailRows(string $kind, int $refId): array {
		return array_map(fn (Email $e) => [
			'id' => (int)$e->getId(), 'at' => $e->getCreatedAt(), 'by' => $this->docs->name((string)$e->getCreatedBy()) ?: $e->getCreatedBy(),
			'from' => $e->getFromAddr(), 'to' => $e->getToAddrs(), 'subject' => $e->getSubject(), 'body' => $e->getBody(), 'fileId' => $e->getFileId(), 'fileName' => $e->getFileName(), 'attached' => array_column(json_decode((string)$e->getAttached(), true) ?: [], 'name'),
			// left at "sending" = the server stopped part way
			'state' => $e->getState() === 'sending' && $this->time->getTime() - (int)$e->getCreatedAt() > 300 ? 'unclear' : $e->getState(),
			'note' => $e->getNote(),
		], array_reverse($this->emails->findWhere(['kind' => $kind, 'ref_id' => $refId], 'id')));
	}

	/**
	 * The quote request's PDF, made now if it was never made (requests from before 0.8.2) or is gone.
	 *
	 * @return array{id: int, name: string}|string the file, or why there is none
	 */
	public function rfqPdf(Rfq $r): array|string {
		$f = $r->getPdfId() ? $this->docs->byId((int)$r->getPdfId()) : null;
		if ($f !== null) {
			return ['id' => (int)$f->getId(), 'name' => $f->getName()];
		}
		$job = $this->jobs->getById((int)$r->getJobId());
		$c = $this->companies->getById((int)$r->getCompanyId());
		$s = $this->suppliers->get((int)$r->getSupplierId());
		if ($job === null || $c === null || $s === null) {
			return 'The request’s job, company or supplier is missing.';
		}
		$lines = json_decode((string)$r->getLines(), true) ?: [];
		$uid = (string)$r->getCreatedBy();
		$date = $this->dayOf((int)$r->getCreatedAt());
		$pdf = $this->docs->rfqPdf($c, $job, $s, $this->suppliers->account($s, (int)$c->getId()), $lines, (string)$r->getShipAddress(), $r->getNeedBy(), $r->getNote(), $date, $uid, $r->getRef());
		$p = $this->docs->file($c, $job, $job->getNumber() . ' RFQ ' . $s->getName() . ' ' . $date, 'pdf', $pdf, $uid, $date);
		if (is_string($p)) {
			return $p;
		}
		$r->setPdfId($p['id']);
		$r->setPdfPath($p['path']);
		$r->setUpdatedAt($this->time->getTime());
		$this->rfqs->update($r);
		return ['id' => $p['id'], 'name' => $p['name']];
	}

	/** Whether someone changed the request's .odt in Files after CrewLedger made it. */
	public function rfqEdited(Rfq $r): bool {
		$f = $r->getFileId() ? $this->docs->byId((int)$r->getFileId()) : null;
		return $f !== null && $f->getMTime() > (int)$r->getCreatedAt() + 60;
	}

	public function getRfq(int $id): ?Rfq {
		return $this->rfqs->getById($id);
	}

	// --- purchase orders --------------------------------------------------------------------------

	public function getPo(int $id): ?Po {
		return $this->pos->getById($id);
	}

	/** @return list<PoLine> */
	private function linesOf(Po $po): array {
		$l = $this->lines->findWhere(['po_id' => (int)$po->getId()]);
		usort($l, fn ($a, $b) => [(int)$a->getSort(), (int)$a->getId()] <=> [(int)$b->getSort(), (int)$b->getId()]);
		return $l;
	}

	/**
	 * A PO as the office sees it ($prices) or as the shop sees it (no prices, no invoices).
	 *
	 * @return array<string, mixed>
	 */
	public function poRow(Po $po, bool $prices = true): array {
		$job = $this->jobs->getById((int)$po->getJobId());
		$s = $this->suppliers->get((int)$po->getSupplierId());
		$lines = [];
		$total = 0.0;
		$missing = false;
		$allIn = true;
		foreach ($this->linesOf($po) as $l) {
			$qty = (float)$l->getQty();
			$got = (float)$l->getReceived();
			$allIn = $allIn && $got + 0.0005 >= $qty;
			$row = ['id' => (int)$l->getId(), 'materialId' => $l->getMaterialId(), 'description' => $l->getDescription(), 'qty' => PurchaseDocs::qty($qty),
				'unit' => $l->getUnit(), 'received' => PurchaseDocs::qty($got), 'left' => PurchaseDocs::qty(max(0, $qty - $got))];
			if ($prices) {
				$amount = $l->getPrice() === null || $l->getPrice() === '' ? null : round($qty * (float)$l->getPrice(), 2);
				$missing = $missing || $amount === null;
				$total += (float)$amount;
				$row['price'] = $l->getPrice() === null || $l->getPrice() === '' ? null : rtrim(rtrim(number_format((float)$l->getPrice(), 4, '.', ''), '0'), '.');
				$row['amount'] = $amount;
			}
			$lines[] = $row;
		}
		$label = $job ? trim($job->getNumber() . ' ' . ($job->getKind() === 'overhead' ? (string)$job->getDescription() : trim((string)$job->getCustomer() . ' ' . (string)$job->getDescription()))) : '';
		$base = [
			'id' => (int)$po->getId(), 'number' => $po->getNumber(), 'companyId' => $po->getCompanyId(), 'jobId' => $po->getJobId(), 'jobNumber' => $job?->getNumber(),
			'jobLabel' => $label, 'supplierId' => $po->getSupplierId(), 'supplierName' => $s?->getName(), 'status' => $po->getStatus(),
			'poDate' => $po->getPoDate(), 'needBy' => $po->getNeedBy(), 'shipTo' => $po->getShipTo(), 'shipAddress' => $po->getShipAddress(),
			'lines' => $lines, 'allReceived' => $lines !== [] && $allIn,
		];
		if (!$prices) {
			return $base;
		}
		$invoices = [];
		$invoiced = 0.0;
		foreach ($this->receipts->findWhere(['po_id' => (int)$po->getId()], 'doc_date') as $r) {
			$invoices[] = ['id' => (int)$r->getId(), 'kind' => $r->getKind(), 'vendor' => $r->getVendor(), 'invoiceNumber' => $r->getInvoiceNumber(),
				'docDate' => $r->getDocDate(), 'amount' => $r->getAmount() === null ? null : number_format((float)$r->getAmount(), 2, '.', ''), 'paidHow' => $r->getPaidHow(), 'settledAt' => $r->getSettledAt()];
			$invoiced += (float)$r->getAmount();
		}
		$total = round($total, 2);
		$invoiced = round($invoiced, 2);
		$pdfs = json_decode((string)$po->getPdfs(), true);
		return $base + [
			'supplierQuote' => $po->getSupplierQuote(), 'rfqId' => $po->getRfqId(), 'note' => $po->getNote(),
			'total' => $total, 'priceMissing' => $missing, 'invoiced' => $invoiced, 'invoices' => $invoices,
			'flag' => self::flag($total, $invoiced, $po->getStatus() === 'closed' || ($lines !== [] && $allIn)),
			'pdfs' => is_array($pdfs) ? array_map(fn ($p) => ['name' => $p['name'] ?? '', 'path' => $p['path'] ?? '', 'at' => $p['at'] ?? null], $pdfs) : [],
			'deliveries' => array_map(fn (PoDelivery $d) => $this->deliveryRow($d), $this->deliveries->findWhere(['po_id' => (int)$po->getId()], 'id')),
			'createdBy' => $po->getCreatedBy(), 'closedAt' => $po->getClosedAt(),
			'emails' => $this->emailRows('po', (int)$po->getId()),
		];
	}

	/** @return array<string, mixed> */
	private function deliveryRow(PoDelivery $d): array {
		$p = $d->getPersonId() ? $this->people->getById((int)$d->getPersonId()) : null;
		$files = json_decode((string)$d->getFiles(), true);
		$lines = json_decode((string)$d->getLines(), true);
		return ['id' => (int)$d->getId(), 'receivedOn' => $d->getReceivedOn(), 'personName' => $p?->getDisplayName() ?? $d->getCreatedBy(),
			'lines' => is_array($lines) ? $lines : [], 'note' => $d->getNote(),
			'files' => is_array($files) ? array_map(fn ($f) => ['name' => $f['name'] ?? '', 'path' => $f['path'] ?? ''], $files) : []];
	}

	/**
	 * The office list. Filters: companyId, jobId, supplierId, status (open | closed | cancelled |
	 * all), q (number, job, supplier).
	 *
	 * @param array<string, mixed> $f
	 * @return list<array<string, mixed>>
	 */
	public function listPos(array $f): array {
		$where = [];
		foreach (['companyId' => 'company_id', 'jobId' => 'job_id', 'supplierId' => 'supplier_id'] as $k => $col) {
			if (!empty($f[$k])) {
				$where[$col] = (int)$f[$k];
			}
		}
		$status = (string)($f['status'] ?? 'open');
		if (isset(self::STATUS[$status])) {
			$where['status'] = $status;
		}
		$q = mb_strtolower(trim((string)($f['q'] ?? '')));
		$out = [];
		foreach ($this->pos->findWhere($where, 'id') as $po) {
			$row = $this->poRow($po);
			unset($row['deliveries']);
			if ($q !== '' && !str_contains(mb_strtolower(implode(' ', [$row['number'], $row['jobLabel'], $row['supplierName'], $row['supplierQuote'], $row['note']])), $q)) {
				continue;
			}
			$out[] = $row;
		}
		usort($out, fn ($a, $b) => [$b['poDate'], $b['id']] <=> [$a['poDate'], $a['id']]);
		return $out;
	}

	/** @return array{materials: list<array<string, mixed>>, rfqs: list<array<string, mixed>>, pos: list<array<string, mixed>>} */
	public function forJob(int $jobId): array {
		$rfqs = $this->rfqs->findWhere(['job_id' => $jobId], 'id');
		return [
			'materials' => $this->materials($jobId),
			'rfqs' => array_reverse(array_map(fn ($r) => $this->rfqRow($r), $rfqs)),
			'pos' => $this->listPos(['jobId' => $jobId, 'status' => 'all']),
		];
	}

	/**
	 * Make or change a PO. Lines: [{id?, materialId?, description, qty, unit, price}]; a line left
	 * out is taken off unless something was received on it. Closed or cancelled POs can't be changed
	 * (reopen first).
	 *
	 * @param array<string, mixed> $d
	 * @return array{po: ?array<string, mixed>, errors: list<string>}
	 */
	public function savePo(array $d, string $uid): array {
		$id = !empty($d['id']) ? (int)$d['id'] : null;
		$po = $id ? $this->pos->getById($id) : new Po();
		if ($po === null) {
			return ['po' => null, 'errors' => ['Unknown PO.']];
		}
		if ($id && $po->getStatus() !== 'open') {
			return ['po' => null, 'errors' => ['This PO is ' . strtolower(self::STATUS[$po->getStatus()] ?? '') . '. Reopen it to change it.']];
		}
		$before = $id ? $this->poRow($po) : null;
		$errors = [];
		$job = $id ? $this->jobs->getById((int)$po->getJobId()) : $this->jobs->getById((int)($d['jobId'] ?? 0));
		if (!$this->purchasable($job)) {
			return ['po' => null, 'errors' => ['Pick the job (or the overhead code for stock).']];
		}
		$c = $this->companies->getById((int)$job->getCompanyId());
		if (array_key_exists('supplierId', $d) || !$id) {
			$s = $this->suppliers->get((int)($d['supplierId'] ?? 0));
			if ($s === null || ($s->getActive() === false && (int)$s->getId() !== (int)$po->getSupplierId())) {
				$errors[] = 'Pick the supplier.';
			} elseif (!$this->suppliers->buysFor($s, (int)$c->getId())) {
				$errors[] = $s->getName() . ' isn’t ticked for ' . $c->getCode() . ' on the supplier list.';
			} else {
				$po->setSupplierId((int)$s->getId());
			}
		}
		$shipTo = (string)($d['shipTo'] ?? $po->getShipTo() ?? 'shop');
		if (!isset(self::SHIP[$shipTo])) {
			$errors[] = 'Ship to the shop, the job site or another address?';
		}
		$po->setShipTo($shipTo);
		if (array_key_exists('shipAddress', $d) || !$id) {
			$po->setShipAddress(EntryRules::cleanText(is_scalar($d['shipAddress'] ?? null) ? (string)$d['shipAddress'] : null, 1000));
		}
		if ($shipTo === 'other' && trim((string)$po->getShipAddress()) === '') {
			$errors[] = 'Type the address to ship to.';
		}
		foreach (['poDate' => 'PO date', 'needBy' => 'Needed by'] as $f => $label) {
			if (array_key_exists($f, $d)) {
				$v = trim((string)$d[$f]);
				if ($v !== '' && !EntryRules::isDate($v)) {
					$errors[] = "{$label} must be a date.";
				}
				$po->{'set' . ucfirst($f)}($v === '' ? null : $v);
			}
		}
		if ($po->getPoDate() === null) {
			$po->setPoDate($this->today());
		}
		foreach (['supplierQuote' => 64, 'note' => 2000] as $f => $max) {
			if (array_key_exists($f, $d)) {
				$v = EntryRules::cleanText(is_scalar($d[$f]) ? (string)$d[$f] : null, 10000);
				if ($v !== null && mb_strlen($v) > $max) {
					$errors[] = ($f === 'note' ? 'Note' : 'Supplier quote number') . " is too long (at most {$max} characters).";
				}
				$po->{'set' . ucfirst($f)}($v);
			}
		}
		if (!$id && !empty($d['rfqId'])) {
			$rfq = $this->rfqs->getById((int)$d['rfqId']);
			$po->setRfqId($rfq !== null && (int)$rfq->getJobId() === (int)$job->getId() ? (int)$rfq->getId() : null);
		}
		// Lines.
		$have = [];
		foreach ($id ? $this->linesOf($po) : [] as $l) {
			$have[(int)$l->getId()] = $l;
		}
		$keep = [];
		$new = [];
		$given = is_array($d['lines'] ?? null) ? array_slice($d['lines'], 0, 300) : null;
		if ($given !== null) {
			foreach ($given as $i => $x) {
				if (!is_array($x)) {
					continue;
				}
				$desc = EntryRules::cleanText(is_scalar($x['description'] ?? null) ? (string)$x['description'] : null, 10000);
				$qty = self::number($x['qty'] ?? '');
				$price = self::number($x['price'] ?? '', 4);
				if ($desc === null && ($qty === null || $qty === false) && ($price === null || $price === false)) {
					continue;
				}
				$n = $i + 1;
				if ($desc === null) {
					$errors[] = "Line {$n}: describe the material.";
				} elseif (mb_strlen($desc) > 500) {
					$errors[] = "Line {$n}: the description is too long (500 characters).";
				}
				if ($qty === false || $qty === null || (float)$qty <= 0) {
					$errors[] = "Line {$n}: quantity must be a number above 0.";
				}
				if ($price === false) {
					$errors[] = "Line {$n}: unit price must be a number, e.g. 12.50 (up to 4 decimals).";
				}
				$lid = !empty($x['id']) ? (int)$x['id'] : null;
				if ($lid !== null && !isset($have[$lid])) {
					$errors[] = "Line {$n} isn’t on this PO.";
					continue;
				}
				$l = $lid !== null ? $have[$lid] : new PoLine();
				$l->setDescription($desc);
				$l->setQty($qty === false || $qty === null ? '0' : $qty);
				$l->setUnit(EntryRules::cleanText(is_scalar($x['unit'] ?? null) ? (string)$x['unit'] : null, 16) ?? 'ea');
				$l->setPrice($price === false ? null : $price);
				$l->setSort($n);
				if ($lid === null) {
					$mid = !empty($x['materialId']) ? (int)$x['materialId'] : null;
					$m = $mid ? $this->materials->getById($mid) : null;
					$l->setMaterialId($m !== null && (int)$m->getJobId() === (int)$job->getId() ? $mid : null);
					$l->setReceived('0');
					$new[] = $l;
				} else {
					$keep[$lid] = $l;
				}
			}
			foreach ($have as $lid => $l) {
				if (!isset($keep[$lid]) && (float)$l->getReceived() > 0) {
					$errors[] = '“' . $l->getDescription() . '” has material received against it, so it stays on the PO.';
				}
			}
			if ($keep === [] && $new === []) {
				$errors[] = 'Add at least one line.';
			}
		} elseif (!$id) {
			$errors[] = 'Add at least one line.';
		}
		if ($errors !== []) {
			return ['po' => null, 'errors' => array_values(array_unique($errors))];
		}
		$now = $this->time->getTime();
		$po->setUpdatedAt($now);
		if (!$id) {
			$po->setCompanyId((int)$c->getId());
			$po->setJobId((int)$job->getId());
			$po->setStatus('open');
			$po->setCreatedBy($uid);
			$po->setCreatedAt($now);
			if ($shipTo !== 'other' && trim((string)$po->getShipAddress()) === '') {
				$po->setShipAddress($this->shipAddress($shipTo, null, $c, $job));
			}
			// Next letter for the job; two people at once: the second takes the next one.
			$seq = 0;
			foreach ($this->pos->findWhere(['job_id' => (int)$job->getId()]) as $x) {
				$seq = max($seq, (int)$x->getSeq());
			}
			for ($try = 0; ; $try++) {
				$seq++;
				$po->setSeq($seq);
				$po->setNumber(self::poNumber((string)$job->getNumber(), $seq));
				try {
					$po = $this->pos->insert($po);
					break;
				} catch (DbException $e) {
					if ($e->getReason() !== DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION || $try > 20) {
						throw $e;
					}
				}
			}
		} else {
			if (array_key_exists('shipTo', $d) && !array_key_exists('shipAddress', $d) && $shipTo !== ($before['shipTo'] ?? null) && $shipTo !== 'other') {
				$po->setShipAddress($this->shipAddress($shipTo, null, $c, $job));
			}
			$po = $this->pos->update($po);
		}
		if ($given !== null) {
			foreach ($have as $lid => $l) {
				if (!isset($keep[$lid])) {
					$this->lines->delete($l);
				}
			}
			foreach ($keep as $l) {
				$this->lines->update($l);
			}
			foreach ($new as $l) {
				$l->setPoId((int)$po->getId());
				$this->lines->insert($l);
			}
		}
		$this->log('po', (int)$po->getId(), $id ? 'update' : 'create', $uid, $before === null ? ['number' => $po->getNumber()] : ['before' => $before]);
		return ['po' => $this->poRow($po), 'errors' => []];
	}

	/**
	 * Open, close or cancel a PO. A PO with material received or invoices linked can't be cancelled.
	 *
	 * @return array{po: ?array<string, mixed>, errors: list<string>}
	 */
	public function setStatus(int $id, string $status, string $uid): array {
		$po = $this->pos->getById($id);
		if ($po === null || !isset(self::STATUS[$status])) {
			return ['po' => null, 'errors' => ['Unknown PO.']];
		}
		if ($status === 'cancelled') {
			foreach ($this->linesOf($po) as $l) {
				if ((float)$l->getReceived() > 0) {
					return ['po' => null, 'errors' => ['Material has been received on this PO, so it can’t be cancelled. Close it instead.']];
				}
			}
			if ($this->receipts->findWhere(['po_id' => $id]) !== []) {
				return ['po' => null, 'errors' => ['Invoices or receipts are linked to this PO, so it can’t be cancelled. Close it instead.']];
			}
		}
		$was = $po->getStatus();
		$po->setStatus($status);
		$po->setClosedAt($status === 'open' ? null : $this->time->getTime());
		$po->setUpdatedAt($this->time->getTime());
		$po = $this->pos->update($po);
		$this->log('po', $id, 'status', $uid, ['from' => $was, 'to' => $status]);
		return ['po' => $this->poRow($po), 'errors' => []];
	}

	/** What a PO's PDF prints, boiled down to compare with a later one (who ordered it left out). */
	private function printed(array $row, Job $job, Company $c, Supplier $s): string {
		$lines = array_map(fn ($l) => [$l['description'], $l['qty'], $l['unit'], $l['price']], $row['lines']);
		return sha1((string)json_encode([$row['number'], $row['poDate'], $row['needBy'], $row['shipAddress'], $row['supplierQuote'], $row['note'], $row['status'] === 'cancelled', $lines,
			PurchaseDocs::jobRef($job), $s->getName(), $s->getAddress(), $s->getContact(), $s->getPhone(), $this->suppliers->account($s, (int)$c->getId()),
			$c->getName(), PurchaseDocs::shopAddress($c), $c->getPoLogo(), $c->getPoTaxExempt(), $c->getPoTerms()]));
	}

	/**
	 * The PO's PDF as the PO stands now: the last one made if nothing on it changed since, else a
	 * new one (0.8.2; what gets emailed is always up to date).
	 *
	 * @return array{id: int, name: string, made: bool}|string the file, or why there is none
	 */
	public function currentPdf(int $id, string $uid): array|string {
		$po = $this->pos->getById($id);
		$job = $po ? $this->jobs->getById((int)$po->getJobId()) : null;
		$c = $po ? $this->companies->getById((int)$po->getCompanyId()) : null;
		$s = $po ? $this->suppliers->get((int)$po->getSupplierId()) : null;
		if ($job === null || $c === null || $s === null) {
			return 'Unknown PO.';
		}
		$list = json_decode((string)$po->getPdfs(), true);
		$last = is_array($list) && $list !== [] ? end($list) : null;
		if ($last !== null) {
			$same = isset($last['sum']) ? $last['sum'] === $this->printed($this->poRow($po), $job, $c, $s) : (int)$po->getUpdatedAt() <= (int)($last['at'] ?? 0);
			if ($same && $this->docs->byId((int)$last['id']) !== null) {
				return ['id' => (int)$last['id'], 'name' => (string)$last['name'], 'made' => false];
			}
		}
		$r = $this->makePdf($id, $uid);
		if ($r['errors'] !== []) {
			return implode(' ', $r['errors']);
		}
		$list = json_decode((string)$this->pos->getById($id)->getPdfs(), true);
		$last = end($list);
		return ['id' => (int)$last['id'], 'name' => (string)$last['name'], 'made' => true];
	}

	/**
	 * Make the PO's PDF and file it with the job. Making it again after a change adds “rev 2”, …;
	 * earlier ones stay.
	 *
	 * @return array{po: ?array<string, mixed>, file: ?array<string, mixed>, errors: list<string>}
	 */
	public function makePdf(int $id, string $uid): array {
		$po = $this->pos->getById($id);
		if ($po === null) {
			return ['po' => null, 'file' => null, 'errors' => ['Unknown PO.']];
		}
		$job = $this->jobs->getById((int)$po->getJobId());
		$c = $this->companies->getById((int)$po->getCompanyId());
		$s = $this->suppliers->get((int)$po->getSupplierId());
		if ($job === null || $c === null || $s === null) {
			return ['po' => null, 'file' => null, 'errors' => ['The PO’s job, company or supplier is missing.']];
		}
		$row = $this->poRow($po);
		if ($row['lines'] === []) {
			return ['po' => null, 'file' => null, 'errors' => ['The PO has no lines.']];
		}
		$pdf = $this->docs->poPdf($c, $job, $s, $this->suppliers->account($s, (int)$c->getId()), $row, $uid);
		$made = $row['pdfs'];
		$date = $this->today();
		$stem = $po->getNumber() . ' ' . $s->getName() . ' ' . $date . (count($made) > 0 ? ' rev ' . (count($made) + 1) : '') . ($po->getStatus() === 'cancelled' ? ' CANCELLED' : '');
		$f = $this->docs->file($c, $job, $stem, 'pdf', $pdf, $uid, $date);
		if (is_string($f)) {
			return ['po' => null, 'file' => null, 'errors' => [$f]];
		}
		$list = json_decode((string)$po->getPdfs(), true);
		$list = is_array($list) ? $list : [];
		$list[] = ['id' => $f['id'], 'path' => $f['path'], 'name' => $f['name'], 'at' => $this->time->getTime(), 'sum' => $this->printed($row, $job, $c, $s)];
		$po->setPdfs(json_encode($list) ?: null);
		$po->setUpdatedAt($this->time->getTime());
		$po = $this->pos->update($po);
		$this->log('po', $id, 'pdf', $uid, ['file' => $f['path']]);
		return ['po' => $this->poRow($po), 'file' => ['name' => $f['name'], 'path' => $f['path']], 'errors' => []];
	}

	/** The n-th PDF made for a PO (newest = -1). */
	public function pdfFile(Po $po, int $n): ?\OCP\Files\File {
		$list = json_decode((string)$po->getPdfs(), true);
		if (!is_array($list) || $list === []) {
			return null;
		}
		$x = $n < 0 ? end($list) : ($list[$n] ?? null);
		return $x ? $this->docs->byId((int)$x['id']) : null;
	}

	public function fileById(int $id): ?\OCP\Files\File {
		return $this->docs->byId($id);
	}

	public function getDelivery(int $id): ?PoDelivery {
		return $this->deliveries->getById($id);
	}

	// --- receiving --------------------------------------------------------------------------------

	/** Can this person receive against POs of this company (phone)? The office always can. */
	public function canReceive(?Person $p, bool $office, int $companyId): bool {
		if ($office) {
			return true;
		}
		return $p !== null && $p->getActive() !== false && ((int)$p->getCompanyId() === $companyId || (bool)$p->getMultiCompany());
	}

	/**
	 * Open POs for the phone: number, supplier, job and lines with what's still to come. No prices.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function openForPhone(?Person $p, bool $office): array {
		$out = [];
		foreach ($this->pos->findWhere(['status' => 'open'], 'id') as $po) {
			if ($this->canReceive($p, $office, (int)$po->getCompanyId())) {
				$out[] = $this->poRow($po, false);
			}
		}
		usort($out, fn ($a, $b) => strcmp((string)$a['number'], (string)$b['number']));
		return $out;
	}

	/**
	 * Record material received: quantities per line (part deliveries are fine), optional packing
	 * slip photos (filed with the job's purchasing papers), date and note.
	 *
	 * @param array<string, mixed> $d poId, receivedOn, lines: [{lineId, qty}], note, uploads: [{token, name}]
	 * @return array{po: ?array<string, mixed>, errors: list<string>, notes: list<string>}
	 */
	public function receive(array $d, ?Person $p, bool $office, string $uid): array {
		$po = $this->pos->getById((int)($d['poId'] ?? 0));
		if ($po === null || !$this->canReceive($p, $office, (int)$po->getCompanyId())) {
			return ['po' => null, 'errors' => ['Unknown PO.'], 'notes' => []];
		}
		if ($po->getStatus() !== 'open') {
			return ['po' => null, 'errors' => ['PO ' . $po->getNumber() . ' is ' . strtolower(self::STATUS[$po->getStatus()]) . '; the office reopens it to receive more.'], 'notes' => []];
		}
		$date = trim((string)($d['receivedOn'] ?? '')) ?: $this->today();
		$errors = [];
		$notes = [];
		if (!EntryRules::isDate($date)) {
			$errors[] = 'The date must be a date.';
		} elseif ($date > $this->today()) {
			$errors[] = 'The date can’t be in the future.';
		}
		$byId = [];
		foreach ($this->linesOf($po) as $l) {
			$byId[(int)$l->getId()] = $l;
		}
		$got = [];
		foreach (is_array($d['lines'] ?? null) ? $d['lines'] : [] as $x) {
			$lid = (int)($x['lineId'] ?? 0);
			$q = self::number($x['qty'] ?? '');
			if ($q === null || (float)$q === 0.0) {
				continue;
			}
			if (!isset($byId[$lid])) {
				$errors[] = 'A line isn’t on this PO.';
				continue;
			}
			if ($q === false) {
				$errors[] = '“' . $byId[$lid]->getDescription() . '”: the quantity must be a number.';
				continue;
			}
			$got[$lid] = ($got[$lid] ?? 0) + (float)$q;
		}
		if ($got === [] && $errors === []) {
			$errors[] = 'Enter how many came in on at least one line.';
		}
		$uploads = is_array($d['uploads'] ?? null) ? array_slice($d['uploads'], 0, 10) : [];
		$files = [];
		foreach ($uploads as $u) {
			$data = $this->receiptService->takeUpload($uid, (string)($u['token'] ?? ''));
			if ($data === null) {
				$errors[] = 'A photo didn’t arrive completely. Try again.';
				break;
			}
			$type = self::fileType($data);
			if ($type === null) {
				$errors[] = 'Photos (JPEG, PNG, HEIC) and PDFs only.';
				break;
			}
			$files[] = [$data, $type];
		}
		if ($errors !== []) {
			return ['po' => null, 'errors' => $errors, 'notes' => []];
		}
		$job = $this->jobs->getById((int)$po->getJobId());
		$c = $this->companies->getById((int)$po->getCompanyId());
		$saved = [];
		foreach ($files as $i => [$data, $ext]) {
			$f = $this->docs->file($c, $job, $date . ' ' . $po->getNumber() . ' packing slip' . (count($files) > 1 ? ' p' . ($i + 1) : ''), $ext, $data, $uid, $date);
			if (is_string($f)) {
				return ['po' => null, 'errors' => ['The packing slip couldn’t be saved: ' . $f], 'notes' => []];
			}
			$saved[] = ['id' => $f['id'], 'path' => $f['path'], 'name' => $f['name']];
		}
		$lines = [];
		foreach ($got as $lid => $q) {
			$l = $byId[$lid];
			$newTotal = (float)$l->getReceived() + $q;
			if ($newTotal < -0.0005) {
				return ['po' => null, 'errors' => ['“' . $l->getDescription() . '”: that would make less than nothing received.'], 'notes' => []];
			}
			if ($newTotal > (float)$l->getQty() + 0.0005) {
				$notes[] = '“' . $l->getDescription() . '”: ' . PurchaseDocs::qty($newTotal) . ' received, ' . PurchaseDocs::qty($l->getQty()) . ' ordered.';
			}
			$lines[] = ['lineId' => $lid, 'qty' => PurchaseDocs::qty($q), 'description' => $l->getDescription()];
		}
		foreach ($got as $lid => $q) {
			$l = $byId[$lid];
			$l->setReceived((string)round((float)$l->getReceived() + $q, 3));
			$this->lines->update($l);
		}
		$dv = new PoDelivery();
		$dv->setPoId((int)$po->getId());
		$dv->setReceivedOn($date);
		$dv->setPersonId($p?->getId());
		$dv->setLines(json_encode($lines) ?: null);
		$dv->setFiles($saved === [] ? null : (json_encode($saved) ?: null));
		$dv->setNote(EntryRules::cleanText(is_scalar($d['note'] ?? null) ? (string)$d['note'] : null, 1000));
		$dv->setCreatedBy($uid);
		$dv->setCreatedAt($this->time->getTime());
		$dv->setUpdatedAt($this->time->getTime());
		$dv = $this->deliveries->insert($dv);
		$this->log('po', (int)$po->getId(), 'receive', $uid, ['delivery' => (int)$dv->getId(), 'lines' => $lines]);
		$row = $this->poRow($po, $office);
		if ($row['allReceived']) {
			$notes[] = 'Everything on PO ' . $po->getNumber() . ' is in.' . ($office ? ' Close the PO when its invoice is in.' : '');
		}
		return ['po' => $row, 'errors' => [], 'notes' => $notes];
	}

	/**
	 * Take back a delivery entered by mistake (office): its quantities come off the lines. The
	 * packing slip stays filed; the delivery is kept in the log.
	 *
	 * @return list<string> errors
	 */
	public function removeDelivery(int $id, string $uid): array {
		$dv = $this->deliveries->getById($id);
		if ($dv === null) {
			return ['Unknown delivery.'];
		}
		$po = $this->pos->getById((int)$dv->getPoId());
		if ($po === null || $po->getStatus() !== 'open') {
			return ['Reopen the PO first.'];
		}
		foreach (json_decode((string)$dv->getLines(), true) ?: [] as $x) {
			$l = $this->lines->getById((int)($x['lineId'] ?? 0));
			if ($l !== null) {
				$l->setReceived((string)max(0, round((float)$l->getReceived() - (float)str_replace(',', '', (string)$x['qty']), 3)));
				$this->lines->update($l);
			}
		}
		$this->log('po', (int)$po->getId(), 'unreceive', $uid, ['delivery' => $dv->jsonSerialize()]);
		$this->deliveries->delete($dv);
		return [];
	}

	private static function fileType(string $data): ?string {
		$h = substr($data, 0, 12);
		return match (true) {
			str_starts_with($h, "\xFF\xD8\xFF") => 'jpg',
			str_starts_with($h, "\x89PNG") => 'png',
			str_starts_with($h, '%PDF') => 'pdf',
			substr($h, 0, 4) === 'RIFF' && substr($h, 8, 4) === 'WEBP' => 'webp',
			substr($h, 4, 4) === 'ftyp' && in_array(substr($h, 8, 4), ['heic', 'heix', 'mif1', 'heif'], true) => 'heic',
			default => null,
		};
	}

	private function log(string $entity, int $id, string $action, string $uid, array $data): void {
		$a = new Audit();
		$a->setEntity($entity);
		$a->setEntityId($id);
		$a->setAction($action);
		$a->setUid($uid);
		$a->setData(json_encode($data) ?: null);
		$a->setCreatedAt($this->time->getTime());
		$this->audit->insert($a);
	}
}
