<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * 0.7.1:
 * - cl_people.office_staff: office staff see and work on jobs, quotes, purchasing, receipts,
 *   reports without pay and the QuickBooks tab, but never time, approvals, payroll or pay.
 * - cl_jobs.quote_contact / quote_contact_phone: who to talk to at the customer about a quote.
 */
class Version000710Date20261219120000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$p = $schema->getTable('cl_people');
		if (!$p->hasColumn('office_staff')) {
			$p->addColumn('office_staff', Types::BOOLEAN, ['notnull' => false, 'default' => false]);
		}
		$j = $schema->getTable('cl_jobs');
		if (!$j->hasColumn('quote_contact')) {
			$j->addColumn('quote_contact', Types::STRING, ['notnull' => false, 'length' => 128]);
		}
		if (!$j->hasColumn('quote_contact_phone')) {
			$j->addColumn('quote_contact_phone', Types::STRING, ['notnull' => false, 'length' => 32]);
		}
		return $schema;
	}
}
