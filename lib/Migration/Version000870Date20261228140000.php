<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * CL-007: Split the single isApprover flag into three roles.
 *
 * is_tc_approver  Approves timecards (time review, approve, send back, office corrections).
 * is_payroll_mgr  Manages payroll (close/reopen periods, signoffs, PTO rates, pay reports).
 * is_administrator  Administers people, companies, import/export, counters, chat sync.
 *
 * Data migration: existing approvers get all three flags set.
 */
class Version000870Date20261228140000 extends SimpleMigrationStep {
	public function __construct(private IDBConnection $db) {
	}

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$t = $schema->getTable('cl_people');

		if (!$t->hasColumn('is_tc_approver')) {
			$t->addColumn('is_tc_approver', Types::BOOLEAN, ['notnull' => false, 'default' => false]);
		}
		if (!$t->hasColumn('is_payroll_mgr')) {
			$t->addColumn('is_payroll_mgr', Types::BOOLEAN, ['notnull' => false, 'default' => false]);
		}
		if (!$t->hasColumn('is_administrator')) {
			$t->addColumn('is_administrator', Types::BOOLEAN, ['notnull' => false, 'default' => false]);
		}

		return $schema;
	}

	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		// Copy is_approver into the three new columns so existing approvers keep all rights.
		$this->db->executeStatement(
			'UPDATE `*PREFIX*cl_people` SET `is_tc_approver` = `is_approver`, `is_payroll_mgr` = `is_approver`, `is_administrator` = `is_approver`'
		);
	}
}
