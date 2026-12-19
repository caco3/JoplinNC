<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Migration;

use OCA\JoplinNC\AppInfo\Application;
use OCP\Config\IUserConfig;
use OCP\Files\IAppData;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/**
 * Removes everything JoplinNC stored in Nextcloud when the app is uninstalled: synced items,
 * attachment cache, sync state, credentials and settings. Nothing is changed on any sync target.
 */
class Uninstall implements IRepairStep {
	public function __construct(
		private IDBConnection $db,
		private IUserConfig $userConfig,
		private IAppConfig $appConfig,
		private IAppData $appData,
	) {
	}

	public function getName(): string {
		return 'Delete the JoplinNC cache (notes and attachments) and its settings';
	}

	public function run(IOutput $output): void {
		if ($this->db->tableExists('joplinnc_items')) {
			$this->db->getQueryBuilder()->delete('joplinnc_items')->executeStatement();
		}
		foreach ($this->appData->getDirectoryListing() as $folder) {
			$folder->delete();
		}
		$this->userConfig->deleteApp(Application::APP_ID);
		$this->appConfig->deleteApp(Application::APP_ID);
	}
}
