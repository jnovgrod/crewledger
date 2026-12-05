<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Quotes: quote fields on jobs, each company's quote numbering and folder settings,
 * and a counter table so every company hands out one number sequence per year.
 */
class Version000300Date20261205000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		$jobs = $schema->getTable('cl_jobs');
		$add = [
			'due_date' => [Types::STRING, ['length' => 10, 'notnull' => false]],
			'estimator_id' => [Types::BIGINT, ['notnull' => false]],
			// fab | mach | mix | field (quotes and jobs)
			'work_type' => [Types::STRING, ['length' => 16, 'notnull' => false]],
			'created_at' => [Types::BIGINT, ['notnull' => false]],
		];
		foreach ($add as $col => [$type, $opts]) {
			if (!$jobs->hasColumn($col)) {
				$jobs->addColumn($col, $type, $opts);
			}
		}

		$co = $schema->getTable('cl_companies');
		$add = [
			'quote_prefix' => [Types::STRING, ['length' => 4, 'notnull' => false]],
			'quotes_folder' => [Types::STRING, ['length' => 255, 'notnull' => false]],
			'estimate_template' => [Types::STRING, ['length' => 512, 'notnull' => false]],
			'quote_subfolders' => [Types::STRING, ['length' => 255, 'notnull' => false]],
		];
		foreach ($add as $col => [$type, $opts]) {
			if (!$co->hasColumn($col)) {
				$co->addColumn($col, $type, $opts);
			}
		}

		if (!$schema->hasTable('cl_counters')) {
			$t = $schema->createTable('cl_counters');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('company_id', Types::BIGINT);
			// quote (later: job)
			$t->addColumn('kind', Types::STRING, ['length' => 16]);
			$t->addColumn('year', Types::INTEGER);
			// the next number to hand out
			$t->addColumn('next_value', Types::INTEGER, ['default' => 1]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['company_id', 'kind', 'year'], 'cl_counter_key');
		}
		return $schema;
	}
}
