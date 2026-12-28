<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * 0.8.6 / CL-003: revision counter on entries for optimistic concurrency control.
 * Every entry starts at 1, every write bumps it, and clients that send the revision
 * they loaded get a 409 if someone else wrote in between.
 */
class Version000860Date20261228120000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$t = $schema->getTable('cl_entries');
		if (!$t->hasColumn('revision')) {
			$t->addColumn('revision', Types::INTEGER, ['notnull' => true, 'default' => 1]);
		}
		return $schema;
	}
}
