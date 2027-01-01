<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Service;

use OCA\CrewLedger\Db\Audit;
use OCA\CrewLedger\Db\AuditMapper;
use OCA\CrewLedger\Db\CompanyMapper;
use OCA\CrewLedger\Db\Supplier;
use OCA\CrewLedger\Db\SupplierMapper;
use OCP\AppFramework\Utility\ITimeFactory;

/**
 * The supplier list (06; 0.4.7): one list for every company. Each supplier says which companies buy
 * there (a supplier that won't ship to one company just isn't ticked for it) and the account number
 * each company has with it. Office only. Suppliers are never removed, only marked not active, so
 * old POs keep their supplier.
 */
class SupplierService {
	public const FIELDS = ['name' => 128, 'contact' => 128, 'email' => 255, 'phone' => 64, 'address' => 1000, 'notes' => 2000];

	/** Column headings a supplier spreadsheet may use (QuickBooks vendor lists included), lower case. */
	private const HEADINGS = [
		'name' => ['name', 'supplier', 'supplier name', 'vendor', 'vendor name', 'company', 'company name', 'display name', 'vendor display name'],
		'contact' => ['contact', 'contact name', 'full name', 'rep', 'sales rep', 'attention', 'attn'],
		'email' => ['email', 'e-mail', 'email address', 'e-mail address'],
		'phone' => ['phone', 'phone number', 'telephone', 'tel', 'main phone', 'work phone'],
		'address' => ['address', 'billing address', 'mailing address', 'full address'],
		'street' => ['street', 'street address', 'address 1', 'address line 1', 'billing address line 1', 'billing street'],
		'street2' => ['address 2', 'address line 2', 'billing address line 2'],
		'city' => ['city', 'billing city', 'town'],
		'state' => ['state', 'billing state', 'st', 'state/province', 'province'],
		'zip' => ['zip', 'zip code', 'postal code', 'billing zip', 'billing postal code', 'postcode'],
		'account' => ['account', 'account number', 'account #', 'account no', 'account no.', 'acct', 'acct #', 'our account', 'customer number', 'customer #'],
		'notes' => ['notes', 'note', 'memo', 'comments'],
	];

	public function __construct(
		private SupplierMapper $suppliers,
		private CompanyMapper $companies,
		private AuditMapper $audit,
		private ITimeFactory $time,
		private SupplierTypes $types,
	) {
	}

	/** @return array<string, string> company id => account number (empty if not known) */
	public static function companiesOf(Supplier $s): array {
		$c = json_decode((string)$s->getCompanies(), true);
		$out = [];
		foreach (is_array($c) ? $c : [] as $k => $v) {
			$out[(string)$k] = is_string($v) ? $v : '';
		}
		return $out;
	}

	/**
	 * Companies that have terms with the supplier (bought on account, invoiced later; 0.7.3), with
	 * the terms as typed (e.g. Net 30; may be empty). Only companies that buy there count.
	 *
	 * @return array<string, string> company id => terms
	 */
	public static function termsOf(Supplier $s): array {
		$t = json_decode((string)$s->getTerms(), true);
		$buys = self::companiesOf($s);
		$out = [];
		foreach (is_array($t) ? $t : [] as $k => $v) {
			if (array_key_exists((string)$k, $buys)) {
				$out[(string)$k] = is_string($v) ? $v : '';
			}
		}
		return $out;
	}

	public function hasTerms(Supplier $s, int $companyId): bool {
		return $s->getActive() !== false && array_key_exists((string)$companyId, self::termsOf($s));
	}

	/** @return array<string, mixed> */
	public function row(Supplier $s): array {
		return ['buysFor' => self::companiesOf($s), 'termsFor' => self::termsOf($s), 'types' => $this->types->of($s->getTypes()), 'aliases' => SupplierNames::others($s), 'active' => $s->getActive() !== false] + $s->jsonSerialize();
	}

	/**
	 * Suppliers each company has terms with, for the phone's "Invoiced (we have terms)" (0.7.3).
	 * Names and terms only: no account numbers or contacts.
	 *
	 * @return array<string, list<array{id: int, name: string, terms: string}>> company id => suppliers
	 */
	public function termsForPhone(): array {
		$out = [];
		foreach ($this->suppliers->findWhere([], 'name') as $s) {
			if ($s->getActive() === false) {
				continue;
			}
			foreach (self::termsOf($s) as $cid => $terms) {
				$out[$cid][] = ['id' => (int)$s->getId(), 'name' => (string)$s->getName(), 'terms' => $terms];
			}
		}
		foreach ($out as &$list) {
			usort($list, fn ($a, $b) => strcasecmp($a['name'], $b['name']));
		}
		return $out;
	}

	/** @return list<Supplier> active suppliers the company buys from */
	public function forCompany(int $companyId): array {
		return array_values(array_filter($this->suppliers->findWhere([], 'name'), fn ($s) => $s->getActive() !== false && $this->buysFor($s, $companyId)));
	}

	/**
	 * Suppliers to suggest on the phone as a vendor is typed (0.8.11), per company: names only, no
	 * account numbers, terms or contacts.
	 *
	 * @param ?int $only just this company's
	 * @return array<string, list<array{id: int, name: string, also: list<string>}>> company id => suppliers
	 */
	public function namesForPhone(?int $only): array {
		$out = [];
		foreach ($this->suppliers->findWhere([], 'name') as $s) {
			if ($s->getActive() === false) {
				continue;
			}
			foreach (array_keys(self::companiesOf($s)) as $cid) {
				if ($only === null || (int)$cid === $only) {
					$out[(string)$cid][] = ['id' => (int)$s->getId(), 'name' => (string)$s->getName(), 'also' => SupplierNames::others($s)];
				}
			}
		}
		foreach ($out as &$list) {
			usort($list, fn ($a, $b) => strcasecmp($a['name'], $b['name']));
		}
		return $out;
	}

	/**
	 * What a typed vendor means for a company: the supplier it matches, or the ones it may be another
	 * name for (0.8.11).
	 *
	 * @return array{supplier: ?array{id: int, name: string}, suggestions: list<array{id: int, name: string}>}
	 */
	public function lookUp(string $name, int $companyId, ?int $poSupplierId = null): array {
		$mine = $this->forCompany($companyId);
		$short = fn (Supplier $s) => ['id' => (int)$s->getId(), 'name' => (string)$s->getName()];
		$hit = SupplierNames::match($name, $mine);
		return ['supplier' => $hit === null ? null : $short($hit),
			'suggestions' => $hit !== null ? [] : array_map($short, SupplierNames::suggest($name, $mine, $poSupplierId))];
	}

	/**
	 * Remember another name for a supplier (0.8.11), so a receipt typed that way finds it. A name that
	 * already means another supplier is refused.
	 *
	 * @return array{supplier: ?array<string, mixed>, errors: list<string>}
	 */
	public function learnName(int $id, string $name, string $uid): array {
		$s = $this->suppliers->getById($id);
		if ($s === null) {
			return ['supplier' => null, 'errors' => ['Unknown supplier.']];
		}
		$name = EntryRules::cleanText($name, 100000) ?? '';
		$key = QboService::norm($name);
		if ($key === '') {
			return ['supplier' => null, 'errors' => ['Type the name first.']];
		}
		if (mb_strlen($name) > SupplierNames::MAX_LENGTH) {
			return ['supplier' => null, 'errors' => ['That name is too long (at most ' . SupplierNames::MAX_LENGTH . ' characters).']];
		}
		foreach ($this->suppliers->findWhere([]) as $x) {
			if ((int)$x->getId() !== $id && in_array($key, SupplierNames::keys($x), true)) {
				return ['supplier' => null, 'errors' => ['“' . $name . '” already means ' . $x->getName() . ' on the supplier list.']];
			}
		}
		if (!in_array($key, SupplierNames::keys($s), true)) {
			$before = $s->jsonSerialize();
			$s->setAliases((string)json_encode(array_merge(SupplierNames::others($s), [$name])));
			$s->setUpdatedAt($this->time->getTime());
			$s = $this->suppliers->update($s);
			$this->log($id, 'update', $uid, $before);
		}
		return ['supplier' => $this->row($s), 'errors' => []];
	}

	/**
	 * Take a learned name off. Receipts already tied to the supplier stay tied.
	 *
	 * @return array{supplier: ?array<string, mixed>, errors: list<string>}
	 */
	public function forgetName(int $id, string $name, string $uid): array {
		$s = $this->suppliers->getById($id);
		if ($s === null) {
			return ['supplier' => null, 'errors' => ['Unknown supplier.']];
		}
		$have = SupplierNames::others($s);
		$keep = array_values(array_filter($have, fn ($x) => $x !== $name));
		if (count($keep) !== count($have)) {
			$before = $s->jsonSerialize();
			$s->setAliases($keep === [] ? null : (string)json_encode($keep));
			$s->setUpdatedAt($this->time->getTime());
			$s = $this->suppliers->update($s);
			$this->log($id, 'update', $uid, $before);
		}
		return ['supplier' => $this->row($s), 'errors' => []];
	}

	/** @return list<array<string, mixed>> */
	public function list(bool $activeOnly = false): array {
		$out = [];
		foreach ($this->suppliers->findWhere([], 'name') as $s) {
			if (!$activeOnly || $s->getActive() !== false) {
				$out[] = $this->row($s);
			}
		}
		usort($out, fn ($a, $b) => strcasecmp((string)$a['name'], (string)$b['name']));
		return $out;
	}

	public function get(int $id): ?Supplier {
		return $this->suppliers->getById($id);
	}

	public function buysFor(Supplier $s, int $companyId): bool {
		return array_key_exists((string)$companyId, self::companiesOf($s));
	}

	public function account(Supplier $s, int $companyId): string {
		return self::companiesOf($s)[(string)$companyId] ?? '';
	}

	/** This supplier sells this type too (0.8.3). */
	public function addType(int $id, string $type, string $uid): void {
		$s = $this->suppliers->getById($id);
		$have = $s !== null ? $this->types->of($s->getTypes()) : [];
		if ($s !== null && !in_array($type, $have, true)) {
			$this->save(['id' => $id, 'types' => array_merge($have, [$type])], $uid);
		}
	}

	private function byName(string $name): ?Supplier {
		$key = mb_strtolower(trim($name));
		foreach ($this->suppliers->findWhere([]) as $s) {
			if (mb_strtolower(trim((string)$s->getName())) === $key) {
				return $s;
			}
		}
		// 0.8.11: a name learned for a supplier is that supplier (a list loaded again fills it in
		// instead of adding it a second time)
		$key = QboService::norm($name);
		foreach ($key === '' ? [] : $this->suppliers->findWhere([]) as $s) {
			if (in_array($key, array_map([QboService::class, 'norm'], SupplierNames::others($s)), true)) {
				return $s;
			}
		}
		return null;
	}

	/**
	 * Add or change a supplier.
	 *
	 * @param array<string, mixed> $d name, contact, email, phone, address, notes, active,
	 *                                buysFor: {companyId: account number}
	 * @return array{supplier: ?array<string, mixed>, errors: list<string>}
	 */
	public function save(array $d, string $uid): array {
		$id = isset($d['id']) && $d['id'] !== '' && $d['id'] !== null ? (int)$d['id'] : null;
		$s = $id ? $this->suppliers->getById($id) : new Supplier();
		if ($s === null) {
			return ['supplier' => null, 'errors' => ['Unknown supplier.']];
		}
		$before = $id ? $s->jsonSerialize() : null;
		$errors = [];
		foreach (self::FIELDS as $f => $max) {
			if (!array_key_exists($f, $d)) {
				continue;
			}
			$v = EntryRules::cleanText(is_scalar($d[$f]) ? (string)$d[$f] : null, 100000);
			if ($v !== null && mb_strlen($v) > $max) {
				$errors[] = ucfirst($f) . " is too long (at most {$max} characters).";
			}
			$s->{'set' . ucfirst($f)}($v);
		}
		if (trim((string)$s->getName()) === '') {
			$errors[] = 'Enter the supplier’s name.';
		} else {
			$same = $this->byName((string)$s->getName());
			if ($same !== null && $same->getId() !== $s->getId()) {
				$errors[] = mb_strtolower(trim((string)$same->getName())) === mb_strtolower(trim((string)$s->getName())) ? '“' . $s->getName() . '” is already on the supplier list.'
					: '“' . $s->getName() . '” is another name for ' . $same->getName() . ' on the supplier list. Take it off there first if it’s a different supplier.';
			}
		}
		if ($s->getEmail() !== null && !filter_var($s->getEmail(), FILTER_VALIDATE_EMAIL)) {
			$errors[] = 'The email address doesn’t look right.';
		}
		if (array_key_exists('buysFor', $d)) {
			$known = [];
			foreach ($this->companies->findWhere([]) as $c) {
				$known[(string)$c->getId()] = true;
			}
			$map = [];
			foreach (is_array($d['buysFor']) ? $d['buysFor'] : [] as $cid => $acct) {
				if (!isset($known[(string)$cid]) || $acct === false || $acct === null) {
					continue;
				}
				$a = EntryRules::cleanText(is_scalar($acct) && $acct !== true ? (string)$acct : '', 64) ?? '';
				$map[(string)$cid] = $a;
			}
			$s->setCompanies($map === [] ? null : (json_encode($map, JSON_FORCE_OBJECT) ?: null));
		}
		// 0.7.3: terms per company, {companyId: "Net 30"}; false/null = no terms. Only companies ticked.
		if (array_key_exists('termsFor', $d)) {
			$buys = self::companiesOf($s);
			$tmap = [];
			foreach (is_array($d['termsFor']) ? $d['termsFor'] : [] as $cid => $t) {
				if (!array_key_exists((string)$cid, $buys) || $t === false || $t === null) {
					continue;
				}
				$tmap[(string)$cid] = EntryRules::cleanText(is_scalar($t) && $t !== true ? (string)$t : '', 64) ?? '';
			}
			$s->setTerms($tmap === [] ? null : (json_encode($tmap, JSON_FORCE_OBJECT) ?: null));
		} elseif (array_key_exists('buysFor', $d) && $s->getTerms() !== null) {
			// a company no longer ticked loses its terms too
			$keep = array_intersect_key(json_decode((string)$s->getTerms(), true) ?: [], self::companiesOf($s));
			$s->setTerms($keep === [] ? null : (json_encode($keep, JSON_FORCE_OBJECT) ?: null));
		}
		if (array_key_exists('types', $d)) {
			$ty = array_values(array_unique(array_filter(array_map(fn ($x) => $this->types->find(is_scalar($x) ? (string)$x : null), is_array($d['types']) ? $d['types'] : []))));
			$s->setTypes($ty === [] ? null : (string)json_encode($ty));
		}
		if (array_key_exists('active', $d)) {
			$s->setActive(filter_var($d['active'], FILTER_VALIDATE_BOOLEAN));
		} elseif (!$id) {
			$s->setActive(true);
		}
		if ($errors !== []) {
			return ['supplier' => null, 'errors' => $errors];
		}
		$now = $this->time->getTime();
		$s->setUpdatedAt($now);
		if (!$id) {
			$s->setCreatedBy($uid);
			$s->setCreatedAt($now);
			$s = $this->suppliers->insert($s);
		} else {
			$s = $this->suppliers->update($s);
		}
		$this->log((int)$s->getId(), $id ? 'update' : 'create', $uid, $before);
		return ['supplier' => $this->row($s), 'errors' => []];
	}

	/**
	 * Which column holds what, from the heading row.
	 *
	 * @param list<string> $head
	 * @return array<string, int> field => column
	 */
	public static function headingMap(array $head): array {
		$map = [];
		foreach ($head as $i => $h) {
			$k = mb_strtolower(trim((string)preg_replace('/\s+/', ' ', str_replace(['_', ':'], ' ', $h))));
			foreach (self::HEADINGS as $field => $names) {
				if (!isset($map[$field]) && in_array($k, $names, true)) {
					$map[$field] = $i;
					break;
				}
			}
		}
		return $map;
	}

	/**
	 * Suppliers from a spreadsheet's rows (first row = headings). Those already on the list (same
	 * name) only get their empty fields filled, unless $overwrite. Every supplier loaded is ticked for
	 * the companies given; an account number column goes to each of those companies.
	 *
	 * @param list<list<string>> $rows
	 * @param list<int> $companyIds
	 * @return array{added: int, filled: int, unchanged: int, notes: list<string>, errors: list<string>}
	 */
	public function import(array $rows, array $companyIds, bool $overwrite, string $uid): array {
		$res = ['added' => 0, 'filled' => 0, 'unchanged' => 0, 'notes' => [], 'errors' => []];
		if (count($rows) < 2) {
			$res['errors'][] = 'The sheet needs a heading row and at least one supplier.';
			return $res;
		}
		$map = self::headingMap($rows[0]);
		if (!isset($map['name'])) {
			$res['errors'][] = 'No supplier name column found. Name the column “Name”, “Supplier” or “Vendor”.';
			return $res;
		}
		$valid = [];
		foreach ($this->companies->findWhere([]) as $c) {
			$valid[(int)$c->getId()] = true;
		}
		$companyIds = array_values(array_filter(array_map('intval', $companyIds), fn ($i) => isset($valid[$i])));
		if ($companyIds === []) {
			$res['errors'][] = 'Tick the company (or companies) that buy from these suppliers.';
			return $res;
		}
		$seen = [];
		foreach (array_slice($rows, 1, 5000) as $n => $r) {
			$get = fn (string $f) => isset($map[$f]) ? trim((string)($r[$map[$f]] ?? '')) : '';
			$name = $get('name');
			if ($name === '') {
				continue;
			}
			$key = mb_strtolower($name);
			if (isset($seen[$key])) {
				$res['notes'][] = "Row " . ($n + 2) . ": “{$name}” is in the sheet twice; the first row was used.";
				continue;
			}
			$seen[$key] = true;
			$address = $get('address');
			if ($address === '') {
				$cityLine = trim(implode(' ', array_filter([trim($get('city') . ($get('state') !== '' ? ',' : '')), $get('state'), $get('zip')])));
				$address = implode("\n", array_filter([$get('street'), $get('street2'), $cityLine]));
			}
			$fields = ['contact' => $get('contact'), 'email' => $get('email'), 'phone' => $get('phone'), 'address' => $address, 'notes' => $get('notes')];
			if ($fields['email'] !== '' && !filter_var($fields['email'], FILTER_VALIDATE_EMAIL)) {
				$res['notes'][] = "{$name}: email “{$fields['email']}” left out (doesn’t look like an address).";
				$fields['email'] = '';
			}
			$acct = $get('account');
			$row = $this->byName($name);
			if ($row === null) {
				$buys = [];
				foreach ($companyIds as $cid) {
					$buys[(string)$cid] = $acct;
				}
				$r2 = $this->save(['name' => $name] + array_map(fn ($v) => $v === '' ? null : $v, $fields) + ['buysFor' => $buys], $uid);
				if ($r2['errors'] !== []) {
					$res['errors'][] = $name . ': ' . implode(' ', $r2['errors']);
				} else {
					$res['added']++;
				}
				continue;
			}
			$change = ['id' => (int)$row->getId()];
			foreach ($fields as $f => $v) {
				$cur = (string)$row->{'get' . ucfirst($f)}();
				if ($v !== '' && ($cur === '' || ($overwrite && $cur !== $v))) {
					$change[$f] = $v;
				}
			}
			$buys = self::companiesOf($row);
			$buysChanged = false;
			foreach ($companyIds as $cid) {
				$k = (string)$cid;
				if (!array_key_exists($k, $buys) || ($acct !== '' && ($buys[$k] === '' || $overwrite) && $buys[$k] !== $acct)) {
					$buys[$k] = $acct !== '' ? $acct : ($buys[$k] ?? '');
					$buysChanged = true;
				}
			}
			if ($buysChanged) {
				$change['buysFor'] = $buys;
			}
			if (count($change) === 1) {
				$res['unchanged']++;
				continue;
			}
			$r2 = $this->save($change, $uid);
			if ($r2['errors'] !== []) {
				$res['errors'][] = $name . ': ' . implode(' ', $r2['errors']);
			} else {
				$res['filled']++;
			}
		}
		return $res;
	}

	/**
	 * Suppliers from a setup file: [{name, contact, email, phone, address, notes, companies}], where
	 * companies is a list of company codes ["LT", "EPI"] or a map {"LT": "account number"}.
	 *
	 * @param list<mixed> $list
	 * @param array<string, int> $codes company code => id
	 * @return array{count: int, errors: list<string>, changes: list<string>}
	 */
	public function importSetup(array $list, array $codes, bool $overwrite, string $uid): array {
		$res = ['count' => 0, 'errors' => [], 'changes' => []];
		foreach ($list as $x) {
			if (!is_array($x) || trim((string)($x['name'] ?? '')) === '') {
				$res['errors'][] = 'Supplier without a name left out.';
				continue;
			}
			$name = trim((string)$x['name']);
			$buys = [];
			$cos = $x['companies'] ?? [];
			foreach (is_array($cos) ? $cos : [] as $k => $v) {
				[$code, $acct] = is_int($k) ? [(string)$v, ''] : [(string)$k, is_scalar($v) ? (string)$v : ''];
				$cid = $codes[strtoupper(trim($code))] ?? null;
				if ($cid === null) {
					$res['errors'][] = "{$name}: unknown company “{$code}”.";
					continue;
				}
				$buys[(string)$cid] = $acct;
			}
			$row = $this->byName($name);
			$d = ['name' => $row !== null ? (string)$row->getName() : $name];
			foreach (['contact', 'email', 'phone', 'address', 'notes'] as $f) {
				if (isset($x[$f]) && is_scalar($x[$f]) && trim((string)$x[$f]) !== '') {
					$v = trim((string)$x[$f]);
					$cur = $row ? (string)$row->{'get' . ucfirst($f)}() : '';
					if ($row === null || $cur === '' || $overwrite) {
						$d[$f] = $v;
					} elseif ($cur !== $v) {
						$res['changes'][] = "Supplier {$name}: kept {$f} “{$cur}” (file has “{$v}”).";
					}
				}
			}
			if ($row !== null) {
				$d['id'] = (int)$row->getId();
				$have = self::companiesOf($row);
				foreach ($buys as $k => $a) {
					if (!array_key_exists($k, $have) || ($a !== '' && ($have[$k] === '' || $overwrite))) {
						$have[$k] = $a !== '' ? $a : ($have[$k] ?? '');
					}
				}
				$buys = $have;
			}
			$d['buysFor'] = $buys;
			// 0.7.3: "terms": {"LT": "Net 30"} (or a list of codes); added to what's there, never taken away
			if (is_array($x['terms'] ?? null)) {
				$tm = $row !== null ? self::termsOf($row) : [];
				foreach ($x['terms'] as $k => $v) {
					[$code, $t] = is_int($k) ? [(string)$v, ''] : [(string)$k, is_scalar($v) ? (string)$v : ''];
					$cid = $codes[strtoupper(trim($code))] ?? null;
					if ($cid !== null && array_key_exists((string)$cid, $buys) && (!array_key_exists((string)$cid, $tm) || ($t !== '' && ($tm[(string)$cid] === '' || $overwrite)))) {
						$tm[(string)$cid] = $t !== '' ? $t : ($tm[(string)$cid] ?? '');
					}
				}
				$d['termsFor'] = $tm;
			}
			// 0.8.3: "types": ["Stainless steel"]; added, never taken away
			if (is_array($x['types'] ?? null)) {
				$d['types'] = array_merge($row !== null ? $this->types->of($row->getTypes()) : [], $x['types']);
			}
			$r = $this->save($d, $uid);
			if ($r['errors'] !== []) {
				$res['errors'][] = $name . ': ' . implode(' ', $r['errors']);
				continue;
			}
			// 0.8.11: "otherNames": ["Acme Trading Co LLC"]; added, never taken away
			foreach (is_array($x['otherNames'] ?? null) ? $x['otherNames'] : [] as $o) {
				$l = $this->learnName((int)$r['supplier']['id'], is_scalar($o) ? (string)$o : '', $uid);
				foreach ($l['errors'] as $e) {
					$res['errors'][] = $name . ': ' . $e;
				}
			}
			$res['count']++;
		}
		return $res;
	}

	private function log(int $id, string $action, string $uid, ?array $before): void {
		$a = new Audit();
		$a->setEntity('supplier');
		$a->setEntityId($id);
		$a->setAction($action);
		$a->setUid($uid);
		$a->setData($before === null ? null : (json_encode(['before' => $before]) ?: null));
		$a->setCreatedAt($this->time->getTime());
		$this->audit->insert($a);
	}
}
