<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Db;

use JsonSerializable;
use OCP\AppFramework\Db\Entity;

/**
 * @method ?int getPersonId()
 * @method void setPersonId(?int $personId)
 * @method ?string getWorkDate()
 * @method void setWorkDate(?string $workDate)
 * @method ?int getJobId()
 * @method void setJobId(?int $jobId)
 * @method ?float getHours()
 * @method void setHours(?float $hours)
 * @method ?string getNote()
 * @method void setNote(?string $note)
 * @method ?string getLocation()
 * @method void setLocation(?string $location)
 * @method ?string getLocPlace()
 * @method void setLocPlace(?string $locPlace)
 * @method ?string getLocState()
 * @method void setLocState(?string $locState)
 * @method ?string getStatus()
 * @method void setStatus(?string $status)
 * @method ?string getTag()
 * @method void setTag(?string $tag)
 * @method ?int getCrewDayId()
 * @method void setCrewDayId(?int $crewDayId)
 * @method ?string getEnteredBy()
 * @method void setEnteredBy(?string $enteredBy)
 * @method ?int getCreatedAt()
 * @method void setCreatedAt(?int $createdAt)
 * @method ?int getUpdatedAt()
 * @method ?string getReviewNote()
 * @method void setReviewNote(?string $reviewNote)
 * @method ?string getReviewedBy()
 * @method void setReviewedBy(?string $reviewedBy)
 * @method ?int getReviewedAt()
 * @method void setReviewedAt(?int $reviewedAt)
 * @method void setUpdatedAt(?int $updatedAt)
 * @method ?int getRevision()
 * @method void setRevision(?int $revision)
 */
class Entry extends Entity implements JsonSerializable {
	protected $personId = null;
	protected $workDate = null;
	protected $jobId = null;
	protected $hours = null;
	protected $note = null;
	protected $location = null;
	protected $locPlace = null;
	protected $locState = null;
	protected $status = null;
	protected $tag = null;
	protected $crewDayId = null;
	protected $enteredBy = null;
	protected $createdAt = null;
	protected $updatedAt = null;
	protected $reviewNote = null;
	protected $reviewedBy = null;
	protected $reviewedAt = null;
	protected $quoteId = null;
	protected $timeoffId = null;
	protected $revision = null;

	public function __construct() {
		$this->addType('personId', 'integer');
		$this->addType('workDate', 'string');
		$this->addType('jobId', 'integer');
		$this->addType('hours', 'float');
		$this->addType('note', 'string');
		$this->addType('location', 'string');
		$this->addType('locPlace', 'string');
		$this->addType('locState', 'string');
		$this->addType('status', 'string');
		$this->addType('tag', 'string');
		$this->addType('crewDayId', 'integer');
		$this->addType('enteredBy', 'string');
		$this->addType('createdAt', 'integer');
		$this->addType('updatedAt', 'integer');
		$this->addType('reviewNote', 'string');
		$this->addType('reviewedBy', 'string');
		$this->addType('reviewedAt', 'integer');
		$this->addType('quoteId', 'integer');
		$this->addType('timeoffId', 'integer');
		$this->addType('revision', 'integer');
	}

	public function jsonSerialize(): array {
		return [
			'id' => $this->id,
			'personId' => $this->personId,
			'workDate' => $this->workDate,
			'jobId' => $this->jobId,
			'hours' => $this->hours,
			'note' => $this->note,
			'location' => $this->location,
			'locPlace' => $this->locPlace,
			'locState' => $this->locState,
			'status' => $this->status,
			'tag' => $this->tag,
			'crewDayId' => $this->crewDayId,
			'enteredBy' => $this->enteredBy,
			'createdAt' => $this->createdAt,
			'updatedAt' => $this->updatedAt,
			'reviewNote' => $this->reviewNote,
			'reviewedBy' => $this->reviewedBy,
			'reviewedAt' => $this->reviewedAt,
			'quoteId' => $this->quoteId,
			'timeoffId' => $this->timeoffId,
			'revision' => $this->revision,
		];
	}
}
