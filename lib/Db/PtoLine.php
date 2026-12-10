<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Db;

use JsonSerializable;
use OCP\AppFramework\Db\Entity;

/**
 * PTO hours given to a person for a calendar year (0.4.6): the year's allowance, hours carried over
 * from last year (only when the person asks), or an adjustment (may be negative). Hours used are
 * the VAC hours in the timesheet; PTO covers vacation and sick.
 *
 * @method ?int getPersonId()
 * @method void setPersonId(?int $personId)
 * @method ?int getYear()
 * @method void setYear(?int $year)
 * @method ?string getKind()
 * @method void setKind(?string $kind)
 * @method ?string getHours()
 * @method void setHours(?string $hours)
 * @method ?string getNote()
 * @method void setNote(?string $note)
 * @method ?string getCreatedBy()
 * @method void setCreatedBy(?string $createdBy)
 * @method ?int getCreatedAt()
 * @method void setCreatedAt(?int $createdAt)
 */
class PtoLine extends Entity implements JsonSerializable {
	protected $personId = null;
	protected $year = null;
	protected $kind = null;
	protected $hours = null;
	protected $note = null;
	protected $createdBy = null;
	protected $createdAt = null;

	public function __construct() {
		$this->addType('personId', 'integer');
		$this->addType('year', 'integer');
		$this->addType('kind', 'string');
		$this->addType('hours', 'string');
		$this->addType('note', 'string');
		$this->addType('createdBy', 'string');
		$this->addType('createdAt', 'integer');
	}

	public function jsonSerialize(): array {
		return [
			'id' => $this->id,
			'personId' => $this->personId,
			'year' => $this->year,
			'kind' => $this->kind,
			'hours' => $this->hours,
			'note' => $this->note,
			'createdBy' => $this->createdBy,
			'createdAt' => $this->createdAt,
		];
	}
}
