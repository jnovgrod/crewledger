<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * 0.8.2: emails sent to suppliers (purchase orders and quote requests), and the PDF kept beside a
 * quote request's .odt.
 */
class Version000820Date20261226210000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$r = $schema->getTable('cl_rfqs');
		if (!$r->hasColumn('pdf_id')) {
			$r->addColumn('pdf_id', Types::BIGINT, ['notnull' => false]);
		}
		if (!$r->hasColumn('pdf_path')) {
			$r->addColumn('pdf_path', Types::TEXT, ['notnull' => false]);
		}
		if (!$schema->hasTable('cl_emails')) {
			$t = $schema->createTable('cl_emails');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('token', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('kind', Types::STRING, ['notnull' => true, 'length' => 8]);
			$t->addColumn('ref_id', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('company_id', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('supplier_id', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('from_addr', Types::STRING, ['notnull' => false, 'length' => 255]);
			$t->addColumn('to_addrs', Types::TEXT, ['notnull' => false]);
			$t->addColumn('subject', Types::STRING, ['notnull' => false, 'length' => 255]);
			$t->addColumn('body', Types::TEXT, ['notnull' => false]);
			$t->addColumn('file_id', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('file_name', Types::STRING, ['notnull' => false, 'length' => 255]);
			$t->addColumn('state', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'sending']);
			$t->addColumn('note', Types::TEXT, ['notnull' => false]);
			$t->addColumn('created_by', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => false]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['token'], 'cl_eml_token');
			$t->addIndex(['kind', 'ref_id'], 'cl_eml_ref');
			$t->addIndex(['created_by', 'company_id'], 'cl_eml_by');
		}
		return $schema;
	}
}
