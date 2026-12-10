<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Tests\Unit;

use OCA\CrewLedger\Db\Benefit;
use OCA\CrewLedger\Service\BenefitService;
use PHPUnit\Framework\TestCase;

/** 0.4.8: benefit value per hour, annualized over hours worked (29 CFR 5.25). Made-up figures. */
class BenefitTest extends TestCase {
	private static function base(): array {
		return ['payPerHour' => 30.0, 'paidHours' => 2080.0, 'ptoHours' => 80.0, 'holidayHours' => 64.0, 'expectedHours' => null,
			'person' => [
				['kind' => 'health', 'name' => 'Health', 'method' => 'month', 'amount' => 600.0],
				['kind' => 'retirement', 'name' => '401(k)', 'method' => 'pct', 'amount' => 4.0],
			],
			'company' => [
				['kind' => 'tax', 'name' => 'Payroll taxes', 'method' => 'pct', 'amount' => 7.65],
				['kind' => 'comp', 'name' => 'Workers comp', 'method' => 'pct', 'amount' => 6.0],
			]];
	}

	public function testWorkedByHand(): void {
		$r = BenefitService::compute(self::base());
		// Hours worked = 2080 paid − 80 PTO − 64 holidays.
		$this->assertSame(1936.0, $r['workedHours']);
		// Health 7,200 + 401(k) 4% of 62,400 = 2,496 + PTO 80 × 30 = 2,400 + holidays 64 × 30 = 1,920 = 14,016.
		$this->assertSame(14016.0, $r['fringeAnnual']);
		$this->assertSame(7.24, $r['fringePerHour']);
		// Job cost: wages 62,400 (PTO and holidays inside) + other benefits 9,696 + taxes and comp 13.65% of wages 8,517.60.
		$this->assertSame(8517.6, $r['burdenAnnual']);
		$this->assertSame(41.64, $r['jobCostPerHour']);
		$labels = array_column($r['items'], 'fringe', 'label');
		$this->assertTrue($labels['PTO (vacation and sick)']);
		$this->assertFalse($labels['Payroll taxes'], 'payroll taxes never count as fringe');
	}

	public function testHealthGoesUp(): void {
		$in = self::base();
		$in['person'][0]['amount'] = 720.0;
		$r = BenefitService::compute($in);
		// 15,456 over 1,936 hours.
		$this->assertSame(7.98, $r['fringePerHour']);
	}

	public function testTypedHoursAndOtherMethods(): void {
		$in = self::base();
		$in['expectedHours'] = 1500.0;
		$in['person'] = [['kind' => 'life', 'name' => 'Life', 'method' => 'year', 'amount' => 300.0], ['kind' => 'other', 'name' => 'Training', 'method' => 'hour', 'amount' => 0.25]];
		$in['ptoHours'] = 0.0;
		$in['holidayHours'] = 0.0;
		$in['company'] = [];
		$r = BenefitService::compute($in);
		$this->assertSame(1500.0, $r['workedHours']);
		$this->assertTrue($r['workedTyped']);
		// 300 / 1500 = 0.20, plus 0.25 per hour worked.
		$this->assertSame(0.45, $r['fringePerHour']);
	}

	public function testSalary(): void {
		$in = self::base();
		$in['payPerHour'] = 65000 / 2080;
		$in['person'] = [];
		$in['company'] = [];
		$r = BenefitService::compute($in);
		$this->assertSame(65000.0, $r['wagesAnnual']);
		// PTO and holidays only: 144 h × 31.25 = 4,500 over 1,936 h.
		$this->assertSame(2.32, $r['fringePerHour']);
	}

	public function testInForce(): void {
		$mk = function (int $id, string $name, string $from, string $amt): Benefit {
			$b = new Benefit();
			$b->setId($id);
			$b->setKind('health');
			$b->setName($name);
			$b->setMethod('month');
			$b->setAmount($amt);
			$b->setEffectiveFrom($from);
			return $b;
		};
		$list = [$mk(1, 'Plan A', '2099-01-01', '600'), $mk(2, 'plan a', '2099-06-01', '720'), $mk(3, 'Dental', '2099-01-01', '40'), $mk(4, 'Dental', '2099-09-01', '0')];
		$may = BenefitService::inForce($list, '2099-05-31');
		$this->assertCount(2, $may);
		$this->assertSame('600', $may[0]->getAmount());
		$jul = BenefitService::inForce($list, '2099-07-01');
		$this->assertSame('720', $jul[0]->getAmount(), 'same name (any capitals) replaces from its date');
		$this->assertCount(1, BenefitService::inForce($list, '2099-10-01'), 'amount 0 = stopped');
		$this->assertCount(0, BenefitService::inForce($list, '2098-12-31'));
	}

	public function testOnTrack(): void {
		$this->assertNull(BenefitService::onTrack(200, '2099-02-01'));
		// 1 Jan to 30 Jun 2099 = 181 days; 900 h → 900 × 365 / 181.
		$this->assertSame(1814.9, BenefitService::onTrack(900, '2099-06-30'));
		// Counted from the first day in CrewLedger when that's later: 1 May to 30 Jun = 61 days.
		$this->assertSame(round(300 * 365 / 61, 1), BenefitService::onTrack(300, '2099-06-30', '2099-05-01'));
		$this->assertNull(BenefitService::onTrack(300, '2099-06-30', '2099-06-01'));
	}
}
