<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Migration;

use Closure;
use OCA\JoplinNC\Service\ItemParser;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Notes: "links" now has the HTML images and links of a note, too. Emptied here, and filled again
 * from the texts when first needed (ItemRepository::backfill()).
 */
class Version002400Date20261225030000 extends SimpleMigrationStep {
	public function __construct(
		private IDBConnection $db,
	) {
	}

	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update('joplinnc_items')
			->set('links', $qb->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
			->where($qb->expr()->eq('item_type', $qb->createNamedParameter(ItemParser::TYPE_NOTE, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}
}
