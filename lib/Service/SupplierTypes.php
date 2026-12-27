<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Service;

use OCA\CrewLedger\AppInfo\Application;
use OCA\CrewLedger\Db\MaterialMapper;
use OCA\CrewLedger\Db\SupplierMapper;
use OCP\IAppConfig;

/**
 * Types of supplier (0.8.3): stainless, laser cutting, hardware… Each material line has one, each
 * supplier any number, so a job's list splits by who sells what. One list for every company.
 */
class SupplierTypes {
	private const KEY = 'supplier_types';
	public const START = [
		'steel' => 'Carbon steel', 'stainless' => 'Stainless steel', 'aluminum' => 'Aluminum', 'hardware' => 'Hardware', 'cutting' => 'Laser and plasma cutting',
		'forming' => 'Forming and rolling', 'machining' => 'Machining', 'finishing' => 'Galvanizing, paint and finishing', 'welding' => 'Welding supplies', 'other' => 'Other',
	];

	public function __construct(
		private IAppConfig $config,
		private MaterialMapper $materials,
		private SupplierMapper $suppliers,
	) {
	}

	/** @return array<string, string> id => name, in order */
	public function all(): array {
		$x = json_decode($this->config->getValueString(Application::APP_ID, self::KEY, ''), true);
		return is_array($x) && $x !== [] ? array_map('strval', $x) : self::START;
	}

	/** @return list<array{id: string, name: string}> */
	public function list(): array {
		$out = [];
		foreach ($this->all() as $id => $name) {
			$out[] = ['id' => (string)$id, 'name' => $name];
		}
		return $out;
	}

	/** The type with this name or id, or null. */
	public function find(?string $s): ?string {
		$s = mb_strtolower(trim((string)$s));
		foreach ($s === '' ? [] : $this->all() as $id => $name) {
			if ($s === (string)$id || $s === mb_strtolower($name)) {
				return (string)$id;
			}
		}
		return null;
	}

	/** @return list<string> a supplier's types that still exist */
	public function of(?string $json): array {
		$x = json_decode((string)$json, true);
		return is_array($x) ? array_values(array_intersect(array_map('strval', array_keys($this->all())), array_map('strval', $x))) : [];
	}

	/**
	 * The whole list as edited: renamed (same id), added (no id) or left out (removed, only when unused).
	 *
	 * @param list<array{id?: ?string, name?: ?string}> $list
	 * @return array{types: list<array{id: string, name: string}>, errors: list<string>}
	 */
	public function save(array $list): array {
		$old = $this->all();
		$new = $names = $errors = [];
		foreach ($list as $x) {
			$name = is_array($x) && is_scalar($x['name'] ?? null) ? (string)EntryRules::cleanText((string)$x['name'], 60) : '';
			if ($name === '') {
				continue;
			}
			if (isset($names[mb_strtolower($name)])) {
				$errors[] = "“{$name}” is on the list twice.";
				continue;
			}
			$names[mb_strtolower($name)] = true;
			$id = is_scalar($x['id'] ?? null) ? (string)$x['id'] : '';
			if (!isset($old[$id]) || isset($new[$id])) {
				$base = substr(trim((string)preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-'), 0, 24) ?: 'type';
				for ($id = $base, $n = 2; isset($old[$id]) || isset($new[$id]); $n++) {
					$id = $base . '-' . $n;
				}
			}
			$new[$id] = $name;
		}
		foreach (array_diff_key($old, $new) as $id => $name) {
			$used = count($this->materials->findWhere(['type' => (string)$id]));
			foreach ($this->suppliers->findWhere([]) as $s) {
				$used += in_array((string)$id, json_decode((string)$s->getTypes(), true) ?: [], true) ? 1 : 0;
			}
			if ($used > 0) {
				$errors[] = "“{$name}” is on {$used} material lines or suppliers, so it can’t be removed. Rename it, or change those first.";
			}
		}
		if ($new === []) {
			$errors[] = 'Keep at least one type.';
		}
		if ($errors === []) {
			$this->config->setValueString(Application::APP_ID, self::KEY, (string)json_encode($new, JSON_FORCE_OBJECT));
		}
		return ['types' => $this->list(), 'errors' => $errors];
	}

	/** A type for a line from its words, among those on the list; null when nothing fits. */
	public function guess(string $text, string $cat): ?string {
		$id = self::guessId($text, $cat);
		return $id !== null && isset($this->all()[$id]) ? $id : null;
	}

	public static function guessId(string $text, string $cat): ?string {
		if ($cat === 'hardware') {
			return 'hardware';
		}
		$rules = $cat === 'outside' ? [
			'cutting' => '/laser|plasma|water ?jet|flame|burn/i',
			'finishing' => '/galv|paint|powder|coat|pickl|passivat|blast|plating|anodiz|zinc/i',
			'machining' => '/machin|mill(ing|ed)|turn(ing|ed)|lathe|bor(e|ing)|drill|\bcnc\b/i',
			'forming' => '/\broll|brake|form|\bbend/i',
			'cutting ' => '/\bcut/i',
		] : [
			'welding' => '/weld(ing)? (wire|rod)|filler|electrode|argon|shielding|abrasive|grinding (disc|wheel)|pickling paste/i',
			'finishing' => '/\bpaint\b|\bprimer\b/i',
			'hardware' => '/\b(hardware|bolts?|nuts?|washers?|screws?|anchors?|eyebolts?|rivets?|studs?)\b/i',
			'stainless' => '/\b(30[1-4]|309|310|31[067]|321|410|420|2205|17-4)[LH]?\b|stainless|\bSST?\b/i',
			'aluminum' => '/\b(6061|6063|5052|5083|5086|3003|2024|7075)\b|alum/i',
			'steel' => '/\bA(36|53|500|513|514|572|588|992|1011|1018)\b|\b(1018|1045|4140|HSS|HRS|CRS)\b|carbon steel|mild steel|\bW\d+ ?[x×]|\b(plate|sheet|angle|channel|beam|tube|tubing|pipe|flat bar|round bar|grating|expanded)\b/i',
		];
		foreach ($rules as $id => $re) {
			if (preg_match($re, $text)) {
				return trim($id);
			}
		}
		return null;
	}
}
