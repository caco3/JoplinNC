<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\BackgroundJob;

use OCA\JoplinNC\AppInfo\Application;
use OCA\JoplinNC\Service\AppSettings;
use OCA\JoplinNC\Service\SyncService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;
use OCP\Config\IUserConfig;
use Psr\Log\LoggerInterface;

/**
 * Syncs every configured user from Joplin Server, by default every 5 minutes (admin setting).
 */
class SyncJob extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private SyncService $sync,
		private IUserConfig $userConfig,
		private LoggerInterface $logger,
		AppSettings $settings,
	) {
		parent::__construct($time);
		$this->setInterval($settings->syncInterval() * 60);
		$this->setTimeSensitivity(IJob::TIME_SENSITIVE);
	}

	protected function run($argument): void {
		$users = $this->userConfig->getValuesByUsers(Application::APP_ID, 'server_url');
		foreach ($users as $userId => $url) {
			if (!is_string($url) || $url === '') {
				continue;
			}
			try {
				$result = $this->sync->sync((string)$userId, 240);
			} catch (\Throwable $e) {
				// One user's broken data or a database hiccup must not stop the sync of the others.
				$this->logger->error('JoplinNC: sync for ' . $userId . ' failed', ['exception' => $e]);
				continue;
			}
			if ($result['error'] !== '') {
				$this->logger->info('JoplinNC: sync for ' . $userId . ' failed: ' . $result['error']);
			}
		}
	}
}
