<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * 0.4.6 (second part): prevailing-wage details and wage rates per job, each person's prevailing-wage
 * classification, the sales rep's name for the sign-off sheet, and the sign-off sheet on each pay period.
 */
class Version000461Date20261210200000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$add = function (string $table, array $cols) use ($schema): void {
			$t = $schema->getTable($table);
			foreach ($cols as $name => [$type, $opts]) {
				if (!$t->hasColumn($name)) {
					$t->addColumn($name, $type, ['notnull' => false] + $opts);
				}
			}
		};
		$add('cl_jobs', [
			'pw_determination' => [Types::STRING, ['length' => 64]],
			'pw_determination_date' => [Types::STRING, ['length' => 10]],
			'pw_contract' => [Types::STRING, ['length' => 64]],
			'pw_prime' => [Types::STRING, ['length' => 128]],
			// weekly40 (over 40 h a week) | daily8 (over 8 h a day or 40 a week)
			'pw_ot_rule' => [Types::STRING, ['length' => 16]],
		]);
		$add('cl_people', ['pw_class' => [Types::STRING, ['length' => 64]]]);
		$add('cl_companies', ['sales_rep_name' => [Types::STRING, ['length' => 128]]]);
		$add('cl_periods', [
			'signoff_path' => [Types::STRING, ['length' => 1000]],
			'signoff_signed_at' => [Types::BIGINT, []],
			'signoff_signed_by' => [Types::STRING, ['length' => 64]],
			'signoff_scan_path' => [Types::STRING, ['length' => 1000]],
		]);
		if (!$schema->hasTable('cl_pw_rates')) {
			$t = $schema->createTable('cl_pw_rates');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('job_id', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('classification', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('base', Types::DECIMAL, ['notnull' => true, 'precision' => 8, 'scale' => 2]);
			$t->addColumn('fringe', Types::DECIMAL, ['notnull' => true, 'precision' => 8, 'scale' => 2, 'default' => 0]);
			$t->addColumn('effective_from', Types::STRING, ['notnull' => false, 'length' => 10]);
			$t->addColumn('note', Types::STRING, ['notnull' => false, 'length' => 500]);
			$t->addColumn('created_by', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => false]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['job_id'], 'cl_pwr_job');
		}
		return $schema;
	}
}
