<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Db;

use JsonSerializable;
use OCP\AppFramework\Db\Entity;

/**
 * A workers' comp class code and its rate per $100 of payroll at one company, from a date (0.4.9).
 *
 * @method ?int getCompanyId()
 * @method void setCompanyId(?int $companyId)
 * @method ?string getCode()
 * @method void setCode(?string $code)
 * @method ?string getDescription()
 * @method void setDescription(?string $description)
 * @method ?string getRate()
 * @method void setRate(?string $rate)
 * @method ?string getEffectiveFrom()
 * @method void setEffectiveFrom(?string $effectiveFrom)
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
class CompClass extends Entity implements JsonSerializable {
	protected $companyId = null;
	protected $code = null;
	protected $description = null;
	protected $rate = null;
	protected $effectiveFrom = null;
	protected $note = null;
	protected $createdBy = null;
	protected $createdAt = null;
	protected $updatedBy = null;
	protected $updatedAt = null;

	public function __construct() {
		$this->addType('companyId', 'integer');
		$this->addType('code', 'string');
		$this->addType('description', 'string');
		$this->addType('rate', 'string');
		$this->addType('effectiveFrom', 'string');
		$this->addType('note', 'string');
		$this->addType('createdBy', 'string');
		$this->addType('createdAt', 'integer');
		$this->addType('updatedBy', 'string');
		$this->addType('updatedAt', 'integer');
	}

	public function jsonSerialize(): array {
		return [
			'id' => $this->id,
			'companyId' => $this->companyId,
			'code' => $this->code,
			'description' => $this->description,
			'rate' => $this->rate,
			'effectiveFrom' => $this->effectiveFrom,
			'note' => $this->note,
			'createdBy' => $this->createdBy,
			'createdAt' => $this->createdAt,
			'updatedBy' => $this->updatedBy,
			'updatedAt' => $this->updatedAt,
		];
	}
}
