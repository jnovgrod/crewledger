<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Db;

use JsonSerializable;
use OCP\AppFramework\Db\Entity;

/**
 * A benefit cost for one person (scope person: counts as prevailing-wage fringe) or a job-cost cost for a company (scope company: payroll taxes, workers comp; not fringe). Effective-dated (0.4.8). method: month | year | pct | hour.
 *
 * @method ?string getScope()
 * @method void setScope(?string $scope)
 * @method ?int getPersonId()
 * @method void setPersonId(?int $personId)
 * @method ?int getCompanyId()
 * @method void setCompanyId(?int $companyId)
 * @method ?string getKind()
 * @method void setKind(?string $kind)
 * @method ?string getName()
 * @method void setName(?string $name)
 * @method ?string getMethod()
 * @method void setMethod(?string $method)
 * @method ?string getAmount()
 * @method void setAmount(?string $amount)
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
class Benefit extends Entity implements JsonSerializable {
	protected $scope = null;
	protected $personId = null;
	protected $companyId = null;
	protected $kind = null;
	protected $name = null;
	protected $method = null;
	protected $amount = null;
	protected $effectiveFrom = null;
	protected $note = null;
	protected $createdBy = null;
	protected $createdAt = null;
	protected $updatedBy = null;
	protected $updatedAt = null;

	public function __construct() {
		$this->addType('scope', 'string');
		$this->addType('personId', 'integer');
		$this->addType('companyId', 'integer');
		$this->addType('kind', 'string');
		$this->addType('name', 'string');
		$this->addType('method', 'string');
		$this->addType('amount', 'string');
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
			'scope' => $this->scope,
			'personId' => $this->personId,
			'companyId' => $this->companyId,
			'kind' => $this->kind,
			'name' => $this->name,
			'method' => $this->method,
			'amount' => $this->amount,
			'effectiveFrom' => $this->effectiveFrom,
			'note' => $this->note,
			'createdBy' => $this->createdBy,
			'createdAt' => $this->createdAt,
			'updatedBy' => $this->updatedBy,
			'updatedAt' => $this->updatedAt,
		];
	}
}
