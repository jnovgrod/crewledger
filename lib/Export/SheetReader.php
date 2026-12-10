<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Export;

/**
 * Reads the first sheet of a spreadsheet into rows of text (0.4.7, loading the supplier list):
 * .csv (comma, semicolon or tab), .ods and .xlsx.
 */
class SheetReader {
	/** @return ?list<list<string>> null if the file can't be read */
	public static function rows(string $data): ?array {
		if (str_starts_with($data, "PK\x03\x04")) {
			$tmp = tempnam(sys_get_temp_dir(), 'clsheet');
			file_put_contents($tmp, $data);
			$zip = new \ZipArchive();
			if ($zip->open($tmp) !== true) {
				unlink($tmp);
				return null;
			}
			try {
				if ($zip->locateName('content.xml') !== false) {
					return self::ods((string)$zip->getFromName('content.xml'));
				}
				if ($zip->locateName('xl/workbook.xml') !== false) {
					return self::xlsx($zip);
				}
				return null;
			} finally {
				$zip->close();
				unlink($tmp);
			}
		}
		if (str_contains(substr($data, 0, 2048), "\0")) {
			return null;
		}
		return self::csv($data);
	}

	/** @return list<list<string>> */
	public static function csv(string $data): array {
		$data = preg_replace('/^\xEF\xBB\xBF/', '', $data) ?? $data;
		if (!mb_check_encoding($data, 'UTF-8')) {
			$data = mb_convert_encoding($data, 'UTF-8', 'Windows-1252');
		}
		$first = strtok($data, "\n") ?: '';
		$sep = ',';
		foreach (["\t", ';'] as $s) {
			if (substr_count($first, $s) > substr_count($first, $sep)) {
				$sep = $s;
			}
		}
		$rows = [];
		$h = fopen('php://memory', 'r+');
		fwrite($h, $data);
		rewind($h);
		while (($r = fgetcsv($h, 0, $sep, '"', '')) !== false) {
			$rows[] = array_map(fn ($v) => trim((string)$v), $r);
		}
		fclose($h);
		return self::trim($rows);
	}

	/** @return ?list<list<string>> */
	private static function ods(string $xml): ?array {
		$doc = new \DOMDocument();
		if (!@$doc->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT)) {
			return null;
		}
		$T = 'urn:oasis:names:tc:opendocument:xmlns:table:1.0';
		$tables = $doc->getElementsByTagNameNS($T, 'table');
		if ($tables->length === 0) {
			return [];
		}
		$rows = [];
		foreach ($tables->item(0)->getElementsByTagNameNS($T, 'table-row') as $tr) {
			$rep = min(1000, max(1, (int)($tr->getAttributeNS($T, 'number-rows-repeated') ?: 1)));
			$row = [];
			foreach ($tr->childNodes as $tc) {
				if (!$tc instanceof \DOMElement || !in_array($tc->localName, ['table-cell', 'covered-table-cell'], true)) {
					continue;
				}
				$n = min(200, max(1, (int)($tc->getAttributeNS($T, 'number-columns-repeated') ?: 1)));
				$parts = [];
				foreach ($tc->childNodes as $p) {
					if ($p instanceof \DOMElement && $p->localName === 'p') {
						$parts[] = $p->textContent;
					}
				}
				$v = trim(implode("\n", $parts));
				for ($i = 0; $i < $n; $i++) {
					$row[] = $v;
				}
			}
			for ($i = 0; $i < $rep && count($rows) < 20000; $i++) {
				$rows[] = $row;
			}
			if (count($rows) >= 20000) {
				break;
			}
		}
		return self::trim($rows);
	}

	/** @return ?list<list<string>> */
	private static function xlsx(\ZipArchive $zip): ?array {
		$strings = [];
		$ss = $zip->getFromName('xl/sharedStrings.xml');
		if ($ss !== false) {
			$d = new \DOMDocument();
			if (@$d->loadXML($ss, LIBXML_NONET)) {
				foreach ($d->getElementsByTagName('si') as $si) {
					$t = '';
					foreach ($si->getElementsByTagName('t') as $x) {
						$t .= $x->textContent;
					}
					$strings[] = $t;
				}
			}
		}
		$name = 'xl/worksheets/sheet1.xml';
		$wb = new \DOMDocument();
		$rels = new \DOMDocument();
		if (@$wb->loadXML((string)$zip->getFromName('xl/workbook.xml'), LIBXML_NONET) && @$rels->loadXML((string)$zip->getFromName('xl/_rels/workbook.xml.rels'), LIBXML_NONET)) {
			$sheet = $wb->getElementsByTagName('sheet')->item(0);
			$rid = $sheet?->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'id');
			foreach ($rels->getElementsByTagName('Relationship') as $r) {
				if ($rid && $r->getAttribute('Id') === $rid) {
					$target = ltrim($r->getAttribute('Target'), '/');
					$name = str_starts_with($target, 'xl/') ? $target : 'xl/' . $target;
				}
			}
		}
		$xml = $zip->getFromName($name);
		$d = new \DOMDocument();
		if ($xml === false || !@$d->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT)) {
			return null;
		}
		$rows = [];
		foreach ($d->getElementsByTagName('row') as $tr) {
			$row = [];
			foreach ($tr->getElementsByTagName('c') as $c) {
				$ref = $c->getAttribute('r');
				$col = 0;
				if (preg_match('/^([A-Z]+)/', $ref, $m)) {
					foreach (str_split($m[1]) as $ch) {
						$col = $col * 26 + (ord($ch) - 64);
					}
					$col--;
				} else {
					$col = count($row);
				}
				if ($col > 200) {
					continue;
				}
				$type = $c->getAttribute('t');
				$v = $c->getElementsByTagName('v')->item(0)?->textContent ?? '';
				if ($type === 's') {
					$v = $strings[(int)$v] ?? '';
				} elseif ($type === 'inlineStr') {
					$v = $c->getElementsByTagName('t')->item(0)?->textContent ?? '';
				}
				while (count($row) < $col) {
					$row[] = '';
				}
				$row[$col] = trim($v);
			}
			$rows[] = $row;
			if (count($rows) >= 20000) {
				break;
			}
		}
		return self::trim($rows);
	}

	/**
	 * Drop empty rows and trailing empty cells.
	 *
	 * @param list<list<string>> $rows
	 * @return list<list<string>>
	 */
	private static function trim(array $rows): array {
		$out = [];
		foreach ($rows as $r) {
			while ($r !== [] && end($r) === '') {
				array_pop($r);
			}
			if ($r !== []) {
				$out[] = array_values($r);
			}
		}
		return $out;
	}
}
