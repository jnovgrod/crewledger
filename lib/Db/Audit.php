<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Db;

use JsonSerializable;
use OCP\AppFramework\Db\Entity;

/**
 * @method ?string getEntity()
 * @method void setEntity(?string $entity)
 * @method ?int getEntityId()
 * @method void setEntityId(?int $entityId)
 * @method ?string getAction()
 * @method void setAction(?string $action)
 * @method ?string getReason()
 * @method void setReason(?string $reason)
 * @method ?string getUid()
 * @method void setUid(?string $uid)
 * @method ?string getData()
 * @method void setData(?string $data)
 * @method ?int getCreatedAt()
 * @method void setCreatedAt(?int $createdAt)
 */
class Audit extends Entity implements JsonSerializable {
	protected $entity = null;
	protected $entityId = null;
	protected $action = null;
	protected $reason = null;
	protected $uid = null;
	protected $data = null;
	protected $createdAt = null;

	public function __construct() {
		$this->addType('entity', 'string');
		$this->addType('entityId', 'integer');
		$this->addType('action', 'string');
		$this->addType('reason', 'string');
		$this->addType('uid', 'string');
		$this->addType('data', 'string');
		$this->addType('createdAt', 'integer');
	}

	public function jsonSerialize(): array {
		return [
			'id' => $this->id,
			'entity' => $this->entity,
			'entityId' => $this->entityId,
			'action' => $this->action,
			'reason' => $this->reason,
			'uid' => $this->uid,
			'data' => $this->data,
			'createdAt' => $this->createdAt,
		];
	}
}
