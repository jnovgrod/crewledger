<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends QBMapper<Job>
 */
class JobMapper extends QBMapper {
	use MapperHelpers;

	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'cl_jobs', Job::class);
	}

	/**
	 * Case-insensitive search on number, customer and description.
	 *
	 * @param list<string> $statuses
	 * @return list<Job>
	 */
	public function search(string $term, array $statuses, int $limit = 50): array {
		$qb = $this->db->getQueryBuilder();
		$like = '%' . $this->db->escapeLikeParameter(mb_strtolower($term)) . '%';
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->in('status', $qb->createNamedParameter($statuses, IQueryBuilder::PARAM_STR_ARRAY)))
			->andWhere($qb->expr()->orX(
				$qb->expr()->iLike('number', $qb->createNamedParameter($like)),
				$qb->expr()->iLike('customer', $qb->createNamedParameter($like)),
				$qb->expr()->iLike('description', $qb->createNamedParameter($like)),
				$qb->expr()->iLike('job_code', $qb->createNamedParameter($like)),
			))
			->orderBy('number')
			->setMaxResults($limit);
		return $this->findEntities($qb);
	}
}
