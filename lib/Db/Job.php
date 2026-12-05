<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Db;

use JsonSerializable;
use OCP\AppFramework\Db\Entity;

/**
 * @method ?int getCompanyId()
 * @method void setCompanyId(?int $companyId)
 * @method ?string getNumber()
 * @method void setNumber(?string $number)
 * @method ?string getKind()
 * @method void setKind(?string $kind)
 * @method ?string getStatus()
 * @method void setStatus(?string $status)
 * @method ?string getCustomer()
 * @method void setCustomer(?string $customer)
 * @method ?string getDescription()
 * @method void setDescription(?string $description)
 * @method ?string getSitePlace()
 * @method void setSitePlace(?string $sitePlace)
 * @method ?string getSiteState()
 * @method void setSiteState(?string $siteState)
 * @method ?string getSalesRef()
 * @method void setSalesRef(?string $salesRef)
 * @method ?bool getPinned()
 * @method void setPinned(?bool $pinned)
 * @method ?int getWonJobId()
 * @method void setWonJobId(?int $wonJobId)
 * @method ?bool getPrevailing()
 * @method void setPrevailing(?bool $prevailing)
 * @method ?string getNotes()
 * @method void setNotes(?string $notes)
 * @method ?string getTalkToken()
 * @method void setTalkToken(?string $talkToken)
 * @method ?string getFolderPath()
 * @method void setFolderPath(?string $folderPath)
 * @method ?string getDueDate()
 * @method void setDueDate(?string $dueDate)
 * @method ?int getEstimatorId()
 * @method void setEstimatorId(?int $estimatorId)
 * @method ?string getWorkType()
 * @method void setWorkType(?string $workType)
 * @method ?int getCreatedAt()
 * @method void setCreatedAt(?int $createdAt)
 */
class Job extends Entity implements JsonSerializable {
	protected $companyId = null;
	protected $number = null;
	protected $kind = null;
	protected $status = null;
	protected $customer = null;
	protected $description = null;
	protected $sitePlace = null;
	protected $siteState = null;
	protected $salesRef = null;
	protected $pinned = null;
	protected $wonJobId = null;
	protected $prevailing = null;
	protected $notes = null;
	protected $talkToken = null;
	protected $folderPath = null;
	protected $dueDate = null;
	protected $estimatorId = null;
	protected $workType = null;
	protected $createdAt = null;

	public function __construct() {
		$this->addType('companyId', 'integer');
		$this->addType('number', 'string');
		$this->addType('kind', 'string');
		$this->addType('status', 'string');
		$this->addType('customer', 'string');
		$this->addType('description', 'string');
		$this->addType('sitePlace', 'string');
		$this->addType('siteState', 'string');
		$this->addType('salesRef', 'string');
		$this->addType('pinned', 'boolean');
		$this->addType('wonJobId', 'integer');
		$this->addType('prevailing', 'boolean');
		$this->addType('notes', 'string');
		$this->addType('talkToken', 'string');
		$this->addType('folderPath', 'string');
		$this->addType('dueDate', 'string');
		$this->addType('estimatorId', 'integer');
		$this->addType('workType', 'string');
		$this->addType('createdAt', 'integer');
	}

	public function jsonSerialize(): array {
		return [
			'id' => $this->id,
			'companyId' => $this->companyId,
			'number' => $this->number,
			'kind' => $this->kind,
			'status' => $this->status,
			'customer' => $this->customer,
			'description' => $this->description,
			'sitePlace' => $this->sitePlace,
			'siteState' => $this->siteState,
			'salesRef' => $this->salesRef,
			'pinned' => $this->pinned,
			'wonJobId' => $this->wonJobId,
			'prevailing' => $this->prevailing,
			'notes' => $this->notes,
			'talkToken' => $this->talkToken,
			'folderPath' => $this->folderPath,
			'dueDate' => $this->dueDate,
			'estimatorId' => $this->estimatorId,
			'workType' => $this->workType,
			'createdAt' => $this->createdAt,
		];
	}
}
