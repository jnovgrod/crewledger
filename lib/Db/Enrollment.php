<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Db;

use JsonSerializable;
use OCP\AppFramework\Db\Entity;

/**
 * A person on a plan, in a tier, from a date (0.4.9); tier waived = not on that kind of plan from that date.
 *
 * @method ?int getPersonId()
 * @method void setPersonId(?int $personId)
 * @method ?string getKind()
 * @method void setKind(?string $kind)
 * @method ?int getPlanId()
 * @method void setPlanId(?int $planId)
 * @method ?string getTier()
 * @method void setTier(?string $tier)
 * @method ?string getEffectiveFrom()
 * @method void setEffectiveFrom(?string $effectiveFrom)
 * @method ?string getCreatedBy()
 * @method void setCreatedBy(?string $createdBy)
 * @method ?int getCreatedAt()
 * @method void setCreatedAt(?int $createdAt)
 * @method ?string getUpdatedBy()
 * @method void setUpdatedBy(?string $updatedBy)
 * @method ?int getUpdatedAt()
 * @method void setUpdatedAt(?int $updatedAt)
 * @method ?string getPremium()
 * @method void setPremium(?string $premium)
 */
class Enrollment extends Entity implements JsonSerializable {
	protected $personId = null;
	protected $kind = null;
	protected $planId = null;
	protected $tier = null;
	protected $premium = null;
	protected $effectiveFrom = null;
	protected $createdBy = null;
	protected $createdAt = null;
	protected $updatedBy = null;
	protected $updatedAt = null;

	public function __construct() {
		$this->addType('personId', 'integer');
		$this->addType('kind', 'string');
		$this->addType('planId', 'integer');
		$this->addType('tier', 'string');
		$this->addType('premium', 'string');
		$this->addType('effectiveFrom', 'string');
		$this->addType('createdBy', 'string');
		$this->addType('createdAt', 'integer');
		$this->addType('updatedBy', 'string');
		$this->addType('updatedAt', 'integer');
	}

	public function jsonSerialize(): array {
		return [
			'id' => $this->id,
			'personId' => $this->personId,
			'kind' => $this->kind,
			'planId' => $this->planId,
			'premium' => $this->premium,
			'tier' => $this->tier,
			'effectiveFrom' => $this->effectiveFrom,
			'createdBy' => $this->createdBy,
			'createdAt' => $this->createdAt,
			'updatedBy' => $this->updatedBy,
			'updatedAt' => $this->updatedAt,
		];
	}
}
