<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Tests\Unit;

use OCA\CrewLedger\Service\SupplierMail;
use PHPUnit\Framework\TestCase;

class SupplierMailTest extends TestCase {
	public function testAddresses(): void {
		$this->assertSame(['a@example.com', 'b@example.com'], SupplierMail::addresses(" a@example.com; b@example.com,\nA@example.com "));
		$this->assertSame([], SupplierMail::addresses('  '));
		$this->assertNull(SupplierMail::addresses('a@example.com, nobody'));
		$this->assertNull(SupplierMail::addresses("a@example.com\r\nBcc: x"));
	}

	public function testPoWording(): void {
		$p = ['kind' => 'po', 'number' => '5100-A', 'company' => 'Test Fab', 'contact' => null, 'me' => 'Ada Example', 'needBy' => null, 'quote' => null];
		[$s, $b] = SupplierMail::wording($p);
		$this->assertSame('Purchase order 5100-A, Test Fab', $s);
		$this->assertSame("Hello,\n\nAttached is our purchase order 5100-A.\n\nPlease reply to confirm you have it and when it will ship.\n\nThank you,\nAda Example\nTest Fab", $b);
		[$s, $b] = SupplierMail::wording(['needBy' => '2027-01-15', 'quote' => 'Q1', 'contact' => 'Pat', 'replaces' => '12/20/2026'] + $p);
		$this->assertSame('Revised purchase order 5100-A, Test Fab', $s);
		$this->assertStringContainsString("Hello Pat,\n\nAttached is our revised purchase order 5100-A. It replaces the one sent on 12/20/2026.\n\nYour quote: Q1\nNeeded by: 01/15/2027\n\n", $b);
		[$s] = SupplierMail::wording(['cancelled' => true] + $p);
		$this->assertTrue(str_starts_with($s, 'Cancelled: '));
	}

	public function testRequestWording(): void {
		[$s, $b] = SupplierMail::wording(['kind' => 'rfq', 'number' => 'job 5100', 'company' => 'Test Fab', 'contact' => '', 'me' => 'Ada', 'needBy' => null, 'lines' => 1]);
		$this->assertSame('Request for quote, job 5100, Test Fab', $s);
		$this->assertStringContainsString('(job 5100, 1 line)', $b);
		$this->assertFalse(str_contains($b, "\n\n\n"));
	}
}
