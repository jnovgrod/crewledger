<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Service;

use OCA\CrewLedger\Db\Audit;
use OCA\CrewLedger\Db\AuditMapper;
use OCA\CrewLedger\Db\Company;
use OCA\CrewLedger\Db\Entry;
use OCA\CrewLedger\Db\EntryMapper;
use OCA\CrewLedger\Db\Job;
use OCA\CrewLedger\Db\JobMapper;
use OCA\CrewLedger\Db\Period;
use OCA\CrewLedger\Db\PeriodMapper;
use OCA\CrewLedger\Db\PersonMapper;
use OCA\CrewLedger\Export\PdfWriter;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;

/**
 * The sales rep's sign-off sheet (0.4.6, 04): at each pay-period close, a printout of the hours on the
 * sales rep's jobs (person, day, job, hours, work done) with a signature line. The rep signs it; the
 * office adds the scan and marks it signed. Payroll isn't held up for it. No commission on it.
 * A sales rep's job is one ticked "Sales rep's job" or numbered with the company's sales rep prefix (SP).
 */
class SignoffService {
	public function __construct(
		private JobMapper $jobs,
		private EntryMapper $entries,
		private PersonMapper $people,
		private PeriodMapper $periods,
		private AuditMapper $audit,
		private ReceiptService $receipts,
		private IRootFolder $root,
		private ITimeFactory $time,
	) {
	}

	public static function isRepJob(Job $j, Company $c): bool {
		if ($j->getCompanyId() !== $c->getId() || !in_array($j->getKind(), ['job', 'standing'], true)) {
			return false;
		}
		$prefix = strtoupper(trim((string)$c->getSalesRefPrefix()));
		return (bool)$j->getSalesRep() || ($prefix !== '' && str_starts_with(strtoupper((string)$j->getNumber()), $prefix));
	}

	public static function repName(Company $c): string {
		return trim((string)$c->getSalesRepName()) ?: 'Sales rep';
	}

	/**
	 * Every entry on the company's sales rep jobs in the period, whoever worked it.
	 *
	 * @return list<array{date: string, person: string, job: string, customer: string, hours: float, note: string, status: string}>
	 */
	public function rows(Company $c, string $start, string $end): array {
		$jobs = [];
		foreach ($this->jobs->findWhere(['company_id' => (int)$c->getId()]) as $j) {
			if (self::isRepJob($j, $c)) {
				$jobs[(int)$j->getId()] = $j;
			}
		}
		$names = [];
		$out = [];
		foreach ($jobs as $jid => $j) {
			foreach ($this->entries->findWhere(['job_id' => $jid], 'work_date') as $e) {
				/** @var Entry $e */
				if ((string)$e->getWorkDate() < $start || (string)$e->getWorkDate() > $end) {
					continue;
				}
				$pid = (int)$e->getPersonId();
				$names[$pid] ??= (string)($this->people->getById($pid)?->getDisplayName() ?? '?');
				$out[] = ['date' => (string)$e->getWorkDate(), 'person' => $names[$pid], 'job' => (string)$j->getNumber(),
					'customer' => trim((string)$j->getCustomer() . ($j->getDescription() ? ' - ' . $j->getDescription() : '')),
					'hours' => (float)$e->getHours(), 'note' => (string)$e->getNote(), 'status' => (string)$e->getStatus()];
			}
		}
		usort($out, fn ($a, $b) => [$a['job'], $a['date'], $a['person']] <=> [$b['job'], $b['date'], $b['person']]);
		return $out;
	}

	/** The printout. */
	public function pdf(Company $c, string $start, string $end, array $rows): string {
		$pdf = new PdfWriter();
		$rep = self::repName($c);
		$fmt = fn (string $d) => (new \DateTimeImmutable($d))->format('D M j, Y');
		$short = fn (string $d) => (new \DateTimeImmutable($d))->format('D n/j');
		$hrs = fn (float $h) => rtrim(rtrim(number_format($h, 2, '.', ''), '0'), '.');
		$L = 40.0;
		$R = PdfWriter::W - 40.0;
		// Columns: date, person, job, hours (right-aligned), work done.
		$cx = ['date' => $L, 'person' => $L + 62, 'job' => $L + 170, 'hoursR' => $L + 258, 'note' => $L + 270];
		$noteW = $R - $cx['note'];
		$page = 1;
		$head = function () use ($pdf, $c, $rep, $start, $end, $fmt, $L, $R, $cx, &$page): float {
			$pdf->text($L, 52, (string)$c->getName(), 15, true);
			$pdf->text($L, 72, "Hours on {$rep}'s jobs - for {$rep}'s sign-off", 11);
			$pdf->text($L, 88, 'Pay period ' . $fmt($start) . ' to ' . $fmt($end), 10);
			$pdf->textRight($R, 52, 'Page ' . $page, 9);
			$y = 112.0;
			$pdf->shade($L - 4, $y - 12, $R - $L + 8, 17);
			foreach ([['date', 'Date'], ['person', 'Person'], ['job', 'Job']] as [$k, $t]) {
				$pdf->text($cx[$k], $y, $t, 9, true);
			}
			$pdf->textRight($cx['hoursR'], $y, 'Hours', 9, true);
			$pdf->text($cx['note'], $y, 'Work done', 9, true);
			return $y + 18;
		};
		$y = $head();
		$need = function (float $h) use (&$y, $pdf, $head, &$page): void {
			if ($y + $h > PdfWriter::H - 150) {
				$pdf->newPage();
				$page++;
				$y = $head();
			}
		};
		$total = 0.0;
		$byJob = [];
		$lastJob = null;
		foreach ($rows as $r) {
			if ($r['job'] !== $lastJob) {
				$need(30);
				if ($lastJob !== null) {
					$y += 4;
				}
				$pdf->text($L, $y, $r['job'] . ($r['customer'] !== '' ? '  ' . $r['customer'] : ''), 10, true);
				$y += 14;
				$lastJob = $r['job'];
			}
			$noteLines = PdfWriter::wrap($r['note'] . ($r['status'] !== 'approved' ? ' (not approved yet)' : ''), 9, $noteW);
			$need(12 * count($noteLines) + 4);
			$pdf->text($cx['date'], $y, $short($r['date']), 9);
			$pdf->text($cx['person'], $y, PdfWriter::wrap($r['person'], 9, 104)[0], 9);
			$pdf->text($cx['job'], $y, $r['job'], 9);
			$pdf->textRight($cx['hoursR'], $y, $hrs($r['hours']), 9);
			foreach ($noteLines as $i => $l) {
				$pdf->text($cx['note'], $y + 12 * $i, $l, 9);
			}
			$y += 12 * count($noteLines) + 3;
			$pdf->line($L, $y - 9, $R, $y - 9, 0.2);
			$total += $r['hours'];
			$byJob[$r['job']] = ($byJob[$r['job']] ?? 0) + $r['hours'];
		}
		$need(40 + 14 * count($byJob));
		$y += 6;
		foreach ($byJob as $job => $h) {
			$pdf->text($cx['job'] - 60, $y, 'Total ' . $job, 9);
			$pdf->textRight($cx['hoursR'], $y, $hrs($h), 9);
			$y += 13;
		}
		$pdf->text($cx['job'] - 60, $y + 2, 'Total hours', 10, true);
		$pdf->textRight($cx['hoursR'], $y + 2, $hrs($total), 10, true);
		// Signature block at the foot of the last page.
		$s = PdfWriter::H - 110;
		$pdf->text($L, $s, 'I have checked the hours above on my jobs.', 10);
		$pdf->line($L, $s + 40, $L + 280, $s + 40, 0.7);
		$pdf->line($L + 320, $s + 40, $R, $s + 40, 0.7);
		$pdf->text($L, $s + 52, $rep . ' - signature', 9);
		$pdf->text($L + 320, $s + 52, 'Date', 9);
		return $pdf->toString();
	}

	/**
	 * At close: write the sheet next to the payroll sheet (only if there are hours on rep jobs).
	 *
	 * @return ?string the sheet's full path, or null when there's nothing to sign
	 */
	public function writeAtClose(Company $c, string $start, string $end, Folder $folder): ?string {
		$rows = $this->rows($c, $start, $end);
		if ($rows === []) {
			return null;
		}
		$code = (string)preg_replace('/[^A-Za-z0-9_-]/', '', (string)$c->getCode()) ?: 'company';
		$name = "{$code} sales rep sign-off {$start} to {$end}.pdf";
		$content = $this->pdf($c, $start, $end, $rows);
		if ($folder->nodeExists($name)) {
			$folder->get($name)->putContent($content);
		} else {
			$folder->newFile($name, $content);
		}
		return $folder->getPath() . '/' . $name;
	}

	/** At reopen: the old sheet is renamed "replaced" and is no longer marked signed (logged). */
	public function atReopen(Period $p, string $today, string $uid): void {
		$old = $p->getSignoffPath();
		if ($old) {
			try {
				$node = $this->root->get($old);
				$replaced = preg_replace('/\.pdf$/', ' (replaced ' . $today . ').pdf', $node->getName());
				$node = $node->move($node->getParent()->getPath() . '/' . $replaced);
				$p->setSignoffPath($node->getPath());
			} catch (NotFoundException|NotPermittedException) {
				// moved or deleted by hand; nothing to rename
			}
		}
		if ($p->getSignoffSignedAt()) {
			$this->log((int)$p->getId(), 'signoff_unsigned_by_reopen', $uid, ['signedAt' => $p->getSignoffSignedAt(), 'signedBy' => $p->getSignoffSignedBy(), 'scan' => $p->getSignoffScanPath()]);
		}
		$p->setSignoffSignedAt(null);
		$p->setSignoffSignedBy(null);
	}

	/**
	 * Mark the period's sheet signed, with the scan if one is added (saved next to the sheet).
	 *
	 * @return array{errors: list<string>, period: ?Period}
	 */
	public function markSigned(?Period $p, string $uid, ?string $token, ?string $fileName): array {
		if ($p === null || $p->getStatus() !== 'closed') {
			return ['errors' => ['Close the pay period first; the sign-off sheet is made then.'], 'period' => null];
		}
		if (!$p->getSignoffPath()) {
			return ['errors' => ['This period has no sign-off sheet (no hours on the sales rep’s jobs).'], 'period' => null];
		}
		if ($token !== null && $token !== '') {
			$data = $this->receipts->takeUpload($uid, $token);
			if ($data === null) {
				return ['errors' => ['The scan didn’t arrive. Try adding it again.'], 'period' => null];
			}
			$ext = strtolower(pathinfo((string)$fileName, PATHINFO_EXTENSION));
			$ext = in_array($ext, ['pdf', 'jpg', 'jpeg', 'png', 'heic', 'webp', 'tif', 'tiff'], true) ? $ext : 'pdf';
			try {
				$sheet = $this->root->get((string)$p->getSignoffPath());
				$dir = $sheet->getParent();
				$base = preg_replace('/\.pdf$/', '', $sheet->getName()) . ' - signed';
				$name = $base . '.' . $ext;
				for ($i = 2; $dir->nodeExists($name); $i++) {
					$name = $base . " ({$i})." . $ext;
				}
				$f = $dir->newFile($name, $data);
				$p->setSignoffScanPath($f->getPath());
			} catch (NotFoundException) {
				return ['errors' => ['The sign-off sheet isn’t where it was saved any more, so the scan can’t go next to it.'], 'period' => null];
			} catch (NotPermittedException) {
				return ['errors' => ['You can’t add files to the folder the sheet is in (it’s in the Files of whoever closed the period).'], 'period' => null];
			}
		}
		$p->setSignoffSignedAt($this->time->getTime());
		$p->setSignoffSignedBy($uid);
		$p = $this->periods->update($p);
		$this->log((int)$p->getId(), 'signoff_signed', $uid, ['scan' => $p->getSignoffScanPath()]);
		return ['errors' => [], 'period' => $p];
	}

	/** @return list<string> errors */
	public function unmark(?Period $p, string $uid): array {
		if ($p === null || !$p->getSignoffSignedAt()) {
			return ['It isn’t marked signed.'];
		}
		$this->log((int)$p->getId(), 'signoff_unsigned', $uid, ['signedAt' => $p->getSignoffSignedAt(), 'signedBy' => $p->getSignoffSignedBy(), 'scan' => $p->getSignoffScanPath()]);
		$p->setSignoffSignedAt(null);
		$p->setSignoffSignedBy(null);
		$this->periods->update($p);
		return [];
	}

	private function log(int $id, string $action, string $uid, array $data): void {
		$a = new Audit();
		$a->setEntity('period');
		$a->setEntityId($id);
		$a->setAction($action);
		$a->setUid($uid);
		$a->setData(json_encode($data) ?: null);
		$a->setCreatedAt($this->time->getTime());
		$this->audit->insert($a);
	}
}
