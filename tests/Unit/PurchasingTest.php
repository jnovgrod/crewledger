<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Tests\Unit;

use OCA\CrewLedger\Db\Company;
use OCA\CrewLedger\Db\Job;
use OCA\CrewLedger\Db\Material;
use OCA\CrewLedger\Export\OdtWriter;
use OCA\CrewLedger\Export\PdfWriter;
use OCA\CrewLedger\Export\SheetReader;
use OCA\CrewLedger\Service\PurchaseDocs;
use OCA\CrewLedger\Service\PurchasingService;
use OCA\CrewLedger\Service\SupplierService;
use PHPUnit\Framework\TestCase;

/** 0.4.7: purchasing — PO numbers, the invoice ≠ PO flag, material text, supplier sheets, PDF pictures, .odt. Made-up data. */
class PurchasingTest extends TestCase {
	public function testPoNumbers(): void {
		$this->assertSame('A', PurchasingService::letters(1));
		$this->assertSame('Z', PurchasingService::letters(26));
		$this->assertSame('AA', PurchasingService::letters(27));
		$this->assertSame('AZ', PurchasingService::letters(52));
		$this->assertSame('BA', PurchasingService::letters(53));
		$this->assertSame('ZZ', PurchasingService::letters(702));
		$this->assertSame('AAA', PurchasingService::letters(703));
		$this->assertSame('5100-B', PurchasingService::poNumber('5100', 2));
		$this->assertSame('99-101-C', PurchasingService::poNumber('99-101', 3));
		$this->assertSame('5176A-A', PurchasingService::poNumber('5176A', 1));
	}

	public function testFlag(): void {
		// $50 floor below $2,500, 2 % above.
		$this->assertNull(PurchasingService::flag(1000, 1050, false));
		$this->assertSame('over', PurchasingService::flag(1000, 1050.02, false));
		$this->assertNull(PurchasingService::flag(5000, 5100, true));
		$this->assertSame('over', PurchasingService::flag(5000, 5100.02, false));
		$this->assertSame('under', PurchasingService::flag(5000, 4899, true));
		$this->assertNull(PurchasingService::flag(5000, 4899, false));
		// Nothing invoiced yet, or no prices on the PO: nothing to compare.
		$this->assertNull(PurchasingService::flag(5000, 0, true));
		$this->assertNull(PurchasingService::flag(0, 120, true));
	}

	public function testNumbers(): void {
		$this->assertSame('1234.5', PurchasingService::number('1,234.5'));
		$this->assertSame('12.125', PurchasingService::number('$12.125'));
		$this->assertFalse(PurchasingService::number('12.1255'));
		$this->assertSame('12.1255', PurchasingService::number('12.1255', 4));
		$this->assertFalse(PurchasingService::number('-1'));
		$this->assertFalse(PurchasingService::number('two'));
		$this->assertNull(PurchasingService::number(' '));
		$this->assertSame('3', PurchaseDocs::qty('3.000'));
		$this->assertSame('2.5', PurchaseDocs::qty(2.5));
		$this->assertSame('1,250', PurchaseDocs::qty(1250));
		$this->assertSame('$12.50', PurchaseDocs::price('12.5'));
		$this->assertSame('$1.2345', PurchaseDocs::price('1.2345'));
		$this->assertSame('$0.125', PurchaseDocs::price('0.125'));
		$this->assertSame('', PurchaseDocs::price(null));
		$this->assertSame('03/07/2099', PurchaseDocs::usDate('2099-03-07'));
	}

	public function testDescribe(): void {
		$m = new Material();
		$m->setShape('W');
		$m->setSize('8x31');
		$m->setGrade('A992');
		$m->setLength("20'");
		$this->assertSame("W 8x31 A992 × 20'", PurchasingService::describe($m));
		$m = new Material();
		$m->setShape('Round bar');
		$m->setSize('2" dia');
		$m->setParts(40);
		$m->setNote('saw cut');
		$this->assertSame('Round bar 2" dia for 40 parts — saw cut', PurchasingService::describe($m));
	}

	public function testAddresses(): void {
		$c = new Company();
		$c->setName('Test Co');
		$c->setShopPlace('Testville');
		$c->setShopState('MD');
		$this->assertSame("Test Co\nTestville, MD", PurchaseDocs::shopAddress($c));
		$this->assertSame(['Testville, MD'], PurchaseDocs::addressLines($c));
		$c->setPoAddress("test co\n1 Road\nTestville, MD 00000");
		$this->assertSame(['1 Road', 'Testville, MD 00000'], PurchaseDocs::addressLines($c));
		$j = new Job();
		$j->setNumber('5100');
		$j->setKind('job');
		$j->setSitePlace('Sitetown');
		$j->setSiteState('VA');
		$this->assertSame("Job site, job 5100\nSitetown, VA", PurchaseDocs::siteAddress($j));
		$j->setSitePlace(null);
		$j->setSiteState(null);
		$this->assertStringContainsString('(add the site address)', PurchaseDocs::siteAddress($j));
	}

	public function testHeadings(): void {
		$m = SupplierService::headingMap(['Vendor', 'Company name', 'Street Address', 'City', 'State', 'ZIP', 'Phone', 'Email', 'Account #', 'Notes']);
		$this->assertSame(0, $m['name']);
		$this->assertSame(2, $m['street']);
		$this->assertSame(5, $m['zip']);
		$this->assertSame(8, $m['account']);
		$m = SupplierService::headingMap(['supplier_name', 'E-mail', 'Billing Address']);
		$this->assertSame(0, $m['name']);
		$this->assertSame(1, $m['email']);
		$this->assertSame(2, $m['address']);
		$this->assertArrayHasKey('name', SupplierService::headingMap(['Name:']));
	}

	public function testSheetReader(): void {
		$rows = SheetReader::rows("Name;Phone\n\"A; B\";555\n\n");
		$this->assertSame([['Name', 'Phone'], ['A; B', '555']], $rows);
		$rows = SheetReader::rows("\xEF\xBB\xBFName\tPhone\nX\t1\n");
		$this->assertSame([['Name', 'Phone'], ['X', '1']], $rows);
		$rows = SheetReader::rows("Name,Note\n\"Quote \"\"Q\"\"\",\"two\nlines\"\n");
		$this->assertSame('Quote "Q"', $rows[1][0]);
		$this->assertSame("two\nlines", $rows[1][1]);
		$this->assertSame('Café', SheetReader::rows("Name\nCaf\xE9\n")[1][0]);
		$this->assertNull(SheetReader::rows("\0\0binary"));
		$this->assertNull(SheetReader::rows("PK\x03\x04 not really a zip"));
	}

	private static function png(int $type, bool $trns = false): string {
		$w = 3;
		$h = 2;
		$ch = [0 => 1, 2 => 3, 3 => 1, 4 => 2, 6 => 4][$type];
		$raw = '';
		for ($y = 0; $y < $h; $y++) {
			// Row filters 0 (none) and 1 (sub), so both are read back.
			$raw .= chr($y);
			for ($x = 0; $x < $w * $ch; $x++) {
				$raw .= chr($y === 0 ? 10 * ($x + 1) : 1);
			}
		}
		$chunk = fn (string $t, string $d) => pack('N', strlen($d)) . $t . $d . pack('N', crc32($t . $d));
		$out = "\x89PNG\r\n\x1A\n" . $chunk('IHDR', pack('NNCCCCC', $w, $h, 8, $type, 0, 0, 0));
		if ($type === 3) {
			$out .= $chunk('PLTE', str_repeat("\x01\x02\x03", 256));
			if ($trns) {
				$out .= $chunk('tRNS', "\x00\x80");
			}
		}
		return $out . $chunk('IDAT', gzcompress($raw)) . $chunk('IEND', '');
	}

	public function testPdfPictures(): void {
		$rgb = PdfWriter::readImage(self::png(2));
		$this->assertSame(3, $rgb['w']);
		$this->assertSame('/DeviceRGB', $rgb['cs']);
		$this->assertNull($rgb['alpha']);
		// Row 2 used the "sub" filter: each byte adds the one a pixel to its left.
		$px = gzuncompress($rgb['data']);
		$this->assertSame(18, strlen($px));
		$this->assertSame([1, 1, 1, 2, 2, 2, 3, 3, 3], array_values(unpack('C*', substr($px, 9))));
		$rgba = PdfWriter::readImage(self::png(6));
		$this->assertSame(6, strlen(gzuncompress($rgba['alpha'])));
		$this->assertSame(18, strlen(gzuncompress($rgba['data'])));
		$gray = PdfWriter::readImage(self::png(0));
		$this->assertSame('/DeviceGray', $gray['cs']);
		$pal = PdfWriter::readImage(self::png(3, true));
		$this->assertSame(18, strlen(gzuncompress($pal['data'])));
		$this->assertNotNull($pal['alpha']);
		$this->assertNull(PdfWriter::readImage('GIF89a'));
		if (function_exists('imagecreatetruecolor')) {
			$im = imagecreatetruecolor(40, 10);
			ob_start();
			imagejpeg($im);
			$jpg = PdfWriter::readImage((string)ob_get_clean());
			$this->assertSame('/DCTDecode', $jpg['filter']);
			$this->assertSame(40, $jpg['w']);
		}
		$pdf = new PdfWriter();
		[$w, $hh] = $pdf->image($rgba, 10, 10, 60, 60);
		$this->assertSame(60.0, $w);
		$this->assertSame(40.0, $hh);
		$s = $pdf->toString();
		$this->assertStringContainsString('/XObject << /Im1 7 0 R >>', $s);
		$this->assertStringContainsString('/SMask 8 0 R', $s);
		$this->assertStringContainsString('/Im1 Do', $s);
		// Every object is listed in the cross-reference table.
		$this->assertMatchesRegularExpression('/xref\n0 9\n/', $s);
	}

	public function testOdt(): void {
		$w = new OdtWriter();
		$w->image(self::png(2));
		$w->heading('Request for quote');
		$w->labelled('To:', "Supplier & Sons\n1 <Main> St");
		$w->table(['#', 'Qty'], [['1', '4']], [1.0, 2.0]);
		$data = $w->toString();
		$tmp = tempnam(sys_get_temp_dir(), 'odt');
		file_put_contents($tmp, $data);
		$z = new \ZipArchive();
		$this->assertTrue($z->open($tmp) === true);
		$this->assertSame('application/vnd.oasis.opendocument.text', $z->getFromName('mimetype'));
		$this->assertSame(0, $z->statName('mimetype')['comp_method']);
		$content = (string)$z->getFromName('content.xml');
		foreach (['styles.xml', 'META-INF/manifest.xml'] as $part) {
			$x = new \DOMDocument();
			$this->assertTrue(@$x->loadXML((string)$z->getFromName($part)), $part . ' is well-formed');
		}
		$this->assertNotSame(false, $z->getFromName('Pictures/logo1.png'));
		$z->close();
		unlink($tmp);
		$d = new \DOMDocument();
		$this->assertTrue($d->loadXML($content));
		$this->assertStringContainsString('Supplier &amp; Sons<text:line-break/>1 &lt;Main&gt; St', $content);
		$this->assertStringContainsString('table:table-header-rows', $content);
	}
}
