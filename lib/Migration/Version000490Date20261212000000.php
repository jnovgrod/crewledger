<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * 0.4.9 labor cost: workers' comp classes and rates, insurance plans with tier premiums, who is on
 * which plan, employer payroll tax figures per year, and each person's shop and field comp classes.
 */
class Version000490Date20261212000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$t = $schema->getTable('cl_people');
		foreach (['comp_shop' => [Types::STRING, ['length' => 16]], 'comp_field' => [Types::STRING, ['length' => 16]], 'site_share' => [Types::DECIMAL, ['precision' => 5, 'scale' => 2]]] as $n => [$type, $o]) {
			if (!$t->hasColumn($n)) {
				$t->addColumn($n, $type, ['notnull' => false] + $o);
			}
		}
		$audit = function ($t): void {
			$t->addColumn('created_by', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('updated_by', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('updated_at', Types::BIGINT, ['notnull' => false]);
		};
		if (!$schema->hasTable('cl_comp_classes')) {
			$t = $schema->createTable('cl_comp_classes');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('company_id', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('code', Types::STRING, ['notnull' => true, 'length' => 16]);
			$t->addColumn('description', Types::STRING, ['notnull' => false, 'length' => 128]);
			// $ per $100 of payroll
			$t->addColumn('rate', Types::DECIMAL, ['notnull' => true, 'precision' => 8, 'scale' => 4]);
			$t->addColumn('effective_from', Types::STRING, ['notnull' => true, 'length' => 10]);
			$t->addColumn('note', Types::STRING, ['notnull' => false, 'length' => 500]);
			$audit($t);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['company_id'], 'cl_comp_company');
		}
		if (!$schema->hasTable('cl_ins_plans')) {
			$t = $schema->createTable('cl_ins_plans');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('company_id', Types::BIGINT, ['notnull' => true]);
			// health | dental | vision
			$t->addColumn('kind', Types::STRING, ['notnull' => true, 'length' => 8]);
			$t->addColumn('name', Types::STRING, ['notnull' => true, 'length' => 64]);
			// pct | employee
			$t->addColumn('split', Types::STRING, ['notnull' => true, 'length' => 8]);
			$t->addColumn('active', Types::BOOLEAN, ['notnull' => false, 'default' => true]);
			$t->addColumn('note', Types::STRING, ['notnull' => false, 'length' => 500]);
			$audit($t);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['company_id'], 'cl_insp_company');
		}
		if (!$schema->hasTable('cl_ins_rates')) {
			$t = $schema->createTable('cl_ins_rates');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('plan_id', Types::BIGINT, ['notnull' => true]);
			// single | spouse | children | family
			$t->addColumn('tier', Types::STRING, ['notnull' => true, 'length' => 8]);
			$t->addColumn('premium', Types::DECIMAL, ['notnull' => true, 'precision' => 10, 'scale' => 2]);
			$t->addColumn('value', Types::DECIMAL, ['notnull' => true, 'precision' => 10, 'scale' => 2]);
			$t->addColumn('effective_from', Types::STRING, ['notnull' => true, 'length' => 10]);
			$audit($t);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['plan_id'], 'cl_insr_plan');
		}
		if (!$schema->hasTable('cl_enrollments')) {
			$t = $schema->createTable('cl_enrollments');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('person_id', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('kind', Types::STRING, ['notnull' => true, 'length' => 8]);
			$t->addColumn('plan_id', Types::BIGINT, ['notnull' => false]);
			// single | spouse | children | family | waived
			$t->addColumn('tier', Types::STRING, ['notnull' => true, 'length' => 8]);
			$t->addColumn('effective_from', Types::STRING, ['notnull' => true, 'length' => 10]);
			$audit($t);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['person_id'], 'cl_enr_person');
		}
		if (!$schema->hasTable('cl_tax_rates')) {
			$t = $schema->createTable('cl_tax_rates');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('year', Types::INTEGER, ['notnull' => true]);
			// ss | medicare | futa (federal, no company) · sui | famli (per company)
			$t->addColumn('kind', Types::STRING, ['notnull' => true, 'length' => 8]);
			$t->addColumn('company_id', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('state', Types::STRING, ['notnull' => false, 'length' => 2]);
			$t->addColumn('rate', Types::DECIMAL, ['notnull' => true, 'precision' => 7, 'scale' => 4]);
			$t->addColumn('wage_base', Types::DECIMAL, ['notnull' => false, 'precision' => 12, 'scale' => 2]);
			$t->addColumn('note', Types::STRING, ['notnull' => false, 'length' => 500]);
			$audit($t);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['year'], 'cl_tax_year');
		}
		return $schema;
	}
}
