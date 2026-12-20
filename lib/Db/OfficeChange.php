<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Db;

use JsonSerializable;
use OCP\AppFramework\Db\Entity;

/**
 * A change the office made to someone's hours (0.7.4): action add | change | remove, the entry as it
 * was and as it is (JSON), the reason (required), who and when, and when the person tapped Seen.
 *
 * @method ?int getPersonId()
 * @method void setPersonId(?int $personId)
 * @method ?int getEntryId()
 * @method void setEntryId(?int $entryId)
 * @method ?string getAction()
 * @method void setAction(?string $action)
 * @method ?string getWorkDate()
 * @method void setWorkDate(?string $workDate)
 * @method ?string getBeforeData()
 * @method void setBeforeData(?string $beforeData)
 * @method ?string getAfterData()
 * @method void setAfterData(?string $afterData)
 * @method ?string getReason()
 * @method void setReason(?string $reason)
 * @method ?string getChangedBy()
 * @method void setChangedBy(?string $changedBy)
 * @method ?int getChangedAt()
 * @method void setChangedAt(?int $changedAt)
 * @method ?int getSeenAt()
 * @method void setSeenAt(?int $seenAt)
 */
class OfficeChange extends Entity implements JsonSerializable {
	protected $personId = null;
	protected $entryId = null;
	protected $action = null;
	protected $workDate = null;
	protected $beforeData = null;
	protected $afterData = null;
	protected $reason = null;
	protected $changedBy = null;
	protected $changedAt = null;
	protected $seenAt = null;

	public function __construct() {
		$this->addType('personId', 'integer');
		$this->addType('entryId', 'integer');
		$this->addType('action', 'string');
		$this->addType('workDate', 'string');
		$this->addType('beforeData', 'string');
		$this->addType('afterData', 'string');
		$this->addType('reason', 'string');
		$this->addType('changedBy', 'string');
		$this->addType('changedAt', 'integer');
		$this->addType('seenAt', 'integer');
	}

	public function jsonSerialize(): array {
		return [
			'id' => $this->id,
			'personId' => $this->personId,
			'entryId' => $this->entryId,
			'action' => $this->action,
			'workDate' => $this->workDate,
			'before' => json_decode((string)$this->beforeData, true),
			'after' => json_decode((string)$this->afterData, true),
			'reason' => $this->reason,
			'changedBy' => $this->changedBy,
			'changedAt' => $this->changedAt,
			'seenAt' => $this->seenAt,
		];
	}
}
