<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Db;

use JsonSerializable;
use OCP\AppFramework\Db\Entity;

/**
 * A person's pay from a date (0.4.6): hourly rate or yearly salary, and the value of their benefits
 * per hour (for loaded wage and prevailing-wage fringe credit). Seen only by people ticked "Sees pay rates".
 *
 * @method ?int getPersonId()
 * @method void setPersonId(?int $personId)
 * @method ?string getEffectiveFrom()
 * @method void setEffectiveFrom(?string $effectiveFrom)
 * @method ?string getPayType()
 * @method void setPayType(?string $payType)
 * @method ?string getAmount()
 * @method void setAmount(?string $amount)
 * @method ?string getBenefitPerHour()
 * @method void setBenefitPerHour(?string $benefitPerHour)
 * @method ?string getNote()
 * @method void setNote(?string $note)
 * @method ?string getCreatedBy()
 * @method void setCreatedBy(?string $createdBy)
 * @method ?int getCreatedAt()
 * @method void setCreatedAt(?int $createdAt)
 * @method ?string getUpdatedBy()
 * @method void setUpdatedBy(?string $updatedBy)
 * @method ?int getUpdatedAt()
 * @method void setUpdatedAt(?int $updatedAt)
 */
class PayRate extends Entity implements JsonSerializable {
	protected $personId = null;
	protected $effectiveFrom = null;
	protected $payType = null;
	protected $amount = null;
	protected $benefitPerHour = null;
	protected $note = null;
	protected $createdBy = null;
	protected $createdAt = null;
	protected $updatedBy = null;
	protected $updatedAt = null;

	public function __construct() {
		$this->addType('personId', 'integer');
		$this->addType('effectiveFrom', 'string');
		$this->addType('payType', 'string');
		$this->addType('amount', 'string');
		$this->addType('benefitPerHour', 'string');
		$this->addType('note', 'string');
		$this->addType('createdBy', 'string');
		$this->addType('createdAt', 'integer');
		$this->addType('updatedBy', 'string');
		$this->addType('updatedAt', 'integer');
	}

	public function jsonSerialize(): array {
		return [
			'id' => $this->id,
			'personId' => $this->personId,
			'effectiveFrom' => $this->effectiveFrom,
			'payType' => $this->payType,
			'amount' => $this->amount,
			'benefitPerHour' => $this->benefitPerHour,
			'note' => $this->note,
			'createdBy' => $this->createdBy,
			'createdAt' => $this->createdAt,
			'updatedBy' => $this->updatedBy,
			'updatedAt' => $this->updatedAt,
		];
	}
}
