<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * 0.4.3: the date someone who works for both companies starts being paid by each; people who may start
 * quotes from the field; each company's Quoting overhead code; who started a quote.
 */
class Version000430Date20261209120000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$people = $schema->getTable('cl_people');
		if (!$people->hasColumn('multi_company_from')) {
			$people->addColumn('multi_company_from', Types::STRING, ['notnull' => false, 'length' => 10]);
		}
		if (!$people->hasColumn('start_quotes')) {
			$people->addColumn('start_quotes', Types::BOOLEAN, ['notnull' => false, 'default' => false]);
		}
		$co = $schema->getTable('cl_companies');
		if (!$co->hasColumn('quoting_code')) {
			$co->addColumn('quoting_code', Types::STRING, ['notnull' => false, 'length' => 32]);
		}
		$jobs = $schema->getTable('cl_jobs');
		if (!$jobs->hasColumn('started_by')) {
			$jobs->addColumn('started_by', Types::BIGINT, ['notnull' => false]);
		}
		return $schema;
	}
}
