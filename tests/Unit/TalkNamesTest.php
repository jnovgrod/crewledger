<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Tests\Unit;

use OCA\CrewLedger\Db\Job;
use OCA\CrewLedger\Service\TalkService;
use PHPUnit\Framework\TestCase;

class TalkNamesTest extends TestCase {
	private function job(string $number, ?string $customer, ?string $desc): Job {
		$j = new Job();
		$j->setNumber($number);
		$j->setCustomer($customer);
		$j->setDescription($desc);
		return $j;
	}

	public function testRoomName(): void {
		$this->assertSame('8861 · IMSC · HE10108rA qty 36', TalkService::roomName($this->job('8861', 'IMSC', 'HE10108rA qty 36')));
		$this->assertSame('0010 · Office', TalkService::roomName($this->job('0010', null, 'Office')));
	}

	public function testFolderNamesAreSafe(): void {
		$this->assertSame('8861 IMSC', TalkService::folderName($this->job('8861', 'IMSC', null)));
		$this->assertSame('26-099 Trex A B', TalkService::folderName($this->job('26-099', 'Trex/A:B', null)));
		$this->assertSame('1 x', TalkService::folderName($this->job('1', '../x', null)));
		$this->assertSame('8861 IMSC - Crew', TalkService::crewFolderName($this->job('8861', 'IMSC', null)));
	}
}
