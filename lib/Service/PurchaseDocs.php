<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Service;

use OCA\CrewLedger\Db\Company;
use OCA\CrewLedger\Db\Job;
use OCA\CrewLedger\Db\Supplier;
use OCA\CrewLedger\Export\OdtWriter;
use OCA\CrewLedger\Export\PdfWriter;
use OCP\Files\Config\IUserMountCache;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

/**
 * Purchasing paperwork (06; 0.4.7): the quote request (.odt, editable) and the purchase order (PDF),
 * and where they're filed. A job's papers go in its office folder › Purchasing; overhead codes and
 * jobs without an office folder use the company's purchasing folder (or its receipts folder)
 * › year › Purchasing, with the job or code in the file name. Files are saved as the person making
 * them when they can see the folder, otherwise as someone in the office; nothing is ever overwritten.
 */
class PurchaseDocs {
	public const SUBFOLDER = 'Purchasing';

	public function __construct(
		private IRootFolder $root,
		private IUserManager $users,
		private ReceiptService $receipts,
		private LoggerInterface $logger,
		private IUserMountCache $mounts,
	) {
	}

	/** The company's shop address as typed for POs, or its name and shop town. */
	public static function shopAddress(Company $c): string {
		$a = trim((string)$c->getPoAddress());
		if ($a !== '') {
			return $a;
		}
		return trim((string)$c->getName() . "\n" . trim((string)$c->getShopPlace() . ($c->getShopState() ? ', ' . $c->getShopState() : '')));
	}

	/** @return list<string> the address lines under the company's name (its name left off if typed first) */
	public static function addressLines(Company $c): array {
		$lines = array_values(array_filter(array_map('trim', preg_split('/\R/', self::shopAddress($c)) ?: []), fn ($l) => $l !== ''));
		if (($lines[0] ?? null) !== null && strcasecmp($lines[0], trim((string)$c->getName())) === 0) {
			array_shift($lines);
		}
		return $lines;
	}

	/** Job site as far as CrewLedger knows it (town, state, county); the office adds the street on the PO. */
	public static function siteAddress(Job $j): string {
		$town = trim((string)$j->getSitePlace() . ($j->getSiteState() ? ', ' . $j->getSiteState() : ''), ', ');
		return trim('Job site, job ' . $j->getNumber() . "\n" . ($town !== '' ? $town : '(add the site address)') . ($j->getSiteCounty() ? "\n" . $j->getSiteCounty() : ''));
	}

	/** "5100" or "5100 (stock)" for papers sent to a supplier (no customer name). */
	public static function jobRef(Job $j): string {
		return trim($j->getNumber() . ($j->getKind() === 'overhead' ? ' (stock)' : ''));
	}

	/** "Job 5100" or "Quote AB26-205": what a supplier is told the request is for (0.8.3). */
	public static function ref(Job $j): string {
		return ($j->getKind() === 'quote' ? 'Quote ' : 'Job ') . self::jobRef($j);
	}

	/** The person's name and email for "Ordered by" / "Asked by". */
	public function who(string $uid): string {
		$u = $this->users->get($uid);
		if ($u === null) {
			return '';
		}
		return trim($u->getDisplayName() . ($u->getEMailAddress() ? ' · ' . $u->getEMailAddress() : ''));
	}

	/** The person's name, to sign an email. */
	public function name(string $uid): string {
		return trim((string)$this->users->get($uid)?->getDisplayName());
	}

	/** The company's logo from the Files of the person making the paper (or someone in the office). */
	public function logo(Company $c, string $uid): ?string {
		$path = trim((string)$c->getPoLogo(), '/ ');
		if ($path === '') {
			return null;
		}
		foreach (array_unique(array_filter([$uid, $this->receipts->officeUid((int)$c->getId())])) as $u) {
			try {
				$n = $this->root->getUserFolder($u)->get($path);
				if ($n instanceof File && $n->getSize() < 5000000) {
					return $n->getContent();
				}
			} catch (\Throwable) {
			}
		}
		return null;
	}

	/**
	 * Save a paper next to the job's other papers. Never overwrites: a name in use gets (2), (3).
	 *
	 * @return array{id: int, path: string, name: string, by: string}|string the file, or why it couldn't be saved
	 */
	public function file(Company $c, Job $job, string $stem, string $ext, string $data, string $uid, string $date): array|string {
		$parts = [];
		$office = trim((string)$job->getFolderPath(), '/ ');
		if ($office !== '') {
			$parts[] = [$office, [self::SUBFOLDER], false];
		}
		$base = trim((string)$c->getPurchasingFolder(), '/ ') ?: trim((string)$c->getReceiptsFolder(), '/ ');
		if ($base !== '') {
			$parts[] = [$base, $c->getPurchasingFolder() ? [substr($date, 0, 4)] : [substr($date, 0, 4), self::SUBFOLDER], true];
		}
		if ($parts === []) {
			return $job->getNumber() . ' has no office folder and ' . $c->getCode() . ' has no purchasing or receipts folder. The office sets “Purchasing folder” on the Companies tab.';
		}
		$who = array_values(array_unique(array_filter([$uid, $this->receipts->officeUid((int)$c->getId())])));
		foreach ($parts as [$top, $sub, $withJob]) {
			foreach ($who as $u) {
				try {
					$home = $this->root->getUserFolder($u);
					$segs = array_values(array_filter(explode('/', $top), fn ($x) => $x !== ''));
					if ($segs === [] || !$home->nodeExists($segs[0])) {
						continue;
					}
					$folder = $home->get($segs[0]);
					if (!$folder instanceof Folder || !$folder->isCreatable()) {
						continue;
					}
					foreach (array_merge(array_slice($segs, 1), $sub) as $s) {
						$next = $folder->nodeExists($s) ? $folder->get($s) : $folder->newFolder($s);
						if (!$next instanceof Folder) {
							throw new \RuntimeException("“{$s}” isn’t a folder.");
						}
						$folder = $next;
					}
					$name = QuoteService::cleanName(($withJob && !str_starts_with($stem, (string)$job->getNumber()) ? $job->getNumber() . ' ' : '') . $stem);
					$file = "{$name}.{$ext}";
					for ($i = 2; $folder->nodeExists($file); $i++) {
						$file = "{$name} ({$i}).{$ext}";
					}
					$f = $folder->newFile($file, $data);
					return ['id' => (int)$f->getId(), 'path' => $home->getRelativePath($f->getPath()), 'name' => $file, 'by' => $u];
				} catch (\Throwable $e) {
					$this->logger->warning('CrewLedger could not file a purchasing paper in ' . $top, ['exception' => $e]);
				}
			}
		}
		return 'The file couldn’t be saved: no one who can open “' . $parts[0][0] . '” could write there.';
	}

	/** A file by its id (so a folder rename doesn't lose it). */
	public function byId(int $id): ?File {
		try {
			foreach ($this->root->getById($id) as $n) {
				if ($n instanceof File) {
					return $n;
				}
			}
			// Filed where this person can't see (saved as someone else in the office): look as someone who can (0.8.2).
			foreach ($this->mounts->getMountsForFileId($id) as $m) {
				foreach ($this->root->getUserFolder($m->getUser()->getUID())->getById($id) as $n) {
					if ($n instanceof File) {
						return $n;
					}
				}
			}
		} catch (\Throwable $e) {
			$this->logger->info('CrewLedger couldn’t open file ' . $id . ': ' . $e->getMessage());
		}
		return null;
	}

	// --- quote request --------------------------------------------------------------------------

	/**
	 * @param list<array{qty: string, unit: string, material: string, length: string, note: string}> $lines
	 */
	public function rfqOdt(Company $c, Job $job, Supplier $s, string $account, array $lines, string $shipTo, ?string $needBy, ?string $note, string $date, string $uid): string {
		$w = new OdtWriter();
		$logo = $this->logo($c, $uid);
		if ($logo !== null) {
			$w->image($logo, 6.0, 2.2);
		}
		$w->para((string)$c->getName(), true);
		$w->para(implode("\n", self::addressLines($c)), false, true);
		$w->heading('Request for quote');
		$w->labelled('Date:', self::usDate($date));
		$w->labelled('Our reference:', self::ref($job));
		$w->blank();
		$to = trim(implode("\n", array_filter([(string)$s->getName(), $s->getContact() ? 'Attn: ' . $s->getContact() : '', (string)$s->getAddress(),
			implode(' · ', array_filter([(string)$s->getPhone(), (string)$s->getEmail()]))])));
		$w->labelled('To:', $to);
		if ($account !== '') {
			$w->labelled('Our account with you:', $account);
		}
		$w->blank();
		$w->para('Please quote the items below: price, lead time and freight.');
		$rows = [];
		foreach ($lines as $i => $l) {
			$rows[] = [(string)($i + 1), $l['qty'], $l['unit'], $l['material'], $l['length'], $l['note']];
		}
		$w->table(['#', 'Qty', 'Unit', 'Item', 'Length', 'Note'], $rows, [0.8, 1.5, 1.3, 7.0, 2.2, 4.2]);
		$w->blank();
		$w->labelled('Ship to:', $shipTo);
		if ($needBy) {
			$w->labelled('Needed by:', self::usDate($needBy));
		}
		if ($c->getPoTaxExempt()) {
			$w->labelled('Tax:', (string)$c->getPoTaxExempt());
		}
		if ($note) {
			$w->blank();
			$w->para($note);
		}
		$w->blank();
		$w->labelled('Please reply to:', $this->who($uid));
		return $w->toString();
	}

	/**
	 * The same request as a PDF (0.8.2), for emailing: opens anywhere.
	 *
	 * @param list<array{qty: string, unit: string, material: string, length: string, note: string}> $lines
	 */
	public function rfqPdf(Company $c, Job $job, Supplier $s, string $account, array $lines, string $shipTo, ?string $needBy, ?string $note, string $date, string $uid, ?string $ref = null): string {
		$pdf = new PdfWriter();
		$L = 40.0;
		$R = 572.0;
		$y = 40.0;
		$page = 1;
		$logo = $this->logo($c, $uid);
		$img = $logo !== null ? PdfWriter::readImage($logo) : null;
		if ($img !== null) {
			[, $hh] = $pdf->image($img, $L, $y, 200, 60);
			$y += $hh + 8;
		}
		$pdf->text($L, $y + 10, (string)$c->getName(), 12, true);
		$y += 14;
		foreach (self::addressLines($c) as $l) {
			$pdf->text($L, $y + 10, $l, 9);
			$y += 11;
		}
		$ry = 54.0;
		$pdf->textRight($R, $ry, 'REQUEST FOR QUOTE', 18, true);
		$ry += 20;
		foreach (array_filter(['Date: ' . self::usDate($date), 'Our reference: ' . ($ref ?? self::ref($job)), $needBy ? 'Needed by: ' . self::usDate($needBy) : null,
			$account !== '' ? 'Our account: ' . $account : null]) as $l) {
			$pdf->textRight($R, $ry, $l, 9.5);
			$ry += 12;
		}
		$y = max($y, $ry) + 12;
		$footer = function () use ($pdf, $L, $R, $job, $ref, &$page): void {
			$pdf->line($L, 752, $R, 752, 0.3);
			$pdf->text($L, 764, 'Request for quote, ' . lcfirst($ref ?? self::ref($job)), 8);
			$pdf->textRight($R, 764, 'Page ' . $page, 8);
		};
		// A block of text, onto the next page when this one is full.
		$block = function (string $text, float $size, bool $bold = false, float $gap = 6) use ($pdf, $L, $R, $footer, &$y, &$page): void {
			foreach (PdfWriter::wrap($text, $size, $R - $L, $bold) as $line) {
				if ($y + $size + 3 > 740) {
					$footer();
					$pdf->newPage();
					$page++;
					$y = 40.0;
				}
				$pdf->text($L, $y + $size, $line, $size, $bold);
				$y += $size + 3;
			}
			$y += $gap;
		};
		$block('To', 8.5, true, 0);
		$block((string)$s->getName(), 9.5, true, 0);
		$block(trim(implode("\n", array_filter([$s->getContact() ? 'Attn: ' . $s->getContact() : '', (string)$s->getAddress(),
			implode(' · ', array_filter([(string)$s->getPhone(), (string)$s->getEmail()]))]))), 9.5, false, 10);
		$block('Please quote the items below: price, lead time and freight.', 10, false, 8);
		$cols = [[$L, '#', 24.0], [$L + 26, 'Qty', 42.0], [$L + 70, 'Unit', 36.0], [$L + 108, 'Item', 210.0], [$L + 322, 'Length', 78.0], [$L + 404, 'Note', $R - $L - 407]];
		$head = function () use ($pdf, $cols, $L, $R, &$y): void {
			$pdf->shade($L, $y, $R - $L, 15, 0.88);
			foreach ($cols as [$x, $t]) {
				$pdf->text($x + 3, $y + 11, $t, 8.5, true);
			}
			$y += 19;
		};
		$head();
		foreach ($lines as $i => $l) {
			$cells = array_map(fn ($v, $c) => PdfWriter::wrap((string)$v, 9.5, $c[2] - 3), [(string)($i + 1), $l['qty'], $l['unit'], $l['material'], $l['length'], $l['note']], $cols);
			$need = 12 * max(1, ...array_map('count', $cells)) + 4;
			if ($y + $need > 735) {
				$footer();
				$pdf->newPage();
				$page++;
				$y = 40.0;
				$head();
			}
			foreach ($cells as $k => $wrapped) {
				foreach ($wrapped as $n => $t) {
					$pdf->text($cols[$k][0] + 3, $y + 9 + 12 * $n, $t, 9.5);
				}
			}
			$y += $need;
			$pdf->line($L, $y - 2, $R, $y - 2, 0.2);
		}
		$y += 12;
		$block('Ship to', 8.5, true, 0);
		$block($shipTo, 9.5, false, 8);
		if ($c->getPoTaxExempt()) {
			$block('TAX EXEMPT: ' . $c->getPoTaxExempt(), 9.5, true);
		}
		if ($note) {
			$block('Notes: ' . $note, 9.5);
		}
		$block('Please reply to: ' . $this->who($uid), 9.5);
		$footer();
		return $pdf->toString();
	}

	// --- purchase order -------------------------------------------------------------------------

	public static function usDate(?string $iso): string {
		if (!$iso || !EntryRules::isDate($iso)) {
			return (string)$iso;
		}
		return (new \DateTimeImmutable($iso))->format('m/d/Y');
	}

	public static function qty(float|string|null $v): string {
		$s = rtrim(rtrim(number_format((float)$v, 3, '.', ','), '0'), '.');
		return $s === '' ? '0' : $s;
	}

	public static function price(float|string|null $v): string {
		if ($v === null || $v === '') {
			return '';
		}
		$s = number_format((float)$v, 4, '.', ',');
		// Keep at least 2 decimals: 12.5000 → 12.50, 1.2345 stays.
		return '$' . preg_replace('/(\.\d\d\d*?)0+$/', '$1', $s);
	}

	/**
	 * @param array<string, mixed> $po the PO row (PurchasingService::poRow, with prices)
	 */
	public function poPdf(Company $c, Job $job, Supplier $s, string $account, array $po, string $uid): string {
		$pdf = new PdfWriter();
		$L = 40.0;
		$R = 572.0;
		$top = 40.0;
		$logo = $this->logo($c, $uid);
		$img = $logo !== null ? PdfWriter::readImage($logo) : null;
		$y = $top;
		if ($img !== null) {
			[, $hh] = $pdf->image($img, $L, $y, 200, 60);
			$y += $hh + 8;
		}
		$pdf->text($L, $y + 10, (string)$c->getName(), 12, true);
		$y += 14;
		foreach (self::addressLines($c) as $l) {
			$pdf->text($L, $y + 10, $l, 9);
			$y += 11;
		}
		// Right: title and numbers.
		$ry = $top + 14;
		$pdf->textRight($R, $ry, 'PURCHASE ORDER', 18, true);
		$ry += 20;
		$pdf->textRight($R, $ry, 'PO ' . $po['number'], 13, true);
		$ry += 15;
		foreach (array_filter([
			'Date: ' . self::usDate($po['poDate']),
			'Job: ' . self::jobRef($job),
			$po['needBy'] ? 'Needed by: ' . self::usDate($po['needBy']) : null,
			$po['supplierQuote'] ? 'Your quote: ' . $po['supplierQuote'] : null,
			$account !== '' ? 'Our account: ' . $account : null,
			$po['status'] === 'cancelled' ? 'CANCELLED' : null,
		]) as $l) {
			$pdf->textRight($R, $ry, $l, 9.5, str_starts_with($l, 'CANCELLED'));
			$ry += 12;
		}
		$y = max($y, $ry) + 12;
		// Vendor and ship-to boxes.
		$boxW = ($R - $L - 16) / 2;
		$vendor = array_values(array_filter(array_merge([(string)$s->getName()], preg_split('/\R/', (string)$s->getAddress()) ?: [],
			[$s->getContact() ? 'Attn: ' . $s->getContact() : '', (string)$s->getPhone(), (string)$s->getEmail()]), fn ($x) => trim((string)$x) !== ''));
		$ship = array_values(array_filter(preg_split('/\R/', (string)$po['shipAddress']) ?: [], fn ($x) => trim($x) !== ''));
		$boxLines = function (array $lines) use ($boxW): array {
			$out = [];
			foreach ($lines as $l) {
				foreach (PdfWriter::wrap($l, 9.5, $boxW - 12) as $w) {
					$out[] = $w;
				}
			}
			return $out;
		};
		$vendor = $boxLines($vendor);
		$ship = $boxLines($ship);
		$h = 22 + 12 * max(count($vendor), count($ship), 3);
		foreach ([[$L, 'VENDOR', $vendor], [$L + $boxW + 16, 'SHIP TO', $ship]] as [$x, $label, $lines]) {
			$pdf->shade($x, $y, $boxW, 14, 0.88);
			$pdf->text($x + 6, $y + 10.5, $label, 8.5, true);
			$pdf->line($x, $y, $x + $boxW, $y);
			$pdf->line($x, $y + $h, $x + $boxW, $y + $h);
			$pdf->line($x, $y, $x, $y + $h);
			$pdf->line($x + $boxW, $y, $x + $boxW, $y + $h);
			$ly = $y + 27;
			foreach ($lines as $i => $l) {
				$pdf->text($x + 6, $ly, $l, 9.5, $i === 0 && $label === 'VENDOR');
				$ly += 12;
			}
		}
		$y += $h + 16;
		// Lines.
		$cols = [[$L, 'Line', 'l'], [$L + 32, 'Qty', 'l'], [$L + 82, 'Unit', 'l'], [$L + 120, 'Description', 'l'], [$R - 70, 'Unit price', 'r'], [$R, 'Amount', 'r']];
		$descW = $R - 70 - 60 - ($L + 120);
		$head = function (float $y) use ($pdf, $cols, $L, $R): float {
			$pdf->shade($L, $y, $R - $L, 15, 0.88);
			foreach ($cols as [$x, $t, $a]) {
				$a === 'r' ? $pdf->textRight($x - 3, $y + 11, $t, 8.5, true) : $pdf->text($x + 3, $y + 11, $t, 8.5, true);
			}
			return $y + 19;
		};
		$y = $head($y);
		$page = 1;
		$footer = function () use ($pdf, $L, $R, $po, &$page): void {
			$pdf->line($L, 752, $R, 752, 0.3);
			$pdf->text($L, 764, 'PO ' . $po['number'], 8);
			$pdf->textRight($R, 764, 'Page ' . $page, 8);
		};
		foreach ($po['lines'] as $i => $l) {
			$desc = PdfWriter::wrap((string)$l['description'], 9.5, $descW);
			$need = 12 * count($desc) + 4;
			if ($y + $need > 735) {
				$footer();
				$pdf->newPage();
				$page++;
				$y = $head(40);
			}
			$pdf->text($cols[0][0] + 3, $y + 9, (string)($i + 1), 9.5);
			$pdf->text($cols[1][0] + 3, $y + 9, self::qty($l['qty']), 9.5);
			$pdf->text($cols[2][0] + 3, $y + 9, (string)($l['unit'] ?? ''), 9.5);
			foreach ($desc as $k => $d) {
				$pdf->text($cols[3][0] + 3, $y + 9 + 12 * $k, $d, 9.5);
			}
			$pdf->textRight($cols[4][0] - 3, $y + 9, $l['price'] === null ? '' : self::price($l['price']), 9.5);
			$pdf->textRight($cols[5][0] - 3, $y + 9, $l['amount'] === null ? '' : '$' . number_format((float)$l['amount'], 2), 9.5);
			$y += $need;
			$pdf->line($L, $y - 2, $R, $y - 2, 0.2);
		}
		// Total, tax-exempt note, notes, terms.
		$tail = [];
		if ($c->getPoTaxExempt()) {
			$tail[] = ['TAX EXEMPT: ' . $c->getPoTaxExempt(), 9.5, true];
		}
		if ($po['note']) {
			$tail[] = ['Notes: ' . $po['note'], 9.5, false];
		}
		if ($c->getPoTerms()) {
			$tail[] = ['Terms and conditions', 8.5, true];
			$tail[] = [(string)$c->getPoTerms(), 7.5, false];
		}
		$by = $this->who($uid);
		if ($by !== '') {
			$tail[] = ['Ordered by: ' . $by, 9, false];
		}
		if ($y + 30 > 735) {
			$footer();
			$pdf->newPage();
			$page++;
			$y = 40;
		}
		$pdf->text($R - 200, $y + 12, 'Total', 11, true);
		$pdf->textRight($R - 3, $y + 12, '$' . number_format((float)$po['total'], 2), 11, true);
		if ($po['priceMissing']) {
			$pdf->textRight($R - 3, $y + 24, 'Lines without a price are not in the total.', 8);
		}
		$y += 36;
		foreach ($tail as [$text, $size, $bold]) {
			foreach (PdfWriter::wrap($text, $size, $R - $L, $bold) as $line) {
				if ($y + $size + 3 > 745) {
					$footer();
					$pdf->newPage();
					$page++;
					$y = 40;
				}
				$pdf->text($L, $y + $size, $line, $size, $bold);
				$y += $size + 3;
			}
			$y += 6;
		}
		$footer();
		return $pdf->toString();
	}
}
