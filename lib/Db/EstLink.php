<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Db;

use OCP\AppFramework\Db\Entity;

/**
 * The estimate file a job's (or quote's) material list was read from, and when (0.8.3).
 *
 * @method ?int getJobId()
 * @method void setJobId(?int $jobId)
 * @method ?int getFileId()
 * @method void setFileId(?int $fileId)
 * @method ?bool getPicked()
 * @method void setPicked(?bool $picked)
 * @method ?string getEtag()
 * @method void setEtag(?string $etag)
 * @method ?string getSkipped()
 * @method void setSkipped(?string $skipped)
 * @method ?string getReadBy()
 * @method void setReadBy(?string $readBy)
 * @method ?int getReadAt()
 * @method void setReadAt(?int $readAt)
 */
class EstLink extends Entity {
	protected $jobId = null;
	protected $fileId = null;
	protected $picked = null;
	protected $etag = null;
	protected $skipped = null;
	protected $readBy = null;
	protected $readAt = null;

	public function __construct() {
		foreach (['jobId', 'fileId', 'readAt'] as $f) {
			$this->addType($f, 'integer');
		}
		$this->addType('picked', 'boolean');
		foreach (['etag', 'skipped', 'readBy'] as $f) {
			$this->addType($f, 'string');
		}
	}
}
