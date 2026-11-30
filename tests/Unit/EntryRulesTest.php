<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Tests\Unit;

use OCA\CrewLedger\Db\Company;
use OCA\CrewLedger\Db\Job;
use OCA\CrewLedger\Service\EntryRules;
use PHPUnit\Framework\TestCase;

class EntryRulesTest extends TestCase {
	private function job(array $props = []): Job {
		$j = new Job();
		$j->setNumber($props['number'] ?? '1000');
		$j->setKind($props['kind'] ?? 'job');
		$j->setStatus($props['status'] ?? 'open');
		$j->setSitePlace($props['sitePlace'] ?? null);
		$j->setSiteState($props['siteState'] ?? null);
		return $j;
	}

	private function company(): Company {
		$c = new Company();
		$c->setShopPlace('Shopville');
		$c->setShopState('MD');
		return $c;
	}

	public function testValidEntryPasses(): void {
		$this->assertSame([], EntryRules::validate($this->job(), '2026-11-20', 7.5, 'weld frame', 'shop', null, '2026-11-29', false));
	}

	public function testMissingJobAndNote(): void {
		$errors = EntryRules::validate(null, '2026-11-20', 8, '  ', 'shop', null, '2026-11-29', false);
		$this->assertCount(2, $errors);
	}

	public function testFutureDateRejected(): void {
		$this->assertNotEmpty(EntryRules::validate($this->job(), '2026-11-30', 8, 'x', 'shop', null, '2026-11-29', false));
	}

	public function testQuarterHoursOnly(): void {
		$this->assertNotEmpty(EntryRules::validate($this->job(), '2026-11-20', 1.1, 'x', 'shop', null, '2026-11-29', false));
		$this->assertSame([], EntryRules::validate($this->job(), '2026-11-20', 1.25, 'x', 'shop', null, '2026-11-29', false));
		$this->assertNotEmpty(EntryRules::validate($this->job(), '2026-11-20', 0, 'x', 'shop', null, '2026-11-29', false));
		$this->assertNotEmpty(EntryRules::validate($this->job(), '2026-11-20', 24.25, 'x', 'shop', null, '2026-11-29', false));
	}

	public function testSiteNeedsJobSite(): void {
		$this->assertNotEmpty(EntryRules::validate($this->job(), '2026-11-20', 8, 'x', 'site', null, '2026-11-29', false));
		$site = $this->job(['sitePlace' => 'Winchester', 'siteState' => 'VA']);
		$this->assertSame([], EntryRules::validate($site, '2026-11-20', 8, 'x', 'site', null, '2026-11-29', false));
	}

	public function testClosedJobNeedsTagAndGoesPending(): void {
		$closed = $this->job(['status' => 'closed']);
		$this->assertNotEmpty(EntryRules::validate($closed, '2026-11-20', 1, 'x', 'shop', null, '2026-11-29', false));
		$this->assertSame([], EntryRules::validate($closed, '2026-11-20', 1, 'x', 'shop', 'warranty', '2026-11-29', false));
		$this->assertSame('pending_reopen', EntryRules::initialStatus($closed));
		$this->assertSame('submitted', EntryRules::initialStatus($this->job()));
	}

	public function testClosedPeriodRejected(): void {
		$this->assertNotEmpty(EntryRules::validate($this->job(), '2026-11-20', 8, 'x', 'shop', null, '2026-11-29', true));
	}

	public function testLocationResolution(): void {
		$site = $this->job(['sitePlace' => 'Winchester', 'siteState' => 'VA']);
		$this->assertSame(['Shopville', 'MD'], EntryRules::resolveLocation('shop', $site, $this->company()));
		$this->assertSame(['Winchester', 'VA'], EntryRules::resolveLocation('site', $site, $this->company()));
	}

	public function testPeriods(): void {
		$this->assertSame('2026-11-23', EntryRules::weekStart('2026-11-29'));
		$this->assertSame('2026-11-16', EntryRules::periodStart('2026-11-29', '2026-11-16', 14));
		$this->assertSame('2026-11-30', EntryRules::periodStart('2026-12-01', '2026-11-16', 14));
		$this->assertSame('2026-11-02', EntryRules::periodStart('2026-11-10', '2026-11-16', 14));
	}
}
