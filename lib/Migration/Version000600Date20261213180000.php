<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\Types;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * 0.6.0: a quote's date and quoted value, for the quote win rate and pipeline reports.
 * - quote_date: when the quote was made. Filled here for quotes already in CrewLedger from a date
 *   in the old quote numbers (yymmdd-nn-…), else from the creation date of the quote's Deck card.
 *   Empty = the day it was added to CrewLedger.
 * - quote_value: the quoted amount typed by the office (wins over the estimate's).
 * - quote_est_value / quote_est_mtime: est_sell_total read from the quote's estimate, and the
 *   estimate's modification time when read (read again only when the file changes).
 */
class Version000600Date20261213180000 extends SimpleMigrationStep {
	public function __construct(
		private IDBConnection $db,
	) {
	}

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$t = $schema->getTable('cl_jobs');
		if (!$t->hasColumn('quote_date')) {
			$t->addColumn('quote_date', Types::STRING, ['notnull' => false, 'length' => 10]);
		}
		if (!$t->hasColumn('quote_value')) {
			$t->addColumn('quote_value', Types::STRING, ['notnull' => false, 'length' => 16]);
		}
		if (!$t->hasColumn('quote_est_value')) {
			$t->addColumn('quote_est_value', Types::DECIMAL, ['notnull' => false, 'precision' => 12, 'scale' => 2]);
		}
		if (!$t->hasColumn('quote_est_mtime')) {
			$t->addColumn('quote_est_mtime', Types::BIGINT, ['notnull' => false]);
		}
		return $schema;
	}

	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$cards = [];
		$schema = $schemaClosure();
		if ($schema->hasTable('deck_cards')) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('c.id', 'c.created_at')->from('deck_cards', 'c')
				->innerJoin('c', 'cl_jobs', 'j', $qb->expr()->eq('j.deck_card_id', 'c.id'))
				->where($qb->expr()->eq('j.kind', $qb->createNamedParameter('quote')));
			$r = $qb->executeQuery();
			while ($row = $r->fetch()) {
				$cards[(int)$row['id']] = (int)$row['created_at'];
			}
			$r->closeCursor();
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'number', 'deck_card_id')->from('cl_jobs')
			->where($qb->expr()->eq('kind', $qb->createNamedParameter('quote')))
			->andWhere($qb->expr()->isNull('quote_date'));
		$r = $qb->executeQuery();
		$set = [];
		while ($row = $r->fetch()) {
			$d = self::dateFromNumber((string)$row['number']);
			if ($d === null && $row['deck_card_id'] !== null && ($cards[(int)$row['deck_card_id']] ?? 0) > 0) {
				$d = gmdate('Y-m-d', $cards[(int)$row['deck_card_id']]);
			}
			if ($d !== null) {
				$set[(int)$row['id']] = $d;
			}
		}
		$r->closeCursor();
		foreach ($set as $id => $d) {
			$u = $this->db->getQueryBuilder();
			$u->update('cl_jobs')->set('quote_date', $u->createNamedParameter($d))
				->where($u->expr()->eq('id', $u->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
			$u->executeStatement();
		}
		if ($set !== []) {
			$output->info(count($set) . ' quote dates filled in from quote numbers or Deck cards.');
		}
	}

	/** "991204-01-XF" → 2099-12-04; null when the number holds no real date. */
	public static function dateFromNumber(string $n): ?string {
		if (!preg_match('/^(\d{2})(\d{2})(\d{2})-\d/', trim($n), $m)) {
			return null;
		}
		[$y, $mo, $d] = [2000 + (int)$m[1], (int)$m[2], (int)$m[3]];
		return checkdate($mo, $d, $y) ? sprintf('%04d-%02d-%02d', $y, $mo, $d) : null;
	}
}
