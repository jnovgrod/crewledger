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
}
