<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * 0.8.3: material lines that come from the estimate (and what it said last), supplier types on lines
 * and suppliers, which estimate file a job's list was read from, drawings sent with an email.
 */
class Version000830Date20261226230000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$add = function (string $table, string $col, string $type, array $o = []) use ($schema): void {
			$t = $schema->getTable($table);
			if (!$t->hasColumn($col)) {
				$t->addColumn($col, $type, ['notnull' => false] + $o);
			}
		};
		$add('cl_materials', 'item', Types::STRING, ['length' => 500]);
		$add('cl_materials', 'type', Types::STRING, ['length' => 32]);
		$add('cl_materials', 'est_src', Types::STRING, ['length' => 16]);
		$add('cl_materials', 'est_data', Types::TEXT);
		$add('cl_materials', 'est_info', Types::TEXT);
		$add('cl_materials', 'est_flag', Types::TEXT);
		$add('cl_suppliers', 'types', Types::TEXT);
		$add('cl_rfqs', 'ref', Types::STRING, ['length' => 80]);
		$add('cl_emails', 'attached', Types::TEXT);
		if (!$schema->hasTable('cl_est_links')) {
			$t = $schema->createTable('cl_est_links');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('job_id', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('file_id', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('picked', Types::BOOLEAN, ['notnull' => false, 'default' => false]);
			$t->addColumn('etag', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('skipped', Types::TEXT, ['notnull' => false]);
			$t->addColumn('read_by', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('read_at', Types::BIGINT, ['notnull' => false]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['job_id'], 'cl_estl_job');
		}
		return $schema;
	}
}
