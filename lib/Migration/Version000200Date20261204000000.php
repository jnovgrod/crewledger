<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Talk integration: a job's conversation and folder, and each company's crew group and job folder location.
 */
class Version000200Date20261204000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$jobs = $schema->getTable('cl_jobs');
		if (!$jobs->hasColumn('talk_token')) {
			$jobs->addColumn('talk_token', Types::STRING, ['length' => 64, 'notnull' => false]);
		}
		if (!$jobs->hasColumn('folder_path')) {
			$jobs->addColumn('folder_path', Types::STRING, ['length' => 1000, 'notnull' => false]);
		}
		$co = $schema->getTable('cl_companies');
		if (!$co->hasColumn('crew_group')) {
			$co->addColumn('crew_group', Types::STRING, ['length' => 64, 'notnull' => false]);
		}
		if (!$co->hasColumn('jobs_folder')) {
			$co->addColumn('jobs_folder', Types::STRING, ['length' => 255, 'notnull' => false]);
		}
		if (!$co->hasColumn('talk_auto')) {
			$co->addColumn('talk_auto', Types::BOOLEAN, ['notnull' => false, 'default' => false]);
		}
		return $schema;
	}
}
