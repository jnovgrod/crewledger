<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Service;

use OCA\CrewLedger\Db\Company;
use OCA\CrewLedger\Db\Job;

/**
 * Pure rules for a time entry: validation, status and where the work happened.
 */
class EntryRules {
	public const TAGS = ['added', 'warranty', 'rework'];
	public const MAX_HOURS_PER_ENTRY = 24.0;

	/**
	 * @return list<string> human-readable problems; empty when the entry is valid
	 */
	public static function validate(
		?Job $job,
		string $workDate,
		float $hours,
		string $note,
		string $location,
		?string $tag,
		string $today,
		bool $periodClosed,
	): array {
		$errors = [];
		if ($job === null) {
			$errors[] = 'Pick a job.';
		}
		if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $workDate)) {
			$errors[] = 'Date is not valid.';
		} elseif ($workDate > $today) {
			$errors[] = 'Time can’t be logged for a future day.';
		}
		if ($hours <= 0 || $hours > self::MAX_HOURS_PER_ENTRY) {
			$errors[] = 'Hours must be more than 0 and at most 24.';
		} elseif (fmod($hours * 4, 1.0) !== 0.0) {
			$errors[] = 'Hours must be in quarter hours.';
		}
		if (trim($note) === '') {
			$errors[] = 'Say what you worked on.';
		}
		if (!in_array($location, ['shop', 'site'], true)) {
			$errors[] = 'Where must be shop or site.';
		} elseif ($location === 'site' && $job !== null && ($job->getSiteState() ?? '') === '') {
			$errors[] = 'This job has no site location; log it as shop.';
		}
		if ($job !== null && self::isClosedJob($job) && !in_array($tag, self::TAGS, true)) {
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

	public static function isClosedJob(Job $job): bool {
		return in_array($job->getKind(), ['job', 'standing'], true) && $job->getStatus() === 'closed';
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
	public static function resolveLocation(string $location, Job $job, ?Company $employer): array {
		if ($location === 'site') {
			return [$job->getSitePlace(), $job->getSiteState()];
		}
		return [$employer?->getShopPlace(), $employer?->getShopState()];
	}

	/**
	 * Start (inclusive) of the pay period containing $date.
	 */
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
}
