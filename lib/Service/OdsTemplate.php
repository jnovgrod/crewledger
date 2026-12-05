<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Service;

use DOMDocument;
use DOMElement;
use DOMXPath;
use ZipArchive;

/**
 * Fills named cells in an OpenDocument spreadsheet (.ods) template.
 *
 * The template marks where each value goes with a named range (Sheet › Named Ranges and
 * Expressions › Define), e.g. "quote_number" on Estimate.B2. Names the template doesn't
 * have are skipped, so any spreadsheet works as a template; it just gets fewer blanks filled.
 */
class OdsTemplate {
	private const NS_TABLE = 'urn:oasis:names:tc:opendocument:xmlns:table:1.0';
	private const NS_OFFICE = 'urn:oasis:names:tc:opendocument:xmlns:office:1.0';
	private const NS_TEXT = 'urn:oasis:names:tc:opendocument:xmlns:text:1.0';
	private const NS_CALCEXT = 'urn:org:documentfoundation:names:experimental:calc:xmlns:calcext:1.0';

	/**
	 * @param string $bytes the .ods file
	 * @param array<string, string|null> $values named range => value (null or '' leaves the cell alone)
	 * @param string $tmpFile a writable temporary file path
	 * @return array{bytes: string, filled: list<string>}
	 */
	public static function fill(string $bytes, array $values, string $tmpFile): array {
		if (file_put_contents($tmpFile, $bytes) === false) {
			throw new \RuntimeException('Could not write a temporary file.');
		}
		$zip = new ZipArchive();
		if ($zip->open($tmpFile) !== true) {
			throw new \RuntimeException('The estimate template isn’t a valid .ods file.');
		}
		$xml = $zip->getFromName('content.xml');
		if ($xml === false) {
			$zip->close();
			throw new \RuntimeException('The estimate template isn’t a valid .ods file.');
		}
		[$xml, $filled] = self::fillContent($xml, $values);
		if ($filled !== []) {
			$zip->addFromString('content.xml', $xml);
		}
		$zip->close();
		$out = (string)file_get_contents($tmpFile);
		return ['bytes' => $out, 'filled' => $filled];
	}

	/**
	 * @param array<string, string|null> $values
	 * @return array{0: string, 1: list<string>} new content.xml and the names that were filled
	 */
	public static function fillContent(string $xml, array $values): array {
		$doc = new DOMDocument();
		$doc->preserveWhiteSpace = true;
		if (!$doc->loadXML($xml, LIBXML_NONET)) {
			throw new \RuntimeException('The estimate template’s content can’t be read.');
		}
		$xp = new DOMXPath($doc);
		$xp->registerNamespace('table', self::NS_TABLE);
		$filled = [];
		foreach ($xp->query('//table:named-range') as $nr) {
			/** @var DOMElement $nr */
			$name = $nr->getAttributeNS(self::NS_TABLE, 'name');
			$value = $values[$name] ?? null;
			if ($value === null || $value === '' || in_array($name, $filled, true)) {
				continue;
			}
			$ref = self::parseAddress($nr->getAttributeNS(self::NS_TABLE, 'cell-range-address'));
			if ($ref === null) {
				continue;
			}
			$cell = self::cell($xp, $ref['sheet'], $ref['row'], $ref['col']);
			if ($cell === null) {
				continue;
			}
			self::setCell($doc, $cell, $value);
			$filled[] = $name;
		}
		return [(string)$doc->saveXML(), $filled];
	}

	/**
	 * Read the numbers in named cells, e.g. an estimate's totals (est_sell_total…).
	 * Uses the values the spreadsheet saved with its formulas, so the estimate must have been
	 * saved in LibreOffice or Collabora after its last change (they always do). Names the file
	 * doesn't have, and cells that aren't numbers, come back as null.
	 *
	 * @param list<string> $names
	 * @return array<string, ?float>
	 */
	public static function read(string $bytes, array $names, string $tmpFile): array {
		if (file_put_contents($tmpFile, $bytes) === false) {
			throw new \RuntimeException('Could not write a temporary file.');
		}
		$zip = new ZipArchive();
		if ($zip->open($tmpFile) !== true) {
			throw new \RuntimeException('The estimate isn’t a valid .ods file.');
		}
		$xml = $zip->getFromName('content.xml');
		$zip->close();
		if ($xml === false) {
			throw new \RuntimeException('The estimate isn’t a valid .ods file.');
		}
		return self::readContent($xml, $names);
	}

	/**
	 * @param list<string> $names
	 * @return array<string, ?float>
	 */
	public static function readContent(string $xml, array $names): array {
		$out = array_fill_keys($names, null);
		$doc = new DOMDocument();
		if (!$doc->loadXML($xml, LIBXML_NONET)) {
			throw new \RuntimeException('The estimate’s content can’t be read.');
		}
		$xp = new DOMXPath($doc);
		$xp->registerNamespace('table', self::NS_TABLE);
		$refs = [];
		foreach ($xp->query('//table:named-range') as $nr) {
			/** @var DOMElement $nr */
			$refs[$nr->getAttributeNS(self::NS_TABLE, 'name')] ??= $nr->getAttributeNS(self::NS_TABLE, 'cell-range-address');
		}
		foreach ($xp->query('//table:named-expression') as $ne) {
			/** @var DOMElement $ne */
			// A name defined as a single cell, e.g. of:=[$Estimate.$F$40]
			$expr = (string)preg_replace('/^(of:)?=?\[?|\]$/', '', $ne->getAttributeNS(self::NS_TABLE, 'expression'));
			$refs[$ne->getAttributeNS(self::NS_TABLE, 'name')] ??= $expr;
		}
		foreach ($names as $name) {
			$ref = isset($refs[$name]) ? self::parseAddress($refs[$name]) : null;
			$cell = $ref === null ? null : self::cell($xp, $ref['sheet'], $ref['row'], $ref['col']);
			if ($cell === null) {
				continue;
			}
			$type = $cell->getAttributeNS(self::NS_OFFICE, 'value-type');
			$v = $cell->getAttributeNS(self::NS_OFFICE, 'value');
			if (in_array($type, ['float', 'currency', 'percentage'], true) && is_numeric($v)) {
				$out[$name] = (float)$v;
			}
		}
		return $out;
	}

	/**
	 * "$Estimate.$B$2", "$'Cost Build-up'.$C$10" or a range "…$B$2:.$D$4" (first cell is used).
	 *
	 * @return array{sheet: string, col: int, row: int}|null zero-based column and row
	 */
	public static function parseAddress(string $addr): ?array {
		if (!preg_match('/^\$?(\'(?:[^\']|\'\')+\'|[^.\'$][^.]*)\.\$?([A-Z]{1,3})\$?(\d+)/', trim($addr), $m)) {
			return null;
		}
		$sheet = $m[1];
		if ($sheet[0] === "'") {
			$sheet = str_replace("''", "'", substr($sheet, 1, -1));
		}
		$col = 0;
		foreach (str_split($m[2]) as $ch) {
			$col = $col * 26 + (ord($ch) - 64);
		}
		return ['sheet' => $sheet, 'col' => $col - 1, 'row' => (int)$m[3] - 1];
	}

	private static function cell(DOMXPath $xp, string $sheet, int $row, int $col): ?DOMElement {
		$table = null;
		foreach ($xp->query('//table:table') as $t) {
			/** @var DOMElement $t */
			if ($t->getAttributeNS(self::NS_TABLE, 'name') === $sheet) {
				$table = $t;
				break;
			}
		}
		if ($table === null) {
			return null;
		}
		$rows = [];
		foreach ($xp->query('.//table:table-row', $table) as $r) {
			/** @var DOMElement $r */
			// Skip rows of tables nested inside cells.
			if (self::owningTable($r) === $table) {
				$rows[] = $r;
			}
		}
		$rowEl = self::pick($rows, $row, 'number-rows-repeated');
		if ($rowEl === null) {
			return null;
		}
		$cells = [];
		foreach ($rowEl->childNodes as $c) {
			if ($c instanceof DOMElement && $c->namespaceURI === self::NS_TABLE
				&& in_array($c->localName, ['table-cell', 'covered-table-cell'], true)) {
				$cells[] = $c;
			}
		}
		$cell = self::pick($cells, $col, 'number-columns-repeated');
		return ($cell !== null && $cell->localName === 'table-cell') ? $cell : null;
	}

	private static function owningTable(DOMElement $el): ?DOMElement {
		$p = $el->parentNode;
		while ($p instanceof DOMElement) {
			if ($p->namespaceURI === self::NS_TABLE && $p->localName === 'table') {
				return $p;
			}
			$p = $p->parentNode;
		}
		return null;
	}

	/**
	 * Find the element covering position $index, splitting a repeated element so the target stands alone.
	 *
	 * @param list<DOMElement> $els
	 */
	private static function pick(array $els, int $index, string $repeatAttr): ?DOMElement {
		$pos = 0;
		foreach ($els as $el) {
			$n = max(1, (int)($el->getAttributeNS(self::NS_TABLE, $repeatAttr) ?: 1));
			if ($index >= $pos + $n) {
				$pos += $n;
				continue;
			}
			if ($n === 1) {
				return $el;
			}
			$before = $index - $pos;
			$after = $n - $before - 1;
			$el->removeAttributeNS(self::NS_TABLE, $repeatAttr);
			if ($before > 0) {
				$b = $el->cloneNode(true);
				if ($before > 1) {
					$b->setAttributeNS(self::NS_TABLE, 'table:' . $repeatAttr, (string)$before);
				}
				$el->parentNode->insertBefore($b, $el);
			}
			if ($after > 0) {
				$a = $el->cloneNode(true);
				if ($after > 1) {
					$a->setAttributeNS(self::NS_TABLE, 'table:' . $repeatAttr, (string)$after);
				}
				$el->parentNode->insertBefore($a, $el->nextSibling);
			}
			return $el;
		}
		return null;
	}

	private static function setCell(DOMDocument $doc, DOMElement $cell, string $value): void {
		foreach (['value-type', 'value', 'date-value', 'time-value', 'boolean-value', 'string-value', 'currency'] as $a) {
			$cell->removeAttributeNS(self::NS_OFFICE, $a);
		}
		$cell->removeAttributeNS(self::NS_TABLE, 'formula');
		$cell->removeAttributeNS(self::NS_CALCEXT, 'value-type');
		foreach (iterator_to_array($cell->childNodes) as $child) {
			if ($child instanceof DOMElement && $child->namespaceURI === self::NS_TEXT && $child->localName === 'p') {
				$cell->removeChild($child);
			}
		}
		$isDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1;
		$type = $isDate ? 'date' : 'string';
		$cell->setAttributeNS(self::NS_OFFICE, 'office:value-type', $type);
		if ($isDate) {
			$cell->setAttributeNS(self::NS_OFFICE, 'office:date-value', $value);
		}
		if ($doc->documentElement->lookupPrefix(self::NS_CALCEXT) !== null) {
			$cell->setAttributeNS(self::NS_CALCEXT, 'calcext:value-type', $type);
		}
		$text = $isDate ? (new \DateTimeImmutable($value))->format('n/j/Y') : $value;
		// Paragraphs go last: a comment (office:annotation) must stay ahead of them.
		foreach (explode("\n", $text) as $line) {
			$p = $doc->createElementNS(self::NS_TEXT, 'text:p');
			$p->appendChild($doc->createTextNode($line));
			$cell->appendChild($p);
		}
	}
}
