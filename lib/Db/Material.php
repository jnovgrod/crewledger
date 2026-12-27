<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Db;

use JsonSerializable;
use OCP\AppFramework\Db\Entity;

/**
 * A line on a job's material list (0.4.7): shape, size, grade, length, qty, unit, weight, part count.
 *
 * @method ?int getJobId()
 * @method void setJobId(?int $jobId)
 * @method ?int getSort()
 * @method void setSort(?int $sort)
 * @method ?string getShape()
 * @method void setShape(?string $shape)
 * @method ?string getSize()
 * @method void setSize(?string $size)
 * @method ?string getGrade()
 * @method void setGrade(?string $grade)
 * @method ?string getLength()
 * @method void setLength(?string $length)
 * @method ?string getQty()
 * @method void setQty(?string $qty)
 * @method ?string getUnit()
 * @method void setUnit(?string $unit)
 * @method ?string getWeight()
 * @method void setWeight(?string $weight)
 * @method ?int getParts()
 * @method void setParts(?int $parts)
 * @method ?string getNote()
 * @method void setNote(?string $note)
 * @method ?string getItem()
 * @method void setItem(?string $item)
 * @method ?string getType()
 * @method void setType(?string $type)
 * @method ?string getEstSrc()
 * @method void setEstSrc(?string $estSrc)
 * @method ?string getEstData()
 * @method void setEstData(?string $estData)
 * @method ?string getEstInfo()
 * @method void setEstInfo(?string $estInfo)
 * @method ?string getEstFlag()
 * @method void setEstFlag(?string $estFlag)
 * @method ?string getCreatedBy()
 * @method void setCreatedBy(?string $createdBy)
 * @method ?int getCreatedAt()
 * @method void setCreatedAt(?int $createdAt)
 * @method ?int getUpdatedAt()
 * @method void setUpdatedAt(?int $updatedAt)
 */
class Material extends Entity implements JsonSerializable {
	protected $jobId = null;
	protected $sort = null;
	protected $shape = null;
	protected $size = null;
	protected $grade = null;
	protected $length = null;
	protected $qty = null;
	protected $unit = null;
	protected $weight = null;
	protected $parts = null;
	protected $note = null;
	protected $item = null;
	protected $type = null;
	protected $estSrc = null;
	protected $estData = null;
	protected $estInfo = null;
	protected $estFlag = null;
	protected $createdBy = null;
	protected $createdAt = null;
	protected $updatedAt = null;

	public function __construct() {
		$this->addType('jobId', 'integer');
		$this->addType('sort', 'integer');
		$this->addType('shape', 'string');
		$this->addType('size', 'string');
		$this->addType('grade', 'string');
		$this->addType('length', 'string');
		$this->addType('qty', 'string');
		$this->addType('unit', 'string');
		$this->addType('weight', 'string');
		$this->addType('parts', 'integer');
		$this->addType('note', 'string');
		$this->addType('item', 'string');
		$this->addType('type', 'string');
		$this->addType('estSrc', 'string');
		$this->addType('estData', 'string');
		$this->addType('estInfo', 'string');
		$this->addType('estFlag', 'string');
		$this->addType('createdBy', 'string');
		$this->addType('createdAt', 'integer');
		$this->addType('updatedAt', 'integer');
	}

	public function jsonSerialize(): array {
		return [
			'id' => $this->id,
			'jobId' => $this->jobId,
			'sort' => $this->sort,
			'shape' => $this->shape,
			'size' => $this->size,
			'grade' => $this->grade,
			'length' => $this->length,
			'qty' => $this->qty,
			'unit' => $this->unit,
			'weight' => $this->weight,
			'parts' => $this->parts,
			'note' => $this->note,
			'item' => $this->item,
			'type' => $this->type,
			'estSrc' => $this->estSrc,
			'estData' => $this->estData,
			'estInfo' => $this->estInfo,
			'estFlag' => $this->estFlag,
			'createdBy' => $this->createdBy,
			'createdAt' => $this->createdAt,
			'updatedAt' => $this->updatedAt,
		];
	}
}
