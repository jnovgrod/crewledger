<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Db;

use JsonSerializable;
use OCP\AppFramework\Db\Entity;

/**
 * A supplier on the shared list (0.4.7). companies: JSON {"<company id>": "<account number>"}: the companies that buy here.
 *
 * @method ?string getName()
 * @method void setName(?string $name)
 * @method ?string getContact()
 * @method void setContact(?string $contact)
 * @method ?string getEmail()
 * @method void setEmail(?string $email)
 * @method ?string getPhone()
 * @method void setPhone(?string $phone)
 * @method ?string getAddress()
 * @method void setAddress(?string $address)
 * @method ?string getCompanies()
 * @method void setCompanies(?string $companies)
 * @method ?string getTerms()
 * @method void setTerms(?string $terms)
 * @method ?string getNotes()
 * @method void setNotes(?string $notes)
 * @method ?bool getActive()
 * @method void setActive(?bool $active)
 * @method ?string getTypes()
 * @method void setTypes(?string $types)
 * @method ?string getAliases()
 * @method void setAliases(?string $aliases)
 * @method ?string getCreatedBy()
 * @method void setCreatedBy(?string $createdBy)
 * @method ?int getCreatedAt()
 * @method void setCreatedAt(?int $createdAt)
 * @method ?int getUpdatedAt()
 * @method void setUpdatedAt(?int $updatedAt)
 */
class Supplier extends Entity implements JsonSerializable {
	protected $name = null;
	protected $contact = null;
	protected $email = null;
	protected $phone = null;
	protected $address = null;
	protected $companies = null;
	protected $terms = null;
	protected $notes = null;
	protected $active = null;
	protected $types = null;
	protected $aliases = null;
	protected $createdBy = null;
	protected $createdAt = null;
	protected $updatedAt = null;

	public function __construct() {
		$this->addType('name', 'string');
		$this->addType('contact', 'string');
		$this->addType('email', 'string');
		$this->addType('phone', 'string');
		$this->addType('address', 'string');
		$this->addType('companies', 'string');
		$this->addType('terms', 'string');
		$this->addType('notes', 'string');
		$this->addType('active', 'boolean');
		$this->addType('types', 'string');
		$this->addType('aliases', 'string');
		$this->addType('createdBy', 'string');
		$this->addType('createdAt', 'integer');
		$this->addType('updatedAt', 'integer');
	}

	public function jsonSerialize(): array {
		return [
			'id' => $this->id,
			'name' => $this->name,
			'contact' => $this->contact,
			'email' => $this->email,
			'phone' => $this->phone,
			'address' => $this->address,
			'companies' => $this->companies,
			'terms' => $this->terms,
			'notes' => $this->notes,
			'active' => $this->active,
			'types' => $this->types,
			'aliases' => $this->aliases,
			'createdBy' => $this->createdBy,
			'createdAt' => $this->createdAt,
			'updatedAt' => $this->updatedAt,
		];
	}
}
