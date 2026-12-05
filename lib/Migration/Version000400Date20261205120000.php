<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Won flow: follow-up on quotes, quote ↔ job link, job numbering settings, crew-side folders,
 * Deck cards, the estimate's totals on the job, and the quote each quoting hour came from.
 */
class Version000400Date20261205120000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		$this->add($schema, 'cl_jobs', [
			// job → the quote it was won from (the quote points back with won_job_id)
			'quote_id' => [Types::BIGINT, ['notnull' => false]],
			'followup_date' => [Types::STRING, ['length' => 10, 'notnull' => false]],
			'followup_notes' => [Types::TEXT, ['notnull' => false]],
			'deck_card_id' => [Types::BIGINT, ['notnull' => false]],
			// crew-side folder paths, one per line
			'crew_folders' => [Types::TEXT, ['notnull' => false]],
			// JSON: each Won step's result, so a failed step can be retried on its own
			'won_steps' => [Types::TEXT, ['notnull' => false]],
			'won_at' => [Types::BIGINT, ['notnull' => false]],
			'won_by' => [Types::STRING, ['length' => 64, 'notnull' => false]],
			'budget_hours' => [Types::FLOAT, ['notnull' => false]],
			'sold_value' => [Types::FLOAT, ['notnull' => false]],
			'target_margin' => [Types::FLOAT, ['notnull' => false]],
			// JSON: every named total read from the estimate when the quote was won
			'estimate_totals' => [Types::TEXT, ['notnull' => false]],
		]);

		$this->add($schema, 'cl_companies', [
			// serial (8866, continues forever) or yearly (26-101, restarts each year)
			'job_numbering' => [Types::STRING, ['length' => 16, 'notnull' => false]],
			// e.g. SP: a won quote with a sales rep's number becomes job SP26-821
			'sales_ref_prefix' => [Types::STRING, ['length' => 8, 'notnull' => false]],
			// e.g. "fab: Welding; mach: Shop Files" or just "Shop Files"
			'crew_folders' => [Types::STRING, ['length' => 512, 'notnull' => false]],
			// e.g. "fab: Fab board; mach: Machining board" or just one board
			'deck_boards' => [Types::STRING, ['length' => 512, 'notnull' => false]],
			// new quotes, won, lost
			'deck_stacks' => [Types::STRING, ['length' => 255, 'notnull' => false]],
		]);

		$this->add($schema, 'cl_people', [
			'quote_followup' => [Types::BOOLEAN, ['notnull' => false, 'default' => false]],
		]);

		$this->add($schema, 'cl_entries', [
			// the quote a quoting hour was logged to, kept after the hours move to the won job
			'quote_id' => [Types::BIGINT, ['notnull' => false]],
		]);

		$jobs = $schema->getTable('cl_jobs');
		if (!$jobs->hasIndex('cl_jobs_card')) {
			$jobs->addIndex(['deck_card_id'], 'cl_jobs_card');
		}
		return $schema;
	}

	/** @param array<string, array{0: string, 1: array<string, mixed>}> $cols */
	private function add(ISchemaWrapper $schema, string $table, array $cols): void {
		$t = $schema->getTable($table);
		foreach ($cols as $col => [$type, $opts]) {
			if (!$t->hasColumn($col)) {
				$t->addColumn($col, $type, $opts);
			}
		}
	}
}
