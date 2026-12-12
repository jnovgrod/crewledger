<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Db;

use JsonSerializable;
use OCP\AppFramework\Db\Entity;

/**
 * An employer payroll tax figure for a year (0.4.9): federal (no company) overrides the built-in figures; per company: state unemployment and Maryland FAMLI.
 *
 * @method ?int getYear()
 * @method void setYear(?int $year)
 * @method ?string getKind()
 * @method void setKind(?string $kind)
 * @method ?int getCompanyId()
 * @method void setCompanyId(?int $companyId)
 * @method ?string getState()
 * @method void setState(?string $state)
 * @method ?string getRate()
 * @method void setRate(?string $rate)
 * @method ?string getWageBase()
 * @method void setWageBase(?string $wageBase)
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
class TaxRate extends Entity implements JsonSerializable {
	protected $year = null;
	protected $kind = null;
	protected $companyId = null;
	protected $state = null;
	protected $rate = null;
	protected $wageBase = null;
	protected $note = null;
	protected $createdBy = null;
	protected $createdAt = null;
	protected $updatedBy = null;
	protected $updatedAt = null;

	public function __construct() {
		$this->addType('year', 'integer');
		$this->addType('kind', 'string');
		$this->addType('companyId', 'integer');
		$this->addType('state', 'string');
		$this->addType('rate', 'string');
		$this->addType('wageBase', 'string');
		$this->addType('note', 'string');
		$this->addType('createdBy', 'string');
		$this->addType('createdAt', 'integer');
		$this->addType('updatedBy', 'string');
		$this->addType('updatedAt', 'integer');
	}

	public function jsonSerialize(): array {
		return [
			'id' => $this->id,
			'year' => $this->year,
			'kind' => $this->kind,
			'companyId' => $this->companyId,
			'state' => $this->state,
			'rate' => $this->rate,
			'wageBase' => $this->wageBase,
			'note' => $this->note,
			'createdBy' => $this->createdBy,
			'createdAt' => $this->createdAt,
			'updatedBy' => $this->updatedBy,
			'updatedAt' => $this->updatedAt,
		];
	}
}
