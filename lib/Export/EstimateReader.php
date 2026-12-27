<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Export;

/**
 * Reads what an estimate (.ods) says has to be bought (0.8.3). Only reads; the file is never written.
 *
 * Found by their headings, whatever the sheets are called:
 * - the cost build-up: Category, Item, Qty / unit, Factor, Unit, Notes (Supplier type optional).
 *   Lines of category Material and Outside… count; labor, equipment and run costs don't.
 * - the hardware list: Item, Qty / unit and a part number, no Category.
 * - a Material tab, when it's filled in: Shape, Size, Grade, Length, Qty (or Qty / unit), Unit, Weight,
 *   Parts, Note, Supplier type. When the build-up carries its total (est_material_tab), both count;
 *   otherwise it takes the place of the build-up's Material lines.
 * Quantities per unit are multiplied by the number of units (est_units, or a cell named Units).
 *
 * Values are those the spreadsheet saved with its formulas. Notes and prices stay in "info", which
 * is for the office and never goes to a supplier.
 */
class EstimateReader {
	private const T = 'urn:oasis:names:tc:opendocument:xmlns:table:1.0';
	private const O = 'urn:oasis:names:tc:opendocument:xmlns:office:1.0';
	/** Bought whole: rounded up. */
	private const WHOLE = ['ea', 'each', 'pc', 'pcs', 'piece', 'pieces', 'sheet', 'sheets', 'bar', 'bars', 'lb', 'lbs', 'ft', 'length', 'lengths', 'plate', 'plates', 'set', 'sets', 'box', 'boxes'];

	/** @return array{units: float, unitsFound: bool, lines: list<array<string, mixed>>, notes: list<string>}|null null when it isn't a readable .ods */
	public static function read(string $bytes): ?array {
		if (!str_starts_with($bytes, "PK\x03\x04")) {
			return null;
		}
		$tmp = tempnam(sys_get_temp_dir(), 'clest');
		file_put_contents($tmp, $bytes);
		$zip = new \ZipArchive();
		$xml = $zip->open($tmp) === true ? $zip->getFromName('content.xml') : false;
		if ($xml !== false) {
			$zip->close();
		}
		unlink($tmp);
		return $xml === false ? null : self::readContent($xml);
	}

	/** @return array{units: float, unitsFound: bool, lines: list<array<string, mixed>>, notes: list<string>}|null */
	public static function readContent(string $xml): ?array {
		$doc = new \DOMDocument();
		if (!@$doc->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT | LIBXML_PARSEHUGE)) {
			return null;
		}
		$sheets = self::sheets($doc);
		[$units, $found] = self::units($doc, $sheets);
		$notes = [];
		$cost = $hard = $mat = [];
		foreach ($sheets as $name => $rows) {
			for ($r = 0; $r < count($rows); $r++) {
				$h = self::headings($rows[$r]);
				$qty = isset($h['qtyunit']) || isset($h['qty']);
				if (isset($h['category'], $h['item']) && $qty) {
					array_push($cost, ...self::costLines($rows, $r, $h, $units));
					break;
				}
				if (isset($h['shape'], $h['size']) && $qty) {
					array_push($mat, ...self::materialLines($rows, $r, $h, $units));
					break;
				}
				if (isset($h['item'], $h['part']) && $qty) {
					array_push($hard, ...self::hardwareLines($rows, $r, $h, $units));
					break;
				}
			}
		}
		// The build-up carries the hardware list as one total; its lines are the ones to buy. Without a
		// link to the list, a line called "Hardware…" is taken for that total.
		$linked = array_filter($cost, fn ($l) => $l['pointer']) !== [];
		if ($hard !== [] && !$linked) {
			$cost = array_filter($cost, fn ($l) => !$l['hardwareTotal']);
		}
		// "Material (see Material tab)": a total carried over from another tab, never a thing to buy.
		$carried = array_filter($cost, fn ($l) => $l['materialTotal']) !== [];
		$cost = array_filter($cost, fn ($l) => !$l['materialTotal'] && !$l['pointer']);
		if ($mat !== [] && !$carried) {
			$cost = array_filter($cost, fn ($l) => $l['cat'] !== 'material');
			$notes[] = 'The Material tab is filled in, so its lines are used in place of the build-up’s Material lines.';
		}
		$lines = array_merge(array_values($mat), array_values($cost), $hard);
		if (!$found && $lines !== []) {
			$notes[] = 'The file doesn’t say how many units (no est_units and no cell labeled Units), so quantities are for one.';
		}
		// The same line twice gets its own key.
		$seen = [];
		foreach ($lines as &$l) {
			unset($l['hardwareTotal'], $l['materialTotal'], $l['pointer']);
			$k = $l['src'] . '|' . self::norm($l['text']);
			$n = $seen[$k] = ($seen[$k] ?? 0) + 1;
			$l['key'] = mb_substr($k, 0, 480) . ($n > 1 ? '|' . $n : '');
		}
		return ['units' => $units, 'unitsFound' => $found, 'lines' => $lines, 'notes' => $notes];
	}

	public static function norm(string $s): string {
		return trim((string)preg_replace('/\s+/u', ' ', mb_strtolower($s)));
	}

	/**
	 * What to say to a supplier for a build-up line: remarks in brackets are taken out ("(blanks;
	 * leftover to spare)", "(sleeves)"), sizes in brackets stay ("(1\", 1½\", 2\")").
	 */
	public static function wording(string $text): string {
		$s = (string)preg_replace_callback('/\s*\(([^()]*)\)/u', function (array $m): string {
			$words = preg_match_all('/\p{L}{2,}/u', $m[1]);
			return $words === 0 && preg_match('/\d/', $m[1]) ? $m[0] : '';
		}, $text);
		$s = trim((string)preg_replace('/\s+([,;.:])/u', '$1', (string)preg_replace('/\s{2,}/u', ' ', $s)), " \t,;:-–");
		return $s !== '' ? $s : trim($text);
	}

	/** @return array{0: ?string, 1: ?string} the quantity to buy, and what it works out to when that was rounded up */
	public static function quantity(float $perUnit, float $units, string $unit): array {
		$total = $perUnit * $units;
		if ($total <= 0) {
			return [null, null];
		}
		$whole = in_array(mb_strtolower($unit), self::WHOLE, true);
		$q = $whole ? ceil(round($total, 3) - 0.001) : round($total, 2);
		$q = max($q, $whole ? 1 : 0.01);
		$exact = self::num(round($total, 2));
		return [self::num($q), self::num($q) !== $exact ? $exact : null];
	}

	public static function num(float $v): string {
		return rtrim(rtrim(number_format($v, 3, '.', ''), '0'), '.');
	}

	/** @return array<string, int> what each column is */
	private static function headings(array $row): array {
		$h = [];
		foreach ($row as $i => $c) {
			$t = self::norm($c['t']);
			if ($t === '' || mb_strlen($t) > 40) {
				continue;
			}
			$is = match (true) {
				$t === 'category' => 'category',
				$t === 'item' || str_starts_with($t, 'item (') => 'item',
				(bool)preg_match('/^(qty|quantity) ?(\/|per) ?unit$/', $t) => 'qtyunit',
				(bool)preg_match('/^(qty|quantity)( total)?$/', $t) || $t === 'total qty' => 'qty',
				$t === 'factor' => 'factor',
				$t === 'unit' => 'unit',
				$t === 'notes' || $t === 'note' => 'note',
				(bool)preg_match('/^(supplier type|buy from|type of supplier)$/', $t) => 'type',
				$t === 'supplier' => 'supplier',
				(bool)preg_match('/^(part ?(#|no\.?|number)|.{2,20} #)$/', $t) => 'part',
				$t === 'shape' => 'shape',
				(bool)preg_match('/^size/', $t) => 'size',
				$t === 'grade' || $t === 'material grade' => 'grade',
				$t === 'length' => 'length',
				(bool)preg_match('/^weight/', $t) => 'weight',
				$t === 'parts' || $t === 'part count' => 'parts',
				default => null,
			};
			if ($is !== null && !isset($h[$is])) {
				$h[$is] = $i;
			}
		}
		return $h;
	}

	private static function costLines(array $rows, int $head, array $h, float $units): array {
		$out = [];
		foreach (array_slice($rows, $head + 1) as $row) {
			$cat = self::norm(self::text($row, $h, 'category'));
			$kind = str_starts_with($cat, 'material') ? 'material' : (str_starts_with($cat, 'outside') ? 'outside' : null);
			$text = self::text($row, $h, 'item');
			$per = self::value($row, $h, 'qtyunit') ?? self::value($row, $h, 'qty');
			if ($kind === null || $text === '' || $per === null || $per <= 0) {
				continue;
			}
			$factor = isset($h['factor']) ? (self::value($row, $h, 'factor') ?? 1.0) : 1.0;
			$unit = self::text($row, $h, 'unit') ?: 'ea';
			$info = array_filter([self::text($row, $h, 'note')]);
			if (self::norm($unit) === 'lot') {
				// A lot is a lot, whatever the number of units; say what it's for.
				$qty = self::num(max(1.0, ceil($per - 0.001)));
				$for = round($factor * $units, 2);
				$say = $for > 1.05 ? ' (for ' . self::num($for) . ' units)' : '';
			} else {
				[$qty, $exact] = self::quantity($per * $factor, $units, $unit);
				$say = '';
				if ($exact !== null) {
					$info[] = "works out to {$exact} {$unit}";
				}
			}
			if ($qty === null) {
				continue;
			}
			$formulas = implode(' ', array_column($row, 'f'));
			$out[] = ['src' => 'cost', 'cat' => $kind, 'text' => $text, 'item' => mb_substr(($kind === 'outside' ? $text : self::wording($text)) . $say, 0, 500), 'qty' => $qty, 'unit' => mb_substr($unit, 0, 16),
				'typeText' => self::text($row, $h, 'type') ?: null, 'info' => implode(' · ', $info) ?: null,
				'hardwareTotal' => $kind === 'material' && (str_contains($formulas, 'est_hardware_total') || (bool)preg_match('/^hardware\b/i', $text)),
				'materialTotal' => $kind === 'material' && str_contains($formulas, 'est_material_tab'),
				'pointer' => $kind === 'material' && str_contains($formulas, 'est_hardware_total')] + self::blank();
		}
		return $out;
	}

	private static function hardwareLines(array $rows, int $head, array $h, float $units): array {
		$out = [];
		$partName = $rows[$head][$h['part']]['t'];
		foreach (array_slice($rows, $head + 1) as $row) {
			$text = self::text($row, $h, 'item');
			$per = self::value($row, $h, 'qtyunit') ?? self::value($row, $h, 'qty');
			if ($text === '' || $per === null || $per <= 0 || preg_match('/^(sub)?total\b/i', $text)) {
				continue;
			}
			$unit = self::text($row, $h, 'unit') ?: 'ea';
			[$qty] = self::quantity($per, $units, $unit);
			$part = self::text($row, $h, 'part');
			$out[] = ['src' => 'hardware', 'cat' => 'hardware', 'text' => $text, 'item' => mb_substr(self::wording($text), 0, 500), 'qty' => $qty, 'unit' => mb_substr($unit, 0, 16),
				'typeText' => self::text($row, $h, 'type') ?: null,
				'info' => implode(' · ', array_filter([self::text($row, $h, 'supplier'), $part !== '' ? $partName . ' ' . $part : '', self::text($row, $h, 'note')])) ?: null,
				'hardwareTotal' => false] + self::blank();
		}
		return $out;
	}

	private static function materialLines(array $rows, int $head, array $h, float $units): array {
		$out = [];
		foreach (array_slice($rows, $head + 1) as $row) {
			$g = fn (string $k, int $max) => mb_substr(self::text($row, $h, $k), 0, $max) ?: null;
			$main = trim(implode(' ', array_filter([$g('shape', 64), $g('size', 128), $g('grade', 64), $g('length', 64)])));
			if ($main === '' || preg_match('/^(sub)?total\b/i', $main)) {
				continue;
			}
			$unit = $g('unit', 16) ?? 'ea';
			$total = self::value($row, $h, 'qty');
			$exact = null;
			if ($total !== null && $total > 0) {
				$qty = self::num($total);
			} else {
				$per = self::value($row, $h, 'qtyunit');
				[$qty, $exact] = $per !== null ? self::quantity($per, $units, $unit) : [null, null];
			}
			if ($qty === null) {
				continue;
			}
			$weight = self::value($row, $h, 'weight');
			$parts = self::value($row, $h, 'parts');
			$out[] = ['src' => 'material', 'cat' => 'material', 'text' => $main, 'item' => null, 'shape' => $g('shape', 64), 'size' => $g('size', 128), 'grade' => $g('grade', 64), 'length' => $g('length', 64),
				'qty' => $qty, 'unit' => $unit, 'weight' => $weight !== null && $weight > 0 ? self::num(round($weight, 2)) : null, 'parts' => $parts !== null && $parts >= 1 ? (int)$parts : null, 'note' => $g('note', 500),
				'typeText' => self::text($row, $h, 'type') ?: null, 'info' => $exact !== null ? "works out to {$exact} {$unit}" : null, 'hardwareTotal' => false] + self::blank();
		}
		return $out;
	}

	private static function blank(): array {
		return ['shape' => null, 'size' => null, 'grade' => null, 'length' => null, 'weight' => null, 'parts' => null, 'note' => null];
	}

	private static function text(array $row, array $h, string $k): string {
		return isset($h[$k]) ? trim((string)preg_replace('/\s+/u', ' ', $row[$h[$k]]['t'] ?? '')) : '';
	}

	private static function value(array $row, array $h, string $k): ?float {
		if (!isset($h[$k], $row[$h[$k]])) {
			return null;
		}
		$c = $row[$h[$k]];
		if ($c['v'] !== null) {
			return $c['v'];
		}
		$t = str_replace([',', ' '], '', $c['t']);
		return is_numeric($t) ? (float)$t : null;
	}

	/** @return array{0: float, 1: bool} */
	private static function units(\DOMDocument $doc, array $sheets): array {
		foreach ($doc->getElementsByTagNameNS(self::T, 'named-range') as $n) {
			if ($n->getAttributeNS(self::T, 'name') === 'est_units'
				&& preg_match('/^\$?(\'(?:[^\']|\'\')+\'|[^.\'$][^.]*)\.\$?([A-Z]{1,2})\$?(\d+)/', $n->getAttributeNS(self::T, 'cell-range-address'), $m)) {
				$sheet = $m[1][0] === "'" ? str_replace("''", "'", substr($m[1], 1, -1)) : $m[1];
				$col = 0;
				foreach (str_split($m[2]) as $ch) {
					$col = $col * 26 + ord($ch) - 64;
				}
				$v = $sheets[$sheet][(int)$m[3] - 1][$col - 1]['v'] ?? null;
				if ($v !== null && $v >= 1) {
					return [$v, true];
				}
			}
		}
		foreach ($sheets as $rows) {
			foreach (array_slice($rows, 0, 60) as $row) {
				foreach ($row as $i => $c) {
					if (preg_match('/^(number of )?units( to build)?:?$/', self::norm($c['t']))) {
						foreach (array_slice($row, $i + 1, 3) as $x) {
							if ($x['v'] !== null && $x['v'] >= 1) {
								return [$x['v'], true];
							}
						}
					}
				}
			}
		}
		return [1.0, false];
	}

	/** @return array<string, list<list<array{t: string, v: ?float, f: string}>>> each sheet's rows, trailing empties left off */
	private static function sheets(\DOMDocument $doc): array {
		$out = [];
		foreach ($doc->getElementsByTagNameNS(self::T, 'table') as $table) {
			$rows = [];
			$gap = 0;
			foreach ($table->getElementsByTagNameNS(self::T, 'table-row') as $tr) {
				$row = [];
				$hold = 0;
				foreach ($tr->childNodes as $tc) {
					if (!$tc instanceof \DOMElement || !in_array($tc->localName, ['table-cell', 'covered-table-cell'], true)) {
						continue;
					}
					$n = max(1, (int)($tc->getAttributeNS(self::T, 'number-columns-repeated') ?: 1));
					$parts = [];
					foreach ($tc->childNodes as $p) {
						if ($p instanceof \DOMElement && $p->localName === 'p') {
							$parts[] = $p->textContent;
						}
					}
					$t = trim(implode(' ', $parts));
					$type = $tc->getAttributeNS(self::O, 'value-type');
					$num = $tc->getAttributeNS(self::O, 'value');
					$v = in_array($type, ['float', 'currency', 'percentage'], true) && is_numeric($num) ? (float)$num : null;
					if ($t === '' && $v === null) {
						$hold += $n;
						continue;
					}
					while ($hold-- > 0 && count($row) < 80) {
						$row[] = ['t' => '', 'v' => null, 'f' => ''];
					}
					$hold = 0;
					for ($i = 0; $i < min($n, 80) && count($row) < 80; $i++) {
						$row[] = ['t' => $t, 'v' => $v, 'f' => $tc->getAttributeNS(self::T, 'formula')];
					}
				}
				$rep = max(1, (int)($tr->getAttributeNS(self::T, 'number-rows-repeated') ?: 1));
				if ($row === []) {
					$gap += $rep;
					continue;
				}
				for (; $gap > 0 && count($rows) < 3000; $gap--) {
					$rows[] = [];
				}
				$gap = 0;
				for ($i = 0; $i < min($rep, 200) && count($rows) < 3000; $i++) {
					$rows[] = $row;
				}
			}
			$out[$table->getAttributeNS(self::T, 'name')] = $rows;
		}
		return $out;
	}
}
