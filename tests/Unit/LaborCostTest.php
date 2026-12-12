<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Tests\Unit;

use OCA\CrewLedger\Service\BenefitService;
use OCA\CrewLedger\Service\LaborCostService;
use PHPUnit\Framework\TestCase;

/** 0.4.9: a worker's labor cost with plan premiums, worked-out payroll taxes, comp classes and spread company costs. Made-up figures. */
class LaborCostTest extends TestCase {
	private static function worker(): array {
		return ['payPerHour' => 30.0, 'paidHours' => 2080.0, 'ptoHours' => 80.0, 'holidayHours' => 64.0, 'expectedHours' => null,
			'person' => [],
			'insurance' => [['label' => 'Health · Family', 'monthly' => LaborCostService::companyShare('pct', 1800.0, 50.0)]],
			'taxes' => [
				['label' => 'Social Security', 'rate' => 6.2, 'base' => 184500.0],
				['label' => 'Medicare', 'rate' => 1.45, 'base' => null],
				['label' => 'FUTA', 'rate' => 0.6, 'base' => 7000.0],
				['label' => 'State unemployment', 'rate' => 2.6, 'base' => 8500.0],
			],
			'comp' => [['label' => 'Shop 3620', 'rate' => 4.0, 'share' => 0.75], ['label' => 'Field 5040', 'rate' => 12.0, 'share' => 0.25]],
			'company' => [['kind' => 'cost', 'name' => 'Safety training', 'method' => 'year', 'amount' => 9680.0]],
			'spreadHours' => 9680.0,
		];
	}

	public function testWorkedByHand(): void {
		$r = BenefitService::compute(self::worker());
		// 2080 − 80 − 64 = 1,936 h worked; wages 30 × 2080 = 62,400.
		$this->assertSame(1936.0, $r['workedHours']);
		$this->assertSame(62400.0, $r['wagesAnnual']);
		// Health: half of 1,800 a month = 10,800 a year; plus PTO 2,400 and holidays 1,920 = 15,120 fringe → 7.81 an hour.
		$this->assertSame(15120.0, $r['fringeAnnual']);
		$this->assertSame(7.81, $r['fringePerHour']);
		// Taxes: SS 3,868.80 + Medicare 904.80 + FUTA 42 (first 7,000) + SUI 221 (first 8,500) = 5,036.60.
		$this->assertSame(5036.6, $r['taxAnnual']);
		// Comp: 62,400 × 75% × 4.00/100 = 1,872 + 62,400 × 25% × 12.00/100 = 1,872.
		$this->assertSame(3744.0, $r['compAnnual']);
		// Company cost 9,680 a year over 9,680 h of everyone's work = $1 an hour → 1,936.
		$this->assertSame(1936.0, $r['costAnnual']);
		// 62,400 + 10,800 + 5,036.60 + 3,744 + 1,936 = 83,916.60 over 1,936 h.
		$this->assertSame(83916.6, $r['loadedAnnual']);
		$this->assertSame(43.35, $r['jobCostPerHour']);
		$this->assertSame(34.5, $r['burdenPct']);
		$groups = array_column($r['items'], 'fringe', 'label');
		$this->assertTrue($groups['Health · Family'], 'the company’s share of health insurance is fringe');
		$this->assertFalse($groups['Social Security']);
		$this->assertFalse($groups['Shop 3620']);
	}

	public function testEmployeePaysASetAmount(): void {
		// EPI style: the employee pays a set amount a month; the company pays the rest.
		$this->assertSame(1550.0, LaborCostService::companyShare('employee', 1800.0, 250.0));
		$this->assertSame(0.0, LaborCostService::companyShare('employee', 200.0, 250.0));
		$this->assertSame(900.0, LaborCostService::companyShare('pct', 1800.0, 50.0));
	}

	public function testWageBaseCaps(): void {
		$in = self::worker();
		$in['payPerHour'] = 200000 / 2080;
		$in['insurance'] = [];
		$in['comp'] = [];
		$in['company'] = [];
		$in['taxes'] = [['label' => 'Social Security', 'rate' => 6.2, 'base' => 184500.0], ['label' => 'Medicare', 'rate' => 1.45, 'base' => null]];
		$r = BenefitService::compute($in);
		$items = array_column($r['items'], 'annual', 'label');
		$this->assertSame(11439.0, $items['Social Security']);
		$this->assertSame(2900.0, $items['Medicare']);
	}

	public function testLatestOnDate(): void {
		$mk = function (int $id, string $code, string $from) {
			$c = new \OCA\CrewLedger\Db\CompClass();
			$c->setId($id);
			$c->setCode($code);
			$c->setEffectiveFrom($from);
			return $c;
		};
		$list = [$mk(1, '5040', '2026-01-01'), $mk(2, '5040', '2026-07-01'), $mk(3, '3620', '2026-01-01'), $mk(4, '5040', '2027-01-01')];
		$on = LaborCostService::latest($list, '2026-12-11', fn ($c) => (string)$c->getCode());
		$this->assertSame(2, (int)$on['5040']->getId());
		$this->assertSame(3, (int)$on['3620']->getId());
	}
}
