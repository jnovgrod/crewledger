<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * 0.4.1: when a quote went lost (for archiving its Deck card after the company's number of days)
 * and the company setting "Archive lost cards after" (days; empty = 30, 0 = never).
 */
class Version000410Date20261207120000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$jobs = $schema->getTable('cl_jobs');
		if (!$jobs->hasColumn('lost_at')) {
			$jobs->addColumn('lost_at', Types::BIGINT, ['notnull' => false]);
		}
		$co = $schema->getTable('cl_companies');
		if (!$co->hasColumn('lost_card_days')) {
			$co->addColumn('lost_card_days', Types::INTEGER, ['notnull' => false]);
		}
		return $schema;
	}
}
