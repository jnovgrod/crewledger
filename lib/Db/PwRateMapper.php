<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\IDBConnection;

/**
 * @extends QBMapper<PwRate>
 */
class PwRateMapper extends QBMapper {
	use MapperHelpers;

	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'cl_pw_rates', PwRate::class);
	}
}
