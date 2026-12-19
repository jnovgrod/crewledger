<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Tests\Unit;

use OCA\CrewLedger\Db\Job;
use OCA\CrewLedger\Service\EntryRules;
use OCA\CrewLedger\Service\WonService;
use PHPUnit\Framework\TestCase;

/** 0.7.1: a week after closing for late time; the customer PO # typed at intake. */
class CleanupTest extends TestCase {
	private static function job(string $status, ?string $closedAt, string $kind = 'job'): Job {
		$j = new Job();
		$j->setKind($kind);
		$j->setStatus($status);
		$j->setClosedAt($closedAt);
		return $j;
	}

	public function testCloseGrace(): void {
		$j = self::job('closed', '2026-12-10');
		$this->assertSame('2026-12-17', EntryRules::closeGraceUntil($j));
		$this->assertFalse(EntryRules::isClosedJob($j, '2026-12-10'), 'the day it closed');
		$this->assertFalse(EntryRules::isClosedJob($j, '2026-12-17'), 'the last day of the week');
		$this->assertTrue(EntryRules::isClosedJob($j, '2026-12-18'), 'the day after');
		$this->assertSame('submitted', EntryRules::initialStatus(self::job('closed', date('Y-m-d'))));
		$this->assertSame('pending_reopen', EntryRules::initialStatus(self::job('closed', '2020-01-01')));
	}

	public function testNoGraceWithoutClosingDate(): void {
		$this->assertTrue(EntryRules::isClosedJob(self::job('closed', null), '2026-12-10'), 'loaded already closed: no week');
		$this->assertNull(EntryRules::closeGraceUntil(self::job('open', '2026-12-10')));
		$this->assertFalse(EntryRules::isClosedJob(self::job('closed', null, 'overhead'), '2026-12-10'), 'only jobs and standing jobs are held');
	}

	public function testPo(): void {
		$this->assertNull(WonService::cleanPo(null));
		$this->assertNull(WonService::cleanPo('   '));
		$this->assertSame('PO 4512-A', WonService::cleanPo(' PO 4512-A '));
		$this->assertFalse(WonService::cleanPo(str_repeat('1', 65)));
	}
}
