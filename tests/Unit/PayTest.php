<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Tests\Unit;

use OCA\CrewLedger\Db\Entry;
use OCA\CrewLedger\Db\Job;
use OCA\CrewLedger\Service\ApprovalService;
use PHPUnit\Framework\TestCase;

class PayTest extends TestCase {
	private function job(int $id, string $number, string $kind = 'job'): Job {
		$j = new Job();
		$j->setId($id);
		$j->setNumber($number);
		$j->setKind($kind);
		return $j;
	}

	private function entry(int $jobId, string $date, float $hours, string $state = 'MD', string $loc = 'shop'): Entry {
		$e = new Entry();
		$e->setJobId($jobId);
		$e->setWorkDate($date);
		$e->setHours($hours);
		$e->setLocState($state);
		$e->setLocation($loc);
		return $e;
	}

	public function testOvertimeIsPerWeekAndExcludesTimeOff(): void {
		$jobs = [1 => $this->job(1, '1001'), 2 => $this->job(2, 'VAC', 'timeoff'), 3 => $this->job(3, 'HOL', 'timeoff')];
		$entries = [
			// week of Nov 16: 44 h worked -> 4 OT
			$this->entry(1, '2026-11-16', 11), $this->entry(1, '2026-11-17', 11), $this->entry(1, '2026-11-18', 11), $this->entry(1, '2026-11-19', 11),
			// week of Nov 23: 30 h worked + 10 VAC + 8 HOL -> no OT
			$this->entry(1, '2026-11-23', 10), $this->entry(1, '2026-11-24', 10, 'VA', 'site'), $this->entry(1, '2026-11-25', 10),
			$this->entry(2, '2026-11-26', 10), $this->entry(3, '2026-11-27', 8),
		];
		$t = ApprovalService::payFor($entries, $jobs);
		$this->assertSame(70.0, $t['regular']);
		$this->assertSame(4.0, $t['overtime']);
		$this->assertSame(10.0, $t['vacation']);
		$this->assertSame(8.0, $t['holiday']);
		$this->assertSame(92.0, $t['total']);
		$this->assertSame(['shop' => 0.0, 'site' => 10.0], $t['byState']['VA']);
		$this->assertSame(64.0, $t['byState']['MD']['shop']);
	}
}
