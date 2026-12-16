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
 * Local cache of Joplin items (notes, notebooks, resources, tags, note-tag links),
 * one row per user and Joplin item id.
 */
class Version000100Date20261216120000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if ($schema->hasTable('joplinnc_items')) {
			return null;
		}

		$t = $schema->createTable('joplinnc_items');
		$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
		$t->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
		$t->addColumn('item_id', Types::STRING, ['notnull' => true, 'length' => 32]);
		$t->addColumn('item_type', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
		$t->addColumn('parent_id', Types::STRING, ['notnull' => false, 'length' => 32, 'default' => '']);
		$t->addColumn('title', Types::TEXT, ['notnull' => false]);
		$t->addColumn('body', Types::TEXT, ['notnull' => false]);
		$t->addColumn('created_time', Types::BIGINT, ['notnull' => true, 'default' => 0]);
		$t->addColumn('updated_time', Types::BIGINT, ['notnull' => true, 'default' => 0]);
		$t->addColumn('user_updated_time', Types::BIGINT, ['notnull' => true, 'default' => 0]);
		$t->addColumn('deleted_time', Types::BIGINT, ['notnull' => true, 'default' => 0]);
		$t->addColumn('is_todo', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
		$t->addColumn('todo_completed', Types::BIGINT, ['notnull' => true, 'default' => 0]);
		$t->addColumn('todo_due', Types::BIGINT, ['notnull' => true, 'default' => 0]);
		$t->addColumn('is_conflict', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
		$t->addColumn('markup_language', Types::SMALLINT, ['notnull' => true, 'default' => 1]);
		$t->addColumn('sort_order', Types::BIGINT, ['notnull' => true, 'default' => 0]);
		$t->addColumn('mime', Types::STRING, ['notnull' => false, 'length' => 255, 'default' => '']);
		$t->addColumn('file_extension', Types::STRING, ['notnull' => false, 'length' => 64, 'default' => '']);
		$t->addColumn('size', Types::BIGINT, ['notnull' => true, 'default' => 0]);
		$t->addColumn('note_id', Types::STRING, ['notnull' => false, 'length' => 32, 'default' => '']);
		$t->addColumn('tag_id', Types::STRING, ['notnull' => false, 'length' => 32, 'default' => '']);
		// All other Joplin properties, kept for writing items back later (JSON).
		$t->addColumn('meta', Types::TEXT, ['notnull' => false]);
		$t->setPrimaryKey(['id']);
		$t->addUniqueIndex(['user_id', 'item_id'], 'joplinnc_items_uid_iid');
		$t->addIndex(['user_id', 'item_type', 'parent_id'], 'joplinnc_items_type_parent');
		$t->addIndex(['user_id', 'note_id'], 'joplinnc_items_note');
		$t->addIndex(['user_id', 'tag_id'], 'joplinnc_items_tag');
		return $schema;
	}
}
