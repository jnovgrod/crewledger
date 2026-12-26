<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * 0.8.1: hours entered from a time-off request remember it; the shared shop-word list for the spell
 * checker; receipts sent to QuickBooks as bills or matched to its charges (cl_qbo_docs), with the
 * accounts, vendor ids and payment accounts that needs. QuickBooks is read in full once more, so the
 * new fields are filled in for what was read before.
 */
class Version000810Date20261226160000 extends SimpleMigrationStep {
	public function __construct(
		private IDBConnection $db,
	) {
	}

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$add = function (string $table, string $col, string $type, array $o) use ($schema): void {
			$t = $schema->getTable($table);
			if (!$t->hasColumn($col)) {
				$t->addColumn($col, $type, ['notnull' => false] + $o);
			}
		};
		$add('cl_entries', 'timeoff_id', Types::BIGINT, []);
		$add('cl_receipts', 'qbo_account', Types::STRING, ['length' => 32]);
		$add('cl_qbo_names', 'acct_type', Types::STRING, ['length' => 64]);
		$add('cl_qbo_txns', 'account_id', Types::STRING, ['length' => 32]);
		$add('cl_qbo_txns', 'party_id', Types::STRING, ['length' => 32]);
		$add('cl_qbo_txns', 'category', Types::STRING, ['length' => 255]);
		if (!$schema->hasTable('cl_qbo_docs')) {
			$t = $schema->createTable('cl_qbo_docs');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('company_id', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('receipt_id', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('kind', Types::STRING, ['notnull' => true, 'length' => 16]);
			$t->addColumn('qbo_id', Types::STRING, ['notnull' => true, 'length' => 32]);
			$t->addColumn('state', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'ok']);
			$t->addColumn('sync_token', Types::STRING, ['notnull' => false, 'length' => 32]);
			$t->addColumn('balance', Types::DECIMAL, ['notnull' => false, 'precision' => 14, 'scale' => 2]);
			$t->addColumn('attached', Types::TEXT, ['notnull' => false]);
			$t->addColumn('note', Types::TEXT, ['notnull' => false]);
			$t->addColumn('how', Types::STRING, ['notnull' => false, 'length' => 16]);
			$t->addColumn('made_by', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('made_at', Types::BIGINT, ['notnull' => false]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['receipt_id'], 'cl_qbod_rcpt');
			$t->addIndex(['company_id', 'kind', 'qbo_id'], 'cl_qbod_qbo');
		}
		if (!$schema->hasTable('cl_spell_words')) {
			$t = $schema->createTable('cl_spell_words');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('word', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('added_by', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('added_at', Types::BIGINT, ['notnull' => false]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['word'], 'cl_spell_word');
		}
		return $schema;
	}

	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update('cl_qbo_conns')->set('last_cdc', $qb->createNamedParameter(null))->executeStatement();
	}
}
