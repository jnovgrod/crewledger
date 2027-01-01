<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Migration;

use Closure;
use OCA\CrewLedger\Db\Supplier;
use OCA\CrewLedger\Service\SupplierNames;
use OCA\CrewLedger\Service\SupplierService;
use OCP\DB\ISchemaWrapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\Types;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * 0.8.11: cl_suppliers.aliases: other names a supplier is known by, JSON ["Acme Trading Co LLC"].
 *
 * Receipts whose typed vendor clearly is one supplier of their company are tied to it. Only the tie is
 * set (and logged); the vendor stays as typed. Names that fit none, or more than one, are left alone.
 * (The number only has to be higher than the last migration's, 000870.)
 */
class Version000880Date20270101120000 extends SimpleMigrationStep {
	public function __construct(private IDBConnection $db) {
	}

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$t = $schema->getTable('cl_suppliers');
		if (!$t->hasColumn('aliases')) {
			$t->addColumn('aliases', Types::TEXT, ['notnull' => false]);
		}
		return $schema;
	}

	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$byCompany = [];
		$qb = $this->db->getQueryBuilder();
		$r = $qb->select('*')->from('cl_suppliers')->executeQuery();
		while ($row = $r->fetch()) {
			$s = Supplier::fromRow($row);
			if ($s->getActive() !== false) {
				foreach (array_keys(SupplierService::companiesOf($s)) as $cid) {
					$byCompany[(int)$cid][] = $s;
				}
			}
		}
		$r->closeCursor();
		if ($byCompany === []) {
			return;
		}
		$qb = $this->db->getQueryBuilder();
		$r = $qb->select('id', 'company_id', 'vendor')->from('cl_receipts')
			->where($qb->expr()->isNull('supplier_id'))->andWhere($qb->expr()->isNotNull('vendor'))->executeQuery();
		$rows = $r->fetchAll();
		$r->closeCursor();
		$n = 0;
		foreach ($rows as $row) {
			$s = SupplierNames::match((string)$row['vendor'], $byCompany[(int)$row['company_id']] ?? []);
			if ($s === null) {
				continue;
			}
			$qb = $this->db->getQueryBuilder();
			$qb->update('cl_receipts')->set('supplier_id', $qb->createNamedParameter((int)$s->getId(), IQueryBuilder::PARAM_INT))
				->where($qb->expr()->eq('id', $qb->createNamedParameter((int)$row['id'], IQueryBuilder::PARAM_INT)))->executeStatement();
			$qb = $this->db->getQueryBuilder();
			$qb->insert('cl_audit')->values([
				'entity' => $qb->createNamedParameter('receipt'),
				'entity_id' => $qb->createNamedParameter((int)$row['id'], IQueryBuilder::PARAM_INT),
				'action' => $qb->createNamedParameter('supplier'),
				'uid' => $qb->createNamedParameter('upgrade'),
				'data' => $qb->createNamedParameter((string)json_encode(['vendor' => $row['vendor'], 'supplierId' => (int)$s->getId(), 'before' => null])),
				'created_at' => $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT),
			])->executeStatement();
			$n++;
		}
		$output->info("CrewLedger: {$n} receipts tied to the supplier typed on them.");
	}
}
