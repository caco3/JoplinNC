<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Notification;

use OCA\JoplinNC\AppInfo\Application;
use OCA\JoplinNC\Db\ItemRepository;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;
use OCP\Notification\AlreadyProcessedException;
use OCP\Notification\INotification;
use OCP\Notification\INotifier;
use OCP\Notification\UnknownNotificationException;

/**
 * The text of a reminder, made each time it is shown: with the current title, and without one for
 * end-to-end encrypted notes that are locked. Reminders of to-dos completed, moved to the trash or
 * given another due date meanwhile disappear.
 */
class Notifier implements INotifier {
	public function __construct(
		private IFactory $l10n,
		private IURLGenerator $url,
		private ItemRepository $items,
	) {
	}

	public function getID(): string {
		return Application::APP_ID;
	}

	public function getName(): string {
		return 'JoplinNC';
	}

	public function prepare(INotification $notification, string $languageCode): INotification {
		if ($notification->getApp() !== Application::APP_ID || $notification->getSubject() !== 'due') {
			throw new UnknownNotificationException();
		}
		$id = $notification->getObjectId();
		$row = $this->items->find($notification->getUser(), $id);
		// Changed elsewhere and still encrypted: what the to-do is like now shows only after unlocking.
		$unknown = $row !== null && (int)$row['e2ee'] === ItemRepository::PENDING;
		if ($row === null || (!$unknown && ((int)$row['is_todo'] === 0 || (int)$row['todo_completed'] !== 0 || (int)$row['deleted_time'] !== 0
			|| (int)$row['todo_due'] !== (int)($notification->getSubjectParameters()['due'] ?? 0)))) {
			throw new AlreadyProcessedException();
		}
		$l = $this->l10n->get(Application::APP_ID, $languageCode);
		$title = $unknown ? '' : trim($this->items->field($row, 'title'));
		return $notification
			->setParsedSubject($title === '' ? $l->t('A to-do is due') : $l->t('Due: %s', [$title]))
			->setLink($this->url->linkToRouteAbsolute('joplinnc.page.index') . '#/all/note/' . $id)
			->setIcon($this->url->getAbsoluteURL($this->url->imagePath(Application::APP_ID, 'app-dark.svg')));
	}
}
