<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Tests\Unit;

use OCA\CrewLedger\Controller\ReportApiController;
use OCA\CrewLedger\Db\Job;
use OCA\CrewLedger\Service\ReportService;
use OCA\CrewLedger\Service\ReportSheets;
use OCA\CrewLedger\Service\SetupService;
use PHPUnit\Framework\TestCase;

/** 0.5.0 reports: overtime weeks and where the premium goes, job profit, comp classes, periods. Made-up figures. */
class ReportTest extends TestCase {
	public function testMondayOfTheWeek(): void {
		$this->assertSame('2026-11-23', ReportService::monday('2026-11-23'));
		$this->assertSame('2026-11-23', ReportService::monday('2026-11-29'));
		$this->assertSame('2026-11-30', ReportService::monday('2026-11-30'));
		$this->assertSame('2026-12-28', ReportService::monday('2027-01-01'));
	}

	/** 50 h in a week: 30 on job 1, 20 on job 2. */
	private static function week(): array {
		$w = [];
		foreach (['2026-11-23', '2026-11-24', '2026-11-25'] as $d) {
			$w[] = ['person' => 7, 'date' => $d, 'job' => 1, 'hours' => 10.0];
		}
		foreach (['2026-11-26', '2026-11-27'] as $d) {
			$w[] = ['person' => 7, 'date' => $d, 'job' => 2, 'hours' => 10.0];
		}
		return $w;
	}

	public function testOvertimeSpreadByHours(): void {
		$r = ReportService::overtimeWeeks(self::week(), []);
		$this->assertCount(1, $r);
		$this->assertSame(10.0, $r[0]['otHours']);
		$this->assertTrue(abs($r[0]['alloc'][1] - 6.0) < 1e-9);
		$this->assertTrue(abs($r[0]['alloc'][2] - 4.0) < 1e-9);
		$this->assertFalse($r[0]['set']);
		$this->assertSame('2026-11-27', $r[0]['lastDate']);
	}

	public function testOvertimeOnTheHotJob(): void {
		$r = ReportService::overtimeWeeks(self::week(), ['7|2026-11-23' => 2]);
		$this->assertSame([2 => 10.0], $r[0]['alloc']);
		$this->assertSame(2, $r[0]['choice']);
		$this->assertTrue($r[0]['set']);
	}

	public function testOvertimePickedSpread(): void {
		$r = ReportService::overtimeWeeks(self::week(), ['7|2026-11-23' => null]);
		$this->assertTrue($r[0]['set']);
		$this->assertNull($r[0]['choice']);
		$this->assertCount(2, $r[0]['alloc']);
	}

	public function testOvertimeOnAJobNotWorkedThatWeekIsSpread(): void {
		$r = ReportService::overtimeWeeks(self::week(), ['7|2026-11-23' => 99]);
		$this->assertNull($r[0]['choice']);
		$this->assertTrue(abs($r[0]['alloc'][1] - 6.0) < 1e-9);
	}

	public function testNoOvertimeAtFortyAndWeeksApart(): void {
		$w = self::week();
		$w[] = ['person' => 7, 'date' => '2026-11-30', 'job' => 1, 'hours' => 12.0];
		$r = ReportService::overtimeWeeks(array_slice($w, 0, 4) + [], []);
		$this->assertSame([], $r);
		$r = ReportService::overtimeWeeks($w, []);
		$this->assertCount(1, $r, 'the 12 h on the next Monday is a new week');
	}

	public function testProfitByHand(): void {
		$p = ReportService::profit(['sold' => 10000.0, 'budgetHours' => 40.0, 'targetMargin' => 0.25, 'hours' => 30.0, 'labor' => 1000.0, 'ot' => 100.0, 'materials' => 1200.0, 'committed' => 500.0]);
		$this->assertSame(2300.0, $p['cost']);
		$this->assertSame(7700.0, $p['contribution']);
		$this->assertSame(0.77, $p['margin']);
		$this->assertSame(0.52, $p['marginVsTarget']);
		$this->assertSame(256.67, $p['perHour']);
		$this->assertSame(-10.0, $p['hoursOver']);
		$this->assertSame(7200.0, $p['contributionAfterCommitted']);
	}

	public function testProfitWithoutSoldValue(): void {
		$p = ReportService::profit(['sold' => null, 'budgetHours' => null, 'targetMargin' => null, 'hours' => 0.0, 'labor' => 0.0, 'ot' => 0.0, 'materials' => 50.0, 'committed' => 0.0]);
		$this->assertNull($p['contribution']);
		$this->assertNull($p['margin']);
		$this->assertNull($p['perHour']);
		$this->assertNull($p['hoursOver']);
		$this->assertSame(50.0, $p['cost']);
	}

	public function testCompClassShopAndSite(): void {
		$this->assertSame('5040', ReportService::compClass('3620', '5040', 'site'));
		$this->assertSame('3620', ReportService::compClass('3620', '5040', 'shop'));
		$this->assertSame('3620', ReportService::compClass('3620', '', 'site'));
		$this->assertSame('5040', ReportService::compClass(null, ' 5040 ', 'shop'));
		$this->assertNull(ReportService::compClass('', null, 'site'));
	}

	public function testIntercompany(): void {
		$cos = [1 => ['name' => 'Alpha Steel Works', 'code' => 'AS'], 2 => ['name' => 'Beta Builders Inc', 'code' => 'BE']];
		$this->assertTrue(ReportService::isIntercompany('BETA BUILDERS INC', 1, $cos));
		$this->assertTrue(ReportService::isIntercompany('BE inv 99-101', 1, $cos));
		$this->assertFalse(ReportService::isIntercompany('Beta Builders Inc', 2, $cos), 'its own name isn’t intercompany');
		$this->assertFalse(ReportService::isIntercompany('Best Electric', 1, $cos));
		$this->assertFalse(ReportService::isIntercompany('', 1, $cos));
	}

	public function testPeriods(): void {
		$p = ReportService::periods(2026, ['2026-07-01', '2025-07-01', '2026-07-01', '2027-07-01'], '2026-12-12');
		$this->assertSame(['Q1 2026', '2026-01-01', '2026-03-31'], [$p[0]['label'], $p[0]['from'], $p[0]['to']]);
		$this->assertSame('2026-12-31', $p[3]['to']);
		$policy = array_values(array_filter($p, fn ($x) => $x['kind'] === 'policy'));
		$this->assertCount(2, $policy, 'a renewal in the future isn’t offered yet');
		$this->assertSame(['2025-07-01', '2026-06-30'], [$policy[0]['from'], $policy[0]['to']]);
		$this->assertSame(['2026-07-01', '2027-06-30'], [$policy[1]['from'], $policy[1]['to']]);
	}

	public function testClosedDate(): void {
		$j = new Job();
		$j->setStatus('closed');
		SetupService::closedDate($j, 'open', '2026-12-12');
		$this->assertSame('2026-12-12', $j->getClosedAt());
		SetupService::closedDate($j, 'closed', '2026-12-20');
		$this->assertSame('2026-12-12', $j->getClosedAt(), 'saving a closed job again keeps the day');
		$j->setStatus('open');
		SetupService::closedDate($j, 'closed', '2026-12-21');
		$this->assertNull($j->getClosedAt());
		$n = new Job();
		$n->setStatus('closed');
		SetupService::closedDate($n, null, '2026-12-12');
		$this->assertNull($n->getClosedAt(), 'a job loaded already closed gets no date');
	}

	public function testFileNamePart(): void {
		$this->assertSame('AB', ReportSheets::namePart('A/B'));
		$this->assertSame('report', ReportSheets::namePart('#?!'));
	}

	/** 0.8.8: dashboard report is in the staff-visible list and report registry. */
	public function testDashboardInStaffConstant(): void {
		$this->assertContains('dashboard', ReportApiController::STAFF);
		$this->assertContains('profit', ReportApiController::STAFF);
		$this->assertNotContains('labor', ReportApiController::STAFF, 'labor cost stays manager-only');
		$this->assertNotContains('comp', ReportApiController::STAFF, 'workers comp stays manager-only');
	}

	public function testDashboardReportMetadata(): void {
		$r = new \ReflectionClass(ReportApiController::class);
		$reports = $r->getConstant('REPORTS');
		$this->assertArrayHasKey('dashboard', $reports);
		[$needsRates, $folder, $title] = $reports['dashboard'];
		$this->assertFalse($needsRates, 'dashboard does not need pay rates');
		$this->assertNull($folder, 'dashboard has no export folder');
		$this->assertSame('Job dashboard', $title);
	}

	/** 0.8.8: profit() edge cases relevant to the dashboard progress bars. */
	public function testProfitZeroBudgetHours(): void {
		$p = ReportService::profit(['sold' => 5000.0, 'budgetHours' => 0.0, 'targetMargin' => null, 'hours' => 10.0, 'labor' => 400.0, 'ot' => 0.0, 'materials' => 200.0, 'committed' => 0.0]);
		$this->assertSame(10.0, $p['hoursOver'], 'hours over is total hours when budget is zero');
		$this->assertSame(600.0, $p['cost']);
		$this->assertSame(4400.0, $p['contribution']);
	}

	public function testProfitNoLabor(): void {
		$p = ReportService::profit(['sold' => 8000.0, 'budgetHours' => 20.0, 'targetMargin' => 0.30, 'hours' => 0.0, 'labor' => 0.0, 'ot' => 0.0, 'materials' => 3000.0, 'committed' => 1000.0]);
		$this->assertSame(3000.0, $p['cost']);
		$this->assertSame(5000.0, $p['contribution']);
		$this->assertSame(0.625, $p['margin']);
		$this->assertSame(0.325, $p['marginVsTarget']);
		$this->assertSame(-20.0, $p['hoursOver'], 'negative: 20 hours under budget');
		$this->assertSame(4000.0, $p['contributionAfterCommitted']);
	}
}
