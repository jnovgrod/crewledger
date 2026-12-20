<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * 0.7.4: office corrections. Each change the office makes to someone's hours (added, changed,
 * removed), with the reason, who and when, and when the person saw it on their phone.
 */
class Version000740Date20261220140000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if (!$schema->hasTable('cl_office_changes')) {
			$t = $schema->createTable('cl_office_changes');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('person_id', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('entry_id', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('action', Types::STRING, ['notnull' => true, 'length' => 16]);
			$t->addColumn('work_date', Types::STRING, ['notnull' => false, 'length' => 10]);
			$t->addColumn('before_data', Types::TEXT, ['notnull' => false]);
			$t->addColumn('after_data', Types::TEXT, ['notnull' => false]);
			$t->addColumn('reason', Types::STRING, ['notnull' => true, 'length' => 255]);
			$t->addColumn('changed_by', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('changed_at', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('seen_at', Types::BIGINT, ['notnull' => false]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['person_id'], 'cl_offchg_person');
			$t->addIndex(['entry_id'], 'cl_offchg_entry');
		}
		return $schema;
	}
}
