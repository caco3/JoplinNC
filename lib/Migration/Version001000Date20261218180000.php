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
 * Notes: "excerpt" (the start of the text for the note list) and "links" (ids of the notes a
 * note links to, " id1 id2 ", for backlinks), so that neither needs the full body of every note.
 * Sealed like the body for end-to-end encrypted notes. Rows from before stay NULL and are
 * filled when first needed (ItemRepository::backfill()).
 */
class Version001000Date20261218180000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$t = $schema->getTable('joplinnc_items');
		if ($t->hasColumn('excerpt')) {
			return null;
		}
		$t->addColumn('excerpt', Types::TEXT, ['notnull' => false]);
		$t->addColumn('links', Types::TEXT, ['notnull' => false]);
		return $schema;
	}
}
