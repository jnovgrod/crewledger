<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * 0.5.1: the customer-order columns of the old S/O log on each job (customer PO, part number and
 * revision, quantity, unit price, ship date, partial shipment, where the job sits, a due-date note
 * such as "Multiple releases"), and each person's own monthly premium on a plan entry (premiums
 * priced per person, e.g. by age).
 */
class Version000510Date20261213120000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$t = $schema->getTable('cl_jobs');
		$cols = [
			'customer_po' => 64, 'part_number' => 255, 'part_rev' => 16, 'qty' => 16, 'unit_price' => 16,
			'ship_date' => 10, 'partial_shipment' => 500, 'where_note' => 255, 'due_note' => 64,
		];
		foreach ($cols as $n => $len) {
			if (!$t->hasColumn($n)) {
				$t->addColumn($n, Types::STRING, ['notnull' => false, 'length' => $len]);
			}
		}
		$t = $schema->getTable('cl_enrollments');
		if (!$t->hasColumn('premium')) {
			// this person's own monthly premium; empty = the plan's tier premium
			$t->addColumn('premium', Types::DECIMAL, ['notnull' => false, 'precision' => 10, 'scale' => 2]);
		}
		return $schema;
	}
}
