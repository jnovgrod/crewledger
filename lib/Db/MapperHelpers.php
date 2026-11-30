<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Db;

use OCP\DB\QueryBuilder\IQueryBuilder;

/**
 * Small query helpers shared by the mappers.
 */
trait MapperHelpers {
	public function getById(int $id): ?object {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		$rows = $this->findEntities($qb);
		return $rows[0] ?? null;
	}

	/**
	 * @param array<string, string|int|bool|null> $where column => value (all must match)
	 * @return list<object>
	 */
	public function findWhere(array $where, ?string $orderBy = null): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName());
		foreach ($where as $col => $val) {
			if ($val === null) {
				$qb->andWhere($qb->expr()->isNull($col));
				continue;
			}
			$type = is_int($val) ? IQueryBuilder::PARAM_INT : (is_bool($val) ? IQueryBuilder::PARAM_BOOL : IQueryBuilder::PARAM_STR);
			$qb->andWhere($qb->expr()->eq($col, $qb->createNamedParameter($val, $type)));
		}
		if ($orderBy !== null) {
			$qb->orderBy($orderBy);
		}
		return $this->findEntities($qb);
	}

	public function findOneWhere(array $where): ?object {
		return $this->findWhere($where)[0] ?? null;
	}
}
