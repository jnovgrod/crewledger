<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Review fields on entries: who approved, when, and the note when sent back.
 */
class Version000101Date20261130120000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$t = $schema->getTable('cl_entries');
		if (!$t->hasColumn('review_note')) {
			$t->addColumn('review_note', Types::STRING, ['length' => 512, 'notnull' => false]);
		}
		if (!$t->hasColumn('reviewed_by')) {
			$t->addColumn('reviewed_by', Types::STRING, ['length' => 64, 'notnull' => false]);
		}
		if (!$t->hasColumn('reviewed_at')) {
			$t->addColumn('reviewed_at', Types::BIGINT, ['notnull' => false]);
		}
		if (!$t->hasIndex('cl_ent_date')) {
			$t->addIndex(['work_date'], 'cl_ent_date');
		}
		return $schema;
	}
}
