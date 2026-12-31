<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Tests\Unit;

use OCA\CrewLedger\Service\SetupService;
use PHPUnit\Framework\TestCase;

/** 0.8.9: a setup file's old "isApprover" stands for all three roles of the 0.8.7 role split. Made-up people. */
class SetupRolesTest extends TestCase {
	private const ROLES = ['isTcApprover', 'isPayrollMgr', 'isAdministrator'];

	public function testOldApproverGetsAllThreeRoles(): void {
		foreach ([true, 'true', 'yes', '1', 1, 'on'] as $v) {
			$p = SetupService::approverRoles(['firstName' => 'Ann', 'lastName' => 'Example', 'isApprover' => $v]);
			foreach (self::ROLES as $r) {
				$this->assertTrue($p[$r] ?? null, "$r from isApprover " . var_export($v, true));
			}
		}
	}

	public function testNotAnApproverTakesNothingAway(): void {
		foreach ([false, 'false', 'no', '0', 0, ''] as $v) {
			$p = SetupService::approverRoles(['firstName' => 'Bo', 'isApprover' => $v]);
			foreach (self::ROLES as $r) {
				$this->assertFalse(array_key_exists($r, $p), "$r not set from isApprover " . var_export($v, true));
			}
		}
		$p = SetupService::approverRoles(['firstName' => 'Cy']);
		$this->assertSame(['firstName' => 'Cy'], $p);
	}

	public function testFileWithTheNewRolesIsTakenAsItIs(): void {
		$in = ['firstName' => 'Di', 'isApprover' => true, 'isTcApprover' => true, 'isPayrollMgr' => false];
		$this->assertSame($in, SetupService::approverRoles($in));
		$in = ['firstName' => 'Ed', 'isApprover' => true, 'isAdministrator' => false];
		$this->assertSame($in, SetupService::approverRoles($in));
	}
}
