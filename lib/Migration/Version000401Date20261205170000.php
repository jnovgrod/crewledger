<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Quote number width per company (LT26-201 vs E26-0101) and a "sales rep's quote" mark on quotes:
 * the sales rep numbers jobs, not quotes, so his job number is typed in when the quote is won.
 */
class Version000401Date20261205170000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$co = $schema->getTable('cl_companies');
		if (!$co->hasColumn('quote_digits')) {
			$co->addColumn('quote_digits', Types::INTEGER, ['notnull' => false]);
		}
		$jobs = $schema->getTable('cl_jobs');
		if (!$jobs->hasColumn('sales_rep')) {
			$jobs->addColumn('sales_rep', Types::BOOLEAN, ['notnull' => false, 'default' => false]);
		}
		return $schema;
	}
}
