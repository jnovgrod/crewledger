<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Db;

use JsonSerializable;
use OCP\AppFramework\Db\Entity;

/**
 * @method ?int getSheetId()
 * @method void setSheetId(?int $sheetId)
 * @method ?int getForemanId()
 * @method void setForemanId(?int $foremanId)
 * @method ?string getWorkDate()
 * @method void setWorkDate(?string $workDate)
 * @method ?int getJobId()
 * @method void setJobId(?int $jobId)
 * @method ?string getLocation()
 * @method void setLocation(?string $location)
 * @method ?string getNote()
 * @method void setNote(?string $note)
 * @method ?bool getLunch()
 * @method void setLunch(?bool $lunch)
 * @method ?bool getWeatherDelay()
 * @method void setWeatherDelay(?bool $weatherDelay)
 * @method ?string getEquipment()
 * @method void setEquipment(?string $equipment)
 * @method ?string getExtraNote()
 * @method void setExtraNote(?string $extraNote)
 * @method ?string getEnteredBy()
 * @method void setEnteredBy(?string $enteredBy)
 * @method ?int getCreatedAt()
 * @method void setCreatedAt(?int $createdAt)
 * @method ?int getUpdatedAt()
 * @method void setUpdatedAt(?int $updatedAt)
 */
class CrewDay extends Entity implements JsonSerializable {
	protected $foremanId = null;
	protected $workDate = null;
	protected $jobId = null;
	protected $location = null;
	protected $note = null;
	protected $lunch = null;
	protected $weatherDelay = null;
	protected $equipment = null;
	protected $extraNote = null;
	protected $enteredBy = null;
	protected $createdAt = null;
	protected $updatedAt = null;
	protected $sheetId = null;

	public function __construct() {
		$this->addType('foremanId', 'integer');
		$this->addType('workDate', 'string');
		$this->addType('jobId', 'integer');
		$this->addType('location', 'string');
		$this->addType('note', 'string');
		$this->addType('lunch', 'boolean');
		$this->addType('weatherDelay', 'boolean');
		$this->addType('equipment', 'string');
		$this->addType('extraNote', 'string');
		$this->addType('enteredBy', 'string');
		$this->addType('createdAt', 'integer');
		$this->addType('updatedAt', 'integer');
		$this->addType('sheetId', 'integer');
	}

	public function jsonSerialize(): array {
		return [
			'id' => $this->id,
			'foremanId' => $this->foremanId,
			'workDate' => $this->workDate,
			'jobId' => $this->jobId,
			'location' => $this->location,
			'note' => $this->note,
			'lunch' => $this->lunch,
			'weatherDelay' => $this->weatherDelay,
			'equipment' => $this->equipment,
			'extraNote' => $this->extraNote,
			'enteredBy' => $this->enteredBy,
			'createdAt' => $this->createdAt,
			'updatedAt' => $this->updatedAt,
			'sheetId' => $this->sheetId,
		];
	}
}
