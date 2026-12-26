<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends QBMapper<Entry>
 */
class EntryMapper extends QBMapper {
	use MapperHelpers;

	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'cl_entries', Entry::class);
	}

	/**
	 * @return list<Entry>
	 */
	public function findForPerson(int $personId, string $from, string $to): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('person_id', $qb->createNamedParameter($personId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->gte('work_date', $qb->createNamedParameter($from)))
			->andWhere($qb->expr()->lte('work_date', $qb->createNamedParameter($to)))
			->orderBy('work_date')->addOrderBy('id');
		return $this->findEntities($qb);
	}

	/**
	 * Job ids this person logged time on since a date, most recent first.
	 *
	 * @return list<int>
	 */
	public function recentJobIds(int $personId, string $since, int $limit = 8, ?string $until = null): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('job_id')->selectAlias($qb->func()->max('work_date'), 'last_date')
			->from($this->getTableName())
			->where($qb->expr()->eq('person_id', $qb->createNamedParameter($personId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->gte('work_date', $qb->createNamedParameter($since)))
			// time off booked ahead (0.8.1) isn't recent work
			->andWhere($qb->expr()->lte('work_date', $qb->createNamedParameter($until ?? '9999-12-31')))
			->groupBy('job_id')
			->orderBy('last_date', 'DESC')
			->setMaxResults($limit);
		$result = $qb->executeQuery();
		$ids = [];
		while ($row = $result->fetch()) {
			$ids[] = (int)$row['job_id'];
		}
		$result->closeCursor();
		return $ids;
	}

	/**
	 * All entries in a date range for a set of people.
	 *
	 * @param list<int> $personIds
	 * @return list<Entry>
	 */
	public function findForPeople(array $personIds, string $from, string $to): array {
		if ($personIds === []) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->in('person_id', $qb->createNamedParameter($personIds, IQueryBuilder::PARAM_INT_ARRAY)))
			->andWhere($qb->expr()->gte('work_date', $qb->createNamedParameter($from)))
			->andWhere($qb->expr()->lte('work_date', $qb->createNamedParameter($to)))
			->orderBy('person_id')->addOrderBy('work_date')->addOrderBy('id');
		return $this->findEntities($qb);
	}
}
