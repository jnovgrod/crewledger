<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Export;

/**
 * Writes a plain OpenDocument spreadsheet (.ods) that opens in Nextcloud Office, LibreOffice and Excel.
 *
 * Cells are strings, numbers, or ['v' => value, 'b' => true] for bold. A null cell is left empty.
 */
class OdsWriter {
	/** @var array<string, list<list<mixed>>> */
	private array $sheets = [];
	/** @var array<string, list<string>> */
	private array $widths = [];

	/**
	 * @param list<list<mixed>> $rows
	 * @param list<string> $widths column widths like '5cm'
	 */
	public function addSheet(string $name, array $rows, array $widths = []): void {
		$this->sheets[$name] = $rows;
		$this->widths[$name] = $widths;
	}

	public function toString(): string {
		$tmp = tempnam(sys_get_temp_dir(), 'clods');
		$zip = new \ZipArchive();
		$zip->open($tmp, \ZipArchive::OVERWRITE);
		$zip->addFromString('mimetype', 'application/vnd.oasis.opendocument.spreadsheet');
		$zip->setCompressionName('mimetype', \ZipArchive::CM_STORE);
		$zip->addFromString('META-INF/manifest.xml', $this->manifest());
		$zip->addFromString('styles.xml', $this->styles());
		$zip->addFromString('content.xml', $this->content());
		$zip->close();
		$data = (string)file_get_contents($tmp);
		unlink($tmp);
		return $data;
	}

	private function manifest(): string {
		return '<?xml version="1.0" encoding="UTF-8"?>'
			. '<manifest:manifest xmlns:manifest="urn:oasis:names:tc:opendocument:xmlns:manifest:1.0" manifest:version="1.2">'
			. '<manifest:file-entry manifest:full-path="/" manifest:media-type="application/vnd.oasis.opendocument.spreadsheet"/>'
			. '<manifest:file-entry manifest:full-path="content.xml" manifest:media-type="text/xml"/>'
			. '<manifest:file-entry manifest:full-path="styles.xml" manifest:media-type="text/xml"/>'
			. '</manifest:manifest>';
	}

	private function styles(): string {
		return '<?xml version="1.0" encoding="UTF-8"?>'
			. '<office:document-styles xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0" xmlns:style="urn:oasis:names:tc:opendocument:xmlns:style:1.0" xmlns:fo="urn:oasis:names:tc:opendocument:xmlns:xsl-fo-compatible:1.0" office:version="1.2">'
			. '<office:styles><style:default-style style:family="table-cell"><style:text-properties style:font-name="Arial" fo:font-family="Arial" fo:font-size="10pt"/></style:default-style></office:styles>'
			. '</office:document-styles>';
	}

	private function content(): string {
		$auto = '<style:style style:name="bold" style:family="table-cell"><style:text-properties fo:font-weight="bold"/></style:style>'
			. '<style:style style:name="num" style:family="table-cell" style:data-style-name="N2"/>'
			. '<style:style style:name="boldnum" style:family="table-cell" style:data-style-name="N2"><style:text-properties fo:font-weight="bold"/></style:style>'
			. '<number:number-style style:name="N2"><number:number number:decimal-places="2" number:min-decimal-places="2" number:min-integer-digits="1"/></number:number-style>';
		$tables = '';
		foreach ($this->sheets as $name => $rows) {
			$cols = '';
			foreach ($this->widths[$name] as $i => $w) {
				$auto .= '<style:style style:name="c' . md5($name) . $i . '" style:family="table-column"><style:table-column-properties style:column-width="' . $this->esc($w) . '"/></style:style>';
				$cols .= '<table:table-column table:style-name="c' . md5($name) . $i . '"/>';
			}
			$body = '';
			foreach ($rows as $row) {
				$body .= '<table:table-row>';
				foreach ($row as $cell) {
					$bold = is_array($cell) && !empty($cell['b']);
					$v = is_array($cell) ? ($cell['v'] ?? null) : $cell;
					if ($v === null || $v === '') {
						$body .= '<table:table-cell/>';
					} elseif (is_int($v) || is_float($v)) {
						$body .= '<table:table-cell table:style-name="' . ($bold ? 'boldnum' : 'num') . '" office:value-type="float" office:value="' . $v . '"><text:p>' . number_format((float)$v, 2) . '</text:p></table:table-cell>';
					} else {
						$body .= '<table:table-cell' . ($bold ? ' table:style-name="bold"' : '') . ' office:value-type="string"><text:p>' . $this->esc((string)$v) . '</text:p></table:table-cell>';
					}
				}
				$body .= '</table:table-row>';
			}
			$tables .= '<table:table table:name="' . $this->esc($name) . '">' . $cols . ($body ?: '<table:table-row><table:table-cell/></table:table-row>') . '</table:table>';
		}
		return '<?xml version="1.0" encoding="UTF-8"?>'
			. '<office:document-content xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0" xmlns:style="urn:oasis:names:tc:opendocument:xmlns:style:1.0" xmlns:text="urn:oasis:names:tc:opendocument:xmlns:text:1.0" xmlns:table="urn:oasis:names:tc:opendocument:xmlns:table:1.0" xmlns:fo="urn:oasis:names:tc:opendocument:xmlns:xsl-fo-compatible:1.0" xmlns:number="urn:oasis:names:tc:opendocument:xmlns:datastyle:1.0" office:version="1.2">'
			. '<office:automatic-styles>' . $auto . '</office:automatic-styles>'
			. '<office:body><office:spreadsheet>' . $tables . '</office:spreadsheet></office:body></office:document-content>';
	}

	private function esc(string $s): string {
		// Control characters aren't allowed in XML and would make the whole file unreadable.
		$s = (string)preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $s);
		return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
	}
}
