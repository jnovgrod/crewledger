<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Export;

/**
 * A very small PDF writer for printouts (0.4.6): US Letter pages, Helvetica and Helvetica-Bold,
 * text and lines. Text is written in the PDF's standard Latin encoding; characters outside it
 * become close plain ones.
 */
class PdfWriter {
	public const W = 612.0;
	public const H = 792.0;

	/** @var list<string> page content streams */
	private array $pages = [];
	private string $cur = '';

	public function __construct() {
		$this->newPage();
	}

	public function newPage(): void {
		if ($this->cur !== '' || $this->pages !== []) {
			$this->pages[] = $this->cur;
		}
		$this->cur = '';
	}

	/** Width of a string in points, close enough for laying out a table. */
	public static function width(string $s, float $size, bool $bold = false): float {
		$w = 0.0;
		foreach (mb_str_split($s) as $ch) {
			$w += match (true) {
				str_contains('il.,:;|!\'', $ch) => 0.28,
				str_contains('fjrtI ', $ch) => 0.33,
				str_contains('mwMW', $ch) => 0.85,
				ctype_upper($ch) || ctype_digit($ch) => 0.64,
				default => 0.53,
			};
		}
		return $w * $size * ($bold ? 1.05 : 1.0);
	}

	/**
	 * Break text into lines no wider than $max points.
	 *
	 * @return list<string>
	 */
	public static function wrap(string $s, float $size, float $max, bool $bold = false): array {
		$out = [];
		foreach (preg_split('/\R/', trim($s)) ?: [''] as $para) {
			$line = '';
			foreach (preg_split('/\s+/', $para) ?: [] as $word) {
				$try = $line === '' ? $word : $line . ' ' . $word;
				if ($line !== '' && self::width($try, $size, $bold) > $max) {
					$out[] = $line;
					$line = $word;
				} else {
					$line = $try;
				}
				while (self::width($line, $size, $bold) > $max && mb_strlen($line) > 1) {
					// One very long word: cut it.
					$n = max(1, (int)floor(mb_strlen($line) * $max / self::width($line, $size, $bold)));
					$out[] = mb_substr($line, 0, $n);
					$line = mb_substr($line, $n);
				}
			}
			$out[] = $line;
		}
		return $out;
	}

	private static function enc(string $s): string {
		$s = strtr($s, ['–' => '-', '—' => '-', '‘' => "'", '’' => "'", '“' => '"', '”' => '"', '…' => '...', '·' => '-', '×' => 'x']);
		$t = @iconv('UTF-8', 'Windows-1252//TRANSLIT', $s);
		$t = $t === false ? preg_replace('/[^\x20-\x7E]/', '?', $s) : $t;
		return strtr((string)$t, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)', "\r" => '', "\n" => ' ']);
	}

	/** Text with its baseline at y points from the top. */
	public function text(float $x, float $y, string $s, float $size = 10, bool $bold = false): void {
		$this->cur .= sprintf("BT /%s %.1F Tf %.2F %.2F Td (%s) Tj ET\n", $bold ? 'F2' : 'F1', $size, $x, self::H - $y, self::enc($s));
	}

	/** Text ending at x (right-aligned). */
	public function textRight(float $x, float $y, string $s, float $size = 10, bool $bold = false): void {
		$this->text($x - self::width($s, $size, $bold), $y, $s, $size, $bold);
	}

	public function line(float $x1, float $y1, float $x2, float $y2, float $w = 0.5): void {
		$this->cur .= sprintf("%.2F w %.2F %.2F m %.2F %.2F l S\n", $w, $x1, self::H - $y1, $x2, self::H - $y2);
	}

	public function shade(float $x, float $y, float $w, float $h, float $grey = 0.92): void {
		$this->cur .= sprintf("q %.2F g %.2F %.2F %.2F %.2F re f Q\n", $grey, $x, self::H - $y - $h, $w, $h);
	}

	public function pageCount(): int {
		return count($this->pages) + 1;
	}

	public function toString(): string {
		$pages = array_merge($this->pages, [$this->cur]);
		$objs = [];
		$objs[1] = '<< /Type /Catalog /Pages 2 0 R >>';
		$n = count($pages);
		$kids = [];
		for ($i = 0; $i < $n; $i++) {
			$kids[] = (5 + 2 * $i) . ' 0 R';
		}
		$objs[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . $n . ' >>';
		$objs[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
		$objs[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
		foreach ($pages as $i => $content) {
			$p = 5 + 2 * $i;
			$objs[$p] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ' . (int)self::W . ' ' . (int)self::H . '] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents ' . ($p + 1) . ' 0 R >>';
			$objs[$p + 1] = '<< /Length ' . strlen($content) . " >>\nstream\n" . $content . "\nendstream";
		}
		$out = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
		$offsets = [];
		ksort($objs);
		foreach ($objs as $num => $body) {
			$offsets[$num] = strlen($out);
			$out .= $num . " 0 obj\n" . $body . "\nendobj\n";
		}
		$xref = strlen($out);
		$out .= 'xref' . "\n0 " . (count($objs) + 1) . "\n0000000000 65535 f \n";
		foreach ($offsets as $off) {
			$out .= sprintf("%010d 00000 n \n", $off);
		}
		$out .= 'trailer' . "\n<< /Size " . (count($objs) + 1) . " /Root 1 0 R >>\nstartxref\n" . $xref . "\n%%EOF\n";
		return $out;
	}
}
