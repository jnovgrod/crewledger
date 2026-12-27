<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Db;

use JsonSerializable;
use OCP\AppFramework\Db\Entity;

/**
 * A quote request sent to one supplier (0.4.7): the lines asked for (JSON), ship-to, date needed and the .odt made.
 *
 * @method ?int getCompanyId()
 * @method void setCompanyId(?int $companyId)
 * @method ?int getJobId()
 * @method void setJobId(?int $jobId)
 * @method ?int getSupplierId()
 * @method void setSupplierId(?int $supplierId)
 * @method ?string getLines()
 * @method void setLines(?string $lines)
 * @method ?string getShipTo()
 * @method void setShipTo(?string $shipTo)
 * @method ?string getShipAddress()
 * @method void setShipAddress(?string $shipAddress)
 * @method ?string getNeedBy()
 * @method void setNeedBy(?string $needBy)
 * @method ?string getNote()
 * @method void setNote(?string $note)
 * @method ?int getFileId()
 * @method void setFileId(?int $fileId)
 * @method ?string getFilePath()
 * @method void setFilePath(?string $filePath)
 * @method ?int getPdfId()
 * @method void setPdfId(?int $pdfId)
 * @method ?string getPdfPath()
 * @method void setPdfPath(?string $pdfPath)
 * @method ?string getRef()
 * @method void setRef(?string $ref)
 * @method ?string getCreatedBy()
 * @method void setCreatedBy(?string $createdBy)
 * @method ?int getCreatedAt()
 * @method void setCreatedAt(?int $createdAt)
 * @method ?int getUpdatedAt()
 * @method void setUpdatedAt(?int $updatedAt)
 */
class Rfq extends Entity implements JsonSerializable {
	protected $companyId = null;
	protected $jobId = null;
	protected $supplierId = null;
	protected $lines = null;
	protected $shipTo = null;
	protected $shipAddress = null;
	protected $needBy = null;
	protected $note = null;
	protected $fileId = null;
	protected $filePath = null;
	protected $pdfId = null;
	protected $pdfPath = null;
	protected $ref = null;
	protected $createdBy = null;
	protected $createdAt = null;
	protected $updatedAt = null;

	public function __construct() {
		$this->addType('companyId', 'integer');
		$this->addType('jobId', 'integer');
		$this->addType('supplierId', 'integer');
		$this->addType('lines', 'string');
		$this->addType('shipTo', 'string');
		$this->addType('shipAddress', 'string');
		$this->addType('needBy', 'string');
		$this->addType('note', 'string');
		$this->addType('fileId', 'integer');
		$this->addType('filePath', 'string');
		$this->addType('pdfId', 'integer');
		$this->addType('pdfPath', 'string');
		$this->addType('ref', 'string');
		$this->addType('createdBy', 'string');
		$this->addType('createdAt', 'integer');
		$this->addType('updatedAt', 'integer');
	}

	public function jsonSerialize(): array {
		return [
			'id' => $this->id,
			'companyId' => $this->companyId,
			'jobId' => $this->jobId,
			'supplierId' => $this->supplierId,
			'lines' => $this->lines,
			'shipTo' => $this->shipTo,
			'shipAddress' => $this->shipAddress,
			'needBy' => $this->needBy,
			'note' => $this->note,
			'fileId' => $this->fileId,
			'filePath' => $this->filePath,
			'pdfId' => $this->pdfId,
			'pdfPath' => $this->pdfPath,
			'ref' => $this->ref,
			'createdBy' => $this->createdBy,
			'createdAt' => $this->createdAt,
			'updatedAt' => $this->updatedAt,
		];
	}
}
