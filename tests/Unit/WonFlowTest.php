<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Tests\Unit;

use OCA\CrewLedger\Db\Company;
use OCA\CrewLedger\Db\Job;
use OCA\CrewLedger\Service\DeckService;
use OCA\CrewLedger\Service\JobFolders;
use OCA\CrewLedger\Service\JobNumbers;
use OCA\CrewLedger\Service\OdsTemplate;
use PHPUnit\Framework\TestCase;

/** Names, numbers and settings used by the Won flow. All names here are made up. */
class WonFlowTest extends TestCase {
	private function job(string $number, ?string $customer, ?string $desc, ?string $work = null): Job {
		$j = new Job();
		$j->setNumber($number);
		$j->setCustomer($customer);
		$j->setDescription($desc);
		$j->setWorkType($work);
		return $j;
	}

	private function company(?string $numbering, ?string $salesPrefix = null): Company {
		$c = new Company();
		$c->setCode('XY');
		$c->setJobNumbering($numbering);
		$c->setSalesRefPrefix($salesPrefix);
		return $c;
	}

	public function testFolderNames(): void {
		$job = $this->job('8699', 'Acme', 'Steel catwalk');
		$quote = $this->job('L26-0412', 'Acme', 'Steel catwalk');
		$this->assertSame('8699 Acme Steel catwalk (L26-0412)', JobFolders::officeName($job, $quote));
		$this->assertSame('8699 Acme Steel catwalk', JobFolders::crewName($job));
		$this->assertSame('26-101 Plant A B', JobFolders::crewName($this->job('26-101', 'Plant/A:B', null)));
		$this->assertSame('8700 x', JobFolders::crewName($this->job('8700', '../x', null)));
		$this->assertSame('8700', JobFolders::officeName($this->job('8700', null, null), null));
	}

	public function testFolderMap(): void {
		$map = JobFolders::parseMap('fab: Welding; mach: Shop Files');
		$this->assertSame(['fab' => 'Welding', 'mach' => 'Shop Files'], $map);
		$this->assertSame(['Welding'], JobFolders::pick($map, 'fab'));
		$this->assertSame(['Shop Files'], JobFolders::pick($map, 'mach'));
		// Fab and machining goes with machining.
		$this->assertSame(['Shop Files'], JobFolders::pick($map, 'mix'));
		$this->assertSame(['Welding'], JobFolders::pick($map, 'field'));
		$this->assertSame(['Welding'], JobFolders::pick($map, null));
		$this->assertSame(['Both'], JobFolders::pick(['fab' => 'F', 'mach' => 'M', 'mix' => 'Both'], 'mix'));
		$this->assertSame(['*' => 'Field Shop/Jobs'], JobFolders::parseMap('/Field Shop/Jobs/'));
		$this->assertSame(['F'], JobFolders::pick(['fab' => 'F'], 'mix'));
		$this->assertSame([], JobFolders::pick([], 'fab'));
		$this->assertNull(JobFolders::parseMap('fab: ../etc'));
		$this->assertNull(JobFolders::parseMap('mach: a*b'));
	}

	public function testManifestCompare(): void {
		$this->assertTrue(JobFolders::sameFiles(['a' => 1, 'b/' => 0, 'b/c' => 5], ['b/c' => 5, 'a' => 1, 'b/' => 0]));
		$this->assertFalse(JobFolders::sameFiles(['a' => 1, 'b/c' => 5], ['a' => 1]));
		$this->assertFalse(JobFolders::sameFiles(['a' => 1], ['a' => 2]));
	}

	public function testJobNumbers(): void {
		$serial = $this->company('serial');
		$yearly = $this->company('yearly');
		$this->assertSame('8866', JobNumbers::format($serial, 2026, 8866));
		$this->assertSame('0042', JobNumbers::format($serial, 2026, 42));
		$this->assertSame('26-101', JobNumbers::format($yearly, 2026, 101));
		$this->assertSame('27-001', JobNumbers::format($yearly, 2027, 1));
		$this->assertSame('8866', JobNumbers::format($this->company(null), 2026, 8866));
		$this->assertSame(8865, JobNumbers::parse($serial, '8865', 2026));
		$this->assertNull(JobNumbers::parse($serial, '26-100', 2026));
		$this->assertNull(JobNumbers::parse($serial, 'L26-0001', 2026));
		$this->assertSame(100, JobNumbers::parse($yearly, '26-100', 2026));
		$this->assertNull(JobNumbers::parse($yearly, '25-300', 2026));
	}

	public function testSalesRepNumbers(): void {
		$c = $this->company('serial', 'SP');
		// Typed in by the office at Won; the prefix is added once.
		$this->assertSame('SP1234', JobNumbers::salesRefNumber($c, '1234')['number']);
		$this->assertSame('SP26-1234', JobNumbers::salesRefNumber($c, '26-1234')['number']);
		$this->assertSame('SP26-1234', JobNumbers::salesRefNumber($c, 'sp 26-1234')['number']);
		$this->assertSame('SP26-821', JobNumbers::salesRefNumber($c, 'SP26-821')['number']);
		$this->assertNull(JobNumbers::salesRefNumber($c, '')['number']);
		$this->assertNotEmpty(JobNumbers::salesRefNumber($c, null)['error']);
		$this->assertNull(JobNumbers::salesRefNumber($c, 'abc')['number']);
		$this->assertNull(JobNumbers::salesRefNumber($c, '26-12')['number']);
		// A sales rep's quote is marked on the quote; a number alone doesn't make it one.
		$q = $this->job('LT26-201', 'Acme', null);
		$q->setSalesRef('1234');
		$this->assertFalse(JobNumbers::isSalesRepJob($c, $q));
		$q->setSalesRep(true);
		$this->assertTrue(JobNumbers::isSalesRepJob($c, $q));
		$this->assertFalse(JobNumbers::isSalesRepJob($this->company('serial'), $q));
	}

	public function testDeckTitleAndStacks(): void {
		$j = $this->job('8866', 'Acme', 'Steel catwalk');
		$this->assertSame('8866 · Acme · Steel catwalk', DeckService::title($j));
		$j->setSoldValue(48100.4);
		$this->assertSame('8866 · Acme · Steel catwalk · $48,100', DeckService::title($j));
		$c = $this->company('serial');
		$this->assertSame(['Quoted', 'Won', 'Lost'], DeckService::stackNames($c));
		$c->setDeckStacks(' Bids , Got it, Lost ');
		$this->assertSame(['Bids', 'Got it', 'Lost'], DeckService::stackNames($c));
		$c->setDeckStacks('Only, two');
		$this->assertCount(2, DeckService::stackNames($c));
	}

	public function testReadEstimateTotals(): void {
		$xml = '<?xml version="1.0"?><office:document-content xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0" '
			. 'xmlns:table="urn:oasis:names:tc:opendocument:xmlns:table:1.0" xmlns:text="urn:oasis:names:tc:opendocument:xmlns:text:1.0">'
			. '<office:body><office:spreadsheet><table:table table:name="Estimate">'
			. '<table:table-row><table:table-cell office:value-type="string"><text:p>x</text:p></table:table-cell>'
			. '<table:table-cell table:formula="of:=1+1" office:value-type="float" office:value="960"/></table:table-row>'
			. '<table:table-row table:number-rows-repeated="2"><table:table-cell table:number-columns-repeated="2"/></table:table-row>'
			. '<table:table-row><table:table-cell/><table:table-cell office:value-type="percentage" office:value="0.3"/></table:table-row>'
			. '<table:table-row><table:table-cell/><table:table-cell office:value-type="string"><text:p>n/a</text:p></table:table-cell></table:table-row>'
			. '</table:table><table:named-expressions>'
			. '<table:named-range table:name="est_total_hours" table:cell-range-address="$Estimate.$B$1"/>'
			. '<table:named-expression table:name="est_markup" table:expression="of:=[$Estimate.$B$4]"/>'
			. '<table:named-range table:name="est_sell_total" table:cell-range-address="$Estimate.$B$5"/>'
			. '</table:named-expressions></office:spreadsheet></office:body></office:document-content>';
		$v = OdsTemplate::readContent($xml, ['est_total_hours', 'est_markup', 'est_sell_total', 'est_material']);
		$this->assertSame(960.0, $v['est_total_hours']);
		$this->assertSame(0.3, $v['est_markup']);
		$this->assertNull($v['est_sell_total']);
		$this->assertNull($v['est_material']);
	}
}
