<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * 0.4.5: time-off requests from the phone, posted in each company's time-off chat.
 */
class Version000450Date20261210120000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$co = $schema->getTable('cl_companies');
		if (!$co->hasColumn('timeoff_chat')) {
			$co->addColumn('timeoff_chat', Types::STRING, ['notnull' => false, 'length' => 255]);
		}
		if (!$schema->hasTable('cl_timeoff')) {
			$t = $schema->createTable('cl_timeoff');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('person_id', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('company_id', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('start_date', Types::STRING, ['notnull' => true, 'length' => 10]);
			$t->addColumn('end_date', Types::STRING, ['notnull' => true, 'length' => 10]);
			$t->addColumn('reason', Types::STRING, ['notnull' => false, 'length' => 500]);
			$t->addColumn('status', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'requested']);
			$t->addColumn('talk_token', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('message_id', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('created_by', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('updated_at', Types::BIGINT, ['notnull' => false]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['person_id', 'start_date'], 'cl_toff_person');
			$t->addIndex(['start_date'], 'cl_toff_start');
		}
		return $schema;
	}
}
