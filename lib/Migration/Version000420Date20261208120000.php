<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * 0.4.2: job code (type of work, e.g. PM) and site county on jobs and quotes; company code lists; people who work for every company; crew sheets with several
 * lines (each line is a cl_crew_days row; lines of one sheet share sheet_id).
 */
class Version000420Date20261208120000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$jobs = $schema->getTable('cl_jobs');
		if (!$jobs->hasColumn('job_code')) {
			$jobs->addColumn('job_code', Types::STRING, ['notnull' => false, 'length' => 8]);
		}
		if (!$jobs->hasColumn('site_county')) {
			$jobs->addColumn('site_county', Types::STRING, ['notnull' => false, 'length' => 64]);
		}
		$co = $schema->getTable('cl_companies');
		foreach (['job_codes', 'state_codes', 'locality_codes'] as $col) {
			if (!$co->hasColumn($col)) {
				$co->addColumn($col, Types::STRING, ['notnull' => false, 'length' => 1000]);
			}
		}
		$people = $schema->getTable('cl_people');
		if (!$people->hasColumn('multi_company')) {
			$people->addColumn('multi_company', Types::BOOLEAN, ['notnull' => false, 'default' => false]);
		}
		$days = $schema->getTable('cl_crew_days');
		if (!$days->hasColumn('sheet_id')) {
			$days->addColumn('sheet_id', Types::BIGINT, ['notnull' => false]);
			$days->addIndex(['sheet_id'], 'cl_crew_days_sheet');
		}
		return $schema;
	}
}
