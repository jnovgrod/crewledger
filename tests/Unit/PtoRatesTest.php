<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Tests\Unit;

use OCA\CrewLedger\Db\Job;
use OCA\CrewLedger\Db\PayRate;
use OCA\CrewLedger\Service\PayRateService;
use OCA\CrewLedger\Service\PtoService;
use PHPUnit\Framework\TestCase;

/** 0.4.6: PTO balance arithmetic, time-off buckets, pay-rate cost per hour and dates. All data made up. */
class PtoRatesTest extends TestCase {
	private function code(string $kind, string $number): Job {
		$j = new Job();
		$j->setKind($kind);
		$j->setNumber($number);
		return $j;
	}

	public function testBuckets(): void {
		$this->assertSame('pto', PtoService::bucket($this->code('timeoff', 'VAC')));
		$this->assertSame('holiday', PtoService::bucket($this->code('timeoff', 'HOL')));
		$this->assertSame('unpaid', PtoService::bucket($this->code('timeoff', 'unp')));
		$this->assertNull(PtoService::bucket($this->code('overhead', 'VAC')));
		$this->assertNull(PtoService::bucket(null));
	}

	public function testSummarize(): void {
		$s = PtoService::summarize(
			[['kind' => 'allowance', 'hours' => 80.0], ['kind' => 'carryover', 'hours' => 8.0], ['kind' => 'adjust', 'hours' => -2.5]],
			[['hours' => 10.0, 'approved' => true], ['hours' => 4.25, 'approved' => false]]);
		$this->assertSame(85.5, $s['given']);
		$this->assertSame(14.25, $s['used']);
		$this->assertSame(10.0, $s['usedApproved']);
		$this->assertSame(71.25, $s['left']);
		$this->assertFalse($s['over']);
		$over = PtoService::summarize([['kind' => 'allowance', 'hours' => 8.0]], [['hours' => 10.0, 'approved' => false]]);
		$this->assertTrue($over['over']);
		$this->assertSame(-2.0, $over['left']);
		$exact = PtoService::summarize([['kind' => 'allowance', 'hours' => 8.0]], [['hours' => 8.0, 'approved' => true]]);
		$this->assertFalse($exact['over']);
	}

	public function testNotes(): void {
		$ok = PtoService::summarize([['kind' => 'allowance', 'hours' => 40.0]], [['hours' => 10.5, 'approved' => false]]);
		$this->assertSame('PTO left for 2099: 29.5 h of 40 h.', PtoService::noteFor(2099, $ok, true));
		$over = PtoService::summarize([['kind' => 'allowance', 'hours' => 40.0]], [['hours' => 46.0, 'approved' => false]]);
		$this->assertSame('PTO for 2099: you have 0 h left; this puts you 6 h over your 40 h.', PtoService::noteFor(2099, $over, true));
		$none = PtoService::summarize([], [['hours' => 8.0, 'approved' => false]]);
		$this->assertStringContainsString('No PTO hours are entered for you for 2099 yet', PtoService::noteFor(2099, $none, false));
	}

	public function testCostPerHour(): void {
		$this->assertSame(30.5, PayRateService::costPerHour('hourly', 25.0, 5.5));
		$this->assertSame(30.0, PayRateService::costPerHour('salary', 62400.0, null));
		$this->assertSame(32.51, PayRateService::costPerHour('salary', 52000.0, 7.51));
	}

	public function testRateOnDate(): void {
		$mk = function (string $from, string $amount): PayRate {
			$r = new PayRate();
			$r->setEffectiveFrom($from);
			$r->setAmount($amount);
			return $r;
		};
		$list = [$mk('2099-06-01', '27.00'), $mk('2099-01-01', '25.00'), $mk('2100-01-01', '28.00')];
		$this->assertNull(PayRateService::onDate($list, '2098-12-31'));
		$this->assertSame('25.00', PayRateService::onDate($list, '2099-05-31')->getAmount());
		$this->assertSame('27.00', PayRateService::onDate($list, '2099-06-01')->getAmount());
		$this->assertSame('28.00', PayRateService::onDate($list, '2100-03-01')->getAmount());
	}
}
