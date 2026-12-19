<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Service;

use OCA\CrewLedger\AppInfo\Application;
use OCA\CrewLedger\Export\OdsWriter;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IAppConfig;

/**
 * Reports as .ods files (0.5.0), saved where 08 says: anything with wages or labor cost in the
 * payroll reports folder, everything else in the reports folder. Both
 * folders are settings kept on the server (Reports tab), not in the code. When a folder isn't set,
 * can't be found or can't be written to by the person, the file goes to their own Files ›
 * CrewLedger/Reports and the screen says so.
 */
class ReportSheets {
	public const FOLDERS = ['reports' => 'reports_folder', 'payroll' => 'payroll_folder'];
	private const FALLBACK = 'CrewLedger/Reports';

	public function __construct(
		private IRootFolder $root,
		private IAppConfig $config,
	) {
	}

	/** @return array{reports: string, payroll: string} */
	public function folders(): array {
		return [
			'reports' => $this->config->getValueString(Application::APP_ID, self::FOLDERS['reports'], ''),
			'payroll' => $this->config->getValueString(Application::APP_ID, self::FOLDERS['payroll'], ''),
		];
	}

	public function setCombinedName(string $name): void {
		$this->config->setValueString(Application::APP_ID, 'combined_name', mb_substr(trim($name), 0, 64));
	}

	public function setFolder(string $which, string $path): void {
		$path = trim(str_replace('\\', '/', $path), " /\t");
		$this->config->setValueString(Application::APP_ID, self::FOLDERS[$which], mb_substr($path, 0, 255));
	}

	/**
	 * The payroll reports folder as this person sees it, for payroll sheets at pay-period close (0.7.2).
	 *
	 * @return array{folder: ?Folder, note: ?string}
	 */
	public function payrollFolder(string $uid): array {
		$want = $this->folders()['payroll'];
		if ($want === '') {
			return ['folder' => null, 'note' => 'the payroll reports folder isn’t set yet (Reports tab › Where reports are saved)'];
		}
		try {
			$uf = $this->root->getUserFolder($uid);
			$n = $uf->nodeExists($want) ? $uf->get($want) : null;
			if ($n instanceof Folder && $n->isCreatable()) {
				return ['folder' => $n, 'note' => null];
			}
			return ['folder' => null, 'note' => $n === null ? "“{$want}” isn’t in your Files (is it shared with you?)" : "you can’t add files to “{$want}”"];
		} catch (\Throwable) {
			return ['folder' => null, 'note' => "“{$want}” couldn’t be opened"];
		}
	}

	/** A safe file-name part: letters, digits, space, - . _ */
	public static function namePart(string $s): string {
		return trim((string)preg_replace('/[^\p{L}\p{N} ._-]+/u', '', $s)) ?: 'report';
	}

	/**
	 * Save a report as the person. @return array{path: string, fallback: bool, note: ?string}
	 *
	 * @throws \RuntimeException
	 */
	public function save(string $uid, string $which, string $name, string $content): array {
		$uf = $this->root->getUserFolder($uid);
		$want = $this->folders()[$which] ?? '';
		$folder = null;
		$note = null;
		if ($want !== '') {
			try {
				$n = $uf->nodeExists($want) ? $uf->get($want) : null;
				if ($n instanceof Folder && $n->isCreatable()) {
					$folder = $n;
				} else {
					$note = $n === null ? "“{$want}” isn’t in your Files (is it shared with you?)" : "you can’t add files to “{$want}”";
				}
			} catch (\Throwable $e) {
				$note = "“{$want}” couldn’t be opened";
			}
		} else {
			$note = ($which === 'payroll' ? 'the payroll reports folder' : 'the reports folder') . ' isn’t set yet (Reports tab › Where reports are saved)';
		}
		$fallback = $folder === null;
		if ($folder === null) {
			$folder = $uf;
			foreach (explode('/', self::FALLBACK) as $part) {
				$node = $folder->nodeExists($part) ? $folder->get($part) : $folder->newFolder($part);
				if (!$node instanceof Folder || $node->isShared() || $node->getOwner()?->getUID() !== $uid) {
					throw new \RuntimeException("Your “{$part}” folder is shared from someone else or isn’t a folder. Rename it in Files, then try again.");
				}
				$folder = $node;
			}
		}
		// Never overwrite: a name in use gets (2), (3)…
		$base = preg_replace('/\.ods$/', '', $name);
		$final = $base . '.ods';
		for ($i = 2; $folder->nodeExists($final); $i++) {
			$final = "$base ($i).ods";
		}
		$folder->newFile($final, $content);
		$path = $uf->getRelativePath($folder->getPath() . '/' . $final) ?? $final;
		return ['path' => ltrim($path, '/'), 'fallback' => $fallback, 'note' => $fallback ? "Saved in your own Files › " . self::FALLBACK . ": $note." : null];
	}

	// ---- sheets ------------------------------------------------------------------------------

	private static function b(mixed $v): array {
		return ['v' => $v, 'b' => true];
	}

	private static function pct(?float $v): ?string {
		return $v === null ? null : number_format($v * 100, 1) . '%';
	}

	/** @param list<string> $notes */
	private static function head(string $title, string $range, array $notes): array {
		$rows = [[self::b($title)], [$range]];
		foreach ($notes as $n) {
			$rows[] = [$n];
		}
		$rows[] = [];
		return $rows;
	}

	public function profitSheet(array $r, string $title, string $range): OdsWriter {
		$w = new OdsWriter();
		$labor = $r['withLabor'];
		$cols = ['Co.', 'Job', 'Customer / description', 'Closed', 'Sold', 'Hour budget', 'Hours', 'Not approved', 'Hours over budget', 'Materials and outside', 'Committed (open POs)'];
		if ($labor) {
			$cols = array_merge($cols, ['Labor', 'Overtime premium', 'Cost', 'Contribution', 'Margin', 'Target margin', 'Margin vs target', 'Contribution / h', 'After committed POs']);
		}
		$qbo = !empty($r['qbo']);
		if ($qbo) {
			$cols = array_merge($cols, ['Invoiced (QuickBooks)', 'Paid (QuickBooks)', 'Open balance (QuickBooks)', 'Job costs in QuickBooks']);
		}
		$rows = self::head($title, $range, $r['notes']);
		$rows[] = array_map([self::class, 'b'], $cols);
		foreach ($r['rows'] as $x) {
			$row = [$x['company'], $x['number'], trim($x['customer'] . ' · ' . $x['description'], ' ·'), ($x['closed'] ?? '') . ($x['closedGuess'] ? ' (last activity)' : ''),
				$x['sold'], $x['budgetHours'], $x['hours'], $x['pendingHours'] ?: null, $x['hoursOver'], $x['materials'], $x['committed'] ?: null];
			if ($labor) {
				$row = array_merge($row, [$x['labor'], $x['otCost'] ?: null, $x['cost'], $x['contribution'], self::pct($x['margin']), self::pct($x['targetMargin']), self::pct($x['marginVsTarget']), $x['perHour'], $x['contributionAfterCommitted']]);
			}
			if ($qbo) {
				$row = array_merge($row, [$x['qboInvoiced'], $x['qboPaid'], $x['qboBalance'], $x['qboCosts']]);
			}
			$rows[] = $row;
		}
		$rows[] = [];
		foreach ($r['totals'] as $t) {
			$row = [self::b($t['label']), self::b($t['jobs'] . ' jobs'), null, null, $t['sold'], $t['budgetHours'], $t['hours'], $t['pendingHours'] ?: null, null, $t['materials'], $t['committed'] ?: null];
			if ($labor) {
				$row = array_merge($row, [$t['labor'], $t['otCost'] ?: null, $t['cost'], $t['contribution'], self::pct($t['margin']), null, null, $t['perHour'], null]);
			}
			if ($qbo) {
				$row = array_merge($row, [$t['qboInvoiced'] ?? null, $t['qboPaid'] ?? null, $t['qboBalance'] ?? null, $t['qboCosts'] ?? null]);
			}
			$rows[] = $row;
		}
		$w->addSheet('Job profit', $rows, ['1.5cm', '2.5cm', '8cm', '3.5cm']);
		if ($labor && $r['overtime'] !== []) {
			$w->addSheet('Overtime weeks', $this->otSheetRows($r['overtime']), ['5cm', '2.5cm']);
		}
		return $w;
	}

	private function otSheetRows(array $weeks): array {
		$rows = [array_map([self::class, 'b'], ['Person', 'Week of', 'Hours worked', 'Overtime hours', 'Premium', 'Charged to', 'Jobs that week (hours)'])];
		foreach ($weeks as $w) {
			$to = 'spread over the week' . ($w['set'] ? '' : ' (not picked yet)');
			foreach ($w['jobs'] as $j) {
				if ($w['choice'] === $j['jobId']) {
					$to = $j['number'];
				}
			}
			$rows[] = [$w['person'], $w['week'], $w['total'], $w['otHours'], $w['premium'], $to, implode('; ', array_map(fn ($j) => $j['number'] . ' ' . $j['hours'], $w['jobs']))];
		}
		return $rows;
	}

	public function laborSheet(array $r, string $title, string $range): OdsWriter {
		$w = new OdsWriter();
		$rows = self::head($title, $range, $r['notes']);
		$rows[] = array_map([self::class, 'b'], ['Co.', 'Job or code', 'Person', 'Hours', 'Not approved', 'Job cost / h', 'Labor', 'Overtime hours', 'Overtime premium', 'Total']);
		$job = null;
		$sub = ['hours' => 0.0, 'labor' => 0.0, 'ot' => 0.0, 'total' => 0.0];
		$flush = function () use (&$rows, &$sub, &$job): void {
			if ($job !== null) {
				$rows[] = [null, self::b($job . ' total'), null, $sub['hours'], null, null, $sub['labor'], null, $sub['ot'] ?: null, self::b(round($sub['total'], 2))];
			}
			$sub = ['hours' => 0.0, 'labor' => 0.0, 'ot' => 0.0, 'total' => 0.0];
		};
		foreach ($r['rows'] as $x) {
			if ($job !== $x['number']) {
				$flush();
				$job = $x['number'];
			}
			$rows[] = [$x['company'], $x['label'], $x['person'], $x['hours'], $x['pendingHours'] ?: null, $x['costPerHour'], $x['labor'], $x['otHours'] ?: null, $x['otCost'] ?: null, $x['total']];
			$sub['hours'] += $x['hours'];
			$sub['labor'] += $x['labor'];
			$sub['ot'] += $x['otCost'];
			$sub['total'] += $x['total'];
		}
		$flush();
		$w->addSheet('Labor by job', $rows, ['1.5cm', '7cm', '5cm']);
		// By person
		$byP = [];
		foreach ($r['rows'] as $x) {
			$byP[$x['person']] ??= ['hours' => 0.0, 'labor' => 0.0, 'ot' => 0.0];
			$byP[$x['person']]['hours'] += $x['hours'];
			$byP[$x['person']]['labor'] += $x['labor'];
			$byP[$x['person']]['ot'] += $x['otCost'];
		}
		ksort($byP);
		$pr = [array_map([self::class, 'b'], ['Person', 'Hours', 'Labor', 'Overtime premium', 'Total'])];
		foreach ($byP as $n => $v) {
			$pr[] = [$n, round($v['hours'], 2), round($v['labor'], 2), round($v['ot'], 2) ?: null, round($v['labor'] + $v['ot'], 2)];
		}
		$w->addSheet('By person', $pr, ['5cm']);
		if ($r['overtime'] !== []) {
			$w->addSheet('Overtime weeks', $this->otSheetRows($r['overtime']), ['5cm', '2.5cm']);
		}
		return $w;
	}

	public function utilizationSheet(array $r, string $title, string $range): OdsWriter {
		$w = new OdsWriter();
		$rows = self::head($title, $range, $r['notes']);
		$rows[] = array_map([self::class, 'b'], ['Co.', 'Person', 'Jobs', 'Standing jobs', 'Quoting', 'Other overhead', 'Worked', 'Utilization', 'PTO', 'Holiday', 'Unpaid', 'Not approved']);
		$line = fn ($x, bool $bold) => [$x['company'], $bold ? self::b($x['person']) : $x['person'], $x['job'], $x['standing'], $x['quoting'], $x['overhead'], $x['worked'], self::pct($x['utilization']), $x['pto'] ?: null, $x['holiday'] ?: null, $x['unpaid'] ?: null, $x['pending'] ?: null];
		foreach ($r['rows'] as $x) {
			$rows[] = $line($x, false);
		}
		$rows[] = [];
		foreach ($r['totals'] as $x) {
			$rows[] = $line($x, true);
		}
		$w->addSheet('Utilization', $rows, ['1.5cm', '5cm']);
		$cr = [array_merge([self::b('Person')], array_map([self::class, 'b'], $r['codes']))];
		foreach (array_merge($r['rows'], $r['totals']) as $x) {
			$cr[] = array_merge([$x['person']], array_map(fn ($c) => $x['codes'][$c] ?? null, $r['codes']));
		}
		$w->addSheet('Overhead by code', $cr, ['5cm']);
		return $w;
	}

	public function compSheet(array $r, string $title, string $range): OdsWriter {
		$w = new OdsWriter();
		$where = ['shop' => 'Shop', 'site' => 'Site', 'pto' => 'PTO / holiday'];
		$rows = self::head($title, $range, $r['notes']);
		$rows[] = array_map([self::class, 'b'], ['Co.', 'State', 'Class', 'Description', 'Shop / site', 'Hours', 'Wages', 'Rate per $100', 'Estimated premium']);
		foreach ($r['rows'] as $x) {
			$rows[] = [$x['company'], $x['state'], $x['class'] ?? '(no class)', $x['description'], $where[$x['where']] ?? $x['where'], $x['hours'], $x['wages'], $x['rate'], $x['premium']];
		}
		$rows[] = [];
		$rows[] = [self::b('By class')];
		foreach ($r['byClass'] as $x) {
			$rows[] = [$x['company'], null, $x['class'] ?? '(no class)', $x['description'], null, $x['hours'], $x['wages'], null, $x['unrated'] ? null : $x['premium']];
		}
		if ($r['otPremium'] !== []) {
			$rows[] = [];
			$rows[] = [self::b('Overtime premium (not in wages above)')];
			foreach ($r['otPremium'] as $x) {
				$rows[] = [null, null, null, $x['person'], null, null, $x['premium']];
			}
		}
		$w->addSheet('Workers comp', $rows, ['1.5cm', '1.5cm', '2cm', '6cm', '3cm']);
		$d = [array_map([self::class, 'b'], ['Person', 'Co.', 'State', 'Class', 'Shop / site', 'Hours', 'Wages'])];
		foreach ($r['detail'] as $x) {
			$d[] = [$x['person'], $x['company'], $x['state'], $x['class'] ?? '(no class)', $where[$x['where']] ?? $x['where'], $x['hours'], $x['wages']];
		}
		$w->addSheet('By person', $d, ['5cm']);
		return $w;
	}

	public function purchasingSheet(array $r, string $title, string $range): OdsWriter {
		$w = new OdsWriter();
		$rows = self::head($title, 'Open POs today; spend ' . $range, $r['notes']);
		$rows[] = [self::b('Open POs')];
		$rows[] = array_map([self::class, 'b'], ['Co.', 'PO', 'Job', 'Supplier', 'PO date', 'Needed by', 'Total', 'Invoiced', 'Not invoiced yet', 'Received']);
		foreach ($r['open'] as $x) {
			$rows[] = [$x['company'], $x['number'], $x['job'], $x['supplier'], $x['poDate'], $x['needBy'], $x['total'], $x['invoiced'], $x['balance'], self::pct($x['received'])];
		}
		$rows[] = [null, self::b('Total not invoiced'), null, null, null, null, null, null, self::b($r['openTotal'])];
		$w->addSheet('Open POs', $rows, ['1.5cm', '2.5cm', '7cm', '5cm']);
		$s = [array_merge(array_map([self::class, 'b'], ['Supplier', 'On supplier list', 'Receipts', 'On POs']), array_map([self::class, 'b'], $r['codes']), [self::b('Total'), self::b('From another of the companies')])];
		foreach ($r['spend'] as $x) {
			$s[] = array_merge([$x['supplier'], $x['onList'] ? 'yes' : 'typed name', $x['count'], $x['onPos'] ?: null], array_map(fn ($c) => $x['byCompany'][$c] ?? null, $r['codes']), [$x['total'], $x['intercompany'] ? 'yes (left out of the combined total)' : null]);
		}
		$s[] = array_merge([self::b('Total')], array_fill(0, 3 + count($r['codes']), null), [self::b($r['spendTotal'])]);
		$w->addSheet('Spend by supplier', $s, ['6cm', '3cm']);
		return $w;
	}

	// ---- 0.6.0 ---------------------------------------------------------------------------------

	private const SOURCE = ['job' => 'job’s sold value', 'typed' => 'typed', 'estimate' => 'estimate', 'none' => ''];

	/** @param list<array<string, mixed>> $groups */
	private static function winRows(array $groups, string $by): array {
		$rows = [array_map([self::class, 'b'], [$by, 'Quotes', 'Won', 'Lost', 'Open', 'Win rate', 'Won $', 'Lost $', 'Open $', 'Win rate by $', 'No value'])];
		foreach ($groups as $g) {
			$rows[] = [$g['label'], $g['quotes'], $g['won'], $g['lost'], $g['open'], self::pct($g['winRate']), $g['wonValue'], $g['lostValue'], $g['openValue'], self::pct($g['winRateValue']), $g['noValue'] ?: null];
		}
		return $rows;
	}

	public function winRateSheet(array $r, string $title, string $range): OdsWriter {
		$w = new OdsWriter();
		$rows = self::head($title, $range, $r['notes']);
		$t = $r['total'];
		$rows[] = [self::b('All quotes'), $t['quotes'] . ' quotes', 'won ' . $t['won'], 'lost ' . $t['lost'], 'open ' . $t['open'], 'win rate ' . (self::pct($t['winRate']) ?? '—'), 'by $ ' . (self::pct($t['winRateValue']) ?? '—')];
		$rows[] = [];
		foreach (['company' => 'Company', 'estimator' => 'Quoted by', 'workType' => 'Type of work', 'month' => 'Month'] as $k => $label) {
			$rows = array_merge($rows, self::winRows($r['by'][$k], $label), [[]]);
		}
		$w->addSheet('Win rate', $rows, ['5cm']);
		$w->addSheet('By customer', self::winRows($r['by']['customer'], 'Customer'), ['7cm']);
		$q = [array_map([self::class, 'b'], ['Co.', 'Quote', 'Date', 'Customer', 'Description', 'Type of work', 'Quoted by', 'Status', 'Job', 'Value', 'Value from'])];
		foreach ($r['rows'] as $x) {
			$q[] = [$x['company'], $x['number'], $x['date'], $x['customer'], $x['description'], $x['workType'], $x['estimator'], $x['status'], $x['job'], $x['value'], self::SOURCE[$x['source']] ?? ''];
		}
		$w->addSheet('Quotes', $q, ['1.5cm', '3cm', '2.5cm', '6cm', '7cm']);
		return $w;
	}

	public function pipelineSheet(array $r, string $title, string $range): OdsWriter {
		$w = new OdsWriter();
		$rows = self::head($title, $range, $r['notes']);
		$rows[] = array_map([self::class, 'b'], ['Age', 'Quotes', 'Value', 'No value']);
		foreach ($r['ages'] as $a) {
			$rows[] = [$a['label'], $a['quotes'], $a['value'], $a['noValue'] ?: null];
		}
		$t = $r['total'];
		$rows[] = [self::b($t['label']), $t['quotes'], $t['value'], $t['noValue'] ?: null];
		$rows[] = ['Follow-up due', $t['followupDue']];
		$rows[] = [];
		$rows[] = array_map([self::class, 'b'], ['Co.', 'Quote', 'Date', 'Age (days)', 'Customer', 'Description', 'Quoted by', 'Due', 'Follow up', 'Value', 'Value from', 'Flags']);
		foreach ($r['rows'] as $x) {
			$flags = trim(($x['followupDue'] ? 'follow-up due ' : '') . ($x['pastDue'] ? 'past due' : ''));
			$rows[] = [$x['company'], $x['number'], $x['date'], $x['age'], $x['customer'], $x['description'], $x['estimator'], $x['due'], $x['followup'], $x['value'], self::SOURCE[$x['source']] ?? '', $flags ?: null];
		}
		$w->addSheet('Pipeline', $rows, ['3cm', '3cm', '2.5cm', '2cm', '6cm', '7cm']);
		return $w;
	}

	public function overtimeSheet(array $r, string $title, string $range): OdsWriter {
		$w = new OdsWriter();
		$cost = $r['withCost'];
		$rows = self::head($title, $range, $r['notes']);
		$rows[] = array_map([self::class, 'b'], array_merge(['Co.', 'Person', 'Week of', 'Hours worked', 'Overtime hours', 'Charged to', 'Jobs that week (hours)', 'Not approved yet'], $cost ? ['Premium'] : []));
		foreach ($r['rows'] as $x) {
			$to = $x['chargedTo'] ?? ('spread over the week' . ($x['set'] ? '' : ' (not picked yet)'));
			$rows[] = array_merge([$x['company'], $x['person'], $x['week'], $x['total'], $x['otHours'], $to, implode('; ', array_map(fn ($j) => $j['number'] . ' ' . $j['hours'], $x['jobs'])), $x['pending'] ?: null], $cost ? [$x['premium']] : []);
		}
		$rows[] = array_merge([self::b('Total'), null, null, null, $r['totals']['otHours'], null, null, null], $cost ? [$r['totals']['premium']] : []);
		$w->addSheet('By person and week', $rows, ['1.5cm', '5cm', '2.5cm']);
		$j = [array_map([self::class, 'b'], array_merge(['Co.', 'Job', 'Overtime hours', 'People'], $cost ? ['Premium'] : []))];
		foreach ($r['byJob'] as $x) {
			$j[] = array_merge([$x['company'], $x['job'], $x['otHours'], $x['people']], $cost ? [$x['premium']] : []);
		}
		$w->addSheet('By job', $j, ['1.5cm', '8cm']);
		return $w;
	}

	public function localitySheet(array $r, string $title, string $range): OdsWriter {
		$w = new OdsWriter();
		$wages = $r['withWages'];
		$rows = self::head($title, $range, $r['notes']);
		$rows[] = array_map([self::class, 'b'], array_merge(['Paid by', 'Person', 'State', 'County or city', 'Hours'], $wages ? ['Wages'] : []));
		foreach ($r['rows'] as $x) {
			$rows[] = array_merge([$x['company'], $x['person'], $x['state'], $x['locality'], $x['hours']], $wages ? [$x['noRate'] ? 'no pay rate' : $x['wages']] : []);
		}
		$w->addSheet('By person', $rows, ['2cm', '5cm', '1.5cm', '6cm']);
		$p = [array_map([self::class, 'b'], array_merge(['State', 'County or city', 'People', 'Hours'], $wages ? ['Wages'] : []))];
		foreach ($r['places'] as $x) {
			$p[] = array_merge([$x['state'], $x['locality'], $x['people'], $x['hours']], $wages ? [$x['wages']] : []);
		}
		$w->addSheet('By place', $p, ['1.5cm', '6cm']);
		if ($r['timeOff'] !== []) {
			$o = [array_map([self::class, 'b'], array_merge(['Paid by', 'Person', 'PTO, holiday and unpaid hours'], $wages ? ['Pay'] : []))];
			foreach ($r['timeOff'] as $x) {
				$o[] = array_merge([$x['company'], $x['person'], $x['hours']], $wages ? [$x['wages']] : []);
			}
			$w->addSheet('Time off', $o, ['2cm', '5cm']);
		}
		return $w;
	}

	public function crossSheet(array $r, string $title, string $range): OdsWriter {
		$w = new OdsWriter();
		$cost = $r['withCost'];
		$rows = self::head($title, $range, $r['notes']);
		$rows[] = array_map([self::class, 'b'], array_merge(['Month', 'Paid by', 'For (owes it)', 'Hours'], $cost ? ['Labor', 'Overtime premium'] : [], ['Materials'], $cost ? ['Total'] : []));
		foreach ($r['bill'] as $b) {
			$rows[] = array_merge([$b['month'], $b['paidBy'], $b['for'], $b['hours']], $cost ? [$b['labor'], $b['ot'] ?: null] : [], [$b['materials'] ?: null], $cost ? [$b['total']] : []);
		}
		$w->addSheet('Intercompany bill', $rows, ['2.5cm', '2cm', '2.5cm']);
		$l = [array_map([self::class, 'b'], array_merge(['Month', 'Paid by', 'For', 'Person', 'Job', 'Hours', 'Not approved yet'], $cost ? ['Labor at cost', 'Overtime premium'] : []))];
		foreach ($r['labor'] as $x) {
			$l[] = array_merge([$x['month'], $x['paidBy'], $x['for'], $x['person'], $x['job'], $x['hours'], $x['pending'] ?: null], $cost ? [$x['noRate'] ? 'no pay rate' : $x['cost'], $x['ot'] ?: null] : []);
		}
		$w->addSheet('Hours', $l, ['2.5cm', '2cm', '2cm', '5cm', '8cm']);
		$m = [array_map([self::class, 'b'], ['Month', 'Paid by', 'For', 'Job', 'Vendor', 'Date', 'Invoice', 'Amount'])];
		foreach ($r['materials'] as $x) {
			$m[] = [$x['month'], $x['paidBy'], $x['for'], $x['job'], $x['vendor'], $x['date'], $x['invoice'], $x['amount']];
		}
		$w->addSheet('Materials', $m, ['2.5cm', '2cm', '2cm', '8cm', '5cm']);
		$e = [array_map([self::class, 'b'], ['Date', 'Crew of', 'For', 'Foreman', 'Job', 'Equipment'])];
		foreach ($r['equipment'] as $x) {
			$e[] = [$x['date'], $x['crewOf'], $x['for'], $x['foreman'], $x['job'], $x['equipment']];
		}
		$w->addSheet('Equipment', $e, ['2.5cm', '2cm', '2cm', '5cm', '8cm', '8cm']);
		return $w;
	}

	public function ptoSheet(array $r, string $title, string $range): OdsWriter {
		$w = new OdsWriter();
		$rows = self::head($title, $range, $r['notes']);
		$rows[] = array_map([self::class, 'b'], ['Co.', 'Name', 'Hours for the year', 'Carried over', 'Adjusted', 'Given', 'Used', 'Used, approved', 'Left', 'Unpaid off', 'Time off asked for']);
		foreach ($r['rows'] as $x) {
			$rows[] = [$x['company'], $x['displayName'], $x['allowance'], $x['carryover'] ?: null, $x['adjust'] ?: null, $x['given'], $x['used'], $x['usedApproved'], $x['left'], $x['unpaid'] ?: null, implode('; ', $x['ahead']) ?: null];
		}
		$w->addSheet('PTO ' . $r['year'], $rows, ['1.5cm', '5cm']);
		return $w;
	}

	/** Company month (0.7.0). @param array<string, mixed> $r */
	public function monthSheet(array $r, string $title, string $range): OdsWriter {
		$w = new OdsWriter();
		$rows = self::head($title, $range, $r['notes']);
		$rows[] = array_map([self::class, 'b'], ['Month', 'Income', 'Cost of goods sold', 'Gross profit', 'Overhead', 'Net', 'Job hours', 'Paid hours', 'Utilization', 'Gross profit / job hour', 'Break-even / job hour']);
		$line = fn (array $x, bool $bold) => [$bold ? self::b((string)$x['month']) : $x['month'], $x['income'], $x['cogs'], $x['gross'], $x['overhead'], $x['net'], $x['jobHours'], $x['paid'],
			self::pct($x['utilization']), $x['grossPerHour'], $x['breakEven']];
		foreach ($r['rows'] as $x) {
			$rows[] = $line($x, false);
		}
		if ($r['totals'] !== null) {
			$rows[] = [];
			$rows[] = $line($r['totals'], true);
		}
		$w->addSheet('Company month', $rows, ['2.5cm']);
		return $w;
	}

	/** Sales rep commission (0.7.0). @param array<string, mixed> $r */
	public function commissionSheet(array $r, string $title, string $range): OdsWriter {
		$w = new OdsWriter();
		$rows = self::head($title . ' · ' . $r['rep'] . ($r['pct'] !== null ? ' · ' . $r['pct'] . '%' : ''), $range, $r['notes']);
		$rows[] = array_map([self::class, 'b'], ['Job', 'Customer / description', 'Status', 'Sold', 'Invoiced', 'Paid in range', 'Open balance', 'Commission']);
		foreach ($r['rows'] as $x) {
			$rows[] = [$x['number'], trim($x['customer'] . ' · ' . $x['description'], ' ·'), $x['status'], $x['sold'], $x['invoiced'], $x['paid'], $x['balance'], $x['commission']];
		}
		if ($r['totals'] !== null) {
			$rows[] = [];
			$rows[] = [self::b('Total'), self::b($r['totals']['jobs'] . ' jobs'), null, null, $r['totals']['invoiced'], $r['totals']['paid'], null, $r['totals']['commission']];
		}
		$w->addSheet('Commission', $rows, ['2.5cm', '8cm']);
		return $w;
	}
}
