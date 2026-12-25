<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\BackgroundJob;

use OCA\JoplinNC\AppInfo\Application;
use OCA\JoplinNC\Service\ReminderService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;
use OCP\Config\IUserConfig;
use Psr\Log\LoggerInterface;

/** Reminds of due to-dos, at every run of Nextcloud's cron; apart from the sync, which can take minutes. */
class ReminderJob extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private ReminderService $reminders,
		private IUserConfig $userConfig,
		private LoggerInterface $logger,
	) {
		parent::__construct($time);
		$this->setInterval(60);
		$this->setTimeSensitivity(IJob::TIME_SENSITIVE);
	}

	protected function run($argument): void {
		foreach ($this->userConfig->getValuesByUsers(Application::APP_ID, 'server_url') as $userId => $url) {
			if (!is_string($url) || $url === '') {
				continue;
			}
			try {
				$this->reminders->remind((string)$userId, $this->time->getTime() * 1000);
			} catch (\Throwable $e) {
				$this->logger->error('JoplinNC: reminders for ' . $userId . ' failed', ['exception' => $e]);
			}
		}
	}
}
