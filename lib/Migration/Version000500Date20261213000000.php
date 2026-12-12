<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * 0.5.0 reports: the day a job was closed (job profit picks jobs closed in a date range), a note
 * kept with a typed sold value / hour budget / target margin, and where each week's overtime
 * premium is charged (one job, or spread over that week's jobs).
 */
class Version000500Date20261213000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$t = $schema->getTable('cl_jobs');
		if (!$t->hasColumn('closed_at')) {
			// YYYY-MM-DD; empty for jobs closed before 0.5.0 (reports then use the last activity)
			$t->addColumn('closed_at', Types::STRING, ['notnull' => false, 'length' => 10]);
		}
		if (!$t->hasColumn('budget_note')) {
			$t->addColumn('budget_note', Types::STRING, ['notnull' => false, 'length' => 500]);
		}
		if (!$schema->hasTable('cl_ot_weeks')) {
			$t = $schema->createTable('cl_ot_weeks');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('person_id', Types::BIGINT, ['notnull' => true]);
			// Monday of the week
			$t->addColumn('week_start', Types::STRING, ['notnull' => true, 'length' => 10]);
			// the job that takes the week's overtime premium; empty = spread over the week's jobs
			$t->addColumn('job_id', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('set_by', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('set_at', Types::BIGINT, ['notnull' => false]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['person_id', 'week_start'], 'cl_otw_person_week');
		}
		return $schema;
	}
}
