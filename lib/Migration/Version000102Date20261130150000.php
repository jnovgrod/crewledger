<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Foreman crew sheets: one per foreman, job and day. Each crew member's hours are entries pointing here.
 */
class Version000102Date20261130150000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if (!$schema->hasTable('cl_crew_days')) {
			$t = $schema->createTable('cl_crew_days');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('foreman_id', Types::BIGINT);
			$t->addColumn('work_date', Types::STRING, ['length' => 10]);
			$t->addColumn('job_id', Types::BIGINT);
			$t->addColumn('location', Types::STRING, ['length' => 8, 'default' => 'site']);
			$t->addColumn('note', Types::STRING, ['length' => 1000, 'notnull' => false]);
			$t->addColumn('lunch', Types::BOOLEAN, ['notnull' => false, 'default' => true]);
			$t->addColumn('weather_delay', Types::BOOLEAN, ['notnull' => false, 'default' => false]);
			// JSON list of {name, kind: owned|rental, hours}
			$t->addColumn('equipment', Types::TEXT, ['notnull' => false]);
			// subs on site, customer requests, change orders
			$t->addColumn('extra_note', Types::STRING, ['length' => 1000, 'notnull' => false]);
			$t->addColumn('entered_by', Types::STRING, ['length' => 64, 'notnull' => false]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('updated_at', Types::BIGINT, ['notnull' => false]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['foreman_id', 'work_date'], 'cl_crew_fore_date');
			$t->addIndex(['work_date'], 'cl_crew_date');
		}
		return $schema;
	}
}
