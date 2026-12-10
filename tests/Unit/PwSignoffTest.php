<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Tests\Unit;

use OCA\CrewLedger\Db\Company;
use OCA\CrewLedger\Db\Job;
use OCA\CrewLedger\Db\PwRate;
use OCA\CrewLedger\Export\PdfWriter;
use OCA\CrewLedger\Service\PwService;
use OCA\CrewLedger\Service\SignoffService;
use PHPUnit\Framework\TestCase;

/** 0.4.6: prevailing-wage shortfall and rate dates, sales rep jobs, the PDF writer. All data made up. */
class PwSignoffTest extends TestCase {
	public function testShortfall(): void {
		$s = PwService::shortfall(32.0, 10.0, 30.0, 5.0);
		$this->assertSame(42.0, $s['required']);
		$this->assertSame(7.0, $s['short']);
		$this->assertTrue($s['belowBase']);
		// Pay above base covers fringe.
		$this->assertSame(0.0, PwService::shortfall(32.0, 10.0, 42.0, 0.0)['short']);
		// Benefits can't make up for pay below base.
		$this->assertSame(2.0, PwService::shortfall(30.0, 12.0, 28.0, 20.0)['short']);
	}

	public function testRateFor(): void {
		$mk = function (string $class, ?string $from, string $base): PwRate {
			$r = new PwRate();
			$r->setClassification($class);
			$r->setEffectiveFrom($from);
			$r->setBase($base);
			return $r;
		};
		$list = [$mk('Ironworker', null, '30.00'), $mk('Ironworker', '2099-06-01', '31.00'), $mk('Laborer', null, '20.00')];
		$this->assertSame('30.00', PwService::rateFor($list, 'ironworker ', '2099-05-31')->getBase());
		$this->assertSame('31.00', PwService::rateFor($list, 'Ironworker', '2099-06-01')->getBase());
		$this->assertNull(PwService::rateFor($list, 'Millwright', '2099-06-01'));
		$this->assertNull(PwService::rateFor($list, null, '2099-06-01'));
	}

	public function testRepJobs(): void {
		$c = new Company();
		$c->setId(1);
		$c->setSalesRefPrefix('sp');
		$j = function (string $number, bool $tick = false, int $co = 1, string $kind = 'job'): Job {
			$x = new Job();
			$x->setCompanyId($co);
			$x->setNumber($number);
			$x->setKind($kind);
			$x->setSalesRep($tick);
			return $x;
		};
		$this->assertTrue(SignoffService::isRepJob($j('SP99-123'), $c));
		$this->assertTrue(SignoffService::isRepJob($j('5100', true), $c));
		$this->assertFalse(SignoffService::isRepJob($j('5100'), $c));
		$this->assertFalse(SignoffService::isRepJob($j('SP99-123', false, 2), $c));
		$this->assertFalse(SignoffService::isRepJob($j('SP99-123', false, 1, 'quote'), $c));
		$this->assertSame('Sales rep', SignoffService::repName($c));
	}

	public function testPdf(): void {
		$lines = PdfWriter::wrap('one two three four five six seven eight nine ten', 10, 60);
		$this->assertTrue(count($lines) > 1);
		foreach ($lines as $l) {
			$this->assertTrue(PdfWriter::width($l, 10) <= 60.0);
		}
		$p = new PdfWriter();
		$p->text(40, 40, 'a (b) c\\ – “d”');
		$out = $p->toString();
		$this->assertTrue(str_starts_with($out, '%PDF-1.4'));
		$this->assertStringContainsString('(a \\(b\\) c\\\\ - "d") Tj', $out);
		$this->assertTrue(str_ends_with($out, "%%EOF\n"));
	}
}
