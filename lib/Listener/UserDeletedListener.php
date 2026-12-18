<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Listener;

use OCA\JoplinNC\Service\SyncService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\User\Events\UserDeletedEvent;

/**
 * Deletes a deleted user's synced notes, attachment cache and sync state. Nextcloud removes
 * the user's settings (credentials) itself; the rest would otherwise be left behind, and a
 * new account with the same user id would see the old notes.
 *
 * @template-implements IEventListener<UserDeletedEvent>
 */
class UserDeletedListener implements IEventListener {
	public function __construct(
		private SyncService $sync,
	) {
	}

	public function handle(Event $event): void {
		if ($event instanceof UserDeletedEvent) {
			$this->sync->reset($event->getUser()->getUID());
		}
	}
}
