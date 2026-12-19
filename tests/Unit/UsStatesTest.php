<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Tests\Unit;

use OCA\CrewLedger\Service\UsStates;
use PHPUnit\Framework\TestCase;

class UsStatesTest extends TestCase {
	public function testFiftyStatesAndDc(): void {
		$this->assertCount(51, UsStates::NAMES);
		$this->assertSame(array_slice(array_keys(UsStates::NAMES), 0, 5), ['VA', 'MD', 'WV', 'PA', 'DC']);
	}

	public function testValid(): void {
		$this->assertTrue(UsStates::valid('VA'));
		$this->assertTrue(UsStates::valid(' md '));
		$this->assertFalse(UsStates::valid('SH'));
		$this->assertFalse(UsStates::valid('V'));
		$this->assertFalse(UsStates::valid(''));
		$this->assertFalse(UsStates::valid(null));
	}

	public function testSameListAsTheScreens(): void {
		$js = (string)file_get_contents(__DIR__ . '/../../js/crewledger-common.js');
		foreach (UsStates::NAMES as $code => $name) {
			$this->assertStringContainsString("['$code', '$name']", $js);
		}
	}
}
