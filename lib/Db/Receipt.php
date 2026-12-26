<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Db;

use JsonSerializable;
use OCP\AppFramework\Db\Entity;

/**
 * A receipt or supplier invoice on a job or overhead code (0.4.4).
 * kind: receipt | invoice. paidHow: card | personal | invoice (on account, still owed) | company.
 * settledAt: when an invoice was paid or a personal purchase paid back. files: JSON list of
 * {id, path, name} (file ids survive folder moves; paths are as the office sees them).
 *
 * @method ?int getCompanyId()
 * @method void setCompanyId(?int $companyId)
 * @method ?int getJobId()
 * @method void setJobId(?int $jobId)
 * @method ?int getPersonId()
 * @method void setPersonId(?int $personId)
 * @method ?string getKind()
 * @method void setKind(?string $kind)
 * @method ?string getVendor()
 * @method void setVendor(?string $vendor)
 * @method ?string getDocDate()
 * @method void setDocDate(?string $docDate)
 * @method ?string getAmount()
 * @method void setAmount(?string $amount)
 * @method ?string getPaidHow()
 * @method void setPaidHow(?string $paidHow)
 * @method ?string getCard()
 * @method void setCard(?string $card)
 * @method ?string getInvoiceNumber()
 * @method void setInvoiceNumber(?string $invoiceNumber)
 * @method ?string getDueDate()
 * @method void setDueDate(?string $dueDate)
 * @method ?string getSettledAt()
 * @method void setSettledAt(?string $settledAt)
 * @method ?string getSettledBy()
 * @method void setSettledBy(?string $settledBy)
 * @method ?string getNote()
 * @method void setNote(?string $note)
 * @method ?string getFiles()
 * @method void setFiles(?string $files)
 * @method ?string getOcrText()
 * @method void setOcrText(?string $ocrText)
 * @method ?string getOcrState()
 * @method void setOcrState(?string $ocrState)
 * @method ?string getCreatedBy()
 * @method void setCreatedBy(?string $createdBy)
 * @method ?int getCreatedAt()
 * @method void setCreatedAt(?int $createdAt)
 * @method ?int getUpdatedAt()
 * @method void setUpdatedAt(?int $updatedAt)
 * @method ?int getPoId()
 * @method void setPoId(?int $poId)
 * @method ?int getSupplierId()
 * @method void setSupplierId(?int $supplierId)
 * @method ?string getQboAccount()
 * @method void setQboAccount(?string $qboAccount)
 */
class Receipt extends Entity implements JsonSerializable {
	protected $companyId = null;
	protected $jobId = null;
	protected $personId = null;
	protected $kind = null;
	protected $vendor = null;
	protected $docDate = null;
	protected $amount = null;
	protected $paidHow = null;
	protected $card = null;
	protected $invoiceNumber = null;
	protected $dueDate = null;
	protected $settledAt = null;
	protected $settledBy = null;
	protected $note = null;
	protected $files = null;
	protected $ocrText = null;
	protected $ocrState = null;
	protected $createdBy = null;
	protected $createdAt = null;
	protected $updatedAt = null;
	protected $poId = null;
	protected $supplierId = null;
	protected $qboAccount = null;

	public function __construct() {
		$this->addType('companyId', 'integer');
		$this->addType('jobId', 'integer');
		$this->addType('personId', 'integer');
		$this->addType('kind', 'string');
		$this->addType('vendor', 'string');
		$this->addType('docDate', 'string');
		$this->addType('amount', 'string');
		$this->addType('paidHow', 'string');
		$this->addType('card', 'string');
		$this->addType('invoiceNumber', 'string');
		$this->addType('dueDate', 'string');
		$this->addType('settledAt', 'string');
		$this->addType('settledBy', 'string');
		$this->addType('note', 'string');
		$this->addType('files', 'string');
		$this->addType('ocrText', 'string');
		$this->addType('ocrState', 'string');
		$this->addType('createdBy', 'string');
		$this->addType('createdAt', 'integer');
		$this->addType('updatedAt', 'integer');
		$this->addType('poId', 'integer');
		$this->addType('supplierId', 'integer');
		$this->addType('qboAccount', 'string');
	}

	/** @return list<array{id: int, path: string, name: string}> */
	public function fileList(): array {
		$f = json_decode((string)$this->files, true);
		return is_array($f) ? array_values($f) : [];
	}

	public function jsonSerialize(): array {
		return [
			'id' => $this->id,
			'companyId' => $this->companyId,
			'jobId' => $this->jobId,
			'personId' => $this->personId,
			'kind' => $this->kind,
			'vendor' => $this->vendor,
			'docDate' => $this->docDate,
			'amount' => $this->amount === null || $this->amount === '' ? null : number_format((float)$this->amount, 2, '.', ''),
			'paidHow' => $this->paidHow,
			'card' => $this->card,
			'invoiceNumber' => $this->invoiceNumber,
			'dueDate' => $this->dueDate,
			'settledAt' => $this->settledAt,
			'settledBy' => $this->settledBy,
			'note' => $this->note,
			'ocrState' => $this->ocrState,
			'createdBy' => $this->createdBy,
			'createdAt' => $this->createdAt,
			'updatedAt' => $this->updatedAt,
			'poId' => $this->poId,
			'supplierId' => $this->supplierId,
			'qboAccount' => $this->qboAccount,
			'files' => array_map(fn ($f) => ['name' => $f['name'] ?? '', 'path' => $f['path'] ?? ''], $this->fileList()),
		];
	}
}
