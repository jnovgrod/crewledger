<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Db;

use JsonSerializable;
use OCP\AppFramework\Db\Entity;

/**
 * A company's health, dental or vision plan (0.4.9). split: pct (company pays a % of the premium) | employee (the employee pays a set $ a month, the company the rest).
 *
 * @method ?int getCompanyId()
 * @method void setCompanyId(?int $companyId)
 * @method ?string getKind()
 * @method void setKind(?string $kind)
 * @method ?string getName()
 * @method void setName(?string $name)
 * @method ?string getSplit()
 * @method void setSplit(?string $split)
 * @method ?bool getActive()
 * @method void setActive(?bool $active)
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
class InsPlan extends Entity implements JsonSerializable {
	protected $companyId = null;
	protected $kind = null;
	protected $name = null;
	protected $split = null;
	protected $active = null;
	protected $note = null;
	protected $createdBy = null;
	protected $createdAt = null;
	protected $updatedBy = null;
	protected $updatedAt = null;

	public function __construct() {
		$this->addType('companyId', 'integer');
		$this->addType('kind', 'string');
		$this->addType('name', 'string');
		$this->addType('split', 'string');
		$this->addType('active', 'boolean');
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
			'kind' => $this->kind,
			'name' => $this->name,
			'split' => $this->split,
			'active' => $this->active,
			'note' => $this->note,
			'createdBy' => $this->createdBy,
			'createdAt' => $this->createdAt,
			'updatedBy' => $this->updatedBy,
			'updatedAt' => $this->updatedAt,
		];
	}
}
