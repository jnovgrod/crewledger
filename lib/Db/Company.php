<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Db;

use JsonSerializable;
use OCP\AppFramework\Db\Entity;

/**
 * @method ?string getCode()
 * @method void setCode(?string $code)
 * @method ?string getName()
 * @method void setName(?string $name)
 * @method ?string getShopPlace()
 * @method void setShopPlace(?string $shopPlace)
 * @method ?string getShopState()
 * @method void setShopState(?string $shopState)
 * @method ?int getPayPeriodDays()
 * @method void setPayPeriodDays(?int $payPeriodDays)
 * @method ?string getPayPeriodAnchor()
 * @method void setPayPeriodAnchor(?string $payPeriodAnchor)
 */
class Company extends Entity implements JsonSerializable {
	protected $code = null;
	protected $name = null;
	protected $shopPlace = null;
	protected $shopState = null;
	protected $payPeriodDays = null;
	protected $payPeriodAnchor = null;

	public function __construct() {
		$this->addType('code', 'string');
		$this->addType('name', 'string');
		$this->addType('shopPlace', 'string');
		$this->addType('shopState', 'string');
		$this->addType('payPeriodDays', 'integer');
		$this->addType('payPeriodAnchor', 'string');
	}

	public function jsonSerialize(): array {
		return [
			'id' => $this->id,
			'code' => $this->code,
			'name' => $this->name,
			'shopPlace' => $this->shopPlace,
			'shopState' => $this->shopState,
			'payPeriodDays' => $this->payPeriodDays,
			'payPeriodAnchor' => $this->payPeriodAnchor,
		];
	}
}
