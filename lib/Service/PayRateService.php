<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Service;

use OCA\CrewLedger\Db\Audit;
use OCA\CrewLedger\Db\AuditMapper;
use OCA\CrewLedger\Db\PayRate;
use OCA\CrewLedger\Db\PayRateMapper;
use OCA\CrewLedger\Db\Person;
use OCA\CrewLedger\Db\PersonMapper;
use OCP\AppFramework\Utility\ITimeFactory;

/**
 * Pay rates and benefit value per hour (0.4.6, 04): effective-dated, per person. Only people ticked
 * "Sees pay rates" can see or change them; being an approver or a Nextcloud admin isn't enough.
 * The tick itself can only be given by someone who already has it. The first one: an active
 * approver turns it on for themselves while nobody has it.
 */
class PayRateService {
	/** Hours in a working year, to turn a salary into a cost per hour (52 × 40). */
	public const YEAR_HOURS = 2080;
	private const TYPES = ['hourly', 'salary'];

	public function __construct(
		private PayRateMapper $rates,
		private PersonMapper $people,
		private AuditMapper $audit,
		private ITimeFactory $time,
	) {
	}

	/** The active person behind an account, if they see pay rates. */
	public function viewer(?string $uid): ?Person {
		if ($uid === null || $uid === '') {
			return null;
		}
		/** @var ?Person $p */
		$p = $this->people->findOneWhere(['uid' => $uid, 'active' => true]);
		return $p !== null && $p->getSeesRates() ? $p : null;
	}

	public function canSee(?string $uid): bool {
		return $this->viewer($uid) !== null;
	}

	/** @return list<Person> everyone who sees pay rates (active or not) */
	public function seers(): array {
		return array_values(array_filter($this->people->findWhere([], 'last_name'), fn (Person $p) => (bool)$p->getSeesRates()));
	}

	/** Pay plus benefits per hour. Salary is spread over 2080 hours. */
	public static function costPerHour(string $type, float $amount, ?float $benefit): float {
		$pay = $type === 'salary' ? $amount / self::YEAR_HOURS : $amount;
		return round($pay + ($benefit ?? 0.0), 2);
	}

	/**
	 * The rate in force on a date: the latest one starting on or before it.
	 *
	 * @param list<PayRate> $list
	 */
	public static function onDate(array $list, string $date): ?PayRate {
		$best = null;
		foreach ($list as $r) {
			if ((string)$r->getEffectiveFrom() <= $date && ($best === null || (string)$r->getEffectiveFrom() > (string)$best->getEffectiveFrom())) {
				$best = $r;
			}
		}
		return $best;
	}

	/** @return array<string, mixed> */
	private function row(PayRate $r): array {
		$benefit = $r->getBenefitPerHour() === null ? null : (float)$r->getBenefitPerHour();
		return [
			'id' => $r->getId(), 'personId' => $r->getPersonId(), 'effectiveFrom' => $r->getEffectiveFrom(), 'payType' => $r->getPayType(),
			'amount' => (float)$r->getAmount(), 'benefitPerHour' => $benefit, 'note' => $r->getNote(),
			'costPerHour' => self::costPerHour((string)$r->getPayType(), (float)$r->getAmount(), $benefit),
			'createdBy' => $r->getCreatedBy(), 'createdAt' => $r->getCreatedAt(), 'updatedBy' => $r->getUpdatedBy(), 'updatedAt' => $r->getUpdatedAt(),
		];
	}

	/**
	 * Everyone with their rate today and their history (newest first).
	 *
	 * @return array{people: list<array<string, mixed>>, seers: list<array{id: int, displayName: ?string, active: ?bool}>}
	 */
	public function overview(string $today): array {
		$byPerson = [];
		foreach ($this->rates->findWhere([], 'effective_from') as $r) {
			$byPerson[(int)$r->getPersonId()][] = $r;
		}
		$out = [];
		foreach ($this->people->findWhere([], 'last_name') as $p) {
			$list = $byPerson[(int)$p->getId()] ?? [];
			if ($list === [] && (!$p->getOnPayroll() || !$p->getActive())) {
				continue;
			}
			$now = self::onDate($list, $today);
			$next = null;
			foreach ($list as $r) {
				if ((string)$r->getEffectiveFrom() > $today && ($next === null || (string)$r->getEffectiveFrom() < (string)$next->getEffectiveFrom())) {
					$next = $r;
				}
			}
			$hist = array_map(fn (PayRate $r) => $this->row($r), $list);
			usort($hist, fn ($a, $b) => strcmp((string)$b['effectiveFrom'], (string)$a['effectiveFrom']));
			$out[] = ['personId' => (int)$p->getId(), 'displayName' => $p->getDisplayName(), 'companyId' => $p->getCompanyId(), 'payType' => $p->getPayType(),
				'active' => $p->getActive(), 'current' => $now ? $this->row($now) : null, 'next' => $next ? $this->row($next) : null, 'history' => $hist];
		}
		return ['people' => $out, 'seers' => array_map(fn (Person $p) => ['id' => (int)$p->getId(), 'displayName' => $p->getDisplayName(), 'active' => $p->getActive()], $this->seers())];
	}

	/** @return list<array<string, mixed>> every rate, for the backup (only for people who see rates) */
	public function export(): array {
		return array_map(fn (PayRate $r) => $this->row($r), $this->rates->findWhere([], 'id'));
	}

	/**
	 * Add or change a rate line.
	 *
	 * @param array<string, mixed> $d id (to change), personId, effectiveFrom, payType, amount, benefitPerHour, note
	 * @return array{errors: list<string>, rate: ?array<string, mixed>}
	 */
	public function save(array $d, string $uid): array {
		$errors = [];
		$id = isset($d['id']) && $d['id'] !== '' && $d['id'] !== null ? (int)$d['id'] : null;
		$r = $id === null ? new PayRate() : $this->rates->getById($id);
		if ($r === null) {
			return ['errors' => ['That rate is no longer there.'], 'rate' => null];
		}
		$pid = $id === null ? (int)($d['personId'] ?? 0) : (int)$r->getPersonId();
		if ($this->people->getById($pid) === null) {
			$errors[] = 'Pick a person.';
		}
		$from = trim((string)($d['effectiveFrom'] ?? ''));
		if (!EntryRules::isDate($from)) {
			$errors[] = 'Give the date the rate starts.';
		}
		$type = (string)($d['payType'] ?? '');
		if (!in_array($type, self::TYPES, true)) {
			$errors[] = 'Pick hourly or salary.';
		}
		$amount = self::money($d['amount'] ?? null);
		if ($amount === null || $amount <= 0) {
			$errors[] = $type === 'salary' ? 'Give the yearly salary in dollars.' : 'Give the hourly rate in dollars.';
		} elseif ($type === 'hourly' && $amount > 1000) {
			$errors[] = 'That hourly rate looks too high (over $1,000). For a yearly salary pick “Salary”.';
		} elseif ($type === 'salary' && ($amount < 1000 || $amount > 10000000)) {
			$errors[] = 'A yearly salary should be between $1,000 and $10,000,000.';
		}
		$benefitRaw = $d['benefitPerHour'] ?? null;
		$benefit = ($benefitRaw === null || trim((string)$benefitRaw) === '') ? null : self::money($benefitRaw);
		if ($benefitRaw !== null && trim((string)$benefitRaw) !== '' && ($benefit === null || $benefit < 0 || $benefit > 500)) {
			$errors[] = 'Benefit value per hour should be between $0 and $500 (or left empty).';
		}
		if ($errors === []) {
			foreach ($this->rates->findWhere(['person_id' => $pid, 'effective_from' => $from]) as $other) {
				if ($other->getId() !== $id) {
					$errors[] = 'There’s already a rate starting ' . $from . ' for this person. Change that one instead.';
				}
			}
		}
		if ($errors !== []) {
			return ['errors' => $errors, 'rate' => null];
		}
		$before = $id === null ? null : $r->jsonSerialize();
		$r->setPersonId($pid);
		$r->setEffectiveFrom($from);
		$r->setPayType($type);
		$r->setAmount(number_format((float)$amount, 2, '.', ''));
		$r->setBenefitPerHour($benefit === null ? null : number_format($benefit, 2, '.', ''));
		$r->setNote(EntryRules::cleanText(isset($d['note']) ? (string)$d['note'] : null, 500));
		$now = $this->time->getTime();
		if ($id === null) {
			$r->setCreatedBy($uid);
			$r->setCreatedAt($now);
			$r = $this->rates->insert($r);
		} else {
			$r->setUpdatedBy($uid);
			$r->setUpdatedAt($now);
			$r = $this->rates->update($r);
		}
		$this->log((int)$r->getId(), $id === null ? 'create' : 'update', $uid, ['before' => $before, 'after' => $r->jsonSerialize()]);
		return ['errors' => [], 'rate' => $this->row($r)];
	}

	/** @return list<string> errors */
	public function remove(int $id, string $uid): array {
		$r = $this->rates->getById($id);
		if ($r === null) {
			return ['That rate is already gone.'];
		}
		$this->log($id, 'remove', $uid, ['before' => $r->jsonSerialize()]);
		$this->rates->delete($r);
		return [];
	}

	/**
	 * Give or take away "Sees pay rates".
	 *
	 * @return list<string> errors
	 */
	public function setAccess(int $personId, bool $on, string $uid): array {
		/** @var ?Person $target */
		$target = $this->people->getById($personId);
		if ($target === null) {
			return ['Pick a person.'];
		}
		$me = $this->viewer($uid);
		if ($me === null) {
			$anyone = array_filter($this->seers(), fn (Person $p) => (bool)$p->getActive());
			/** @var ?Person $self */
			$self = $this->people->findOneWhere(['uid' => $uid, 'active' => true]);
			$first = $anyone === [] && $on && $self !== null && $self->getIsAdministrator() && (int)$self->getId() === $personId;
			if (!$first) {
				return [$anyone === []
					? 'Nobody sees pay rates yet. An administrator turns them on for themselves first (their own name on the list).'
					: 'Only someone who sees pay rates can change who sees them.'];
			}
		}
		// 0.4.8 (decided 2026-12-10): after the first person, pay rates go only to people ticked Supervisor.
		if ($on && $me !== null && (int)$target->getId() !== (int)$me->getId() && !$target->getSupervisor()) {
			return [$target->getDisplayName() . ' isn’t ticked Supervisor (People tab). Pay rates go only to supervisors.'];
		}
		if ($on && (!$target->getActive() || $target->getUid() === null)) {
			return ['Only an active person with a Nextcloud account can see pay rates.'];
		}
		$target->setSeesRates($on);
		$this->people->update($target);
		$this->log($personId, $on ? 'rates_on' : 'rates_off', $uid, ['person' => $target->getDisplayName()]);
		return [];
	}

	private static function money(mixed $v): ?float {
		if ($v === null) {
			return null;
		}
		$s = str_replace([',', '$', ' '], '', trim((string)$v));
		return is_numeric($s) ? round((float)$s, 2) : null;
	}

	private function log(int $id, string $action, string $uid, array $data): void {
		$a = new Audit();
		$a->setEntity(in_array($action, ['rates_on', 'rates_off'], true) ? 'person' : 'pay_rate');
		$a->setEntityId($id);
		$a->setAction($action);
		$a->setUid($uid);
		$a->setData(json_encode($data) ?: null);
		$a->setCreatedAt($this->time->getTime());
		$this->audit->insert($a);
	}
}
