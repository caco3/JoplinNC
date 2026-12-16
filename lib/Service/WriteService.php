<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Service;

use OCA\JoplinNC\AppInfo\Application;
use OCA\JoplinNC\Db\ItemRepository;
use OCP\Config\IUserConfig;

/**
 * Writes notes and notebooks to Joplin Server.
 *
 * Follows Joplin's Synchronizer (packages/lib/Synchronizer.ts, upload step):
 * - every write happens under a Joplin sync lock (fails while another client holds an
 *   exclusive lock, e.g. during a sync target upgrade);
 * - before uploading a note, the current remote version is loaded; if it changed since the
 *   user opened the note and its title or body differ from what the user saved
 *   (Note.mustHandleConflict), the user's version is stored as a conflict copy
 *   (is_conflict = 1, conflict_original_id) and the remote version is kept
 *   (handleConflictAction, SyncAction.NoteConflict);
 * - writing is refused when the sync target uses end-to-end encryption, because JoplinNC
 *   cannot encrypt and must never upload plain text into an encrypted target.
 */
class WriteService {
	private const LOCK_SYNC = 1;
	/** Lock client type "desktop": JoplinNC behaves like a desktop client. */
	private const LOCK_CLIENT_TYPE = 1;

	public function __construct(
		private ClientFactory $clients,
		private ItemParser $parser,
		private ItemSerializer $serializer,
		private ItemRepository $items,
		private IUserConfig $userConfig,
	) {
	}

	/**
	 * Creates a note.
	 * @param array{title?: string, body?: string, parentId: string, isTodo?: bool, todoDue?: int} $values
	 */
	public function createNote(string $userId, array $values): array {
		$parentId = (string)($values['parentId'] ?? '');
		$this->requireFolder($userId, $parentId);
		$now = $this->now();
		$item = $this->serializer->newItem(ItemParser::TYPE_NOTE, [
			'id' => $this->newId(),
			'title' => $this->cleanTitle((string)($values['title'] ?? '')),
			'body' => (string)($values['body'] ?? ''),
			'parent_id' => $parentId,
			'created_time' => $now,
			'updated_time' => $now,
			'user_created_time' => $now,
			'user_updated_time' => $now,
			'order' => $now,
			'is_todo' => !empty($values['isTodo']) ? 1 : 0,
			'todo_due' => max(0, (int)($values['todoDue'] ?? 0)),
		]);
		$this->withLock($userId, fn (JoplinServerClient $c) => $this->upload($userId, $c, $item));
		return ['id' => $item['id'], 'conflictId' => ''];
	}

	/**
	 * Changes a note. $baseUpdatedTime is the updated_time of the version the user edited
	 * (null for changes that do not depend on what the user saw, e.g. moving to the trash).
	 *
	 * @param array{title?: string, body?: string, parentId?: string, isTodo?: bool,
	 *              todoCompleted?: bool, todoDue?: int, deleted?: bool} $changes
	 * @return array{id: string, conflictId: string} conflictId is set when the user's version
	 *         was saved as a conflict copy because the note had been changed elsewhere
	 */
	public function updateNote(string $userId, string $noteId, array $changes, ?int $baseUpdatedTime): array {
		$this->requireId($noteId);
		if (isset($changes['parentId'])) {
			$this->requireFolder($userId, (string)$changes['parentId']);
		}

		return $this->withLock($userId, function (JoplinServerClient $c) use ($userId, $noteId, $changes, $baseUpdatedTime) {
			$raw = $this->clients->withRetry($userId, $c, fn (JoplinServerClient $cl) => $cl->getItemContent($noteId . '.md'));
			$local = $this->items->find($userId, $noteId);

			if ($raw === null) {
				// Deleted on the server since it was opened: keep the user's text as a conflict copy.
				if ($local === null || !$this->changesText($changes)) {
					$this->items->delete($userId, $noteId);
					throw new WriteException('This note was deleted in another Joplin app.', 404);
				}
				$mine = $this->applyChanges($this->localItem($local), $changes);
				$conflictId = $this->uploadConflictCopy($userId, $c, $mine);
				$this->items->delete($userId, $noteId);
				return ['id' => '', 'conflictId' => $conflictId];
			}

			$remote = $this->parser->parse($raw);
			if ((int)$remote['type_'] !== ItemParser::TYPE_NOTE || $remote['id'] !== $noteId) {
				throw new WriteException('Unexpected item on Joplin Server.', 409);
			}
			if (!empty($remote['encryption_applied'])) {
				throw new WriteException('This note is encrypted. JoplinNC cannot edit encrypted notes.', 409);
			}

			$mine = $this->applyChanges($remote, $changes);
			$remoteChanged = $baseUpdatedTime !== null && (int)$remote['updated_time'] !== $baseUpdatedTime;
			if ($remoteChanged && $this->changesText($changes)
				&& ($mine['title'] !== $remote['title'] || $mine['body'] !== $remote['body'])) {
				$conflictId = $this->uploadConflictCopy($userId, $c, $mine);
				$this->items->upsert($userId, $remote);
				return ['id' => $noteId, 'conflictId' => $conflictId];
			}

			$now = max($this->now(), (int)$remote['updated_time'] + 1);
			$mine['updated_time'] = $now;
			$mine['user_updated_time'] = $now;
			$this->upload($userId, $c, $mine);
			return ['id' => $noteId, 'conflictId' => ''];
		});
	}

	/** Creates a notebook (optionally inside another one). */
	public function createFolder(string $userId, string $title, string $parentId = ''): array {
		if ($parentId !== '') {
			$this->requireFolder($userId, $parentId);
		}
		$title = $this->cleanTitle($title);
		if ($title === '') {
			throw new WriteException('A notebook needs a name.');
		}
		$now = $this->now();
		$item = $this->serializer->newItem(ItemParser::TYPE_FOLDER, [
			'id' => $this->newId(),
			'title' => $title,
			'parent_id' => $parentId,
			'created_time' => $now,
			'updated_time' => $now,
			'user_created_time' => $now,
			'user_updated_time' => $now,
		]);
		$this->withLock($userId, fn (JoplinServerClient $c) => $this->upload($userId, $c, $item));
		return ['id' => $item['id']];
	}

	/** Renames a notebook. Folders have no conflict copies in Joplin: the newest change wins. */
	public function renameFolder(string $userId, string $folderId, string $title): void {
		$this->requireId($folderId);
		$title = $this->cleanTitle($title);
		if ($title === '') {
			throw new WriteException('A notebook needs a name.');
		}
		$this->withLock($userId, function (JoplinServerClient $c) use ($userId, $folderId, $title) {
			$raw = $this->clients->withRetry($userId, $c, fn (JoplinServerClient $cl) => $cl->getItemContent($folderId . '.md'));
			if ($raw === null) {
				throw new WriteException('This notebook was deleted in another Joplin app.', 404);
			}
			$folder = $this->parser->parse($raw);
			if ((int)$folder['type_'] !== ItemParser::TYPE_FOLDER || !empty($folder['encryption_applied'])) {
				throw new WriteException('This notebook cannot be changed.', 409);
			}
			$now = max($this->now(), (int)$folder['updated_time'] + 1);
			$folder['title'] = $title;
			$folder['updated_time'] = $now;
			$folder['user_updated_time'] = $now;
			$this->upload($userId, $c, $folder);
		});
	}

	/**
	 * Runs $fn while holding a Joplin sync lock. Writes take a few requests, far below the
	 * lock lifetime of 3 minutes, so the lock is not refreshed.
	 * @template T
	 * @param callable(JoplinServerClient): T $fn
	 * @return T
	 */
	private function withLock(string $userId, callable $fn): mixed {
		$client = $this->clients->forUser($userId);
		$this->requireUnencryptedTarget($userId, $client);
		$clientId = $this->clientId($userId);
		try {
			$this->clients->withRetry($userId, $client, fn (JoplinServerClient $c) => $c->acquireLock(self::LOCK_SYNC, self::LOCK_CLIENT_TYPE, $clientId));
		} catch (JoplinServerException $e) {
			if ($e->getHttpStatus() === 409) {
				throw new WriteException('Another Joplin app is upgrading or repairing the sync data right now. Please try again in a few minutes.', 409);
			}
			throw $e;
		}
		try {
			return $fn($client);
		} finally {
			try {
				$client->releaseLock(self::LOCK_SYNC, self::LOCK_CLIENT_TYPE, $clientId);
			} catch (\Throwable) {
				// The lock expires on its own after 3 minutes.
			}
		}
	}

	private function requireUnencryptedTarget(string $userId, JoplinServerClient $client): void {
		$info = $this->clients->withRetry($userId, $client, fn (JoplinServerClient $c) => $c->getInfo());
		if ($info === null) {
			throw new WriteException('The Joplin Server account has not been set up by a Joplin app yet.', 409);
		}
		if (!empty($info['e2ee']['value'])) {
			throw new WriteException('End-to-end encryption is enabled for these notes. JoplinNC can only edit unencrypted notes.', 409);
		}
		if ((int)($info['version'] ?? 0) !== 3) {
			throw new WriteException('Unsupported Joplin sync data version. JoplinNC supports version 3.', 409);
		}
	}

	/** Uploads one item and stores it in the local database. */
	private function upload(string $userId, JoplinServerClient $client, array $item): void {
		$content = $this->serializer->serialize($item);
		// Never upload something Joplin could not read back.
		$check = $this->parser->parse($content);
		if ($check['id'] !== $item['id'] || ($check['body'] ?? null) !== ($item['body'] ?? null) || $check['title'] !== $item['title']) {
			throw new WriteException('Internal error: the note could not be encoded for Joplin.', 500);
		}
		$this->clients->withRetry($userId, $client, fn (JoplinServerClient $c) => $c->putItemContent($item['id'] . '.md', $content));
		$this->items->upsert($userId, $item);
	}

	/** Like Note.createConflictNote(): a copy with a new id, marked as conflict of the original. */
	private function uploadConflictCopy(string $userId, JoplinServerClient $client, array $note): string {
		$copy = $note;
		$copy['id'] = $this->newId();
		$copy['is_conflict'] = 1;
		$copy['conflict_original_id'] = $note['id'];
		$copy['is_shared'] = 0;
		$copy['share_id'] = '';
		$now = $this->now();
		$copy['updated_time'] = $now;
		$copy['user_updated_time'] = $now;
		$this->upload($userId, $client, $copy);
		return $copy['id'];
	}

	private function applyChanges(array $note, array $changes): array {
		if (array_key_exists('title', $changes)) {
			$note['title'] = $this->cleanTitle((string)$changes['title']);
		}
		if (array_key_exists('body', $changes)) {
			$note['body'] = (string)$changes['body'];
		}
		if (array_key_exists('parentId', $changes)) {
			$note['parent_id'] = (string)$changes['parentId'];
		}
		if (array_key_exists('isTodo', $changes)) {
			$note['is_todo'] = $changes['isTodo'] ? 1 : 0;
			if (!$changes['isTodo']) {
				$note['todo_completed'] = 0;
			}
		}
		if (array_key_exists('todoCompleted', $changes)) {
			$done = (bool)$changes['todoCompleted'];
			if ($done !== (bool)(int)($note['todo_completed'] ?? 0)) {
				$note['todo_completed'] = $done ? $this->now() : 0;
			}
		}
		if (array_key_exists('todoDue', $changes)) {
			$note['todo_due'] = max(0, (int)$changes['todoDue']);
		}
		if (array_key_exists('deleted', $changes)) {
			$note['deleted_time'] = $changes['deleted'] ? $this->now() : 0;
		}
		return $note;
	}

	private function changesText(array $changes): bool {
		return array_key_exists('title', $changes) || array_key_exists('body', $changes);
	}

	/** The locally cached version of an item in parsed form (used when the remote one is gone). */
	private function localItem(array $row): array {
		$item = json_decode((string)$row['meta'], true) ?: [];
		$item['title'] = $this->items->dec($row['title']);
		$item['body'] = $this->items->dec($row['body']);
		$item['type_'] = (int)$row['item_type'];
		return $item;
	}

	private function requireFolder(string $userId, string $folderId): void {
		$this->requireId($folderId);
		$row = $this->items->find($userId, $folderId);
		if ($row === null || (int)$row['item_type'] !== ItemParser::TYPE_FOLDER || (int)$row['deleted_time'] > 0) {
			throw new WriteException('Notebook not found.', 404);
		}
	}

	private function requireId(string $id): void {
		if (!preg_match('/^[a-f0-9]{32}$/', $id)) {
			throw new WriteException('Invalid id.');
		}
	}

	/** Titles are one line in Joplin's format. */
	private function cleanTitle(string $title): string {
		return trim(preg_replace('/[\r\n]+/', ' ', $title) ?? '');
	}

	/** Lock client id of this user's JoplinNC "device". */
	private function clientId(string $userId): string {
		$id = $this->userConfig->getValueString($userId, Application::APP_ID, 'client_id', '', true);
		if (!preg_match('/^[a-f0-9]{32}$/', $id)) {
			$id = $this->newId();
			$this->userConfig->setValueString($userId, Application::APP_ID, 'client_id', $id, true);
		}
		return $id;
	}

	private function newId(): string {
		return bin2hex(random_bytes(16));
	}

	private function now(): int {
		return (int)floor(microtime(true) * 1000);
	}
}
