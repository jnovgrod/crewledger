<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Tests\Unit;

use OCA\CrewLedger\Db\Company;
use OCA\CrewLedger\Db\Job;
use OCA\CrewLedger\Service\EntryRules;
use OCA\CrewLedger\Service\JobCode;
use PHPUnit\Framework\TestCase;

/** 0.4.2: job codes, full references, where the work was done. Made-up lists and numbers. */
class JobCodeTest extends TestCase {
	private function company(): Company {
		$c = new Company();
		$c->setJobCodes("AA = Alpha work; BB = Beta work\nCC: Gamma");
		$c->setStateCodes('XX = 1; YY = 2');
		$c->setLocalityCodes('1 = Northtown City; 2 = South County');
		$c->setShopPlace('Hometown');
		$c->setShopState('XX');
		return $c;
	}

	private function job(?string $code, ?string $state = null, ?string $county = null): Job {
		$j = new Job();
		$j->setNumber('99-095');
		$j->setJobCode($code);
		$j->setSiteState($state);
		$j->setSiteCounty($county);
		return $j;
	}

	public function testLists(): void {
		$this->assertSame(['AA' => 'Alpha work', 'BB' => 'Beta work', 'CC' => 'Gamma'], JobCode::codes($this->company()->getJobCodes()));
		$this->assertSame(['xx' => '1', 'yy' => '2'], JobCode::numbers('XX = 1; YY = 2'));
		$this->assertSame(['northtown city' => '1', 'south county' => '2'], JobCode::numbers('1 = Northtown City; 2 = South County'));
		$this->assertSame(['Northtown City', 'South County'], JobCode::names('1 = Northtown City; 2 = South County'));
		$this->assertSame([], JobCode::codes(null));
	}

	public function testReference(): void {
		$c = $this->company();
		$this->assertSame('99-095-AA-12', JobCode::reference($this->job('AA', 'XX', 'South County'), $c));
		$this->assertSame('99-095-BB-20', JobCode::reference($this->job('BB', 'YY', null), $c));
		$this->assertSame('99-095-BB-00', JobCode::reference($this->job('BB', null, 'Elsewhere'), $c));
		$this->assertSame('99-095-AA-11', JobCode::reference($this->job('aa', 'xx', 'northtown city'), $c));
		$this->assertNull(JobCode::reference($this->job(null, 'XX'), $c));
		$this->assertSame('99-095-AA', JobCode::reference($this->job('AA', 'XX'), new Company()));
	}

	public function testStripReference(): void {
		$this->assertSame('99-095', JobCode::stripReference('99-095-AA-12'));
		$this->assertSame('99-051', JobCode::stripReference('99-051-BB-20'));
		$this->assertSame('99-074', JobCode::stripReference('99-074-AA'));
		$this->assertSame('rails', JobCode::stripReference('rails'));
	}

	public function testWhere(): void {
		$home = $this->company();
		$other = new Company();
		$other->setShopPlace('Fieldtown');
		$other->setShopState('YY');
		$j = $this->job('AA');
		$this->assertSame(['Hometown', 'XX'], EntryRules::resolveLocation('shop', $j, $home));
		$this->assertSame(['Fieldtown', 'YY'], EntryRules::resolveLocation('shop', $j, $home, $other));
		$this->assertSame(['Northtown', 'YY'], EntryRules::resolveLocation('site', $j, $home, null, 'Northtown', 'yy'));
		$sited = $this->job('AA', 'XX');
		$sited->setSitePlace('Siteville');
		$this->assertSame(['Siteville', 'XX'], EntryRules::resolveLocation('site', $sited, $home, null, 'Ignored', 'YY'));
	}

	public function testSiteNeedsAState(): void {
		$v = fn (?string $typed) => EntryRules::validate($this->job('AA'), '2099-01-05', 8, 'work', 'site', null, '2099-01-06', false, null, false, $typed);
		$this->assertContains('Type the job site’s town and state (pick the state from the list).', $v(null));
		// 0.7.2: a US state, not any two letters
		$this->assertContains('Type the job site’s town and state (pick the state from the list).', $v('YY'));
		$this->assertSame([], $v('VA'));
	}

	public function testOverheadForBothCompanies(): void {
		$oh = new Job();
		$oh->setKind('overhead');
		$oh->setCompanyId(2);
		$off = new Job();
		$off->setKind('timeoff');
		$off->setCompanyId(2);
		$v = fn (Job $j, bool $multi) => EntryRules::validate($j, '2099-01-05', 8, 'x', 'shop', null, '2099-01-06', false, 1, $multi);
		$this->assertNotEmpty($v($oh, false));
		$this->assertSame([], $v($oh, true));
		$this->assertNotEmpty($v($off, true));
	}

	public function testWhoPays(): void {
		$p = new \OCA\CrewLedger\Db\Person();
		$p->setCompanyId(1);
		$other = new Job();
		$other->setKind('job');
		$other->setCompanyId(2);
		$off = new Job();
		$off->setKind('timeoff');
		$off->setCompanyId(2);
		$this->assertSame(1, EntryRules::payCompanyId($p, $other));
		$p->setMultiCompany(true);
		$this->assertSame(2, EntryRules::payCompanyId($p, $other));
		$this->assertSame(1, EntryRules::payCompanyId($p, $off));
		$this->assertSame(1, EntryRules::payCompanyId($p, null));
	}
}
