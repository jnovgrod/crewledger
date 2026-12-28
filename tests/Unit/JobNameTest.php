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
}
