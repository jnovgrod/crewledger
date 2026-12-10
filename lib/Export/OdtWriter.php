<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Export;

/**
 * Writes a plain OpenDocument text file (.odt) that opens and edits in Nextcloud Office,
 * LibreOffice and Word (0.4.7, quote requests). Paragraphs, bold, a heading, a table and one
 * picture (a logo).
 */
class OdtWriter {
	/** @var list<string> body XML */
	private array $body = [];
	/** @var array<string, string> Pictures/<name> => data */
	private array $pictures = [];

	private static function x(string $s): string {
		return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
	}

	/** Text with line breaks kept. */
	private static function lines(string $s): string {
		return implode('<text:line-break/>', array_map(fn ($l) => self::x($l), preg_split('/\R/', $s) ?: ['']));
	}

	public function heading(string $s): void {
		$this->body[] = '<text:p text:style-name="H">' . self::x($s) . '</text:p>';
	}

	public function para(string $s, bool $bold = false, bool $small = false): void {
		$style = $bold ? 'B' : ($small ? 'S' : 'P');
		$this->body[] = '<text:p text:style-name="' . $style . '">' . self::lines($s) . '</text:p>';
	}

	/** A label in bold followed by plain text on the same line. */
	public function labelled(string $label, string $text): void {
		$this->body[] = '<text:p text:style-name="P"><text:span text:style-name="Bold">' . self::x($label) . '</text:span> ' . self::lines($text) . '</text:p>';
	}

	public function blank(): void {
		$this->body[] = '<text:p text:style-name="P"/>';
	}

	/**
	 * A picture (JPEG or PNG), at most $maxWcm wide and $maxHcm high. Ignored if it can't be read.
	 */
	public function image(string $data, float $maxWcm = 6.0, float $maxHcm = 2.5): void {
		$info = @getimagesizefromstring($data);
		if ($info === false || $info[0] < 1 || $info[1] < 1 || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)) {
			return;
		}
		$ext = $info[2] === IMAGETYPE_PNG ? 'png' : 'jpg';
		$name = 'Pictures/logo' . (count($this->pictures) + 1) . '.' . $ext;
		$this->pictures[$name] = $data;
		$scale = min($maxWcm / $info[0], $maxHcm / $info[1]);
		$w = sprintf('%.2fcm', $info[0] * $scale);
		$h = sprintf('%.2fcm', $info[1] * $scale);
		$this->body[] = '<text:p text:style-name="P"><draw:frame draw:name="Logo" text:anchor-type="as-char" svg:width="' . $w . '" svg:height="' . $h . '">'
			. '<draw:image xlink:href="' . $name . '" xlink:type="simple" xlink:show="embed" xlink:actuate="onLoad"/></draw:frame></text:p>';
	}

	/**
	 * @param list<string> $head
	 * @param list<list<string>> $rows
	 * @param list<float> $widthsCm
	 */
	public function table(array $head, array $rows, array $widthsCm): void {
		$n = count($this->body);
		$t = '<table:table table:name="Lines' . $n . '" table:style-name="T">';
		foreach ($widthsCm as $i => $wc) {
			$t .= '<table:table-column table:style-name="C' . $n . '_' . $i . '"/>';
		}
		$cell = fn (string $s, string $p) => '<table:table-cell table:style-name="Cell" office:value-type="string"><text:p text:style-name="' . $p . '">' . self::lines($s) . '</text:p></table:table-cell>';
		$t .= '<table:table-header-rows><table:table-row>' . implode('', array_map(fn ($s) => $cell($s, 'TB'), $head)) . '</table:table-row></table:table-header-rows>';
		foreach ($rows as $r) {
			$t .= '<table:table-row>' . implode('', array_map(fn ($s) => $cell((string)$s, 'TP'), $r)) . '</table:table-row>';
		}
		$t .= '</table:table>';
		$this->body[] = ['table' => $t, 'n' => $n, 'widths' => $widthsCm];
	}

	public function toString(): string {
		$cols = '';
		$body = '';
		foreach ($this->body as $b) {
			if (is_array($b)) {
				foreach ($b['widths'] as $i => $wc) {
					$cols .= '<style:style style:name="C' . $b['n'] . '_' . $i . '" style:family="table-column"><style:table-column-properties style:column-width="' . sprintf('%.2fcm', $wc) . '"/></style:style>';
				}
				$body .= $b['table'];
			} else {
				$body .= $b;
			}
		}
		$ns = 'xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0" xmlns:style="urn:oasis:names:tc:opendocument:xmlns:style:1.0"'
			. ' xmlns:text="urn:oasis:names:tc:opendocument:xmlns:text:1.0" xmlns:table="urn:oasis:names:tc:opendocument:xmlns:table:1.0"'
			. ' xmlns:draw="urn:oasis:names:tc:opendocument:xmlns:drawing:1.0" xmlns:fo="urn:oasis:names:tc:opendocument:xmlns:xsl-fo-compatible:1.0"'
			. ' xmlns:xlink="http://www.w3.org/1999/xlink" xmlns:svg="urn:oasis:names:tc:opendocument:xmlns:svg-compatible:1.0" office:version="1.2"';
		$auto = '<style:style style:name="T" style:family="table"><style:table-properties style:width="17cm" table:align="left"/></style:style>' . $cols
			. '<style:style style:name="Cell" style:family="table-cell"><style:table-cell-properties fo:padding="0.08cm" fo:border="0.5pt solid #808080"/></style:style>'
			. '<style:style style:name="Bold" style:family="text"><style:text-properties fo:font-weight="bold"/></style:style>';
		$content = '<?xml version="1.0" encoding="UTF-8"?><office:document-content ' . $ns . '><office:automatic-styles>' . $auto
			. '</office:automatic-styles><office:body><office:text>' . $body . '</office:text></office:body></office:document-content>';
		$p = fn (string $name, string $text, string $top = '0cm') => '<style:style style:name="' . $name . '" style:family="paragraph"><style:paragraph-properties fo:margin-top="' . $top . '" fo:margin-bottom="0.12cm"/><style:text-properties ' . $text . '/></style:style>';
		$styles = '<?xml version="1.0" encoding="UTF-8"?><office:document-styles ' . $ns . '><office:font-face-decls/><office:styles>'
			. '<style:default-style style:family="paragraph"><style:text-properties style:font-name="Liberation Sans" fo:font-family="Arial" fo:font-size="10pt"/></style:default-style>'
			. $p('P', 'fo:font-size="10pt"')
			. $p('S', 'fo:font-size="8.5pt"')
			. $p('B', 'fo:font-size="10pt" fo:font-weight="bold"')
			. $p('H', 'fo:font-size="16pt" fo:font-weight="bold"', '0.2cm')
			. $p('TP', 'fo:font-size="9.5pt"')
			. $p('TB', 'fo:font-size="9.5pt" fo:font-weight="bold"')
			. '</office:styles><office:automatic-styles><style:page-layout style:name="PL"><style:page-layout-properties fo:page-width="21.59cm" fo:page-height="27.94cm" fo:margin-top="1.8cm" fo:margin-bottom="1.8cm" fo:margin-left="2cm" fo:margin-right="2cm"/></style:page-layout></office:automatic-styles>'
			. '<office:master-styles><style:master-page style:name="Standard" style:page-layout-name="PL"/></office:master-styles></office:document-styles>';
		$manifest = '<?xml version="1.0" encoding="UTF-8"?><manifest:manifest xmlns:manifest="urn:oasis:names:tc:opendocument:xmlns:manifest:1.0" manifest:version="1.2">'
			. '<manifest:file-entry manifest:full-path="/" manifest:media-type="application/vnd.oasis.opendocument.text"/>'
			. '<manifest:file-entry manifest:full-path="content.xml" manifest:media-type="text/xml"/>'
			. '<manifest:file-entry manifest:full-path="styles.xml" manifest:media-type="text/xml"/>';
		foreach (array_keys($this->pictures) as $name) {
			$manifest .= '<manifest:file-entry manifest:full-path="' . $name . '" manifest:media-type="image/' . (str_ends_with($name, 'png') ? 'png' : 'jpeg') . '"/>';
		}
		$manifest .= '</manifest:manifest>';
		$tmp = tempnam(sys_get_temp_dir(), 'clodt');
		$zip = new \ZipArchive();
		$zip->open($tmp, \ZipArchive::OVERWRITE);
		$zip->addFromString('mimetype', 'application/vnd.oasis.opendocument.text');
		$zip->setCompressionName('mimetype', \ZipArchive::CM_STORE);
		$zip->addFromString('META-INF/manifest.xml', $manifest);
		$zip->addFromString('styles.xml', $styles);
		$zip->addFromString('content.xml', $content);
		foreach ($this->pictures as $name => $data) {
			$zip->addFromString($name, $data);
		}
		$zip->close();
		$data = (string)file_get_contents($tmp);
		unlink($tmp);
		return $data;
	}
}
