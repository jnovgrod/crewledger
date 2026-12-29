<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Db;

use JsonSerializable;
use OCP\AppFramework\Db\Entity;

/**
 * @method ?bool getSeesRates()
 * @method void setSeesRates(?bool $seesRates)
 * @method ?bool getMultiCompany()
 * @method ?string getMultiCompanyFrom()
 * @method void setMultiCompanyFrom(?string $multiCompanyFrom)
 * @method ?bool getStartQuotes()
 * @method void setStartQuotes(?bool $startQuotes)
 * @method ?bool getOfficeStaff()
 * @method void setOfficeStaff(?bool $officeStaff)
 * @method void setMultiCompany(?bool $multiCompany)
 * @method ?string getUid()
 * @method void setUid(?string $uid)
 * @method ?string getEmail()
 * @method void setEmail(?string $email)
 * @method ?string getFirstName()
 * @method void setFirstName(?string $firstName)
 * @method ?string getLastName()
 * @method void setLastName(?string $lastName)
 * @method ?string getDisplayName()
 * @method void setDisplayName(?string $displayName)
 * @method ?string getTag()
 * @method void setTag(?string $tag)
 * @method ?int getCompanyId()
 * @method void setCompanyId(?int $companyId)
 * @method ?string getRole()
 * @method void setRole(?string $role)
 * @method ?bool getIsForeman()
 * @method void setIsForeman(?bool $isForeman)
 * @method ?string getPayType()
 * @method void setPayType(?string $payType)
 * @method ?bool getOnPayroll()
 * @method void setOnPayroll(?bool $onPayroll)
 * @method ?string getEntryMode()
 * @method void setEntryMode(?string $entryMode)
 * @method ?bool getCanBeCrew()
 * @method void setCanBeCrew(?bool $canBeCrew)
 * @method ?bool getIsApprover()
 * @method void setIsApprover(?bool $isApprover)
 * @method ?bool getIsTcApprover()
 * @method void setIsTcApprover(?bool $isTcApprover)
 * @method ?bool getIsPayrollMgr()
 * @method void setIsPayrollMgr(?bool $isPayrollMgr)
 * @method ?bool getIsAdministrator()
 * @method void setIsAdministrator(?bool $isAdministrator)
 * @method ?bool getActive()
 * @method void setActive(?bool $active)
 * @method ?string getPwClass()
 * @method void setPwClass(?string $pwClass)
 * @method ?string getCompShop()
 * @method void setCompShop(?string $compShop)
 * @method ?string getCompField()
 * @method void setCompField(?string $compField)
 * @method ?string getSiteShare()
 * @method void setSiteShare(?string $siteShare)
 * @method ?string getExpectedHours()
 * @method void setExpectedHours(?string $expectedHours)
 * @method ?bool getSupervisor()
 * @method void setSupervisor(?bool $supervisor)
 */
class Person extends Entity implements JsonSerializable {
	protected $compShop = null;
	protected $compField = null;
	protected $siteShare = null;
	protected $expectedHours = null;
	protected $supervisor = null;
	protected $uid = null;
	protected $email = null;
	protected $firstName = null;
	protected $lastName = null;
	protected $displayName = null;
	protected $tag = null;
	protected $companyId = null;
	protected $role = null;
	protected $isForeman = null;
	protected $payType = null;
	protected $onPayroll = null;
	protected $entryMode = null;
	protected $canBeCrew = null;
	protected $isApprover = null;
	protected $isTcApprover = null;
	protected $isPayrollMgr = null;
	protected $isAdministrator = null;
	protected $active = null;
	protected $quoteFollowup = null;
	protected $multiCompany = null;
	protected $startQuotes = null;
	protected $officeStaff = null;
	protected $multiCompanyFrom = null;
	/** Sees pay rates (0.4.6). Never set by the setup file or the person form: only through PayRateService::setAccess. */
	protected $seesRates = null;

	protected $pwClass = null;
	public function __construct() {
		$this->addType('compShop', 'string');
		$this->addType('compField', 'string');
		$this->addType('siteShare', 'string');
		$this->addType('expectedHours', 'string');
		$this->addType('supervisor', 'boolean');
		$this->addType('pwClass', 'string');
		$this->addType('uid', 'string');
		$this->addType('email', 'string');
		$this->addType('firstName', 'string');
		$this->addType('lastName', 'string');
		$this->addType('displayName', 'string');
		$this->addType('tag', 'string');
		$this->addType('companyId', 'integer');
		$this->addType('role', 'string');
		$this->addType('isForeman', 'boolean');
		$this->addType('payType', 'string');
		$this->addType('onPayroll', 'boolean');
		$this->addType('entryMode', 'string');
		$this->addType('canBeCrew', 'boolean');
		$this->addType('isApprover', 'boolean');
		$this->addType('isTcApprover', 'boolean');
		$this->addType('isPayrollMgr', 'boolean');
		$this->addType('isAdministrator', 'boolean');
		$this->addType('active', 'boolean');
		$this->addType('quoteFollowup', 'boolean');
		$this->addType('multiCompanyFrom', 'string');
		$this->addType('officeStaff', 'boolean');
		$this->addType('startQuotes', 'boolean');
		$this->addType('multiCompany', 'boolean');
		$this->addType('seesRates', 'boolean');
	}

	public function jsonSerialize(): array {
		return [
			'id' => $this->id,
			'compShop' => $this->compShop,
			'compField' => $this->compField,
			'siteShare' => $this->siteShare,
			'expectedHours' => $this->expectedHours,
			'supervisor' => $this->supervisor,
			'uid' => $this->uid,
			'email' => $this->email,
			'firstName' => $this->firstName,
			'lastName' => $this->lastName,
			'displayName' => $this->displayName,
			'tag' => $this->tag,
			'companyId' => $this->companyId,
			'role' => $this->role,
			'isForeman' => $this->isForeman,
			'payType' => $this->payType,
			'onPayroll' => $this->onPayroll,
			'entryMode' => $this->entryMode,
			'canBeCrew' => $this->canBeCrew,
			'isApprover' => $this->isApprover,
			'isTcApprover' => $this->isTcApprover,
			'isPayrollMgr' => $this->isPayrollMgr,
			'isAdministrator' => $this->isAdministrator,
			'active' => $this->active,
			'quoteFollowup' => $this->quoteFollowup,
			'multiCompany' => $this->multiCompany,
			'startQuotes' => $this->startQuotes,
			'officeStaff' => $this->officeStaff,
			'multiCompanyFrom' => $this->multiCompanyFrom,
			'seesRates' => (bool)$this->seesRates,
			'pwClass' => $this->pwClass,
		];
	}
}
