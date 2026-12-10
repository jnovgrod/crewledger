<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Migration;

use Closure;
use OCA\CrewLedger\Service\PtoService;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * 0.4.6: PTO hours per person and year (vacation and sick in one balance), pay rates and benefit
 * value per hour (effective-dated, seen only by people ticked "Sees pay rates"), and an unpaid
 * time-off code (UNP) at every company that has the VAC code.
 */
class Version000460Date20261210180000 extends SimpleMigrationStep {
	public function __construct(
		private IDBConnection $db,
	) {
	}

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$people = $schema->getTable('cl_people');
		if (!$people->hasColumn('sees_rates')) {
			$people->addColumn('sees_rates', Types::BOOLEAN, ['notnull' => false, 'default' => false]);
		}
		if (!$schema->hasTable('cl_pto')) {
			$t = $schema->createTable('cl_pto');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('person_id', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('year', Types::INTEGER, ['notnull' => true]);
			// allowance | carryover | adjust
			$t->addColumn('kind', Types::STRING, ['notnull' => true, 'length' => 16]);
			$t->addColumn('hours', Types::DECIMAL, ['notnull' => true, 'precision' => 7, 'scale' => 2]);
			$t->addColumn('note', Types::STRING, ['notnull' => false, 'length' => 500]);
			$t->addColumn('created_by', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => false]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['person_id', 'year'], 'cl_pto_person_year');
		}
		if (!$schema->hasTable('cl_pay_rates')) {
			$t = $schema->createTable('cl_pay_rates');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('person_id', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('effective_from', Types::STRING, ['notnull' => true, 'length' => 10]);
			// hourly | salary
			$t->addColumn('pay_type', Types::STRING, ['notnull' => true, 'length' => 16]);
			// dollars per hour, or dollars per year for salary
			$t->addColumn('amount', Types::DECIMAL, ['notnull' => true, 'precision' => 12, 'scale' => 2]);
			$t->addColumn('benefit_per_hour', Types::DECIMAL, ['notnull' => false, 'precision' => 8, 'scale' => 2]);
			$t->addColumn('note', Types::STRING, ['notnull' => false, 'length' => 500]);
			$t->addColumn('created_by', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('updated_by', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('updated_at', Types::BIGINT, ['notnull' => false]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['person_id', 'effective_from'], 'cl_rate_person_from');
		}
		return $schema;
	}

	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$n = PtoService::addUnpaidCodes($this->db, time());
		if ($n > 0) {
			$output->info("Added the unpaid time-off code (UNP) at {$n} companies.");
		}
	}
}
