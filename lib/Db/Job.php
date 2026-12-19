<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Db;

use JsonSerializable;
use OCP\AppFramework\Db\Entity;

/**
 * @method ?string getSiteCounty()
 * @method ?int getStartedBy()
 * @method void setStartedBy(?int $startedBy)
 * @method void setSiteCounty(?string $siteCounty)
 * @method ?string getJobCode()
 * @method void setJobCode(?string $jobCode)
 * @method ?int getLostAt()
 * @method void setLostAt(?int $lostAt)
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
 * @method ?string getPwDetermination()
 * @method void setPwDetermination(?string $pwDetermination)
 * @method ?string getPwDeterminationDate()
 * @method void setPwDeterminationDate(?string $pwDeterminationDate)
 * @method ?string getPwContract()
 * @method void setPwContract(?string $pwContract)
 * @method ?string getPwPrime()
 * @method void setPwPrime(?string $pwPrime)
 * @method ?string getCustomerPo()
 * @method void setCustomerPo(?string $customerPo)
 * @method ?string getPartNumber()
 * @method void setPartNumber(?string $partNumber)
 * @method ?string getPartRev()
 * @method void setPartRev(?string $partRev)
 * @method ?string getQty()
 * @method void setQty(?string $qty)
 * @method ?string getUnitPrice()
 * @method void setUnitPrice(?string $unitPrice)
 * @method ?string getShipDate()
 * @method void setShipDate(?string $shipDate)
 * @method ?string getPartialShipment()
 * @method void setPartialShipment(?string $partialShipment)
 * @method ?string getWhereNote()
 * @method void setWhereNote(?string $whereNote)
 * @method ?string getDueNote()
 * @method void setDueNote(?string $dueNote)
 * @method ?string getClosedAt()
 * @method void setClosedAt(?string $closedAt)
 * @method ?string getBudgetNote()
 * @method void setBudgetNote(?string $budgetNote)
 * @method ?string getQuoteDate()
 * @method void setQuoteDate(?string $quoteDate)
 * @method ?string getQuoteValue()
 * @method void setQuoteValue(?string $quoteValue)
 * @method ?string getQuoteContactPhone()
 * @method void setQuoteContactPhone(?string $quoteContactPhone)
 * @method ?string getQuoteContact()
 * @method void setQuoteContact(?string $quoteContact)
 * @method ?float getQuoteEstValue()
 * @method void setQuoteEstValue(?float $quoteEstValue)
 * @method ?int getQuoteEstMtime()
 * @method void setQuoteEstMtime(?int $quoteEstMtime)
 * @method ?string getPwOtRule()
 * @method void setPwOtRule(?string $pwOtRule)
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
	protected $quoteId = null;
	protected $followupDate = null;
	protected $followupNotes = null;
	protected $deckCardId = null;
	protected $crewFolders = null;
	protected $wonSteps = null;
	protected $wonAt = null;
	protected $wonBy = null;
	protected $budgetHours = null;
	protected $soldValue = null;
	protected $targetMargin = null;
	protected $estimateTotals = null;
	protected $salesRep = null;
	protected $lostAt = null;
	protected $jobCode = null;
	protected $siteCounty = null;
	protected $startedBy = null;

	protected $pwDetermination = null;
	protected $pwDeterminationDate = null;
	protected $pwContract = null;
	protected $pwPrime = null;
	protected $pwOtRule = null;
	protected $customerPo = null;
	protected $partNumber = null;
	protected $partRev = null;
	protected $qty = null;
	protected $unitPrice = null;
	protected $shipDate = null;
	protected $partialShipment = null;
	protected $whereNote = null;
	protected $dueNote = null;
	protected $closedAt = null;
	protected $budgetNote = null;
	protected $quoteDate = null;
	protected $quoteValue = null;
	protected $quoteContactPhone = null;
	protected $quoteContact = null;
	protected $quoteEstValue = null;
	protected $quoteEstMtime = null;
	public function __construct() {
		$this->addType('pwOtRule', 'string');
		$this->addType('customerPo', 'string');
		$this->addType('partNumber', 'string');
		$this->addType('partRev', 'string');
		$this->addType('qty', 'string');
		$this->addType('unitPrice', 'string');
		$this->addType('shipDate', 'string');
		$this->addType('partialShipment', 'string');
		$this->addType('whereNote', 'string');
		$this->addType('dueNote', 'string');
		$this->addType('closedAt', 'string');
		$this->addType('budgetNote', 'string');
		$this->addType('quoteDate', 'string');
		$this->addType('quoteContact', 'string');
		$this->addType('quoteContactPhone', 'string');
		$this->addType('quoteValue', 'string');
		$this->addType('quoteEstValue', 'float');
		$this->addType('quoteEstMtime', 'integer');
		$this->addType('pwPrime', 'string');
		$this->addType('pwContract', 'string');
		$this->addType('pwDeterminationDate', 'string');
		$this->addType('pwDetermination', 'string');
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
		$this->addType('quoteId', 'integer');
		$this->addType('followupDate', 'string');
		$this->addType('followupNotes', 'string');
		$this->addType('deckCardId', 'integer');
		$this->addType('crewFolders', 'string');
		$this->addType('wonSteps', 'string');
		$this->addType('wonAt', 'integer');
		$this->addType('wonBy', 'string');
		$this->addType('budgetHours', 'float');
		$this->addType('soldValue', 'float');
		$this->addType('targetMargin', 'float');
		$this->addType('estimateTotals', 'string');
		$this->addType('salesRep', 'boolean');
		$this->addType('lostAt', 'integer');
		$this->addType('jobCode', 'string');
		$this->addType('startedBy', 'integer');
		$this->addType('siteCounty', 'string');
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
			'quoteId' => $this->quoteId,
			'followupDate' => $this->followupDate,
			'followupNotes' => $this->followupNotes,
			'deckCardId' => $this->deckCardId,
			'crewFolders' => $this->crewFolders,
			'wonSteps' => $this->wonSteps,
			'wonAt' => $this->wonAt,
			'wonBy' => $this->wonBy,
			'budgetHours' => $this->budgetHours,
			'soldValue' => $this->soldValue,
			'targetMargin' => $this->targetMargin,
			'estimateTotals' => $this->estimateTotals,
			'salesRep' => $this->salesRep,
			'lostAt' => $this->lostAt,
			'jobCode' => $this->jobCode,
			'siteCounty' => $this->siteCounty,
			'startedBy' => $this->startedBy,
			'pwDetermination' => $this->pwDetermination,
			'pwDeterminationDate' => $this->pwDeterminationDate,
			'pwContract' => $this->pwContract,
			'pwPrime' => $this->pwPrime,
			'pwOtRule' => $this->pwOtRule,
			'customerPo' => $this->customerPo,
			'partNumber' => $this->partNumber,
			'partRev' => $this->partRev,
			'qty' => $this->qty,
			'unitPrice' => $this->unitPrice,
			'shipDate' => $this->shipDate,
			'partialShipment' => $this->partialShipment,
			'whereNote' => $this->whereNote,
			'dueNote' => $this->dueNote,
			'closedAt' => $this->closedAt,
			'quoteDate' => $this->quoteDate,
			'quoteValue' => $this->quoteValue,
			'quoteContactPhone' => $this->quoteContactPhone,
			'quoteContact' => $this->quoteContact,
			'quoteEstValue' => $this->quoteEstValue,
			'budgetNote' => $this->budgetNote,
		];
	}
}
