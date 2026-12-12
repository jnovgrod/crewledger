<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Db;

use JsonSerializable;
use OCP\AppFramework\Db\Entity;

/**
 * A plan tier's monthly premium from a date (0.4.9): value = company % (split pct) or the employee's $ a month (split employee).
 *
 * @method ?int getPlanId()
 * @method void setPlanId(?int $planId)
 * @method ?string getTier()
 * @method void setTier(?string $tier)
 * @method ?string getPremium()
 * @method void setPremium(?string $premium)
 * @method ?string getValue()
 * @method void setValue(?string $value)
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
 */
class InsRate extends Entity implements JsonSerializable {
	protected $planId = null;
	protected $tier = null;
	protected $premium = null;
	protected $value = null;
	protected $effectiveFrom = null;
	protected $createdBy = null;
	protected $createdAt = null;
	protected $updatedBy = null;
	protected $updatedAt = null;

	public function __construct() {
		$this->addType('planId', 'integer');
		$this->addType('tier', 'string');
		$this->addType('premium', 'string');
		$this->addType('value', 'string');
		$this->addType('effectiveFrom', 'string');
		$this->addType('createdBy', 'string');
		$this->addType('createdAt', 'integer');
		$this->addType('updatedBy', 'string');
		$this->addType('updatedAt', 'integer');
	}

	public function jsonSerialize(): array {
		return [
			'id' => $this->id,
			'planId' => $this->planId,
			'tier' => $this->tier,
			'premium' => $this->premium,
			'value' => $this->value,
			'effectiveFrom' => $this->effectiveFrom,
			'createdBy' => $this->createdBy,
			'createdAt' => $this->createdAt,
			'updatedBy' => $this->updatedBy,
			'updatedAt' => $this->updatedAt,
		];
	}
}
