<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Tests\Unit;

use OCA\CrewLedger\Db\Company;
use OCA\CrewLedger\Db\Job;
use OCA\CrewLedger\Service\OdsTemplate;
use OCA\CrewLedger\Service\QuoteService;
use PHPUnit\Framework\TestCase;

class QuoteTest extends TestCase {
	private function company(string $code, ?string $prefix = null): Company {
		$c = new Company();
		$c->setCode($code);
		$c->setQuotePrefix($prefix);
		return $c;
	}

	private function quote(string $number, ?string $customer, ?string $desc): Job {
		$j = new Job();
		$j->setNumber($number);
		$j->setCustomer($customer);
		$j->setDescription($desc);
		return $j;
	}

	public function testNumbers(): void {
		$this->assertSame('L', QuoteService::prefix($this->company('LT')));
		$this->assertSame('E', QuoteService::prefix($this->company('EPI')));
		$this->assertSame('Q', QuoteService::prefix($this->company('42')));
		$this->assertSame('ER', QuoteService::prefix($this->company('EPI', 'er')));
		$this->assertSame('L26-0412', QuoteService::format('L', 2026, 412));
		$this->assertSame('E27-0001', QuoteService::format('E', 2027, 1));
		$this->assertSame('L26-10000', QuoteService::format('L', 2026, 10000));
		$this->assertSame(['prefix' => 'L', 'yy' => 26, 'n' => 412], QuoteService::parse('L26-0412'));
		// Three digits, two letters: LT26-201 (keeps quotes apart from 4-digit sales rep job numbers)
		$this->assertSame('LT26-201', QuoteService::format('LT', 2026, 201, 3));
		$this->assertSame('LT26-1000', QuoteService::format('LT', 2026, 1000, 3));
		$this->assertSame(['prefix' => 'LT', 'yy' => 26, 'n' => 201], QuoteService::parse('LT26-201'));
		$lt = $this->company('LT', 'LT');
		$this->assertSame(4, QuoteService::digits($lt));
		$lt->setQuoteDigits(3);
		$this->assertSame(3, QuoteService::digits($lt));
		$lt->setQuoteDigits(9);
		$this->assertSame(4, QuoteService::digits($lt));
		$this->assertNull(QuoteService::parse('Q26087'));
		$this->assertNull(QuoteService::parse('260310-02-NM'));
		$this->assertSame(2026, QuoteService::yearOf($this->quote('E26-0087', null, null), 2030));
		$this->assertSame(2030, QuoteService::yearOf($this->quote('Q26087', null, null), 2030));
	}

	public function testFolderNames(): void {
		$this->assertSame('L26-0412 Acme - Steel Catwalk', QuoteService::folderName($this->quote('L26-0412', 'Acme', 'Steel Catwalk')));
		$this->assertSame('E26-0087 Zenith', QuoteService::folderName($this->quote('E26-0087', 'Zenith', null)));
		$this->assertSame('L26-0001 A B - x y', QuoteService::folderName($this->quote('L26-0001', 'A/B', '../x:y')));
	}

	public function testPathsAndSubfolders(): void {
		$this->assertTrue(QuoteService::safePath('Estimating/Quotes'));
		$this->assertFalse(QuoteService::safePath('Estimating/../Data'));
		$this->assertFalse(QuoteService::safePath('C:\\Quotes'));
		$this->assertSame(['Quote', 'Job Info', 'Pictures'], QuoteService::subfolderNames(' Quote, Job Info,,Pictures '));
		$this->assertNull(QuoteService::subfolderNames('Quote, Job/Info'));
		$this->assertNull(QuoteService::subfolderNames('..'));
	}

	public function testParseAddress(): void {
		$this->assertSame(['sheet' => 'Estimate', 'col' => 1, 'row' => 1], OdsTemplate::parseAddress('$Estimate.$B$2'));
		$this->assertSame(['sheet' => "Cost Build-up", 'col' => 27, 'row' => 9], OdsTemplate::parseAddress("$'Cost Build-up'.\$AB\$10"));
		$this->assertSame(['sheet' => "Bob's", 'col' => 0, 'row' => 0], OdsTemplate::parseAddress("$'Bob''s'.\$A\$1:.\$C\$3"));
		$this->assertNull(OdsTemplate::parseAddress('#REF!'));
	}

	private const DOC = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<office:document-content xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0" xmlns:table="urn:oasis:names:tc:opendocument:xmlns:table:1.0" xmlns:text="urn:oasis:names:tc:opendocument:xmlns:text:1.0" xmlns:calcext="urn:org:documentfoundation:names:experimental:calc:xmlns:calcext:1.0"><office:body><office:spreadsheet>
<table:table table:name="Estimate">
<table:table-row><table:table-cell office:value-type="string"><text:p>Quote</text:p></table:table-cell><table:table-cell table:number-columns-repeated="5"/></table:table-row>
<table:table-row table:number-rows-repeated="8"><table:table-cell table:number-columns-repeated="6"/></table:table-row>
<table:table-row><table:table-cell table:number-columns-spanned="2"/><table:covered-table-cell/><table:table-cell office:value-type="float" office:value="133" table:formula="of:=100+33"><text:p>133</text:p></table:table-cell></table:table-row>
</table:table>
<table:named-expressions>
<table:named-range table:name="quote_number" table:cell-range-address="$Estimate.$B$1"/>
<table:named-range table:name="quote_customer" table:cell-range-address="$Estimate.$D$4"/>
<table:named-range table:name="quote_date" table:cell-range-address="$Estimate.$C$10"/>
<table:named-range table:name="quote_due" table:cell-range-address="$Estimate.$B$10"/>
<table:named-range table:name="quote_site" table:cell-range-address="$Missing.$A$1"/>
<table:named-range table:name="est_labor_rate" table:cell-range-address="$Estimate.$C$10"/>
</table:named-expressions>
</office:spreadsheet></office:body></office:document-content>
XML;

	public function testFillNamedCells(): void {
		[$xml, $filled] = OdsTemplate::fillContent(self::DOC, [
			'quote_number' => 'L26-0412',
			'quote_customer' => 'Acme & Sons <East>',
			'quote_date' => '2026-12-05',
			'quote_due' => 'skipped: covered cell',
			'quote_site' => 'skipped: no such sheet',
			'quote_description' => 'skipped: not in the template',
		]);
		$this->assertSame(['quote_number', 'quote_customer', 'quote_date'], $filled);

		$doc = new \DOMDocument();
		$doc->loadXML($xml);
		$xp = new \DOMXPath($doc);
		$xp->registerNamespace('table', 'urn:oasis:names:tc:opendocument:xmlns:table:1.0');
		$xp->registerNamespace('office', 'urn:oasis:names:tc:opendocument:xmlns:office:1.0');
		$rows = $xp->query('//table:table-row');
		// The repeated block of 8 rows is split around row 4: 2 + 1 + 5, plus the first and last rows.
		$this->assertSame(5, $rows->length);
		$cellText = function (int $row, int $col) use ($xp, $rows): string {
			$cells = $xp->query('table:table-cell|table:covered-table-cell', $rows->item($row));
			$i = 0;
			foreach ($cells as $c) {
				$n = (int)($c->getAttributeNS('urn:oasis:names:tc:opendocument:xmlns:table:1.0', 'number-columns-repeated') ?: 1);
				if ($col < $i + $n) {
					return $c->textContent;
				}
				$i += $n;
			}
			return '?';
		};
		$this->assertSame('Quote', $cellText(0, 0));
		$this->assertSame('L26-0412', $cellText(0, 1));
		$this->assertSame('', $cellText(0, 2));
		$this->assertSame('Acme & Sons <East>', $cellText(2, 3));
		$this->assertSame('', $cellText(2, 2));
		$this->assertSame('', $cellText(3, 3));
		$this->assertSame('12/5/2026', $cellText(4, 2));

		$date = $xp->query('//table:table-row[5]/table:table-cell[2]')->item(0);
		$this->assertSame('date', $date->getAttributeNS('urn:oasis:names:tc:opendocument:xmlns:office:1.0', 'value-type'));
		$this->assertSame('2026-12-05', $date->getAttributeNS('urn:oasis:names:tc:opendocument:xmlns:office:1.0', 'date-value'));
		$this->assertSame('', $date->getAttributeNS('urn:oasis:names:tc:opendocument:xmlns:table:1.0', 'formula'));
	}

	public function testNothingToFillLeavesTemplateAlone(): void {
		[, $filled] = OdsTemplate::fillContent(self::DOC, ['quote_number' => null, 'quote_customer' => '']);
		$this->assertSame([], $filled);
	}
}
