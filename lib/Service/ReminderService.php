<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Service;

use OCA\JoplinNC\AppInfo\Application;
use OCA\JoplinNC\Db\ItemRepository;
use OCP\Config\IUserConfig;
use OCP\Notification\IManager;

/**
 * Nextcloud notifications for to-dos that become due, for users who turned them on. Only the id
 * of the note is stored with the notification, never its title (see Notifier).
 */
class ReminderService {
	/** User setting: to-dos due until then (ms) were reported. Not set while reminders are off. */
	private const UNTIL = 'reminded_until';

	/** After a break (cron stopped, disconnected for a while), nothing older than a week is reported. */
	private const LOOK_BACK = 7 * 24 * 3600 * 1000;

	/** And not hundreds of to-dos at once. */
	private const MAX_AT_ONCE = 20;

	public function __construct(
		private ItemRepository $items,
		private IUserConfig $userConfig,
		private IManager $notifications,
	) {
	}

	/** Notifies about the to-dos that became due since the last time. $now: ms. */
	public function remind(string $userId, int $now): void {
		$until = (int)$this->userConfig->getValueString($userId, Application::APP_ID, self::UNTIL, '0', true);
		$settings = json_decode($this->userConfig->getValueString($userId, Application::APP_ID, 'settings', '', true), true);
		if (!is_array($settings) || empty($settings['reminders'])) {
			if ($until !== 0) {
				$this->userConfig->deleteUserConfig($userId, Application::APP_ID, self::UNTIL);
			}
			return;
		}
		// Just turned on: nothing about what was due before.
		$todos = $until === 0 ? [] : $this->items->dueTodos($userId, max($until, $now - self::LOOK_BACK), $now, self::MAX_AT_ONCE + 1);
		$done = $now;
		if (count($todos) > self::MAX_AT_ONCE) {
			// The next run goes on with those due later than the last one reported now.
			$next = array_pop($todos)['due'];
			$todos = array_filter($todos, fn (array $todo) => $todo['due'] < $next) ?: $todos;
			$done = end($todos)['due'];
		}
		// Written first: rather miss a reminder than repeat it every few minutes if something fails.
		$this->userConfig->setValueString($userId, Application::APP_ID, self::UNTIL, (string)$done, true);
		foreach ($todos as $todo) {
			$notification = $this->notifications->createNotification();
			$notification->setApp(Application::APP_ID)
				->setUser($userId)
				->setDateTime((new \DateTime())->setTimestamp(intdiv($todo['due'], 1000)))
				->setObject('todo', $todo['id'])
				->setSubject('due', ['due' => $todo['due']]);
			$this->notifications->notify($notification);
		}
	}
}
