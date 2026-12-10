<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Db;

use JsonSerializable;
use OCP\AppFramework\Db\Entity;

/**
 * A time-off request from the phone (0.4.5): days off and why, posted in the company's time-off chat
 * so everyone sees who is off when. Noted, not approved (04). status: requested | cancelled.
 *
 * @method ?int getPersonId()
 * @method void setPersonId(?int $personId)
 * @method ?int getCompanyId()
 * @method void setCompanyId(?int $companyId)
 * @method ?string getStartDate()
 * @method void setStartDate(?string $startDate)
 * @method ?string getEndDate()
 * @method void setEndDate(?string $endDate)
 * @method ?string getReason()
 * @method void setReason(?string $reason)
 * @method ?string getStatus()
 * @method void setStatus(?string $status)
 * @method ?string getTalkToken()
 * @method void setTalkToken(?string $talkToken)
 * @method ?int getMessageId()
 * @method void setMessageId(?int $messageId)
 * @method ?string getCreatedBy()
 * @method void setCreatedBy(?string $createdBy)
 * @method ?int getCreatedAt()
 * @method void setCreatedAt(?int $createdAt)
 * @method ?int getUpdatedAt()
 * @method void setUpdatedAt(?int $updatedAt)
 */
class TimeOff extends Entity implements JsonSerializable {
	protected $personId = null;
	protected $companyId = null;
	protected $startDate = null;
	protected $endDate = null;
	protected $reason = null;
	protected $status = null;
	protected $talkToken = null;
	protected $messageId = null;
	protected $createdBy = null;
	protected $createdAt = null;
	protected $updatedAt = null;

	public function __construct() {
		$this->addType('personId', 'integer');
		$this->addType('companyId', 'integer');
		$this->addType('startDate', 'string');
		$this->addType('endDate', 'string');
		$this->addType('reason', 'string');
		$this->addType('status', 'string');
		$this->addType('talkToken', 'string');
		$this->addType('messageId', 'integer');
		$this->addType('createdBy', 'string');
		$this->addType('createdAt', 'integer');
		$this->addType('updatedAt', 'integer');
	}

	public function jsonSerialize(): array {
		return [
			'id' => $this->id,
			'personId' => $this->personId,
			'companyId' => $this->companyId,
			'startDate' => $this->startDate,
			'endDate' => $this->endDate,
			'reason' => $this->reason,
			'status' => $this->status,
			'talkToken' => $this->talkToken,
			'messageId' => $this->messageId,
			'createdBy' => $this->createdBy,
			'createdAt' => $this->createdAt,
			'updatedAt' => $this->updatedAt,
		];
	}
}
