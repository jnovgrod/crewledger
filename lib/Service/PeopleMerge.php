<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Service;

use OCA\CrewLedger\Db\Audit;
use OCA\CrewLedger\Db\AuditMapper;
use OCA\CrewLedger\Db\Person;
use OCA\CrewLedger\Db\PersonMapper;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Two entries on the People list that are one person: everything of one moves to the other, then the
 * empty one goes. Nothing is lost: time, crew sheets, quotes they quoted or started all move, and the
 * kept person's empty fields are filled from the other (the kept person's own values win).
 */
class PeopleMerge {
	/** Tables and columns that point at a person. */
	private const REFS = [['cl_entries', 'person_id'], ['cl_crew_days', 'foreman_id'], ['cl_jobs', 'estimator_id'], ['cl_jobs', 'started_by'],
		['cl_receipts', 'person_id'], ['cl_timeoff', 'person_id'], ['cl_pto', 'person_id'], ['cl_pay_rates', 'person_id'], ['cl_ot_weeks', 'person_id']];

	/** Fields copied to the kept person only where theirs is empty. */
	private const FILL = ['uid', 'email', 'firstName', 'lastName', 'displayName', 'tag', 'companyId', 'role', 'payType', 'entryMode', 'multiCompanyFrom'];

	/** Settings where "yes" on either wins. */
	private const EITHER = ['isForeman', 'canBeCrew', 'isApprover', 'isTcApprover', 'isPayrollMgr', 'isAdministrator', 'onPayroll', 'active', 'quoteFollowup', 'multiCompany', 'startQuotes'];

	public function __construct(
		private IDBConnection $db,
		private PersonMapper $people,
		private AuditMapper $audit,
		private ITimeFactory $time,
		private TalkService $talk,
	) {
	}

	/**
	 * @return array{person: ?array<string, mixed>, moved: array<string, int>, errors: list<string>}
	 */
	public function merge(int $fromId, int $intoId, string $uid): array {
		/** @var ?Person $from */
		$from = $this->people->getById($fromId);
		/** @var ?Person $into */
		$into = $this->people->getById($intoId);
		if ($from === null || $into === null) {
			return ['person' => null, 'moved' => [], 'errors' => ['Pick two people on the list.']];
		}
		if ($fromId === $intoId) {
			return ['person' => null, 'moved' => [], 'errors' => ['Pick someone else to merge into.']];
		}
		if ($from->getUid() !== null && $into->getUid() !== null && $from->getUid() !== $into->getUid()) {
			return ['person' => null, 'moved' => [], 'errors' => ['Both are linked to different Nextcloud accounts (' . $from->getUid() . ', ' . $into->getUid()
				. '). Unlink the wrong one on the People tab first.']];
		}
		$before = ['from' => $from->jsonSerialize(), 'into' => $into->jsonSerialize()];
		$moved = [];
		$this->db->beginTransaction();
		try {
			foreach (self::REFS as [$table, $col]) {
				$qb = $this->db->getQueryBuilder();
				$qb->update($table)
					->set($col, $qb->createNamedParameter($intoId, IQueryBuilder::PARAM_INT))
					->where($qb->expr()->eq($col, $qb->createNamedParameter($fromId, IQueryBuilder::PARAM_INT)));
				$moved[$table . '.' . $col] = $qb->executeStatement();
			}
			$takeUid = $into->getUid() === null ? $from->getUid() : null;
			foreach (self::FILL as $f) {
				$mine = $into->{'get' . ucfirst($f)}();
				$theirs = $from->{'get' . ucfirst($f)}();
				if (($mine === null || $mine === '') && $theirs !== null && $theirs !== '' && $f !== 'uid') {
					$into->{'set' . ucfirst($f)}($theirs);
				}
			}
			foreach (self::EITHER as $f) {
				if ($from->{'get' . ucfirst($f)}() && !$into->{'get' . ucfirst($f)}()) {
					$into->{'set' . ucfirst($f)}(true);
				}
			}
			// The account link moves last: one account can't be on two people at once.
			$this->people->delete($from);
			if ($takeUid !== null) {
				$into->setUid($takeUid);
			}
			$into = $this->people->update($into);
			$a = new Audit();
			$a->setEntity('person');
			$a->setEntityId($intoId);
			$a->setAction('merge');
			$a->setUid($uid);
			$a->setData(json_encode($before + ['moved' => $moved]) ?: null);
			$a->setCreatedAt($this->time->getTime());
			$this->audit->insert($a);
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			return ['person' => null, 'moved' => [], 'errors' => ['Nothing was changed: ' . $e->getMessage()]];
		}
		try {
			$this->talk->syncAllCrewGroups();
		} catch (\Throwable) {
		}
		return ['person' => $into->jsonSerialize(), 'moved' => $moved, 'errors' => []];
	}
}
