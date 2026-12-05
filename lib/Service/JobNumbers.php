<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Service;

use OCA\CrewLedger\Db\Company;
use OCA\CrewLedger\Db\Job;
use OCA\CrewLedger\Db\JobMapper;

/**
 * Job numbers handed out when a quote is won. A company setting picks the style:
 * - serial: 4 digits that continue forever (8866, 8867…), like a sales-order log;
 * - yearly: yy-### that restarts each year (26-101, then 27-001).
 * A sales rep's quote (marked on the quote, company prefix set) takes the rep's own job number,
 * typed in when it's won: SP + his number.
 * The office sets where each counter continues; numbers already used are skipped.
 */
class JobNumbers {
	public const KIND = 'job';

	public function __construct(
		private QuoteService $quotes,
		private JobMapper $jobs,
	) {
	}

	public static function style(Company $c): string {
		return $c->getJobNumbering() === 'yearly' ? 'yearly' : 'serial';
	}

	/** Serial counters don't restart, so they live under year 0. */
	private function counterYear(Company $c, int $year): int {
		return self::style($c) === 'yearly' ? $year : 0;
	}

	public static function format(Company $c, int $year, int $n): string {
		return self::style($c) === 'yearly' ? sprintf('%02d-%03d', $year % 100, $n) : sprintf('%04d', $n);
	}

	/** "8866" → 8866; "26-101" → 101 (for the current yy only); anything else → null. */
	public static function parse(Company $c, string $number, int $year): ?int {
		if (self::style($c) === 'yearly') {
			return preg_match('/^(\d{2})-(\d{3,5})$/', $number, $m) && (int)$m[1] === $year % 100 ? (int)$m[2] : null;
		}
		return preg_match('/^\d{4,6}$/', $number) ? (int)$number : null;
	}

	/** A quote marked "sales rep's quote" becomes a sales rep job when the company sets a prefix. */
	public static function isSalesRepJob(Company $c, Job $quote): bool {
		return trim((string)$c->getSalesRefPrefix()) !== '' && (bool)$quote->getSalesRep();
	}

	/**
	 * The sales rep's job number, typed in by the office (he numbers jobs, not quotes; CrewLedger
	 * doesn't know his latest number). "1234", "26-1234", "SP26-1234" and "sp 26-1234" all give
	 * the prefix plus the number as typed.
	 *
	 * @return array{number: ?string, error: ?string}
	 */
	public static function salesRefNumber(Company $c, ?string $typed): array {
		$prefix = strtoupper(trim((string)$c->getSalesRefPrefix()));
		$ref = (string)preg_replace('/\s+/', '', strtoupper(trim((string)$typed)));
		if ($ref === '') {
			return ['number' => null, 'error' => 'This is a sales rep’s quote: enter the sales rep’s job number to mark it won.'];
		}
		if ($prefix !== '' && str_starts_with($ref, $prefix)) {
			$ref = substr($ref, strlen($prefix));
		}
		if (!preg_match('/^(\d{2}-)?\d{3,5}$/', $ref)) {
			return ['number' => null, 'error' => "The sales rep’s job number “{$typed}” should be digits, e.g. 1234 or 26-1234."];
		}
		return ['number' => $prefix . $ref, 'error' => null];
	}

	/** Highest number of this style already in use (e.g. jobs loaded from the setup file). */
	private function highestUsed(Company $c, int $year): int {
		$max = 0;
		foreach ($this->jobs->findWhere(['company_id' => (int)$c->getId()]) as $j) {
			if (in_array($j->getKind(), ['job'], true)) {
				$n = self::parse($c, (string)$j->getNumber(), $year);
				if ($n !== null) {
					$max = max($max, $n);
				}
			}
		}
		return $max;
	}

	public function peekNext(Company $c, int $year): string {
		$cy = $this->counterYear($c, $year);
		$n = $this->quotes->counterValue((int)$c->getId(), $cy, self::KIND) ?? ($this->highestUsed($c, $year) + 1);
		while ($this->quotes->numberUsed($c, self::format($c, $year, $n))) {
			$n++;
		}
		return self::format($c, $year, $n);
	}

	public function allocate(Company $c, int $year): string {
		$cy = $this->counterYear($c, $year);
		$this->quotes->ensureCounter($c, $cy, self::KIND, $this->highestUsed($c, $year) + 1);
		return $this->quotes->take($c, $cy, self::KIND, fn (int $v) => self::format($c, $year, $v));
	}

	/** @return list<string> errors */
	public function setNext(Company $c, int $next, int $year): array {
		$max = self::style($c) === 'yearly' ? 999 : 999999;
		if ($next < 1 || $next > $max) {
			return ["The next job number must be between 1 and {$max}."];
		}
		$num = self::format($c, $year, $next);
		if ($this->quotes->numberUsed($c, $num)) {
			return [$num . ' is already used.'];
		}
		$this->quotes->writeCounter($c, $this->counterYear($c, $year), self::KIND, $next);
		return [];
	}
}
