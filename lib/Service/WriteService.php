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
 * - when the sync target uses end-to-end encryption, everything is encrypted before upload
 *   (the user must have unlocked the master key in this session); plain text is never
 *   uploaded into an encrypted target.
 */
class WriteService {
	/** The Joplin version whose sync data JoplinNC writes (compared with appMinVersion in info.json). */
	private const JOPLIN_VERSION = '3.7.0';
	private const LOCK_SYNC = 1;
	/** @var array<string, array<string, string>> user => item id => master key of the share the item belongs to */
	private array $shareKeys = [];
	/** @var array<string, bool> user id => the sync target uses end-to-end encryption */
	private array $encrypted = [];
	/** Lock client type "desktop": JoplinNC behaves like a desktop client. */
	private const LOCK_CLIENT_TYPE = 1;
	/** @var array<string, float> user id => when the sync lock was last acquired */
	private array $lockedAt = [];
	/** @var array<string, SyncTarget> user id => client of the change that holds the sync lock right now */
	private array $held = [];

	public function __construct(
		private ClientFactory $clients,
		private ItemParser $parser,
		private ItemSerializer $serializer,
		private ItemRepository $items,
		private IUserConfig $userConfig,
		private E2eeService $e2ee,
		private AppSettings $settings,
	) {
	}

	/**
	 * Creates a note.
	 * @param array{title?: string, body?: string, parentId: string, isTodo?: bool, todoDue?: int,
	 *              tags?: list<string>, properties?: array<string, scalar>, id?: string} $values see
	 *              EditController::createNote(); id: of the new note, so that others can link to it before it exists
	 */
	public function createNote(string $userId, array $values): array {
		$parentId = (string)($values['parentId'] ?? '');
		$this->requireFolder($userId, $parentId);
		$id = $values['id'] ?? $this->newId();
		$this->requireId($id);
		$now = $this->now();
		$properties = $values['properties'] ?? [];
		$time = fn (string $name) => (int)($properties[$name] ?? 0) ?: $now;
		$place = fn (string $name, int $digits) => number_format((float)($properties[$name] ?? 0), $digits, '.', '');
		$item = $this->serializer->newItem(ItemParser::TYPE_NOTE, [
			'id' => $id,
			'title' => $this->cleanTitle((string)($values['title'] ?? '')),
			'body' => (string)($values['body'] ?? ''),
			'parent_id' => $parentId,
			'created_time' => $now,
			'updated_time' => $now,
			'user_created_time' => $time('createdTime'),
			'user_updated_time' => $time('updatedTime'),
			'order' => $now,
			'is_todo' => !empty($values['isTodo']) ? 1 : 0,
			'todo_due' => max(0, (int)($values['todoDue'] ?? 0)),
			'todo_completed' => !empty($values['isTodo']) ? max(0, (int)($properties['todoCompleted'] ?? 0)) : 0,
			'source_url' => $this->cleanTitle((string)($properties['sourceUrl'] ?? '')),
			'author' => $this->cleanTitle((string)($properties['author'] ?? '')),
			'latitude' => $place('latitude', 8),
			'longitude' => $place('longitude', 8),
			'altitude' => $place('altitude', 4),
			'markup_language' => (int)($properties['markupLanguage'] ?? 1) === 2 ? 2 : 1,
		]);
		$this->withLock($userId, function (SyncTarget $c) use ($userId, $item, $values) {
			if (isset($values['id']) && ($this->items->find($userId, $item['id']) !== null
				|| $this->clients->withRetry($userId, $c, fn (SyncTarget $cl) => $cl->getItemContent($item['id'] . '.md')) !== null)) {
				throw new WriteException('There is already a note with this id.', 409);
			}
			$this->upload($userId, $c, $item);
			foreach (array_unique(array_filter(array_map('trim', $values['tags'] ?? []))) as $tag) {
				$this->addTag($userId, $item['id'], $tag);
			}
		});
		return ['id' => $item['id'], 'conflictId' => ''];
	}

	/**
	 * Changes a note. $baseUpdatedTime is the updated_time of the version the user edited
	 * (null for changes that do not depend on what the user saw, e.g. moving to the trash).
	 *
	 * @param array{title?: string, body?: string, parentId?: string, isTodo?: bool,
	 *              todoCompleted?: bool, todoDue?: int, deleted?: bool} $changes
	 * @param bool $merge the browser can merge: when the text was changed elsewhere, save nothing and tell
	 * @return array{id: string, conflictId: string, changedElsewhere?: true} conflictId is set when the
	 *         user's version was saved as a conflict copy because the note had been changed elsewhere;
	 *         changedElsewhere: nothing was saved, the other version is in the local copy now ($merge)
	 */
	public function updateNote(string $userId, string $noteId, array $changes, ?int $baseUpdatedTime, bool $merge = false): array {
		$this->requireId($noteId);
		if (isset($changes['parentId'])) {
			$this->requireFolder($userId, (string)$changes['parentId']);
		}

		return $this->withLock($userId, function (SyncTarget $c) use ($userId, $noteId, $changes, $baseUpdatedTime, $merge) {
			$raw = $this->clients->withRetry($userId, $c, fn (SyncTarget $cl) => $cl->getItemContent($noteId . '.md'));
			$local = $this->items->find($userId, $noteId);

			if ($raw === null) {
				// Deleted on the server since it was opened: keep the user's text as a conflict copy.
				if (!$this->changesText($changes)) {
					$this->items->delete($userId, $noteId);
					throw new WriteException('This note was deleted in another Joplin app.', 404);
				}
				// A sync may have removed the cached note already: the text the user sent is then all there is.
				$mine = $this->applyChanges($local !== null ? $this->items->item($local) : $this->emptyNote($noteId), $changes);
				$conflictId = $this->uploadConflictCopy($userId, $c, $mine);
				$this->items->delete($userId, $noteId);
				return ['id' => '', 'conflictId' => $conflictId];
			}

			$remote = $this->readRemote($userId, $raw);
			if ((int)$remote['type_'] !== ItemParser::TYPE_NOTE || $remote['id'] !== $noteId) {
				throw new WriteException('Unexpected item on Joplin Server.', 409);
			}

			if ((int)($remote['is_locked'] ?? 0) !== 0 && $this->changesText($changes)) {
				// Its text is encrypted with the note lock key, which JoplinNC does not have: saving
				// would destroy it, and a conflict copy would hold in clear what was locked.
				throw new WriteException('This note is locked. Unlock it in a Joplin app to change it.', 409);
			}
			$mine = $this->applyChanges($remote, $changes);
			$remoteChanged = $baseUpdatedTime !== null && (int)$remote['updated_time'] !== $baseUpdatedTime;
			if ($remoteChanged && $this->changesText($changes)
				&& ($mine['title'] !== $remote['title'] || $mine['body'] !== $remote['body'])) {
				if ($merge && (int)($remote['deleted_time'] ?? 0) === 0) {
					$this->storeLocal($userId, $remote);
					return ['id' => $noteId, 'conflictId' => '', 'changedElsewhere' => true];
				}
				$conflictId = $this->uploadConflictCopy($userId, $c, $mine);
				$this->storeLocal($userId, $remote);
				return ['id' => $noteId, 'conflictId' => $conflictId];
			}

			$now = max($this->now(), (int)$remote['updated_time'] + 1);
			$mine['updated_time'] = $now;
			if (array_diff_key($changes, ['parentId' => true, 'deleted' => true]) !== []) {
				// Moving a note, also to the trash and back, keeps the date the user sees, like in Joplin.
				$mine['user_updated_time'] = $now;
			}
			$this->upload($userId, $c, $mine);
			return ['id' => $noteId, 'conflictId' => ''];
		});
	}

	/**
	 * Runs one change for each of several notes, all under one sync lock. A note that cannot be
	 * changed does not stop the others; a sync target that fails does.
	 *
	 * @param list<string> $noteIds
	 * @param callable(string): mixed $change gets the note id, e.g. fn ($id) => $this->restoreNote($userId, $id)
	 * @return array{done: list<string>, failed: list<array{id: string, error: string}>}
	 */
	public function forEachNote(string $userId, array $noteIds, callable $change): array {
		// Finish even if the browser gives up waiting.
		ignore_user_abort(true);
		return $this->withLock($userId, function () use ($noteIds, $change) {
			$done = [];
			$failed = [];
			foreach (array_values(array_unique($noteIds)) as $id) {
				try {
					$change($id);
					$done[] = $id;
				} catch (WriteException $e) {
					$failed[] = ['id' => $id, 'error' => $e->getMessage()];
				} catch (JoplinServerException $e) {
					$failed[] = ['id' => $id, 'error' => $e->getMessage()];
					break;
				}
			}
			return ['done' => $done, 'failed' => $failed];
		});
	}

	/** Marks a to-do as completed or open; other notes stay as they are. */
	public function completeTodo(string $userId, string $noteId, bool $completed): void {
		$note = $this->items->find($userId, $noteId);
		if ($note !== null && (int)$note['is_todo'] !== 0) {
			$this->updateNote($userId, $noteId, ['todoCompleted' => $completed], null);
		}
	}

	/**
	 * Saves the current version of a note to its history (a Joplin revision), so it can be
	 * restored later; used before the note is overwritten. The browser makes the title and
	 * body diffs against the newest revision ($parentId, '' if there is none) with the same
	 * diff library as Joplin; the metadata diff is made here.
	 *
	 * @param int $baseUpdatedTime updated_time of the note version the diffs lead to
	 * @return array{id: string} id of the new revision, '' if there was nothing to save
	 */
	public function saveRevision(string $userId, string $noteId, string $parentId, string $titleDiff,
		string $bodyDiff, int $baseUpdatedTime): array {
		$this->requireId($noteId);
		if ($parentId !== '') {
			$this->requireId($parentId);
		}
		try {
			$titleDiff = RevisionMetadata::textPatch($titleDiff === '' ? '[]' : $titleDiff);
			$bodyDiff = RevisionMetadata::textPatch($bodyDiff === '' ? '[]' : $bodyDiff);
		} catch (\InvalidArgumentException|\JsonException) {
			throw new WriteException('Invalid revision.');
		}

		return $this->withLock($userId, function (SyncTarget $c) use ($userId, $noteId, $parentId, $titleDiff, $bodyDiff, $baseUpdatedTime) {
			$raw = $this->clients->withRetry($userId, $c, fn (SyncTarget $cl) => $cl->getItemContent($noteId . '.md'));
			if ($raw === null) {
				throw new WriteException('This note was deleted in another Joplin app.', 404);
			}
			$note = $this->readRemote($userId, $raw);
			if ((int)$note['type_'] !== ItemParser::TYPE_NOTE || $note['id'] !== $noteId) {
				throw new WriteException('This note cannot be changed (encrypted or unexpected type).', 409);
			}
			if ((int)($note['is_locked'] ?? 0) !== 0) {
				throw new WriteException('This note is locked. Unlock it in a Joplin app to change it.', 409);
			}
			if ((int)$note['updated_time'] !== $baseUpdatedTime) {
				throw new WriteException('The note was changed in another Joplin app. Please try again.', 409);
			}
			$revisions = $this->items->revisions($userId, $noteId);
			$latest = $revisions === [] ? '' : $revisions[count($revisions) - 1]['id'];
			if ($parentId !== $latest) {
				throw new WriteException('The note history was changed in another Joplin app. Please try again.', 409);
			}
			try {
				$parentMd = $parentId === '' ? [] : RevisionMetadata::merged($revisions, $parentId);
				$mdDiff = RevisionMetadata::diff($parentMd, RevisionMetadata::ofNote($note));
			} catch (\InvalidArgumentException|\JsonException) {
				throw new WriteException('The note history cannot be read (it may be encrypted).', 409);
			}
			if ($titleDiff === '[]' && $bodyDiff === '[]' && RevisionMetadata::isEmpty($mdDiff)) {
				return ['id' => ''];
			}

			$now = $this->now();
			$revision = $this->serializer->newItem(ItemParser::TYPE_REVISION, [
				'id' => $this->newId(),
				'parent_id' => $parentId,
				'item_type' => ItemParser::TYPE_NOTE,
				'item_id' => $noteId,
				// Like RevisionService for an old note: a recent time, so Joplin's cleanup
				// of revisions older than the history limit does not remove it right away.
				'item_updated_time' => max((int)$note['updated_time'], $now - 1),
				'title_diff' => $titleDiff,
				'body_diff' => $bodyDiff,
				'metadata_diff' => $mdDiff,
				'encryption_applied' => 0,
				'updated_time' => $now,
				'created_time' => $now,
				'is_locked' => 0,
			]);
			$this->upload($userId, $c, $revision);
			return ['id' => $revision['id']];
		});
	}

	/** Creates a notebook (optionally inside another one). $icon: as Joplin stores it (JSON), e.g. of an imported one. */
	public function createFolder(string $userId, string $title, string $parentId = '', string $icon = ''): array {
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
			'icon' => is_array(json_decode($icon, true)) ? $icon : '',
			'created_time' => $now,
			'updated_time' => $now,
			'user_created_time' => $now,
			'user_updated_time' => $now,
		]);
		$this->withLock($userId, fn (SyncTarget $c) => $this->upload($userId, $c, $item));
		return ['id' => $item['id']];
	}

	/** Renames a notebook. Folders have no conflict copies in Joplin: the newest change wins. */
	public function renameFolder(string $userId, string $folderId, string $title): void {
		$title = $this->cleanTitle($title);
		if ($title === '') {
			throw new WriteException('A notebook needs a name.');
		}
		$this->changeFolder($userId, $folderId, function (array $folder, int $now) use ($title) {
			$folder['title'] = $title;
			$folder['user_updated_time'] = $now;
			return $folder;
		});
	}

	/** Moves a notebook with everything in it into another one, or to the top level ($parentId ''), like Folder.moveToFolder(). */
	public function moveFolder(string $userId, string $folderId, string $parentId): void {
		if ($parentId !== '') {
			$this->requireFolder($userId, $parentId);
		}
		// Folder.canNestUnder(): not into itself or a notebook below it, that would cut both off the tree.
		$seen = [];
		for ($id = $parentId; $id !== '' && !isset($seen[$id]); $id = (string)($this->items->find($userId, $id)['parent_id'] ?? '')) {
			if ($id === $folderId) {
				throw new WriteException('A notebook cannot be moved into itself.');
			}
			$seen[$id] = true;
		}
		$this->changeFolder($userId, $folderId, function (array $folder) use ($userId, $folderId, $parentId) {
			if ((string)$folder['parent_id'] === $parentId) {
				return null; // it is there already; a shared notebook at the top must stay shared
			}
			$shared = (string)($folder['share_id'] ?? '') !== '';
			if ($shared && (string)$folder['parent_id'] === '' && $parentId !== '') {
				throw new WriteException('A shared notebook cannot be moved into another one.', 409);
			}
			if ($shared && $parentId === '') {
				// At the top level it would be taken for a share of its own. The Joplin apps do the same;
				// they update the items in it at their next sync.
				$folder['share_id'] = '';
				unset($this->shareKeys[$userId][$folderId]);
			}
			$folder['parent_id'] = $parentId;
			return $folder;
		});
	}

	/** @param callable(array, int): ?array $change gets the current remote notebook and the time of the change; null: leave it */
	private function changeFolder(string $userId, string $folderId, callable $change): void {
		$this->requireId($folderId);
		$this->withLock($userId, function (SyncTarget $c) use ($userId, $folderId, $change) {
			$raw = $this->clients->withRetry($userId, $c, fn (SyncTarget $cl) => $cl->getItemContent($folderId . '.md'));
			if ($raw === null) {
				throw new WriteException('This notebook was deleted in another Joplin app.', 404);
			}
			$folder = $this->readRemote($userId, $raw);
			if ((int)$folder['type_'] !== ItemParser::TYPE_FOLDER) {
				throw new WriteException('This notebook cannot be changed.', 409);
			}
			$now = max($this->now(), (int)$folder['updated_time'] + 1);
			$changed = $change($folder, $now);
			if ($changed === null) {
				$this->storeLocal($userId, $folder);
				return;
			}
			$changed['updated_time'] = $now;
			$this->upload($userId, $c, $changed);
		});
	}

	/** Adds a tag to a note; creates the tag if no tag with this title exists (Tag.addNoteTagByTitle). */
	public function addTag(string $userId, string $noteId, string $title): void {
		$this->requireId($noteId);
		$title = $this->cleanTitle($title);
		if ($title === '') {
			throw new WriteException('A tag needs a name.');
		}
		$note = $this->items->find($userId, $noteId);
		if ($note === null || (int)$note['item_type'] !== ItemParser::TYPE_NOTE) {
			throw new WriteException('Note not found.', 404);
		}
		$this->withLock($userId, function (SyncTarget $c) use ($userId, $noteId, $title) {
			$now = $this->now();
			$tag = $this->items->findTagByTitle($userId, $title);
			if ($tag === null) {
				$item = $this->serializer->newItem(ItemParser::TYPE_TAG, [
					'id' => $this->newId(), 'title' => $title,
					'created_time' => $now, 'updated_time' => $now, 'user_created_time' => $now, 'user_updated_time' => $now,
				]);
				$this->upload($userId, $c, $item);
				$tag = ['id' => $item['id']];
			}
			if ($this->items->noteTagIds($userId, $noteId, $tag['id']) !== []) {
				return;
			}
			$this->upload($userId, $c, $this->serializer->newItem(ItemParser::TYPE_NOTE_TAG, [
				'id' => $this->newId(), 'note_id' => $noteId, 'tag_id' => $tag['id'],
				'created_time' => $now, 'updated_time' => $now, 'user_created_time' => $now, 'user_updated_time' => $now,
			]));
		});
	}

	/** Removes a tag from a note (Tag.removeNote); the tag itself stays. */
	public function removeTag(string $userId, string $noteId, string $tagId): void {
		$this->requireId($noteId);
		$this->requireId($tagId);
		$ids = $this->items->noteTagIds($userId, $noteId, $tagId);
		if ($ids === []) {
			return;
		}
		$this->withLock($userId, function (SyncTarget $c) use ($userId, $ids) {
			foreach ($ids as $id) {
				$this->deleteRemote($userId, $c, $id);
			}
		});
	}

	/** Renames a tag. Two tags with the same name are refused, like in the Joplin apps. */
	public function renameTag(string $userId, string $tagId, string $title): void {
		$this->requireId($tagId);
		$title = $this->cleanTitle($title);
		if ($title === '') {
			throw new WriteException('A tag needs a name.');
		}
		$existing = $this->items->findTagByTitle($userId, $title);
		if ($existing !== null && $existing['id'] !== $tagId) {
			throw new WriteException('A tag with this name exists already.', 409);
		}
		$this->withLock($userId, function (SyncTarget $c) use ($userId, $tagId, $title) {
			$raw = $this->clients->withRetry($userId, $c, fn (SyncTarget $cl) => $cl->getItemContent($tagId . '.md'));
			if ($raw === null) {
				$this->items->delete($userId, $tagId);
				throw new WriteException('This tag was deleted in another Joplin app.', 404);
			}
			$tag = $this->readRemote($userId, $raw);
			if ((int)$tag['type_'] !== ItemParser::TYPE_TAG) {
				throw new WriteException('This tag cannot be changed.', 409);
			}
			$now = max($this->now(), (int)$tag['updated_time'] + 1);
			$tag['title'] = $title;
			$tag['updated_time'] = $now;
			$tag['user_updated_time'] = $now;
			$this->upload($userId, $c, $tag);
		});
	}

	/** Removes a tag from all notes and deletes it (Tag.untagAll); the notes stay. */
	public function deleteTag(string $userId, string $tagId): void {
		$this->requireId($tagId);
		$tag = $this->items->find($userId, $tagId);
		if ($tag === null || (int)$tag['item_type'] !== ItemParser::TYPE_TAG) {
			throw new WriteException('Tag not found.', 404);
		}
		ignore_user_abort(true);
		$this->withLock($userId, function (SyncTarget $c) use ($userId, $tagId) {
			foreach ($this->items->tagLinkIds($userId, $tagId) as $id) {
				$this->keepLock($userId, $c);
				$this->deleteRemote($userId, $c, $id);
			}
			$this->deleteRemote($userId, $c, $tagId);
		});
	}

	/**
	 * Uploads an attachment (blob first, then its metadata, like the Synchronizer).
	 * @return array{id: string, title: string, mime: string, size: int, fileExtension: string}
	 */
	/**
	 * @param string $title resource title; the file name when empty. draw.io diagrams use
	 *                      `drawio-{"sketch":false}` like the Joplin draw.io plugin.
	 */
	public function uploadResource(string $userId, string $fileName, string $mime, string $content, string $title = ''): array {
		$fileName = trim(preg_replace('/[\x00-\x1f\/\\\\]+/', '_', $fileName) ?? '');
		if ($fileName === '') {
			$fileName = 'attachment';
		}
		$ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
		if (!preg_match('/^[a-z0-9]{1,10}$/', $ext)) {
			$ext = '';
		}
		if (!preg_match('#^[a-z0-9][a-z0-9.+-]*/[a-z0-9][a-z0-9.+-]*$#i', $mime)) {
			$mime = 'application/octet-stream';
		}
		$title = $this->cleanTitle($title);
		if ($title === '') {
			$title = $fileName;
		}
		$now = $this->now();
		$item = $this->serializer->newItem(ItemParser::TYPE_RESOURCE, [
			'id' => $this->newId(), 'title' => $title, 'mime' => strtolower($mime), 'file_extension' => $ext,
			'size' => strlen($content), 'blob_updated_time' => $now, 'ocr_status' => 0, 'ocr_driver_id' => 1,
			'created_time' => $now, 'updated_time' => $now, 'user_created_time' => $now, 'user_updated_time' => $now,
		]);
		$this->withLock($userId, function (SyncTarget $c) use ($userId, $item, $content) {
			if ($this->encrypted[$userId] ?? false) {
				// Like Resource.fullPathForSyncUpload(): the blob is encrypted too.
				$content = $this->encryptOrFail(fn () => $this->e2ee->encryptFile($userId, $content));
				$item['encryption_blob_encrypted'] = 1;
			}
			$this->clients->withRetry($userId, $c, fn (SyncTarget $cl) => $cl->putItemContent('.resource/' . $item['id'], $content));
			$this->upload($userId, $c, $item);
		});
		return [
			'id' => $item['id'], 'title' => $title, 'mime' => $item['mime'], 'size' => strlen($content),
			'fileExtension' => $ext, 'updatedTime' => $now,
		];
	}

	/** Moves a notebook with all its notes and notebooks to the trash (Folder.batchDelete toTrash). */
	public function trashFolder(string $userId, string $folderId): void {
		$this->requireFolder($userId, $folderId);
		// Finish even if the browser gives up waiting: half a notebook in the trash is worse.
		ignore_user_abort(true);
		$this->withLock($userId, function (SyncTarget $c) use ($userId, $folderId) {
			$this->requireNothingSharedInClear($userId, $folderId);
			$now = $this->now();
			$walk = function (string $id) use (&$walk, $userId, $c, $now) {
				foreach ($this->items->children($userId, $id) as $child) {
					if ($child['type'] === ItemParser::TYPE_FOLDER) {
						$walk($child['id']);
					}
					if ($child['deletedTime'] === 0) {
						$this->keepLock($userId, $c);
						$this->setDeleted($userId, $c, $child['id'], $now);
					}
				}
			};
			$walk($folderId);
			$this->setDeleted($userId, $c, $folderId, $now);
		});
	}

	/** Restores a notebook and everything in it that is in the trash, plus the notebooks above it. */
	public function restoreFolder(string $userId, string $folderId): void {
		$this->requireId($folderId);
		ignore_user_abort(true);
		$this->withLock($userId, function (SyncTarget $c) use ($userId, $folderId) {
			$this->requireNothingSharedInClear($userId, $folderId);
			$this->restoreParents($userId, $c, $folderId, true);
			$walk = function (string $id) use (&$walk, $userId, $c) {
				foreach ($this->items->children($userId, $id) as $child) {
					if ($child['deletedTime'] > 0) {
						$this->keepLock($userId, $c);
						$this->setDeleted($userId, $c, $child['id'], 0);
					}
					if ($child['type'] === ItemParser::TYPE_FOLDER) {
						$walk($child['id']);
					}
				}
			};
			$walk($folderId);
		});
	}

	/**
	 * Items others read in clear are not changed while the target is encrypted, see readRemote(). For a
	 * notebook this is checked before the first change: it must not end up halfway in the trash.
	 */
	private function requireNothingSharedInClear(string $userId, string $folderId): void {
		if (!($this->encrypted[$userId] ?? false)) {
			return;
		}
		$seen = [];
		$walk = function (string $id) use (&$walk, &$seen, $userId): bool {
			$seen[$id] = true;
			foreach ($this->items->children($userId, $id) as $child) {
				if ($child['sharedInClear'] || (!isset($seen[$child['id']]) && $child['type'] === ItemParser::TYPE_FOLDER && $walk($child['id']))) {
					return true;
				}
			}
			return false;
		};
		$row = $this->items->find($userId, $folderId);
		if (($row !== null && $this->items->isSharedInClear($row)) || $walk($folderId)) {
			throw new WriteException('Something in this notebook is published or shared without encryption. Change it in a Joplin app, so that others can still read it.', 409);
		}
	}

	/** Restores a note from the trash, and the notebooks it is in if they are in the trash too. */
	public function restoreNote(string $userId, string $noteId): array {
		$this->requireId($noteId);
		$note = $this->items->find($userId, $noteId);
		if ($note === null || (int)$note['item_type'] !== ItemParser::TYPE_NOTE) {
			throw new WriteException('Note not found.', 404);
		}
		$this->withLock($userId, function (SyncTarget $c) use ($userId, $noteId, $note) {
			$this->restoreParents($userId, $c, (string)$note['parent_id'], true);
			$this->setDeleted($userId, $c, $noteId, 0);
		});
		return ['id' => $noteId, 'conflictId' => ''];
	}

	/** Deletes a note from the trash for good, with its tag links (attachments stay, like in Joplin). */
	public function deleteNotePermanently(string $userId, string $noteId): void {
		$this->requireId($noteId);
		$note = $this->items->find($userId, $noteId);
		if ($note === null || (int)$note['item_type'] !== ItemParser::TYPE_NOTE) {
			throw new WriteException('Note not found.', 404);
		}
		if ((int)$note['deleted_time'] === 0) {
			throw new WriteException('Only notes in the trash can be deleted permanently.');
		}
		$this->withLock($userId, function (SyncTarget $c) use ($userId, $noteId) {
			if (!$this->deleteTrashed($userId, $c, $noteId)) {
				throw new WriteException('This note was restored in another Joplin app, so it was not deleted.', 409);
			}
		});
	}

	/**
	 * Deletes everything in the trash for good (emptyTrash() in Joplin), or only the notebook $folderId
	 * with what is in it. Stops after $seconds, so that a full trash does not run into a time limit:
	 * the caller goes on while "remaining" is not 0.
	 *
	 * @return array{deleted: int, remaining: int}
	 */
	public function emptyTrash(string $userId, int $seconds, string $folderId = ''): array {
		$ids = $this->items->trashedIds($userId);
		if ($folderId !== '') {
			$this->requireId($folderId);
			$ids = $this->trashedBelow($userId, $folderId, $ids);
		}
		if ($ids === []) {
			return ['deleted' => 0, 'remaining' => 0];
		}
		ignore_user_abort(true);
		return $this->withLock($userId, function (SyncTarget $c) use ($userId, $ids, $seconds) {
			$end = microtime(true) + $seconds;
			$deleted = 0;
			foreach ($ids as $i => $id) {
				if ($i > 0 && microtime(true) > $end) {
					return ['deleted' => $deleted, 'remaining' => count($ids) - $i];
				}
				$this->keepLock($userId, $c);
				if ($this->deleteTrashed($userId, $c, $id)) {
					$deleted++;
				}
			}
			return ['deleted' => $deleted, 'remaining' => 0];
		});
	}

	/**
	 * @param list<string> $trashed ids of everything in the trash
	 * @return list<string> those in the notebook $folderId, the innermost first, then the notebook itself
	 */
	private function trashedBelow(string $userId, string $folderId, array $trashed): array {
		$trashed = array_fill_keys($trashed, true);
		$out = [];
		$walk = function (string $id) use (&$walk, &$out, $userId, &$trashed) {
			if (!isset($trashed[$id])) {
				return;
			}
			unset($trashed[$id]);
			foreach ($this->items->children($userId, $id) as $child) {
				$walk($child['id']);
			}
			$out[] = $id;
		};
		$walk($folderId);
		return $out;
	}

	/**
	 * Deletes a note (with its tag links) or notebook that is in the trash from the sync target.
	 * @return bool false if it is not in the trash any more, or is a notebook with something in it that is not
	 */
	private function deleteTrashed(string $userId, SyncTarget $c, string $id): bool {
		// The cached copy can be older than a restore in another Joplin app: ask the sync target.
		$raw = $this->clients->withRetry($userId, $c, fn (SyncTarget $cl) => $cl->getItemContent($id . '.md'));
		if ($raw !== null) {
			// deleted_time stays readable with end-to-end encryption.
			if ((int)($this->parser->parse($raw)['deleted_time'] ?? 0) === 0) {
				try {
					$this->storeLocal($userId, $this->readRemote($userId, $raw));
				} catch (WriteException) {
					// E.g. published while encryption is used: the next sync stores it. The others are deleted.
				}
				return false;
			}
		}
		foreach ($this->items->children($userId, $id) as $child) {
			if ($child['deletedTime'] === 0) {
				return false;
			}
		}
		foreach ($this->items->noteTagIds($userId, $id) as $linkId) {
			$this->deleteRemote($userId, $c, $linkId);
		}
		$this->deleteRemote($userId, $c, $id);
		return true;
	}

	/** Sets deleted_time of a note or notebook, based on the current remote version. */
	private function setDeleted(string $userId, SyncTarget $c, string $id, int $deletedTime): void {
		$raw = $this->clients->withRetry($userId, $c, fn (SyncTarget $cl) => $cl->getItemContent($id . '.md'));
		if ($raw === null) {
			$this->items->delete($userId, $id);
			return;
		}
		$item = $this->readRemote($userId, $raw);
		if (!in_array((int)$item['type_'], [ItemParser::TYPE_NOTE, ItemParser::TYPE_FOLDER], true)) {
			throw new WriteException('An item cannot be changed (encrypted or unexpected type).', 409);
		}
		if ((int)($item['deleted_time'] ?? 0) === $deletedTime || ($deletedTime > 0 && (int)($item['deleted_time'] ?? 0) > 0)) {
			$this->storeLocal($userId, $item);
			return;
		}
		$now = max($this->now(), (int)$item['updated_time'] + 1);
		$item['deleted_time'] = $deletedTime;
		$item['updated_time'] = $now;
		$this->upload($userId, $c, $item);
	}

	/** Restores the notebook $folderId (if $includeSelf) and all notebooks above it that are in the trash. */
	private function restoreParents(string $userId, SyncTarget $c, string $folderId, bool $includeSelf): void {
		$seen = [];
		$id = $folderId;
		$first = true;
		while ($id !== '' && !isset($seen[$id])) {
			$seen[$id] = true;
			$row = $this->items->find($userId, $id);
			if ($row === null || (int)$row['item_type'] !== ItemParser::TYPE_FOLDER) {
				break;
			}
			if ((int)$row['deleted_time'] > 0 && ($includeSelf || !$first)) {
				$this->setDeleted($userId, $c, $id, 0);
			}
			$first = false;
			$id = (string)$row['parent_id'];
		}
	}

	private function deleteRemote(string $userId, SyncTarget $c, string $id): void {
		$this->clients->withRetry($userId, $c, fn (SyncTarget $cl) => $cl->deleteItem($id . '.md'));
		$this->items->delete($userId, $id);
	}

	/**
	 * Runs $fn while holding a Joplin sync lock. Writes take a few requests, far below the
	 * lock lifetime of 3 minutes, so the lock is not refreshed.
	 * @template T
	 * @param callable(SyncTarget): T $fn
	 * @return T
	 */
	private function withLock(string $userId, callable $fn): mixed {
		if (isset($this->held[$userId])) {
			// One of several changes, see forEachNote().
			$this->keepLock($userId, $this->held[$userId]);
			return $fn($this->held[$userId]);
		}
		$client = $this->clients->forUser($userId);
		$this->requireWritableTarget($userId, $client);
		$clientId = $this->clientId($userId);
		try {
			$this->clients->withRetry($userId, $client, fn (SyncTarget $c) => $c->acquireLock(self::LOCK_SYNC, self::LOCK_CLIENT_TYPE, $clientId));
		} catch (JoplinServerException $e) {
			if ($e->getHttpStatus() === 409) {
				throw new WriteException('Another Joplin app is upgrading or repairing the sync data right now. Please try again in a few minutes.', 409);
			}
			throw $e;
		}
		$this->lockedAt[$userId] = microtime(true);
		$this->held[$userId] = $client;
		try {
			return $fn($client);
		} finally {
			unset($this->lockedAt[$userId], $this->held[$userId]);
			try {
				$client->releaseLock(self::LOCK_SYNC, self::LOCK_CLIENT_TYPE, $clientId);
			} catch (\Throwable) {
				// The lock expires on its own after 3 minutes.
			}
		}
	}

	/**
	 * For changes of many items under one lock (a notebook with hundreds of notes): renews the
	 * lock (Joplin Server refreshes a lock its own client acquires again) and the PHP time limit.
	 */
	private function keepLock(string $userId, SyncTarget $client): void {
		if (function_exists('set_time_limit')) {
			@set_time_limit(120);
		}
		// Joplin Server drops a lock after 3 minutes; renew it well before.
		if (microtime(true) - ($this->lockedAt[$userId] ?? 0) < $this->settings->lockRefreshSeconds()) {
			return;
		}
		$this->clients->withRetry($userId, $client, fn (SyncTarget $c) => $c->acquireLock(self::LOCK_SYNC, self::LOCK_CLIENT_TYPE, $this->clientId($userId)));
		$this->lockedAt[$userId] = microtime(true);
	}

	private function requireWritableTarget(string $userId, SyncTarget $client): void {
		$info = $this->clients->withRetry($userId, $client, fn (SyncTarget $c) => $c->getInfo());
		if ($info === null) {
			throw new WriteException('The Joplin Server account has not been set up by a Joplin app yet.', 409);
		}
		$this->e2ee->rememberInfo($userId, $info);
		$this->encrypted[$userId] = !empty($info['e2ee']['value']);
		if ($this->encrypted[$userId]) {
			// Never upload plain text into an encrypted target.
			if (!$this->e2ee->isUnlocked($userId)) {
				throw new WriteException('Your notes are end-to-end encrypted. Unlock them with your master password first.', 423);
			}
			$active = (string)($info['activeMasterKeyId']['value'] ?? '');
			if ($active !== '' && $active !== $this->e2eeActiveKey($userId)) {
				throw new WriteException('The encryption key was changed in another Joplin app. Please lock and unlock your notes again.', 409);
			}
		}
		if ((int)($info['version'] ?? 0) !== 3) {
			throw new WriteException('Unsupported Joplin sync data version. JoplinNC supports version 3.', 409);
		}
		// Like checkIfCanSync() in Joplin: older apps must not write to data that needs a newer one.
		if (version_compare((string)($info['appMinVersion'] ?? '0.0.0'), self::JOPLIN_VERSION, '>')) {
			throw new WriteException('The sync data needs a newer version of Joplin than JoplinNC supports. Please update JoplinNC; until then your notes can only be read here.', 409);
		}
	}

	/** Uploads one item and stores it in the local database. */
	private function upload(string $userId, SyncTarget $client, array $item): void {
		$content = $this->serializer->serialize($item);
		// Never upload something Joplin could not read back.
		$check = $this->parser->parse($content);
		if ($check['id'] !== $item['id'] || ($check['body'] ?? null) !== ($item['body'] ?? null)
			|| ($check['title'] ?? '') !== ($item['title'] ?? '')) {
			throw new WriteException('Internal error: the note could not be encoded for Joplin.', 500);
		}
		if ($this->encrypted[$userId] ?? false) {
			// BaseItem.serializeForSync(): only ids and times stay readable.
			$masterKeyId = $this->shareKeys[$userId][(string)$item['id']] ?? '';
			$cipher = $this->encryptOrFail(fn () => $this->e2ee->encryptString($userId, $content, $masterKeyId));
			$outer = $this->serializer->encryptedItem($item, $cipher);
			$back = $this->e2ee->decryptItem($userId, $this->parser->parse($this->serializer->serialize($outer)));
			if (($back['body'] ?? null) !== ($item['body'] ?? null) || ($back['title'] ?? '') !== ($item['title'] ?? '')) {
				throw new WriteException('Internal error: the note could not be encrypted for Joplin.', 500);
			}
			$this->clients->withRetry($userId, $client, fn (SyncTarget $c) => $c->putItemContent($item['id'] . '.md', $this->serializer->serialize($outer)));
			$this->storeLocal($userId, $item);
			return;
		}
		$this->clients->withRetry($userId, $client, fn (SyncTarget $c) => $c->putItemContent($item['id'] . '.md', $content));
		$this->storeLocal($userId, $item);
	}

	/**
	 * Stores an item read from or written to the sync target. With end-to-end encryption it is the
	 * decrypted item: it must be sealed, never kept as plain text in the database.
	 */
	private function storeLocal(string $userId, array $item): void {
		$this->items->upsert($userId, $item, ($this->encrypted[$userId] ?? false) ? ItemRepository::SEALED : ItemRepository::PLAIN);
	}

	/** Parses an item read from the sync target, decrypting it when it is encrypted. */
	private function readRemote(string $userId, string $raw): array {
		$outer = $this->parser->parse($raw);
		if (empty($outer['encryption_applied'])) {
			if (($this->encrypted[$userId] ?? false) && ItemRepository::isShared($outer)) {
				// Published, or in a notebook shared without encryption (Joplin's itemCanBeEncrypted()): encrypted
				// with the user's key, nobody else could read it any more. Uploading it in clear is not decided
				// here either: the Joplin apps ask the user before they do that.
				throw new WriteException('This item is published or shared without encryption. Change it in a Joplin app, so that others can still read it.', 409);
			}
			return $outer;
		}
		try {
			$item = $this->e2ee->decryptItem($userId, $outer);
			if ((string)($item['share_id'] ?? '') !== '') {
				// An encrypted share has its own master key: the user's own would lock the others out.
				$this->shareKeys[$userId][(string)$item['id']] = $this->e2ee->masterKeyIdOf($outer);
			}
			return $item;
		} catch (JoplinCryptoException $e) {
			throw new WriteException('This item cannot be decrypted: ' . $e->getMessage(), 409);
		}
	}

	private function encryptOrFail(callable $fn): string {
		try {
			return $fn();
		} catch (JoplinCryptoException $e) {
			throw new WriteException('Encryption failed: ' . $e->getMessage(), 423);
		}
	}

	private function e2eeActiveKey(string $userId): string {
		return $this->e2ee->activeKeyId($userId);
	}

	/** Like Note.createConflictNote(): a copy with a new id, marked as conflict of the original. */
	private function uploadConflictCopy(string $userId, SyncTarget $client, array $note): string {
		$copy = $note;
		$copy['id'] = $this->newId();
		$copy['is_conflict'] = 1;
		$copy['conflict_original_id'] = $note['id'];
		$copy['is_shared'] = 0;
		$copy['share_id'] = '';
		$copy['deleted_time'] = 0; // the note may be in the trash meanwhile; the copy must not be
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
			if (!empty($note['is_conflict'])) {
				// Like Note.moveToFolder(): moved to a notebook, a conflict copy becomes a note of its own.
				$note['is_conflict'] = 0;
				$note['conflict_original_id'] = '';
			}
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

	/** A note of which only the id is known (its cached copy is gone). */
	private function emptyNote(string $noteId): array {
		$now = $this->now();
		return $this->serializer->newItem(ItemParser::TYPE_NOTE, [
			'id' => $noteId, 'title' => '', 'body' => '', 'parent_id' => '',
			'created_time' => $now, 'updated_time' => $now, 'user_created_time' => $now, 'user_updated_time' => $now,
		]);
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
