<?php
/**
 * SPDX-FileCopyrightText: 2026 Jordan Novgrod
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\CrewLedger\Tests\Unit;

use OCA\CrewLedger\Db\Job;
use OCA\CrewLedger\Service\JobName;
use PHPUnit\Framework\TestCase;

class JobNameTest extends TestCase {
	private function job(string $number, string $kind, ?string $customer, ?string $description, ?string $part = null): Job {
		$j = new Job();
		$j->setNumber($number);
		$j->setKind($kind);
		$j->setCustomer($customer);
		$j->setDescription($description);
		$j->setPartNumber($part);
		return $j;
	}

	public function testJobsOfOneCustomerDiffer(): void {
		$this->assertSame('9001 Made-up Co · Tubes', JobName::full($this->job('9001', 'standing', 'Made-up Co', 'Tubes'), 'AB'));
		$this->assertSame('9002 Made-up Co · P-77', JobName::full($this->job('9002', 'standing', 'Made-up Co', null, 'P-77'), 'AB'), 'no description: the part number');
		$this->assertSame('9003 Made-up Co', JobName::full($this->job('9003', 'job', 'Made-up Co', ''), 'AB'));
	}

	public function testOverheadSaysItsCompany(): void {
		$this->assertSame('990 AB Shop', JobName::full($this->job('990', 'overhead', null, 'Shop'), 'AB'));
		$this->assertSame('AB Shop', JobName::what($this->job('990', 'overhead', null, 'AB Shop'), 'AB'), 'not twice');
		$this->assertSame('AB Abrasives', JobName::what($this->job('991', 'overhead', null, 'Abrasives'), 'AB'));
		$this->assertSame('Shop', JobName::what($this->job('990', 'overhead', null, 'Shop')));
	}

	public function testTimeOff(): void {
		$this->assertSame('LWOP Time off without pay', JobName::full($this->job('UNP', 'timeoff', null, 'Time off without pay'), 'AB'));
		$this->assertSame('', JobName::full(null));
	}

	/** 0.8.4: time off without pay may be 0 hours with no note; nothing else may. */
	public function testLwopNeedsNoHoursOrNote(): void {
		$check = fn (string $number, string $kind, float $hours, string $note) => \OCA\CrewLedger\Service\EntryRules::validate($this->job($number, $kind, null, 'x'), '2026-03-02', $hours, $note, 'shop', null, '2026-03-02', false);
		$this->assertSame([], $check('UNP', 'timeoff', 0, ''));
		$this->assertSame([], $check('UNP', 'timeoff', 4, ''));
		$this->assertSame(['Hours must be from 0 to 24.'], $check('UNP', 'timeoff', -1, ''));
		$this->assertCount(2, $check('VAC', 'timeoff', 0, ''));
		$this->assertCount(2, $check('HOL', 'timeoff', 0, ''));
		$this->assertCount(2, $check('9001', 'standing', 0, ''));
		$this->assertCount(2, $check('UNP', 'overhead', 0, ''), 'a work code with that number is still work');
	}
}
