<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * 0.4.7 purchasing (06): the supplier list, a material list per job, quote requests, purchase
 * orders with their lines and deliveries, each receipt's PO, and the company's PO settings
 * (address, logo, terms, tax-exempt note, purchasing folder).
 */
class Version000470Date20261210230000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$add = function (string $table, array $cols) use ($schema): void {
			$t = $schema->getTable($table);
			foreach ($cols as $name => [$type, $opts]) {
				if (!$t->hasColumn($name)) {
					$t->addColumn($name, $type, ['notnull' => false] + $opts);
				}
			}
		};
		$add('cl_companies', [
			'po_address' => [Types::STRING, ['length' => 1000]],
			'po_logo' => [Types::STRING, ['length' => 512]],
			'po_terms' => [Types::TEXT, []],
			'po_tax_exempt' => [Types::STRING, ['length' => 1000]],
			'purchasing_folder' => [Types::STRING, ['length' => 255]],
		]);
		$add('cl_receipts', ['po_id' => [Types::BIGINT, []]]);

		$base = function (string $name) use ($schema) {
			$t = $schema->createTable($name);
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			return $t;
		};
		$who = function ($t): void {
			$t->addColumn('created_by', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('updated_at', Types::BIGINT, ['notnull' => false]);
		};
		if (!$schema->hasTable('cl_suppliers')) {
			$t = $base('cl_suppliers');
			$t->addColumn('name', Types::STRING, ['notnull' => true, 'length' => 128]);
			$t->addColumn('contact', Types::STRING, ['notnull' => false, 'length' => 128]);
			$t->addColumn('email', Types::STRING, ['notnull' => false, 'length' => 255]);
			$t->addColumn('phone', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('address', Types::STRING, ['notnull' => false, 'length' => 1000]);
			// JSON {"<company id>": "<account number or empty>"}: the companies that buy here.
			$t->addColumn('companies', Types::STRING, ['notnull' => false, 'length' => 2000]);
			$t->addColumn('notes', Types::STRING, ['notnull' => false, 'length' => 2000]);
			$t->addColumn('active', Types::BOOLEAN, ['notnull' => false, 'default' => true]);
			$who($t);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['name'], 'cl_sup_name');
		}
		if (!$schema->hasTable('cl_materials')) {
			$t = $base('cl_materials');
			$t->addColumn('job_id', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('sort', Types::INTEGER, ['notnull' => false]);
			$t->addColumn('shape', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('size', Types::STRING, ['notnull' => false, 'length' => 128]);
			$t->addColumn('grade', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('length', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('qty', Types::DECIMAL, ['notnull' => false, 'precision' => 12, 'scale' => 3]);
			$t->addColumn('unit', Types::STRING, ['notnull' => false, 'length' => 16]);
			$t->addColumn('weight', Types::DECIMAL, ['notnull' => false, 'precision' => 12, 'scale' => 2]);
			$t->addColumn('parts', Types::INTEGER, ['notnull' => false]);
			$t->addColumn('note', Types::STRING, ['notnull' => false, 'length' => 500]);
			$who($t);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['job_id'], 'cl_mat_job');
		}
		if (!$schema->hasTable('cl_rfqs')) {
			$t = $base('cl_rfqs');
			$t->addColumn('company_id', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('job_id', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('supplier_id', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('lines', Types::TEXT, ['notnull' => false]);
			$t->addColumn('ship_to', Types::STRING, ['notnull' => false, 'length' => 16]);
			$t->addColumn('ship_address', Types::STRING, ['notnull' => false, 'length' => 1000]);
			$t->addColumn('need_by', Types::STRING, ['notnull' => false, 'length' => 10]);
			$t->addColumn('note', Types::STRING, ['notnull' => false, 'length' => 2000]);
			$t->addColumn('file_id', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('file_path', Types::STRING, ['notnull' => false, 'length' => 1000]);
			$who($t);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['job_id'], 'cl_rfq_job');
		}
		if (!$schema->hasTable('cl_pos')) {
			$t = $base('cl_pos');
			$t->addColumn('company_id', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('job_id', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('supplier_id', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('number', Types::STRING, ['notnull' => true, 'length' => 48]);
			$t->addColumn('seq', Types::INTEGER, ['notnull' => true]);
			// open | closed | cancelled
			$t->addColumn('status', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'open']);
			$t->addColumn('po_date', Types::STRING, ['notnull' => false, 'length' => 10]);
			$t->addColumn('need_by', Types::STRING, ['notnull' => false, 'length' => 10]);
			// shop | site | other
			$t->addColumn('ship_to', Types::STRING, ['notnull' => false, 'length' => 16]);
			$t->addColumn('ship_address', Types::STRING, ['notnull' => false, 'length' => 1000]);
			$t->addColumn('supplier_quote', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('rfq_id', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('note', Types::STRING, ['notnull' => false, 'length' => 2000]);
			// JSON list of {id, path, name, at}: every PDF made, newest last (none is ever removed).
			$t->addColumn('pdfs', Types::TEXT, ['notnull' => false]);
			$t->addColumn('closed_at', Types::BIGINT, ['notnull' => false]);
			$who($t);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['company_id', 'number'], 'cl_po_number');
			$t->addIndex(['job_id'], 'cl_po_job');
			$t->addIndex(['supplier_id'], 'cl_po_sup');
		}
		if (!$schema->hasTable('cl_po_lines')) {
			$t = $base('cl_po_lines');
			$t->addColumn('po_id', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('sort', Types::INTEGER, ['notnull' => false]);
			$t->addColumn('material_id', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('description', Types::STRING, ['notnull' => true, 'length' => 500]);
			$t->addColumn('qty', Types::DECIMAL, ['notnull' => true, 'precision' => 12, 'scale' => 3]);
			$t->addColumn('unit', Types::STRING, ['notnull' => false, 'length' => 16]);
			$t->addColumn('price', Types::DECIMAL, ['notnull' => false, 'precision' => 12, 'scale' => 4]);
			$t->addColumn('received', Types::DECIMAL, ['notnull' => false, 'precision' => 12, 'scale' => 3, 'default' => 0]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['po_id'], 'cl_pol_po');
		}
		if (!$schema->hasTable('cl_po_deliveries')) {
			$t = $base('cl_po_deliveries');
			$t->addColumn('po_id', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('received_on', Types::STRING, ['notnull' => true, 'length' => 10]);
			$t->addColumn('person_id', Types::BIGINT, ['notnull' => false]);
			// JSON list of {lineId, qty}
			$t->addColumn('lines', Types::TEXT, ['notnull' => false]);
			$t->addColumn('files', Types::TEXT, ['notnull' => false]);
			$t->addColumn('note', Types::STRING, ['notnull' => false, 'length' => 1000]);
			$who($t);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['po_id'], 'cl_pod_po');
		}
		return $schema;
	}
}
