<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

class Version000100Date20261130000000 extends SimpleMigrationStep {

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('cl_companies')) {
			$t = $schema->createTable('cl_companies');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('code', Types::STRING, ['length' => 16]);
			$t->addColumn('name', Types::STRING, ['length' => 128]);
			$t->addColumn('shop_place', Types::STRING, ['length' => 128, 'notnull' => false]);
			$t->addColumn('shop_state', Types::STRING, ['length' => 2, 'notnull' => false]);
			$t->addColumn('pay_period_days', Types::SMALLINT, ['default' => 7]);
			$t->addColumn('pay_period_anchor', Types::STRING, ['length' => 10, 'notnull' => false]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['code'], 'cl_comp_code');
		}

		if (!$schema->hasTable('cl_people')) {
			$t = $schema->createTable('cl_people');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('uid', Types::STRING, ['length' => 64, 'notnull' => false]);
			$t->addColumn('email', Types::STRING, ['length' => 255, 'notnull' => false]);
			$t->addColumn('first_name', Types::STRING, ['length' => 64]);
			$t->addColumn('last_name', Types::STRING, ['length' => 64]);
			$t->addColumn('display_name', Types::STRING, ['length' => 128]);
			$t->addColumn('tag', Types::STRING, ['length' => 16, 'notnull' => false]);
			$t->addColumn('company_id', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('role', Types::STRING, ['length' => 64, 'notnull' => false]);
			$t->addColumn('is_foreman', Types::BOOLEAN, ['notnull' => false, 'default' => false]);
			$t->addColumn('pay_type', Types::STRING, ['length' => 32, 'notnull' => false]);
			$t->addColumn('on_payroll', Types::BOOLEAN, ['notnull' => false, 'default' => true]);
			// self | crew | none
			$t->addColumn('entry_mode', Types::STRING, ['length' => 8, 'default' => 'self']);
			$t->addColumn('can_be_crew', Types::BOOLEAN, ['notnull' => false, 'default' => false]);
			$t->addColumn('is_approver', Types::BOOLEAN, ['notnull' => false, 'default' => false]);
			$t->addColumn('active', Types::BOOLEAN, ['notnull' => false, 'default' => true]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['uid'], 'cl_people_uid');
			$t->addIndex(['company_id'], 'cl_people_comp');
		}

		if (!$schema->hasTable('cl_jobs')) {
			$t = $schema->createTable('cl_jobs');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('company_id', Types::BIGINT);
			$t->addColumn('number', Types::STRING, ['length' => 32]);
			// job | standing | quote | overhead | timeoff
			$t->addColumn('kind', Types::STRING, ['length' => 16, 'default' => 'job']);
			// open | closed (jobs), open | won | lost (quotes)
			$t->addColumn('status', Types::STRING, ['length' => 16, 'default' => 'open']);
			$t->addColumn('customer', Types::STRING, ['length' => 128, 'notnull' => false]);
			$t->addColumn('description', Types::STRING, ['length' => 255, 'notnull' => false]);
			$t->addColumn('site_place', Types::STRING, ['length' => 128, 'notnull' => false]);
			$t->addColumn('site_state', Types::STRING, ['length' => 2, 'notnull' => false]);
			$t->addColumn('sales_ref', Types::STRING, ['length' => 32, 'notnull' => false]);
			$t->addColumn('pinned', Types::BOOLEAN, ['notnull' => false, 'default' => false]);
			$t->addColumn('won_job_id', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('prevailing', Types::BOOLEAN, ['notnull' => false, 'default' => false]);
			$t->addColumn('notes', Types::TEXT, ['notnull' => false]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['company_id', 'number'], 'cl_jobs_num');
			$t->addIndex(['status'], 'cl_jobs_status');
		}

		if (!$schema->hasTable('cl_entries')) {
			$t = $schema->createTable('cl_entries');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('person_id', Types::BIGINT);
			$t->addColumn('work_date', Types::STRING, ['length' => 10]);
			$t->addColumn('job_id', Types::BIGINT);
			$t->addColumn('hours', Types::DECIMAL, ['precision' => 6, 'scale' => 2]);
			$t->addColumn('note', Types::STRING, ['length' => 512]);
			// shop | site
			$t->addColumn('location', Types::STRING, ['length' => 8, 'default' => 'shop']);
			$t->addColumn('loc_place', Types::STRING, ['length' => 128, 'notnull' => false]);
			$t->addColumn('loc_state', Types::STRING, ['length' => 2, 'notnull' => false]);
			// submitted | approved | sent_back | pending_reopen
			$t->addColumn('status', Types::STRING, ['length' => 16, 'default' => 'submitted']);
			// added | warranty | rework (only for hours on closed jobs)
			$t->addColumn('tag', Types::STRING, ['length' => 16, 'notnull' => false]);
			$t->addColumn('crew_day_id', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('entered_by', Types::STRING, ['length' => 64, 'notnull' => false]);
			$t->addColumn('created_at', Types::BIGINT, ['default' => 0]);
			$t->addColumn('updated_at', Types::BIGINT, ['default' => 0]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['person_id', 'work_date'], 'cl_ent_person_date');
			$t->addIndex(['job_id'], 'cl_ent_job');
			$t->addIndex(['crew_day_id'], 'cl_ent_crew');
		}

		if (!$schema->hasTable('cl_audit')) {
			$t = $schema->createTable('cl_audit');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('entity', Types::STRING, ['length' => 32]);
			$t->addColumn('entity_id', Types::BIGINT);
			$t->addColumn('action', Types::STRING, ['length' => 32]);
			$t->addColumn('reason', Types::STRING, ['length' => 512, 'notnull' => false]);
			$t->addColumn('uid', Types::STRING, ['length' => 64, 'notnull' => false]);
			$t->addColumn('data', Types::TEXT, ['notnull' => false]);
			$t->addColumn('created_at', Types::BIGINT, ['default' => 0]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['entity', 'entity_id'], 'cl_audit_ent');
		}

		if (!$schema->hasTable('cl_periods')) {
			$t = $schema->createTable('cl_periods');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('company_id', Types::BIGINT);
			$t->addColumn('start_date', Types::STRING, ['length' => 10]);
			$t->addColumn('end_date', Types::STRING, ['length' => 10]);
			// open | closed
			$t->addColumn('status', Types::STRING, ['length' => 8, 'default' => 'open']);
			$t->addColumn('closed_at', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('file_path', Types::STRING, ['length' => 512, 'notnull' => false]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['company_id', 'start_date'], 'cl_per_start');
		}

		return $schema;
	}
}
