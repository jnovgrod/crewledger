<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Tests\Unit;

use OCA\CrewLedger\Export\EstimateReader;
use OCA\CrewLedger\Service\JobDrawings;
use OCA\CrewLedger\Service\SupplierTypes;
use PHPUnit\Framework\TestCase;

class EstimateReaderTest extends TestCase {
	public function testWordingKeepsRemarksFromSuppliers(): void {
		$this->assertSame('Plate 1/2" × 48" × 96"', EstimateReader::wording('Plate 1/2" × 48" × 96" (blanks; leftover to spare)'));
		$this->assertSame('304 pipe: 2½" + ¾"', EstimateReader::wording('304 pipe: 2½" (sleeves) + ¾" (rails)'));
		$this->assertSame('Flat bar 1/4" (1", 1½")', EstimateReader::wording('Flat bar 1/4" (1", 1½")'));
		$this->assertSame('(all of it)', EstimateReader::wording('(all of it)'));
	}

	public function testQuantity(): void {
		$this->assertSame(['5', '4.5'], EstimateReader::quantity(0.75, 6, 'sheet'));
		$this->assertSame(['2', null], EstimateReader::quantity(0.333333333333333, 6, 'bar'));
		$this->assertSame(['7.5', null], EstimateReader::quantity(1.25, 6, 'hr'));
		$this->assertSame([null, null], EstimateReader::quantity(0, 6, 'ea'));
	}

	public function testGuess(): void {
		$this->assertSame('stainless', SupplierTypes::guessId('316L pipe', 'material'));
		$this->assertSame('hardware', SupplierTypes::guessId('316 hex bolts', 'material'));
		$this->assertSame('forming', SupplierTypes::guessId('Roll plates', 'outside'));
		$this->assertNull(SupplierTypes::guessId('Something', 'outside'));
	}

	public function testPricedPapers(): void {
		$this->assertTrue(JobDrawings::pricey('Customer_Quote_R1.pdf') && JobDrawings::pricey('PO 5100-A.pdf') && JobDrawings::pricey('BuildCost.pdf'));
		$this->assertFalse(JobDrawings::pricey('Support R2.pdf') || JobDrawings::pricey('Portal frame.dxf'));
	}

	/** Totals carried over from the Material and Hardware tabs aren't bought; the lines on those tabs are. */
	public function testCarriedTotals(): void {
		$cell = fn ($c) => is_array($c) ? '<table:table-cell table:formula="of:=' . $c[1] . '" office:value-type="float" office:value="' . $c[0] . '"><text:p>' . $c[0] . '</text:p></table:table-cell>'
			: '<table:table-cell' . (is_string($c) ? '' : ' office:value-type="float" office:value="' . $c . '"') . '><text:p>' . $c . '</text:p></table:table-cell>';
		$sheet = fn (string $n, array $rows) => '<table:table table:name="' . $n . '">' . implode('', array_map(fn ($r) => '<table:table-row>' . implode('', array_map($cell, $r)) . '</table:table-row>', $rows)) . '</table:table>';
		$read = fn (array $sheets) => array_column(EstimateReader::readContent('<office:document-content xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0" xmlns:table="urn:oasis:names:tc:opendocument:xmlns:table:1.0" xmlns:text="urn:oasis:names:tc:opendocument:xmlns:text:1.0"><office:body><office:spreadsheet>'
			. implode('', array_map($sheet, array_keys($sheets), $sheets)) . '</office:spreadsheet></office:body></office:document-content>')['lines'], 'text');
		$head = ['Category', 'Item', 'Qty / unit', 'Unit', 'Rate ($)'];
		$hw = ['Material', 'Hardware (see Hardware tab)', 1, 'lot', [5, 'est_hardware_total']];
		$mt = ['Material', 'Material (see Material tab)', 1, 'lot', [90, 'est_material_tab']];
		$paint = ['Material', 'Paint', 2, 'ea', 40];
		$steel = [['Shape', 'Size', 'Qty / unit'], ['Angle', 'L3x3', 2]];
		$bolts = [['Item', 'Part #', 'Qty / unit'], ['Bolt', 'B-1', 4]];
		$this->assertSame([], $read(['C' => [$head, $mt, $hw]]));
		$this->assertSame(['Angle L3x3', 'Paint', 'Bolt'], $read(['C' => [$head, $mt, $hw, $paint], 'M' => $steel, 'H' => $bolts]));
		$this->assertSame(['Angle L3x3'], $read(['C' => [$head, $paint], 'M' => $steel]), 'no link to the Material tab: it takes the place of the Material lines');
		$this->assertSame(['Hardware misc', 'Bolt'], $read(['C' => [$head, $hw, ['Material', 'Hardware misc', 1, 'lot', 50]], 'H' => $bolts]));
		$this->assertSame(['Bolt'], $read(['C' => [$head, ['Material', 'Hardware', 1, 'lot', 5]], 'H' => $bolts]));
	}
}
