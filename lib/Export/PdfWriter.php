<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Export;

/**
 * A very small PDF writer for printouts (0.4.6): US Letter pages, Helvetica and Helvetica-Bold,
 * text and lines. Text is written in the PDF's standard Latin encoding; characters outside it
 * become close plain ones. 0.4.7: JPEG and PNG pictures (a company logo on a purchase order).
 */
class PdfWriter {
	public const W = 612.0;
	public const H = 792.0;

	/** @var list<string> page content streams */
	private array $pages = [];
	private string $cur = '';
	/** @var list<array{w: int, h: int, cs: string, bpc: int, filter: string, data: string, parms: ?string, alpha: ?string}> */
	private array $images = [];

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

	/**
	 * A picture's size in pixels and what's needed to put it in the PDF, or null if it isn't a
	 * JPEG or a PNG this writer can read (8-bit, not interlaced).
	 *
	 * @return ?array{w: int, h: int, cs: string, bpc: int, filter: string, data: string, parms: ?string, alpha: ?string}
	 */
	public static function readImage(string $data): ?array {
		if (str_starts_with($data, "\xFF\xD8")) {
			$info = @getimagesizefromstring($data);
			if ($info === false || $info[0] < 1 || $info[1] < 1) {
				return null;
			}
			$ch = (int)($info['channels'] ?? 3);
			$cs = $ch === 1 ? '/DeviceGray' : ($ch === 4 ? '/DeviceCMYK' : '/DeviceRGB');
			return ['w' => (int)$info[0], 'h' => (int)$info[1], 'cs' => $cs, 'bpc' => 8, 'filter' => '/DCTDecode', 'data' => $data, 'parms' => $ch === 4 ? '/Decode [1 0 1 0 1 0 1 0]' : null, 'alpha' => null];
		}
		if (str_starts_with($data, "\x89PNG\r\n\x1A\n")) {
			return self::readPng($data);
		}
		return null;
	}

	/** @return ?array{w: int, h: int, cs: string, bpc: int, filter: string, data: string, parms: ?string, alpha: ?string} */
	private static function readPng(string $data): ?array {
		$pos = 8;
		$idat = '';
		$plte = '';
		$trns = '';
		$w = $h = $depth = $type = $interlace = 0;
		while ($pos + 8 <= strlen($data)) {
			$len = unpack('N', substr($data, $pos, 4))[1];
			$tag = substr($data, $pos + 4, 4);
			$body = substr($data, $pos + 8, $len);
			$pos += 12 + $len;
			if ($tag === 'IHDR') {
				$hd = unpack('Nw/Nh/Cdepth/Ctype/Ccomp/Cfilter/Cinterlace', $body);
				[$w, $h, $depth, $type, $interlace] = [$hd['w'], $hd['h'], $hd['depth'], $hd['type'], $hd['interlace']];
			} elseif ($tag === 'PLTE') {
				$plte = $body;
			} elseif ($tag === 'tRNS') {
				$trns = $body;
			} elseif ($tag === 'IDAT') {
				$idat .= $body;
			} elseif ($tag === 'IEND') {
				break;
			}
		}
		$chans = [0 => 1, 2 => 3, 3 => 1, 4 => 2, 6 => 4][$type] ?? 0;
		if ($w < 1 || $h < 1 || $depth !== 8 || $interlace !== 0 || $chans === 0 || $w * $h > 25000000) {
			return null;
		}
		$raw = @gzuncompress($idat);
		$stride = $w * $chans;
		if ($raw === false || strlen($raw) < $h * ($stride + 1)) {
			return null;
		}
		// Undo the PNG row filters.
		$prev = str_repeat("\0", $stride);
		$color = '';
		$alpha = '';
		$hasAlpha = $type === 4 || $type === 6 || ($type === 3 && $trns !== '');
		for ($y = 0; $y < $h; $y++) {
			$f = ord($raw[$y * ($stride + 1)]);
			$line = substr($raw, $y * ($stride + 1) + 1, $stride);
			$out = '';
			for ($i = 0; $i < $stride; $i++) {
				$a = $i >= $chans ? ord($out[$i - $chans]) : 0;
				$b = ord($prev[$i]);
				$c = $i >= $chans ? ord($prev[$i - $chans]) : 0;
				$x = ord($line[$i]);
				$v = match ($f) {
					1 => $x + $a,
					2 => $x + $b,
					3 => $x + intdiv($a + $b, 2),
					4 => $x + self::paeth($a, $b, $c),
					default => $x,
				};
				$out .= chr($v & 0xFF);
			}
			$prev = $out;
			if ($type === 2 || $type === 0) {
				$color .= $out;
			} elseif ($type === 6 || $type === 4) {
				$n = $chans - 1;
				for ($i = 0; $i < $w; $i++) {
					$color .= substr($out, $i * $chans, $n);
					$alpha .= $out[$i * $chans + $n];
				}
			} else {
				for ($i = 0; $i < $w; $i++) {
					$k = ord($out[$i]);
					$color .= str_pad(substr($plte, $k * 3, 3), 3, "\0");
					if ($hasAlpha) {
						$alpha .= $k < strlen($trns) ? $trns[$k] : "\xFF";
					}
				}
			}
		}
		$gray = $type === 0 || $type === 4;
		return ['w' => $w, 'h' => $h, 'cs' => $gray ? '/DeviceGray' : '/DeviceRGB', 'bpc' => 8, 'filter' => '/FlateDecode',
			'data' => (string)gzcompress($color), 'parms' => null, 'alpha' => $hasAlpha ? (string)gzcompress($alpha) : null];
	}

	private static function paeth(int $a, int $b, int $c): int {
		$p = $a + $b - $c;
		$pa = abs($p - $a);
		$pb = abs($p - $b);
		$pc = abs($p - $c);
		return ($pa <= $pb && $pa <= $pc) ? $a : ($pb <= $pc ? $b : $c);
	}

	/**
	 * Draw a picture read with readImage(), fitted inside the box (top-left at x, y) keeping its
	 * shape. Returns the width and height drawn.
	 *
	 * @param array{w: int, h: int, cs: string, bpc: int, filter: string, data: string, parms: ?string, alpha: ?string} $img
	 * @return array{0: float, 1: float}
	 */
	public function image(array $img, float $x, float $y, float $maxW, float $maxH): array {
		$scale = min($maxW / $img['w'], $maxH / $img['h']);
		$dw = $img['w'] * $scale;
		$dh = $img['h'] * $scale;
		$this->images[] = $img;
		$n = count($this->images);
		$this->cur .= sprintf("q %.2F 0 0 %.2F %.2F %.2F cm /Im%d Do Q\n", $dw, $dh, $x, self::H - $y - $dh, $n);
		return [$dw, $dh];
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
		$next = 5 + 2 * $n;
		$xobj = '';
		foreach ($this->images as $k => $img) {
			$num = $next++;
			$smask = '';
			if ($img['alpha'] !== null) {
				$sm = $next++;
				$objs[$sm] = '<< /Type /XObject /Subtype /Image /Width ' . $img['w'] . ' /Height ' . $img['h'] . ' /ColorSpace /DeviceGray /BitsPerComponent 8 /Filter /FlateDecode /Length ' . strlen($img['alpha']) . " >>\nstream\n" . $img['alpha'] . "\nendstream";
				$smask = ' /SMask ' . $sm . ' 0 R';
			}
			$objs[$num] = '<< /Type /XObject /Subtype /Image /Width ' . $img['w'] . ' /Height ' . $img['h'] . ' /ColorSpace ' . $img['cs'] . ' /BitsPerComponent ' . $img['bpc']
				. ' /Filter ' . $img['filter'] . ($img['parms'] ? ' ' . $img['parms'] : '') . $smask . ' /Length ' . strlen($img['data']) . " >>\nstream\n" . $img['data'] . "\nendstream";
			$xobj .= ' /Im' . ($k + 1) . ' ' . $num . ' 0 R';
		}
		$res = '/Font << /F1 3 0 R /F2 4 0 R >>' . ($xobj !== '' ? ' /XObject <<' . $xobj . ' >>' : '');
		foreach ($pages as $i => $content) {
			$p = 5 + 2 * $i;
			$objs[$p] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ' . (int)self::W . ' ' . (int)self::H . '] /Resources << ' . $res . ' >> /Contents ' . ($p + 1) . ' 0 R >>';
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
