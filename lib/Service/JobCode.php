<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Service;

use OCA\CrewLedger\Db\Company;
use OCA\CrewLedger\Db\Job;

/**
 * A job's full reference as crews write it: number, type of work code, then the state's and the
 * locality's numbers from the company's lists, e.g. 99-095-PM-12 (type PM, state 1, locality 2).
 * An unknown state or locality is 0 (99-051-SS-20). The lists are company settings, typed like
 * "SS = Structural steel; PM = Plant maintenance", "VA = 1; MD = 2", "1 = Some City; 2 = Some County".
 */
class JobCode {
	/** @return array<string, string> code => meaning ("SS" => "Structural steel") */
	public static function codes(?string $list): array {
		$out = [];
		foreach (self::pairs($list) as [$a, $b]) {
			$out[strtoupper($a)] = $b;
		}
		return $out;
	}

	/**
	 * Name => number from a list written either way round ("VA = 1" or "1 = Northtown City").
	 *
	 * @return array<string, string> lower-cased name => digit(s)
	 */
	public static function numbers(?string $list): array {
		$out = [];
		foreach (self::pairs($list) as [$a, $b]) {
			if (ctype_digit($a) && !ctype_digit($b)) {
				$out[mb_strtolower($b)] = $a;
			} elseif (ctype_digit($b)) {
				$out[mb_strtolower($a)] = $b;
			}
		}
		return $out;
	}

	/** The names in a numbered list, as typed ("Northtown City", "South County"). @return list<string> */
	public static function names(?string $list): array {
		$out = [];
		foreach (self::pairs($list) as [$a, $b]) {
			$out[] = ctype_digit($a) ? $b : $a;
		}
		return $out;
	}

	/** @return list<array{0: string, 1: string}> */
	private static function pairs(?string $list): array {
		$out = [];
		foreach (preg_split('/[;\n]+/', (string)$list) ?: [] as $item) {
			$parts = preg_split('/\s*[=:]\s*/', trim($item), 2);
			if ($parts !== false && count($parts) === 2 && $parts[0] !== '' && $parts[1] !== '') {
				$out[] = [trim($parts[0]), trim($parts[1])];
			}
		}
		return $out;
	}

	/** The full reference, or null when the job has no code. */
	public static function reference(Job $job, ?Company $c): ?string {
		$code = strtoupper(trim((string)$job->getJobCode()));
		if ($code === '' || $job->getNumber() === null) {
			return null;
		}
		$ref = $job->getNumber() . '-' . $code;
		if ($c === null || (trim((string)$c->getStateCodes()) === '' && trim((string)$c->getLocalityCodes()) === '')) {
			return $ref;
		}
		$state = self::numbers($c->getStateCodes())[mb_strtolower(trim((string)$job->getSiteState()))] ?? '0';
		$loc = self::numbers($c->getLocalityCodes())[mb_strtolower(trim((string)$job->getSiteCounty()))] ?? '0';
		return $ref . '-' . $state . $loc;
	}

	/** "99-095-PM-12" → "99-095" so a typed reference finds its job; anything else unchanged. */
	public static function stripReference(string $q): string {
		return preg_match('/^(.+?)-[A-Za-z]{2}(-\d{1,3})?$/', trim($q), $m) && preg_match('/\d/', $m[1]) ? $m[1] : $q;
	}
}
