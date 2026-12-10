<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Db;

use JsonSerializable;
use OCP\AppFramework\Db\Entity;

/**
 * A line on a purchase order (0.4.7): description, qty, unit, unit price, qty received so far.
 *
 * @method ?int getPoId()
 * @method void setPoId(?int $poId)
 * @method ?int getSort()
 * @method void setSort(?int $sort)
 * @method ?int getMaterialId()
 * @method void setMaterialId(?int $materialId)
 * @method ?string getDescription()
 * @method void setDescription(?string $description)
 * @method ?string getQty()
 * @method void setQty(?string $qty)
 * @method ?string getUnit()
 * @method void setUnit(?string $unit)
 * @method ?string getPrice()
 * @method void setPrice(?string $price)
 * @method ?string getReceived()
 * @method void setReceived(?string $received)
 */
class PoLine extends Entity implements JsonSerializable {
	protected $poId = null;
	protected $sort = null;
	protected $materialId = null;
	protected $description = null;
	protected $qty = null;
	protected $unit = null;
	protected $price = null;
	protected $received = null;

	public function __construct() {
		$this->addType('poId', 'integer');
		$this->addType('sort', 'integer');
		$this->addType('materialId', 'integer');
		$this->addType('description', 'string');
		$this->addType('qty', 'string');
		$this->addType('unit', 'string');
		$this->addType('price', 'string');
		$this->addType('received', 'string');
	}

	public function jsonSerialize(): array {
		return [
			'id' => $this->id,
			'poId' => $this->poId,
			'sort' => $this->sort,
			'materialId' => $this->materialId,
			'description' => $this->description,
			'qty' => $this->qty,
			'unit' => $this->unit,
			'price' => $this->price,
			'received' => $this->received,
		];
	}
}
