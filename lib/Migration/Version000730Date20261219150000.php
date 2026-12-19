<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * 0.7.3:
 * - cl_suppliers.terms: which companies have terms (an account we're invoiced on) with the supplier,
 *   and what they are, as JSON {companyId: "Net 30"}.
 * - cl_receipts.supplier_id: the supplier a purchase on terms was picked from on the phone.
 */
class Version000730Date20261219150000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$s = $schema->getTable('cl_suppliers');
		if (!$s->hasColumn('terms')) {
			$s->addColumn('terms', Types::TEXT, ['notnull' => false]);
		}
		$r = $schema->getTable('cl_receipts');
		if (!$r->hasColumn('supplier_id')) {
			$r->addColumn('supplier_id', Types::INTEGER, ['notnull' => false]);
		}
		return $schema;
	}
}
