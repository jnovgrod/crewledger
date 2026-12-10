<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Db;

use JsonSerializable;
use OCP\AppFramework\Db\Entity;

/**
 * Material received against a PO (0.4.7): lines and quantities (JSON), packing slip photos (JSON), who and when.
 *
 * @method ?int getPoId()
 * @method void setPoId(?int $poId)
 * @method ?string getReceivedOn()
 * @method void setReceivedOn(?string $receivedOn)
 * @method ?int getPersonId()
 * @method void setPersonId(?int $personId)
 * @method ?string getLines()
 * @method void setLines(?string $lines)
 * @method ?string getFiles()
 * @method void setFiles(?string $files)
 * @method ?string getNote()
 * @method void setNote(?string $note)
 * @method ?string getCreatedBy()
 * @method void setCreatedBy(?string $createdBy)
 * @method ?int getCreatedAt()
 * @method void setCreatedAt(?int $createdAt)
 * @method ?int getUpdatedAt()
 * @method void setUpdatedAt(?int $updatedAt)
 */
class PoDelivery extends Entity implements JsonSerializable {
	protected $poId = null;
	protected $receivedOn = null;
	protected $personId = null;
	protected $lines = null;
	protected $files = null;
	protected $note = null;
	protected $createdBy = null;
	protected $createdAt = null;
	protected $updatedAt = null;

	public function __construct() {
		$this->addType('poId', 'integer');
		$this->addType('receivedOn', 'string');
		$this->addType('personId', 'integer');
		$this->addType('lines', 'string');
		$this->addType('files', 'string');
		$this->addType('note', 'string');
		$this->addType('createdBy', 'string');
		$this->addType('createdAt', 'integer');
		$this->addType('updatedAt', 'integer');
	}

	public function jsonSerialize(): array {
		return [
			'id' => $this->id,
			'poId' => $this->poId,
			'receivedOn' => $this->receivedOn,
			'personId' => $this->personId,
			'lines' => $this->lines,
			'files' => $this->files,
			'note' => $this->note,
			'createdBy' => $this->createdBy,
			'createdAt' => $this->createdAt,
			'updatedAt' => $this->updatedAt,
		];
	}
}
