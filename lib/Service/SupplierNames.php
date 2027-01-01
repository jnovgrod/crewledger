<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Service;

use OCA\CrewLedger\Db\Supplier;

/**
 * Which supplier a typed or printed name means (06; 0.8.11). A supplier is known by its name on the
 * list and by the other names learned for it ("Same as …?"). Capitals, punctuation and one trailing
 * Inc/LLC/Co don't matter. A name that could be two suppliers matches neither: CrewLedger never guesses,
 * it only suggests.
 */
class SupplierNames {
	public const MAX_LENGTH = 128;

	/** First words too common to suggest a supplier by. */
	private const COMMON = ['steel', 'metal', 'metals', 'supply', 'industrial', 'national', 'american', 'united', 'general', 'first', 'north', 'south', 'east', 'west', 'eastern', 'western', 'northern', 'southern', 'the'];

	/** @return list<string> the other names learned for the supplier, as they were typed */
	public static function others(Supplier $s): array {
		$a = json_decode((string)$s->getAliases(), true);
		return is_array($a) ? array_values(array_filter($a, fn ($x) => is_string($x) && trim($x) !== '')) : [];
	}

	/** @return list<string> every name the supplier is known by, ready to compare */
	public static function keys(Supplier $s): array {
		return array_values(array_unique(array_filter(array_map([QboService::class, 'norm'], array_merge([(string)$s->getName()], self::others($s))), fn ($k) => $k !== '')));
	}

	/**
	 * The one supplier a name means, or null when none or more than one fits. The name on the list
	 * comes before learned names, and the exact name before a close one ("Acme Inc" and "Acme LLC"
	 * can both be on the list).
	 *
	 * @param iterable<Supplier> $suppliers
	 */
	public static function match(string $typed, iterable $suppliers): ?Supplier {
		$exact = mb_strtolower(trim($typed));
		$key = QboService::norm($typed);
		if ($exact === '') {
			return null;
		}
		$by = ['exact' => [], 'name' => [], 'other' => []];
		foreach ($suppliers as $s) {
			if (mb_strtolower(trim((string)$s->getName())) === $exact) {
				$by['exact'][] = $s;
			}
			if ($key !== '' && QboService::norm((string)$s->getName()) === $key) {
				$by['name'][] = $s;
			} elseif ($key !== '' && in_array($key, self::keys($s), true)) {
				$by['other'][] = $s;
			}
		}
		foreach ($by as $hits) {
			if ($hits !== []) {
				return count($hits) === 1 ? $hits[0] : null;
			}
		}
		return null;
	}

	/** The name without any of its trailing Inc, Co, LLC…: "acme trading co llc" → "acme trading". */
	private static function core(string $name): string {
		$k = QboService::norm($name);
		while (($n = QboService::norm($k)) !== $k) {
			$k = $n;
		}
		return $k;
	}

	/** How alike two names are, 0 = not at all. Only for suggesting. */
	public static function likeness(string $a, string $b): int {
		$a = self::core($a);
		$b = self::core($b);
		if ($a === '' || $b === '') {
			return 0;
		}
		if ($a === $b) {
			return 100;
		}
		[$sa, $sb] = [str_replace(' ', '', $a), str_replace(' ', '', $b)];
		if ($sa === $sb) {
			return 90;
		}
		[$short, $long] = strlen($a) <= strlen($b) ? [$a, $b] : [$b, $a];
		if (strlen($short) >= 3 && !in_array($short, self::COMMON, true) && str_starts_with($long, $short . ' ')) {
			return 80;
		}
		$min = min(strlen($sa), strlen($sb));
		if ($min >= 5 && max(strlen($sa), strlen($sb)) < 200 && levenshtein($sa, $sb) <= ($min >= 8 ? 2 : 1)) {
			return 70;
		}
		$words = explode(' ', $long);
		$initials = implode('', array_map(fn ($w) => $w[0], $words));
		if (count($words) >= 3 && str_replace(' ', '', $short) === $initials) {
			return 60;
		}
		[$wa, $wb] = [explode(' ', $a)[0], explode(' ', $b)[0]];
		if (min(strlen($wa), strlen($wb)) >= 4 && !in_array($wa, self::COMMON, true) && !in_array($wb, self::COMMON, true)
			&& ($wa === $wb || (min(strlen($wa), strlen($wb)) >= 5 && levenshtein($wa, $wb) <= 1))) {
			return 50;
		}
		return 0;
	}

	/**
	 * Suppliers a typed name may be another name for, the likeliest first.
	 *
	 * @param iterable<Supplier> $suppliers
	 * @param ?int $firstId one to put first whatever its name (the supplier of the receipt's PO)
	 * @return list<Supplier>
	 */
	public static function suggest(string $typed, iterable $suppliers, ?int $firstId = null, int $max = 3): array {
		if (trim($typed) === '') {
			return [];
		}
		$found = [];
		foreach ($suppliers as $s) {
			$score = $firstId !== null && (int)$s->getId() === $firstId ? 1000 : 0;
			foreach (array_merge([(string)$s->getName()], self::others($s)) as $n) {
				$score = max($score, self::likeness($typed, $n));
			}
			if ($score > 0) {
				$found[] = [$score, $s];
			}
		}
		usort($found, fn ($x, $y) => ($y[0] <=> $x[0]) ?: strcasecmp((string)$x[1]->getName(), (string)$y[1]->getName()));
		return array_map(fn ($x) => $x[1], array_slice($found, 0, $max));
	}
}
