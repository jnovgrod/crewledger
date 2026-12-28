<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Service;

use OCA\CrewLedger\Db\Company;
use OCA\CrewLedger\Db\Job;
use OCA\CrewLedger\Db\Person;

/**
 * Pure rules for a time entry: validation, status and where the work happened.
 */
class EntryRules {
	public const TAGS = ['added', 'warranty', 'rework'];
	public const MAX_HOURS_PER_ENTRY = 24.0;

	/**
	 * @return list<string> human-readable problems; empty when the entry is valid
	 */
	public const MAX_NOTE = 500;

	public static function validate(
		?Job $job,
		string $workDate,
		float $hours,
		string $note,
		string $location,
		?string $tag,
		string $today,
		bool $periodClosed,
		?int $employerId = null,
		bool $multiCompany = false,
		?string $typedSiteState = null,
	): array {
		$errors = [];
		if ($job === null) {
			$errors[] = 'Pick a job.';
		}
		if (!self::isDate($workDate)) {
			$errors[] = 'Date is not valid.';
		} elseif ($workDate > $today && $job?->getKind() !== 'timeoff') {
			$errors[] = $job === null ? 'Time can’t be logged for a future day.' : 'Time can’t be logged for a future day. Only time off (PTO, LWOP, holiday) can go in ahead.';
		} elseif ($workDate > self::timeOffUntil($today)) {
			$errors[] = 'Time off can go in through ' . self::timeOffUntil($today) . '.';
		}
		// Time off without pay may be just the day: 0 hours and nothing to explain (0.8.4).
		$unpaid = PtoService::bucket($job) === 'unpaid';
		if ($hours < 0 || ($hours <= 0 && !$unpaid) || $hours > self::MAX_HOURS_PER_ENTRY) {
			$errors[] = $unpaid ? 'Hours must be from 0 to 24.' : 'Hours must be more than 0 and at most 24.';
		} elseif (fmod($hours * 4, 1.0) !== 0.0) {
			$errors[] = 'Hours must be in quarter hours.';
		}
		if (trim($note) === '') {
			if (!$unpaid) {
				$errors[] = 'Say what you worked on.';
			}
		} elseif (mb_strlen(trim($note)) > self::MAX_NOTE) {
			$errors[] = 'Keep the note under ' . self::MAX_NOTE . ' characters.';
		}
		// Someone who works for every company (multiCompany) may use the other company's overhead codes;
		// vacation and holiday always stay with the employer.
		$ownOnly = $multiCompany ? ['timeoff'] : ['overhead', 'timeoff'];
		if ($job !== null && $employerId !== null && in_array($job->getKind(), $ownOnly, true) && $job->getCompanyId() !== $employerId) {
			// Cross-company work goes on the other company's jobs, but overhead, vacation and holiday stay with the employer.
			$errors[] = 'Use your own company’s ' . ($job->getKind() === 'timeoff' ? 'vacation and holiday codes.' : 'overhead codes.');
		}
		if (!in_array($location, ['shop', 'site'], true)) {
			$errors[] = 'Where must be shop or site.';
		} elseif ($location === 'site' && $job !== null && ($job->getSiteState() ?? '') === '' && !UsStates::valid($typedSiteState)) {
			$errors[] = 'Type the job site’s town and state (pick the state from the list).';
		}
		if ($job !== null && self::isClosedJob($job, $today) && !in_array($tag, self::TAGS, true)) {
			$errors[] = 'Say whether this is added work, warranty or rework.';
		}
		if ($job !== null && $job->getKind() === 'quote' && $job->getStatus() !== 'open') {
			$errors[] = 'This quote is no longer open.';
		}
		if ($periodClosed) {
			$errors[] = 'That pay period is closed.';
		}
		return $errors;
	}

	/** The last day time off can be entered for ahead of time (0.8.1): the end of next year. */
	public static function timeOffUntil(string $today): string {
		return ((int)substr($today, 0, 4) + 1) . '-12-31';
	}

	/** Days after a job is closed during which time can still be added as usual (0.7.1: "a week buffer"). */
	public const CLOSE_GRACE_DAYS = 7;

	/**
	 * A job closed in the last week still takes time as usual, for hours not in yet when it was closed.
	 * After that, hours on it are held until the job is reopened.
	 */
	public static function isClosedJob(Job $job, ?string $today = null): bool {
		return in_array($job->getKind(), ['job', 'standing'], true) && $job->getStatus() === 'closed' && !self::inCloseGrace($job, $today);
	}

	/** The last day a closed job takes time as usual, or null (not closed, or no closing date). */
	public static function closeGraceUntil(Job $job): ?string {
		$closed = (string)($job->getClosedAt() ?? '');
		if ($job->getStatus() !== 'closed' || !self::isDate($closed)) {
			return null;
		}
		return (new \DateTimeImmutable($closed))->modify('+' . self::CLOSE_GRACE_DAYS . ' days')->format('Y-m-d');
	}

	public static function inCloseGrace(Job $job, ?string $today = null): bool {
		$until = self::closeGraceUntil($job);
		return $until !== null && ($today ?? date('Y-m-d')) <= $until;
	}

	/**
	 * Hours on a closed job wait for the job to be reopened.
	 */
	public static function initialStatus(Job $job): string {
		return self::isClosedJob($job) ? 'pending_reopen' : 'submitted';
	}

	/**
	 * Where the hours were worked. "shop" is the employer's shop; "site" is the job's site.
	 *
	 * @return array{0: ?string, 1: ?string} [place, state]
	 */
	public static function resolveLocation(string $location, Job $job, ?Company $employer, ?Company $shop = null, ?string $typedPlace = null, ?string $typedState = null): array {
		if ($location === 'site') {
			if (($job->getSiteState() ?? '') === '' && $typedState !== null && trim($typedState) !== '') {
				$place = self::cleanText($typedPlace, 128);
				return [$place === '' ? null : $place, strtoupper(trim($typedState))];
			}
			return [$job->getSitePlace(), $job->getSiteState()];
		}
		// "Shop" is the employer's shop unless another company's shop was picked.
		$shop ??= $employer;
		return [$shop?->getShopPlace(), $shop?->getShopState()];
	}

	/**
	 * Start (inclusive) of the pay period containing $date.
	 */
	/** Fallback anchor (a Monday) for a company with no pay-period start set. */
	public const DEFAULT_ANCHOR = '2024-01-01';

	/** Strict Y-m-d check: a real calendar date and nothing else. */
	public static function isDate(string $s): bool {
		$d = \DateTimeImmutable::createFromFormat('!Y-m-d', $s);
		return $d !== false && $d->format('Y-m-d') === $s;
	}

	/** Pay period length for a company: 7 or 14 days. */
	public static function companyDays(?Company $c): int {
		$days = (int)($c?->getPayPeriodDays() ?? 7);
		return in_array($days, [7, 14], true) ? $days : 7;
	}

	/** First day of the company's pay period that contains $date. */
	public static function companyPeriodStart(string $date, ?Company $c): string {
		$anchor = $c?->getPayPeriodAnchor();
		if ($anchor === null || !self::isDate($anchor)) {
			$anchor = self::DEFAULT_ANCHOR;
		}
		return self::periodStart($date, $anchor, self::companyDays($c));
	}

	/** True when $start is exactly the first day of one of the company's pay periods. */
	public static function isPeriodStart(string $start, Company $c): bool {
		return self::isDate($start) && self::companyPeriodStart($start, $c) === $start;
	}

	/** Remove control characters (they break exports) and trim. */
	public static function cleanText(?string $s, int $max): ?string {
		if ($s === null) {
			return null;
		}
		$s = trim((string)preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $s));
		return $s === '' ? null : mb_substr($s, 0, $max);
	}

	public static function periodStart(string $date, string $anchor, int $days): string {
		$d = new \DateTimeImmutable($date);
		$a = new \DateTimeImmutable($anchor);
		$diff = (int)$a->diff($d)->format('%r%a');
		$offset = (($diff % $days) + $days) % $days;
		return $d->modify('-' . $offset . ' days')->format('Y-m-d');
	}

	/**
	 * Monday of the week containing $date.
	 */
	public static function weekStart(string $date): string {
		$d = new \DateTimeImmutable($date);
		$dow = (int)$d->format('N');
		return $d->modify('-' . ($dow - 1) . ' days')->format('Y-m-d');
	}

	/**
	 * The company that pays for an entry. Usually the person's employer. Someone who works for both
	 * companies is paid by each company for its own work: hours on the other company's jobs and
	 * overhead go on that company's payroll (vacation and holiday stay with the employer), from the
	 * person's "paid by each company from" date; before that date the employer pays for everything.
	 */
	public static function payCompanyId(Person $p, ?Job $job, ?string $date = null): ?int {
		$from = (string)($p->getMultiCompanyFrom() ?? '');
		$started = $from === '' || $date === null || $date >= $from;
		if ($p->getMultiCompany() && $started && $job !== null && $job->getKind() !== 'timeoff' && $job->getCompanyId() !== null) {
			return (int)$job->getCompanyId();
		}
		return $p->getCompanyId();
	}
}
