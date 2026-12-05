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
 * A sales rep's quote (sales rep's number filled in, company prefix set) gets the next number from the
 * rep's own count instead: SP26-821, running 001–999 and then starting again.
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

	/** Kind of the sales rep's counter (e.g. SP26-821). */
	public const SALES_KIND = 'sales';

	/** A quote with a sales rep's number becomes a sales rep job when the company sets a prefix. */
	public static function isSalesRepJob(Company $c, Job $quote): bool {
		return trim((string)$c->getSalesRefPrefix()) !== '' && trim((string)$quote->getSalesRef()) !== '';
	}

	/** SP + yy + 3-digit count; the count runs on across years and goes back to 001 after 999. */
	public static function salesFormat(Company $c, int $year, int $v): string {
		$n = (($v - 1) % 999) + 1;
		return sprintf('%s%02d-%03d', strtoupper(trim((string)$c->getSalesRefPrefix())), $year % 100, $n);
	}

	public function peekSales(Company $c, int $year): string {
		$v = $this->quotes->counterValue((int)$c->getId(), 0, self::SALES_KIND) ?? 1;
		for ($i = 0; $i < 999 && $this->quotes->numberUsed($c, self::salesFormat($c, $year, $v)); $i++) {
			$v++;
		}
		return self::salesFormat($c, $year, $v);
	}

	public function allocateSales(Company $c, int $year): string {
		$this->quotes->ensureCounter($c, 0, self::SALES_KIND, 1);
		return $this->quotes->take($c, 0, self::SALES_KIND, fn (int $v) => self::salesFormat($c, $year, $v));
	}

	/** @return list<string> errors */
	public function setNextSales(Company $c, int $next, int $year): array {
		if ($next < 1 || $next > 999) {
			return ['The next sales rep job number must be between 1 and 999.'];
		}
		if ($this->quotes->numberUsed($c, self::salesFormat($c, $year, $next))) {
			return [self::salesFormat($c, $year, $next) . ' is already used.'];
		}
		$this->quotes->writeCounter($c, 0, self::SALES_KIND, $next);
		return [];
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
