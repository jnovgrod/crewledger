<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Db;

use JsonSerializable;
use OCP\AppFramework\Db\Entity;

/**
 * A purchase order (0.4.7). number = job + letter (5100-A); status open | closed | cancelled; pdfs: JSON list of every PDF made.
 *
 * @method ?int getCompanyId()
 * @method void setCompanyId(?int $companyId)
 * @method ?int getJobId()
 * @method void setJobId(?int $jobId)
 * @method ?int getSupplierId()
 * @method void setSupplierId(?int $supplierId)
 * @method ?string getNumber()
 * @method void setNumber(?string $number)
 * @method ?int getSeq()
 * @method void setSeq(?int $seq)
 * @method ?string getStatus()
 * @method void setStatus(?string $status)
 * @method ?string getPoDate()
 * @method void setPoDate(?string $poDate)
 * @method ?string getNeedBy()
 * @method void setNeedBy(?string $needBy)
 * @method ?string getShipTo()
 * @method void setShipTo(?string $shipTo)
 * @method ?string getShipAddress()
 * @method void setShipAddress(?string $shipAddress)
 * @method ?string getSupplierQuote()
 * @method void setSupplierQuote(?string $supplierQuote)
 * @method ?int getRfqId()
 * @method void setRfqId(?int $rfqId)
 * @method ?string getNote()
 * @method void setNote(?string $note)
 * @method ?string getPdfs()
 * @method void setPdfs(?string $pdfs)
 * @method ?int getClosedAt()
 * @method void setClosedAt(?int $closedAt)
 * @method ?string getCreatedBy()
 * @method void setCreatedBy(?string $createdBy)
 * @method ?int getCreatedAt()
 * @method void setCreatedAt(?int $createdAt)
 * @method ?int getUpdatedAt()
 * @method void setUpdatedAt(?int $updatedAt)
 */
class Po extends Entity implements JsonSerializable {
	protected $companyId = null;
	protected $jobId = null;
	protected $supplierId = null;
	protected $number = null;
	protected $seq = null;
	protected $status = null;
	protected $poDate = null;
	protected $needBy = null;
	protected $shipTo = null;
	protected $shipAddress = null;
	protected $supplierQuote = null;
	protected $rfqId = null;
	protected $note = null;
	protected $pdfs = null;
	protected $closedAt = null;
	protected $createdBy = null;
	protected $createdAt = null;
	protected $updatedAt = null;

	public function __construct() {
		$this->addType('companyId', 'integer');
		$this->addType('jobId', 'integer');
		$this->addType('supplierId', 'integer');
		$this->addType('number', 'string');
		$this->addType('seq', 'integer');
		$this->addType('status', 'string');
		$this->addType('poDate', 'string');
		$this->addType('needBy', 'string');
		$this->addType('shipTo', 'string');
		$this->addType('shipAddress', 'string');
		$this->addType('supplierQuote', 'string');
		$this->addType('rfqId', 'integer');
		$this->addType('note', 'string');
		$this->addType('pdfs', 'string');
		$this->addType('closedAt', 'integer');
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
			'number' => $this->number,
			'seq' => $this->seq,
			'status' => $this->status,
			'poDate' => $this->poDate,
			'needBy' => $this->needBy,
			'shipTo' => $this->shipTo,
			'shipAddress' => $this->shipAddress,
			'supplierQuote' => $this->supplierQuote,
			'rfqId' => $this->rfqId,
			'note' => $this->note,
			'pdfs' => $this->pdfs,
			'closedAt' => $this->closedAt,
			'createdBy' => $this->createdBy,
			'createdAt' => $this->createdAt,
			'updatedAt' => $this->updatedAt,
		];
	}
}
