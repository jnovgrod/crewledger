<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * 0.4.4: receipts and supplier invoices on jobs and overhead codes; each company's receipts folder
 * (for overhead and jobs without an office folder) and its company cards.
 */
class Version000440Date20261210120000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$co = $schema->getTable('cl_companies');
		if (!$co->hasColumn('receipts_folder')) {
			$co->addColumn('receipts_folder', Types::STRING, ['notnull' => false, 'length' => 255]);
		}
		if (!$co->hasColumn('cards')) {
			$co->addColumn('cards', Types::STRING, ['notnull' => false, 'length' => 1000]);
		}
		if (!$schema->hasTable('cl_receipts')) {
			$t = $schema->createTable('cl_receipts');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('company_id', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('job_id', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('person_id', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('kind', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'receipt']);
			$t->addColumn('vendor', Types::STRING, ['notnull' => false, 'length' => 128]);
			$t->addColumn('doc_date', Types::STRING, ['notnull' => false, 'length' => 10]);
			$t->addColumn('amount', Types::DECIMAL, ['notnull' => false, 'precision' => 12, 'scale' => 2]);
			$t->addColumn('paid_how', Types::STRING, ['notnull' => true, 'length' => 16]);
			$t->addColumn('card', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('invoice_number', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('due_date', Types::STRING, ['notnull' => false, 'length' => 10]);
			$t->addColumn('settled_at', Types::STRING, ['notnull' => false, 'length' => 10]);
			$t->addColumn('settled_by', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('note', Types::STRING, ['notnull' => false, 'length' => 1000]);
			$t->addColumn('files', Types::TEXT, ['notnull' => false]);
			$t->addColumn('ocr_text', Types::TEXT, ['notnull' => false]);
			$t->addColumn('ocr_state', Types::STRING, ['notnull' => false, 'length' => 16]);
			$t->addColumn('created_by', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('updated_at', Types::BIGINT, ['notnull' => false]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['company_id', 'doc_date'], 'cl_rcpt_co_date');
			$t->addIndex(['job_id'], 'cl_rcpt_job');
			$t->addIndex(['person_id'], 'cl_rcpt_person');
		}
		return $schema;
	}
}
