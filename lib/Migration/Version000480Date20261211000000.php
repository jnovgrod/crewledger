<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * 0.4.8: benefit costs per person and company job-cost costs (effective-dated lines), the
 * company's paid holiday hours, a person's expected hours worked, and the Supervisor setting.
 */
class Version000480Date20261211000000 extends SimpleMigrationStep {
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
		$add('cl_companies', [
			'holiday_hours' => [Types::DECIMAL, ['precision' => 6, 'scale' => 2]],
			'paid_hours' => [Types::DECIMAL, ['precision' => 6, 'scale' => 2]],
		]);
		$add('cl_people', [
			'expected_hours' => [Types::DECIMAL, ['precision' => 6, 'scale' => 2]],
			'supervisor' => [Types::BOOLEAN, ['default' => false]],
		]);
		if (!$schema->hasTable('cl_benefits')) {
			$t = $schema->createTable('cl_benefits');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			// person: a benefit for one person (fringe); company: a job-cost cost for everyone at a company (not fringe)
			$t->addColumn('scope', Types::STRING, ['notnull' => true, 'length' => 8]);
			$t->addColumn('person_id', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('company_id', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('kind', Types::STRING, ['notnull' => true, 'length' => 16]);
			$t->addColumn('name', Types::STRING, ['notnull' => true, 'length' => 64]);
			// month | year | pct | hour
			$t->addColumn('method', Types::STRING, ['notnull' => true, 'length' => 8]);
			$t->addColumn('amount', Types::DECIMAL, ['notnull' => true, 'precision' => 12, 'scale' => 4]);
			$t->addColumn('effective_from', Types::STRING, ['notnull' => true, 'length' => 10]);
			$t->addColumn('note', Types::STRING, ['notnull' => false, 'length' => 500]);
			$t->addColumn('created_by', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('updated_by', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('updated_at', Types::BIGINT, ['notnull' => false]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['person_id'], 'cl_ben_person');
			$t->addIndex(['company_id'], 'cl_ben_company');
		}
		return $schema;
	}
}
