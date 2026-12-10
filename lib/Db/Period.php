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
 * @method ?string getSignoffPath()
 * @method void setSignoffPath(?string $signoffPath)
 * @method ?int getSignoffSignedAt()
 * @method void setSignoffSignedAt(?int $signoffSignedAt)
 * @method ?string getSignoffSignedBy()
 * @method void setSignoffSignedBy(?string $signoffSignedBy)
 * @method ?string getSignoffScanPath()
 * @method void setSignoffScanPath(?string $signoffScanPath)
 */
class Period extends Entity implements JsonSerializable {
	protected $companyId = null;
	protected $startDate = null;
	protected $endDate = null;
	protected $status = null;
	protected $closedAt = null;
	protected $filePath = null;

	protected $signoffPath = null;
	protected $signoffSignedAt = null;
	protected $signoffSignedBy = null;
	protected $signoffScanPath = null;
	public function __construct() {
		$this->addType('signoffScanPath', 'string');
		$this->addType('signoffSignedBy', 'string');
		$this->addType('signoffSignedAt', 'integer');
		$this->addType('signoffPath', 'string');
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
			'signoffPath' => $this->signoffPath,
			'signoffSignedAt' => $this->signoffSignedAt,
			'signoffSignedBy' => $this->signoffSignedBy,
			'signoffScanPath' => $this->signoffScanPath,
		];
	}
}
