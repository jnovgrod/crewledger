<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Db;

use OCP\AppFramework\Db\Entity;

/**
 * An email to a supplier with a purchase order or quote request attached (0.8.2). State: sending,
 * sent (the mail server took it), failed (it didn't go), unclear (can't tell: look in Sent).
 *
 * @method ?string getToken()
 * @method void setToken(?string $token)
 * @method ?string getKind()
 * @method void setKind(?string $kind)
 * @method ?int getRefId()
 * @method void setRefId(?int $refId)
 * @method ?int getCompanyId()
 * @method void setCompanyId(?int $companyId)
 * @method ?int getSupplierId()
 * @method void setSupplierId(?int $supplierId)
 * @method ?string getFromAddr()
 * @method void setFromAddr(?string $fromAddr)
 * @method ?string getToAddrs()
 * @method void setToAddrs(?string $toAddrs)
 * @method ?string getSubject()
 * @method void setSubject(?string $subject)
 * @method ?string getBody()
 * @method void setBody(?string $body)
 * @method ?int getFileId()
 * @method void setFileId(?int $fileId)
 * @method ?string getFileName()
 * @method void setFileName(?string $fileName)
 * @method ?string getAttached()
 * @method void setAttached(?string $attached)
 * @method ?string getState()
 * @method void setState(?string $state)
 * @method ?string getNote()
 * @method void setNote(?string $note)
 * @method ?string getCreatedBy()
 * @method void setCreatedBy(?string $createdBy)
 * @method ?int getCreatedAt()
 * @method void setCreatedAt(?int $createdAt)
 */
class Email extends Entity {
	protected $token = null;
	protected $kind = null;
	protected $refId = null;
	protected $companyId = null;
	protected $supplierId = null;
	protected $fromAddr = null;
	protected $toAddrs = null;
	protected $subject = null;
	protected $body = null;
	protected $fileId = null;
	protected $fileName = null;
	protected $attached = null;
	protected $state = null;
	protected $note = null;
	protected $createdBy = null;
	protected $createdAt = null;

	public function __construct() {
		foreach (['refId', 'companyId', 'supplierId', 'fileId', 'createdAt'] as $f) {
			$this->addType($f, 'integer');
		}
		foreach (['token', 'kind', 'fromAddr', 'toAddrs', 'subject', 'body', 'fileName', 'attached', 'state', 'note', 'createdBy'] as $f) {
			$this->addType($f, 'string');
		}
	}
}
