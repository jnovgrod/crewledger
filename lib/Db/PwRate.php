<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Db;

use JsonSerializable;
use OCP\AppFramework\Db\Entity;

/**
 * A prevailing-wage rate on a job (0.4.6): classification, base and fringe per hour, from a date
 * (empty = the whole job). Copied from the job's wage determination; another job's rates can be copied in.
 *
 * @method ?int getJobId()
 * @method void setJobId(?int $jobId)
 * @method ?string getClassification()
 * @method void setClassification(?string $classification)
 * @method ?string getBase()
 * @method void setBase(?string $base)
 * @method ?string getFringe()
 * @method void setFringe(?string $fringe)
 * @method ?string getEffectiveFrom()
 * @method void setEffectiveFrom(?string $effectiveFrom)
 * @method ?string getNote()
 * @method void setNote(?string $note)
 * @method ?string getCreatedBy()
 * @method void setCreatedBy(?string $createdBy)
 * @method ?int getCreatedAt()
 * @method void setCreatedAt(?int $createdAt)
 */
class PwRate extends Entity implements JsonSerializable {
	protected $jobId = null;
	protected $classification = null;
	protected $base = null;
	protected $fringe = null;
	protected $effectiveFrom = null;
	protected $note = null;
	protected $createdBy = null;
	protected $createdAt = null;

	public function __construct() {
		$this->addType('jobId', 'integer');
		$this->addType('classification', 'string');
		$this->addType('base', 'string');
		$this->addType('fringe', 'string');
		$this->addType('effectiveFrom', 'string');
		$this->addType('note', 'string');
		$this->addType('createdBy', 'string');
		$this->addType('createdAt', 'integer');
	}

	public function jsonSerialize(): array {
		return [
			'id' => $this->id,
			'jobId' => $this->jobId,
			'classification' => $this->classification,
			'base' => $this->base,
			'fringe' => $this->fringe,
			'effectiveFrom' => $this->effectiveFrom,
			'note' => $this->note,
			'createdBy' => $this->createdBy,
			'createdAt' => $this->createdAt,
		];
	}
}
