<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Db;

use JsonSerializable;
use OCP\AppFramework\Db\Entity;

/**
 * @method ?int getCompanyId()
 * @method void setCompanyId(?int $companyId)
 * @method ?string getStartDate()
 * @method void setStartDate(?string $startDate)
 * @method ?string getEndDate()
 * @method void setEndDate(?string $endDate)
 * @method ?string getStatus()
 * @method void setStatus(?string $status)
 * @method ?int getClosedAt()
 * @method void setClosedAt(?int $closedAt)
 * @method ?string getFilePath()
 * @method void setFilePath(?string $filePath)
 */
class Period extends Entity implements JsonSerializable {
	protected $companyId = null;
	protected $startDate = null;
	protected $endDate = null;
	protected $status = null;
	protected $closedAt = null;
	protected $filePath = null;

	public function __construct() {
		$this->addType('companyId', 'integer');
		$this->addType('startDate', 'string');
		$this->addType('endDate', 'string');
		$this->addType('status', 'string');
		$this->addType('closedAt', 'integer');
		$this->addType('filePath', 'string');
	}

	public function jsonSerialize(): array {
		return [
			'id' => $this->id,
			'companyId' => $this->companyId,
			'startDate' => $this->startDate,
			'endDate' => $this->endDate,
			'status' => $this->status,
			'closedAt' => $this->closedAt,
			'filePath' => $this->filePath,
		];
	}
}
