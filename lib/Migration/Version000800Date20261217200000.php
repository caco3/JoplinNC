<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * End-to-end encryption: "e2ee" tells how a row is stored.
 * 0 = plain Joplin item; 1 = encrypted Joplin item not decrypted yet (meta holds the
 * cipher text); 2 = decrypted, with its content sealed by a key derived from the Joplin
 * master key (only usable while the user has unlocked it in their session).
 */
class Version000800Date20261217200000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$t = $schema->getTable('joplinnc_items');
		if ($t->hasColumn('e2ee')) {
			return null;
		}
		$t->addColumn('e2ee', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
		$t->addIndex(['user_id', 'e2ee'], 'joplinnc_items_e2ee');
		return $schema;
	}
}
