<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Tests\Unit;

use OCA\CrewLedger\Db\Company;
use OCA\CrewLedger\Db\Job;
use OCA\CrewLedger\Export\OdsWriter;
use OCA\CrewLedger\Service\EntryRules;
use PHPUnit\Framework\TestCase;

class SecurityRulesTest extends TestCase {
	private function company(?string $anchor, int $days): Company {
		$c = new Company();
		$c->setId(1);
		$c->setPayPeriodAnchor($anchor);
		$c->setPayPeriodDays($days);
		return $c;
	}

	public function testStrictDates(): void {
		$this->assertSame(true, EntryRules::isDate('2026-11-16'));
		foreach (['20261116', '2026-11-16 00:00', '2026-11-16 +0 day', 'last year', '2026-02-30', '../2026-11-16', ''] as $bad) {
			$this->assertSame(false, EntryRules::isDate($bad));
		}
	}

	public function testPeriodStartsMustLineUp(): void {
		$lt = $this->company('2026-11-02', 14);
		$this->assertSame(true, EntryRules::isPeriodStart('2026-11-16', $lt));
		$this->assertSame(false, EntryRules::isPeriodStart('2026-11-23', $lt));
		$this->assertSame(false, EntryRules::isPeriodStart('20261116', $lt));
	}

	public function testNoAnchorStillLocksWholeWeek(): void {
		$c = $this->company(null, 7);
		$this->assertSame('2026-11-23', EntryRules::companyPeriodStart('2026-11-23', $c));
		$this->assertSame('2026-11-23', EntryRules::companyPeriodStart('2026-11-25', $c));
		$bad = $this->company('2026-11-02', 0);
		$this->assertSame(7, EntryRules::companyDays($bad));
	}

	public function testCleanText(): void {
		$this->assertSame("a\nb", EntryRules::cleanText("  a\x00\x07\nb\x1F ", 50));
		$this->assertSame('abc', EntryRules::cleanText('abcdef', 3));
		$this->assertSame(null, EntryRules::cleanText("\x01 ", 10));
	}

	public function testOverheadStaysWithEmployer(): void {
		$vac = new Job();
		$vac->setCompanyId(2);
		$vac->setNumber('HOL');
		$vac->setKind('timeoff');
		$vac->setStatus('open');
		$this->assertNotEmpty(EntryRules::validate($vac, '2026-11-20', 8, 'Holiday', 'shop', null, '2026-11-29', false, 1));
		$this->assertSame([], EntryRules::validate($vac, '2026-11-20', 8, 'Holiday', 'shop', null, '2026-11-29', false, 2));
		$job = new Job();
		$job->setCompanyId(2);
		$job->setKind('job');
		$job->setStatus('open');
		$this->assertSame([], EntryRules::validate($job, '2026-11-20', 8, 'help erect', 'shop', null, '2026-11-29', false, 1));
	}

	public function testNoteLengthAndNan(): void {
		$job = new Job();
		$job->setKind('job');
		$job->setStatus('open');
		$this->assertNotEmpty(EntryRules::validate($job, '2026-11-20', 8, str_repeat('x', 501), 'shop', null, '2026-11-29', false));
		$this->assertNotEmpty(EntryRules::validate($job, '2026-11-20', NAN, 'x', 'shop', null, '2026-11-29', false));
	}

	public function testOdsSurvivesControlCharacters(): void {
		$w = new OdsWriter();
		$w->addSheet('Detail', [["bad\x00\x0Bnote", '=HYPERLINK("http://x")']]);
		$zip = tempnam(sys_get_temp_dir(), 'odst');
		file_put_contents($zip, $w->toString());
		$z = new \ZipArchive();
		$z->open($zip);
		$xml = (string)$z->getFromName('content.xml');
		$z->close();
		unlink($zip);
		$this->assertSame(true, simplexml_load_string($xml) !== false);
		$this->assertSame(false, str_contains($xml, 'table:formula'));
	}
}
