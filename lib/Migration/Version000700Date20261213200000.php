<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * 0.7.0: QuickBooks Online (07).
 * - cl_qbo_conns: one connection per company (QBO company id, encrypted sign-in tokens, sync state).
 * - cl_qbo_names: QBO's customers (incl. sub-customers / projects) and vendors, as last read.
 * - cl_qbo_links: CrewLedger customer names, jobs and suppliers linked to QBO names.
 * - cl_qbo_txns: invoices, credit memos, sales receipts, payments, bills, vendor credits and
 *   expenses read from QBO, one row per line that matters (job, amount).
 */
class Version000700Date20261213200000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('cl_qbo_conns')) {
			$t = $schema->createTable('cl_qbo_conns');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('company_id', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('realm_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('env', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'production']);
			$t->addColumn('qbo_name', Types::STRING, ['notnull' => false, 'length' => 255]);
			$t->addColumn('access_token', Types::TEXT, ['notnull' => false]);
			$t->addColumn('access_expires', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('refresh_token', Types::TEXT, ['notnull' => false]);
			$t->addColumn('refresh_expires', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('refresh_hard_expires', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('connected_by', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('connected_at', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('last_sync', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('last_cdc', Types::STRING, ['notnull' => false, 'length' => 32]);
			$t->addColumn('last_error', Types::TEXT, ['notnull' => false]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['company_id'], 'cl_qboc_co');
		}

		if (!$schema->hasTable('cl_qbo_names')) {
			$t = $schema->createTable('cl_qbo_names');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('company_id', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('kind', Types::STRING, ['notnull' => true, 'length' => 16]);
			$t->addColumn('qbo_id', Types::STRING, ['notnull' => true, 'length' => 32]);
			$t->addColumn('name', Types::STRING, ['notnull' => true, 'length' => 500]);
			$t->addColumn('full_name', Types::STRING, ['notnull' => false, 'length' => 1000]);
			$t->addColumn('parent_qbo_id', Types::STRING, ['notnull' => false, 'length' => 32]);
			$t->addColumn('is_job', Types::BOOLEAN, ['notnull' => false, 'default' => false]);
			$t->addColumn('is_project', Types::BOOLEAN, ['notnull' => false, 'default' => false]);
			$t->addColumn('active', Types::BOOLEAN, ['notnull' => false, 'default' => true]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['company_id', 'kind', 'qbo_id'], 'cl_qbon_key');
		}

		if (!$schema->hasTable('cl_qbo_links')) {
			$t = $schema->createTable('cl_qbo_links');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('company_id', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('kind', Types::STRING, ['notnull' => true, 'length' => 16]);
			$t->addColumn('local_key', Types::STRING, ['notnull' => true, 'length' => 255]);
			$t->addColumn('qbo_id', Types::STRING, ['notnull' => true, 'length' => 32]);
			$t->addColumn('how', Types::STRING, ['notnull' => false, 'length' => 16]);
			$t->addColumn('linked_by', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('linked_at', Types::BIGINT, ['notnull' => false]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['company_id', 'kind', 'local_key'], 'cl_qbol_key');
		}

		if (!$schema->hasTable('cl_qbo_txns')) {
			$t = $schema->createTable('cl_qbo_txns');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('company_id', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('txn_type', Types::STRING, ['notnull' => true, 'length' => 24]);
			$t->addColumn('qbo_id', Types::STRING, ['notnull' => true, 'length' => 32]);
			$t->addColumn('line_no', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$t->addColumn('txn_date', Types::STRING, ['notnull' => false, 'length' => 10]);
			$t->addColumn('doc_number', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('party', Types::STRING, ['notnull' => false, 'length' => 500]);
			$t->addColumn('qbo_customer_id', Types::STRING, ['notnull' => false, 'length' => 32]);
			$t->addColumn('amount', Types::DECIMAL, ['notnull' => true, 'precision' => 14, 'scale' => 2, 'default' => 0]);
			$t->addColumn('balance', Types::DECIMAL, ['notnull' => false, 'precision' => 14, 'scale' => 2]);
			$t->addColumn('linked_type', Types::STRING, ['notnull' => false, 'length' => 24]);
			$t->addColumn('linked_id', Types::STRING, ['notnull' => false, 'length' => 32]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['company_id', 'txn_type', 'qbo_id'], 'cl_qbot_txn');
			$t->addIndex(['company_id', 'qbo_customer_id'], 'cl_qbot_cust');
		}
		return $schema;
	}
}
