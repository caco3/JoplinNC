<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Db;

use OCA\JoplinNC\Service\E2eeSession;
use OCA\JoplinNC\Service\ItemParser;
use OCP\DB\Exception as DbException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Access to the joplinnc_items table. Every query is scoped to one user.
 */
class ItemRepository {
	private const TABLE = 'joplinnc_items';

	/** Columns filled from Joplin properties of the same name. */
	private const DIRECT = [
		'parent_id', 'created_time', 'updated_time', 'user_updated_time', 'deleted_time',
		'is_todo', 'todo_completed', 'todo_due', 'is_conflict', 'markup_language',
		'mime', 'file_extension', 'size', 'note_id', 'tag_id',
	];

	/**
	 * Private-use character that starts an escaped 4-byte character
	 * (emoji etc.) on MySQL databases without utf8mb4: U+E000 + hex + ";".
	 */
	private const ESC = "\u{E000}";

	private bool $escape4Byte;

	/** Values of the e2ee column, see Version000800Date20261217200000. */
	public const PLAIN = 0;
	public const PENDING = 1;
	public const SEALED = 2;

	/** @var array<string, bool> user id => has sealed items (cached per request) */
	private array $hasSealed = [];

	public function __construct(
		private IDBConnection $db,
		private E2eeSession $e2ee,
	) {
		$this->escape4Byte = !$db->supports4ByteText();
	}

	/** Makes text storable in a database without 4-byte UTF-8 support (reversible). */
	public function enc(string $text): string {
		if (!$this->escape4Byte) {
			return $text;
		}
		$text = str_replace(self::ESC, self::ESC . 'E000;', $text);
		return preg_replace_callback('/[\x{10000}-\x{10FFFF}]/u', fn ($m) => self::ESC . strtoupper(dechex(mb_ord($m[0], 'UTF-8'))) . ';', $text) ?? $text;
	}

	/**
	 * Reverses enc(). A sealed value (decrypted end-to-end encrypted content) is opened only
	 * while unlocked and only with the item and column it was sealed for, see field().
	 */
	public function dec(?string $text, string $context = ''): string {
		$text = (string)$text;
		if (E2eeSession::isSealed($text)) {
			return $this->dec($context === '' ? '' : ($this->e2ee->open($text, $context) ?? ''));
		}
		if (!$this->escape4Byte || !str_contains($text, self::ESC)) {
			return $text;
		}
		return preg_replace_callback('/\x{E000}([0-9A-F]{1,6});/u', fn ($m) => mb_chr((int)hexdec($m[1]), 'UTF-8'), $text) ?? $text;
	}

	/** A text column of a row (needs the row's item_id), decoded or opened. */
	public function field(array $row, string $column): string {
		return $this->dec($row[$column] ?? null, E2eeSession::context((string)($row['item_id'] ?? ''), $column));
	}

	/** Properties of a row (JSON in the meta column). */
	public function meta(array $row): array {
		$meta = json_decode($this->field($row, 'meta'), true);
		return is_array($meta) ? $meta : [];
	}

	/**
	 * Inserts or replaces one parsed Joplin item.
	 * $e2ee: PLAIN; PENDING for an encrypted item as received (kept until it can be decrypted);
	 * SEALED for a decrypted item of an encrypted sync target: its content is stored sealed
	 * with the session's data key (requires an unlocked session).
	 */
	public function upsert(string $userId, array $item, int $e2ee = self::PLAIN): void {
		$row = [
			'user_id' => $userId,
			'item_id' => $item['id'],
			'item_type' => (int)$item['type_'],
			'title' => $this->enc((string)($item['title'] ?? '')),
			'body' => isset($item['body']) ? $this->enc((string)$item['body']) : null,
			'sort_order' => (int)($item['order'] ?? 0),
		];
		foreach (self::DIRECT as $col) {
			if (!array_key_exists($col, $item)) {
				continue;
			}
			$row[$col] = in_array($col, ['parent_id', 'mime', 'file_extension', 'note_id', 'tag_id'], true)
				? (string)$item[$col]
				: (int)$item[$col];
		}
		if ((int)$item['type_'] === ItemParser::TYPE_REVISION) {
			// The note a revision belongs to, so its history can be looked up.
			$row['note_id'] = (string)($item['item_id'] ?? '');
		}
		$meta = $item;
		unset($meta['title'], $meta['body']);
		// Default JSON escaping keeps this ASCII-only, so it is safe without utf8mb4.
		$row['meta'] = json_encode($meta, JSON_UNESCAPED_SLASHES);
		$row['e2ee'] = $e2ee;
		$isNote = (int)$item['type_'] === ItemParser::TYPE_NOTE;
		// The text of a locked note is cipher text: nothing to show in the list.
		$excerpt = $isNote ? ((int)($item['is_locked'] ?? 0) !== 0 ? '' : self::excerpt((string)($item['body'] ?? ''))) : null;
		$links = $isNote ? self::links((string)($item['body'] ?? '')) : null;
		if ($isNote) {
			$row['excerpt'] = $this->enc($excerpt);
			$row['links'] = $links;
		}
		if ($e2ee === self::SEALED) {
			// Sealed values are base64, so they are safe without utf8mb4 too.
			$seal = fn (string $value, string $column) => $this->e2ee->seal($value, E2eeSession::context((string)$item['id'], $column));
			$row['title'] = $seal((string)($item['title'] ?? ''), 'title');
			if (isset($item['body'])) {
				$row['body'] = $seal((string)$item['body'], 'body');
			}
			if ($isNote) {
				$row['excerpt'] = $seal($excerpt, 'excerpt');
				$row['links'] = $seal($links, 'links');
			}
			$row['meta'] = $seal($row['meta'], 'meta');
			if (isset($row['mime'])) {
				$row['mime'] = $seal($row['mime'], 'mime');
			}
			$row['file_extension'] = ''; // in meta; too short a column for a sealed value
			$this->hasSealed[$userId] = true;
		}

		// The background sync and a user's change can store the same item at the same moment:
		// the second insert then hits the unique index; once more is enough.
		for ($attempt = 1; ; $attempt++) {
			try {
				$this->replace($userId, $item['id'], $row);
				return;
			} catch (DbException $e) {
				if ($attempt > 1 || $e->getReason() !== DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
					throw $e;
				}
			}
		}
	}

	/** Deletes and inserts in one transaction. */
	private function replace(string $userId, string $itemId, array $row): void {
		$this->db->beginTransaction();
		try {
			$this->delete($userId, $itemId);
			$qb = $this->db->getQueryBuilder();
			$qb->insert(self::TABLE);
			foreach ($row as $col => $value) {
				$qb->setValue($col, $qb->createNamedParameter($value, is_int($value) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR));
			}
			$qb->executeStatement();
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
	}

	/** Published on the web, or in a shared notebook (Joplin Server). */
	public static function isShared(array $item): bool {
		return (int)($item['is_shared'] ?? 0) !== 0 || (string)($item['share_id'] ?? '') !== '';
	}

	/** Shared, and readable by the others without a key (a database row; encrypted items are stored sealed). */
	public function isSharedInClear(array $row): bool {
		return (int)$row['e2ee'] === self::PLAIN && self::isShared($this->meta($row));
	}

	/** Joplin's updated_time of an item, or null if it is not stored. */
	public function updatedTime(string $userId, string $itemId): ?int {
		$qb = $this->db->getQueryBuilder();
		$qb->select('updated_time')->from(self::TABLE)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('item_id', $qb->createNamedParameter($itemId)));
		$value = $qb->executeQuery()->fetchOne();
		return $value === false ? null : (int)$value;
	}

	/** @return array<string, int> every stored item of a user: id => Joplin's updated_time */
	public function updatedTimes(string $userId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('item_id', 'updated_time')->from(self::TABLE)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		$out = [];
		$r = $qb->executeQuery();
		while ($row = $r->fetch()) {
			$out[(string)$row['item_id']] = (int)$row['updated_time'];
		}
		$r->closeCursor();
		return $out;
	}

	public function delete(string $userId, string $itemId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete(self::TABLE)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('item_id', $qb->createNamedParameter($itemId)));
		$qb->executeStatement();
	}

	public function deleteAll(string $userId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete(self::TABLE)->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		$qb->executeStatement();
		unset($this->hasSealed[$userId]);
	}

	/** @return array<int, int> item_type => count (ignores trashed items) */
	public function countByType(string $userId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('item_type')
			->selectAlias($qb->func()->count('*'), 'n')
			->from(self::TABLE)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('deleted_time', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
			->groupBy('item_type');
		$out = [];
		$r = $qb->executeQuery();
		while ($row = $r->fetch()) {
			$out[(int)$row['item_type']] = (int)$row['n'];
		}
		$r->closeCursor();
		return $out;
	}

	/** Notebooks with their number of (non-trashed) notes. */
	public function folders(string $userId): array {
		$counts = $this->countGrouped($userId, ItemParser::TYPE_NOTE, 'parent_id');
		$folders = [];
		foreach ($this->select($userId, ItemParser::TYPE_FOLDER, ['item_id', 'parent_id', 'title', 'sort_order', 'meta']) as $row) {
			$meta = $this->meta($row);
			$folders[] = [
				'id' => $row['item_id'],
				'parentId' => (string)$row['parent_id'],
				'title' => $this->field($row, 'title'),
				'icon' => $this->folderIcon((string)($meta['icon'] ?? '')),
				'noteCount' => $counts[$row['item_id']] ?? 0,
			];
		}
		usort($folders, fn ($a, $b) => strnatcasecmp($a['title'], $b['title']));
		return $folders;
	}

	/** Tags that are used by at least one note, with note counts. */
	public function tags(string $userId): array {
		$counts = $this->tagNoteCounts($userId);
		$tags = [];
		foreach ($this->select($userId, ItemParser::TYPE_TAG, ['item_id', 'title']) as $row) {
			$n = $counts[$row['item_id']] ?? 0;
			if ($n > 0) {
				$tags[] = ['id' => $row['item_id'], 'title' => $this->field($row, 'title'), 'noteCount' => $n];
			}
		}
		usort($tags, fn ($a, $b) => strnatcasecmp($a['title'], $b['title']));
		return $tags;
	}

	/**
	 * Note list.
	 *
	 * @param array{folderIds?: list<string>, tagId?: string, query?: string, view?: string,
	 *              sort?: string, desc?: bool, showCompleted?: bool, todosOnTop?: bool} $filter
	 *   folderIds: restrict to these notebooks (empty = all); view: 'notes' (default),
	 *   'trash' or 'conflicts'; sort: 'updated' (default), 'created' or 'title'.
	 */
	public function notes(string $userId, array $filter, int $limit = 1000, ?bool &$truncated = null): array {
		$truncated = false;
		$folderIds = $filter['folderIds'] ?? [];
		$tagId = $filter['tagId'] ?? '';
		$view = $filter['view'] ?? 'notes';
		$sort = $filter['sort'] ?? 'updated';
		$desc = $filter['desc'] ?? ($sort !== 'title');
		$words = array_values(array_filter(preg_split('/\s+/', trim($filter['query'] ?? '')) ?: [], fn ($w) => $w !== ''));
		// Sealed (end-to-end encrypted) notes can only be searched after decrypting them.
		$searchInPhp = $words !== [] && $this->hasSealed($userId);
		$noteIds = null;
		if ($tagId !== '') {
			$noteIds = $this->noteIdsForTag($userId, $tagId);
			if ($noteIds === []) {
				return [];
			}
		}

		$query = function (array $columns) use ($userId, $folderIds, $noteIds, $view, $filter, $words, $searchInPhp): IQueryBuilder {
			$qb = $this->db->getQueryBuilder();
			$qb->select(...$columns)
				->from(self::TABLE)
				->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
				->andWhere($qb->expr()->eq('item_type', $qb->createNamedParameter(ItemParser::TYPE_NOTE, IQueryBuilder::PARAM_INT)))
				->andWhere($qb->expr()->neq('e2ee', $qb->createNamedParameter(self::PENDING, IQueryBuilder::PARAM_INT)));
			if ($view === 'trash') {
				$qb->andWhere($qb->expr()->gt('deleted_time', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)));
			} else {
				$qb->andWhere($qb->expr()->eq('deleted_time', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)));
				$qb->andWhere($qb->expr()->eq('is_conflict', $qb->createNamedParameter($view === 'conflicts' ? 1 : 0, IQueryBuilder::PARAM_INT)));
			}
			if ($folderIds !== []) {
				$qb->andWhere($qb->expr()->in('parent_id', $qb->createNamedParameter($folderIds, IQueryBuilder::PARAM_STR_ARRAY)));
			}
			if ($noteIds !== null) {
				$qb->andWhere($qb->expr()->in('item_id', $qb->createNamedParameter($noteIds, IQueryBuilder::PARAM_STR_ARRAY)));
			}
			if (!($filter['showCompleted'] ?? true)) {
				$qb->andWhere($qb->expr()->orX(
					$qb->expr()->eq('is_todo', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)),
					$qb->expr()->eq('todo_completed', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)),
				));
			}
			foreach ($searchInPhp ? [] : $words as $word) {
				$like = '%' . $this->db->escapeLikeParameter($this->enc($word)) . '%';
				$qb->andWhere($qb->expr()->orX(
					$qb->expr()->iLike('title', $qb->createNamedParameter($like)),
					$qb->expr()->iLike('body', $qb->createNamedParameter($like)),
				));
			}
			return $qb;
		};

		// The list shows excerpts; full bodies are only read to search sealed notes.
		$columns = ['item_id', 'parent_id', 'title', 'excerpt', 'created_time', 'updated_time', 'user_updated_time', 'deleted_time', 'is_todo', 'todo_completed', 'todo_due', 'is_conflict', 'meta'];
		if ($searchInPhp) {
			$columns[] = 'body';
		}
		$order = null;
		if ($sort === 'title' && !$searchInPhp) {
			// Titles are compared in PHP (natural order, after decoding; sealed titles are
			// ciphertext in SQL), so SQL cannot pick the first $limit: sort all titles first.
			$titles = [];
			$r = $query(['item_id', 'title'])->executeQuery();
			while ($row = $r->fetch()) {
				$titles[(string)$row['item_id']] = $this->field($row, 'title');
			}
			$r->closeCursor();
			uasort($titles, fn ($a, $b) => ($desc ? -1 : 1) * strnatcasecmp($a, $b));
			$truncated = count($titles) > $limit;
			$order = array_flip(array_slice(array_keys($titles), 0, $limit));
			if ($order === []) {
				return [];
			}
			$qb = $query($columns);
			$qb->andWhere($qb->expr()->in('item_id', $qb->createNamedParameter(array_keys($order), IQueryBuilder::PARAM_STR_ARRAY)));
		} else {
			$qb = $query($columns);
			$qb->orderBy($sort === 'created' ? 'created_time' : ($sort === 'title' ? 'title' : 'user_updated_time'), $desc ? 'DESC' : 'ASC');
			if (!$searchInPhp) {
				$qb->setMaxResults($limit + 1); // one more, to know whether there are more
			}
		}

		$notes = [];
		$missing = [];
		$r = $qb->executeQuery();
		while ($row = $r->fetch()) {
			$title = $this->field($row, 'title');
			if ($searchInPhp) {
				$body = $this->field($row, 'body');
				foreach ($words as $w) {
					if (mb_stripos($title, $w) === false && mb_stripos($body, $w) === false) {
						continue 2;
					}
				}
			}
			if (count($notes) >= $limit) {
				$truncated = true;
				break;
			}
			if ($row['excerpt'] === null) {
				$missing[] = (string)$row['item_id'];
			}
			$meta = $this->meta($row);
			$notes[] = [
				'id' => $row['item_id'],
				'parentId' => (string)$row['parent_id'],
				'title' => $title,
				'excerpt' => $row['excerpt'] === null ? '' : $this->field($row, 'excerpt'),
				'createdTime' => (int)($meta['user_created_time'] ?? 0) ?: (int)$row['created_time'],
				'updatedTime' => (int)$row['user_updated_time'] ?: (int)$row['updated_time'],
				'deletedTime' => (int)$row['deleted_time'],
				'isTodo' => (bool)$row['is_todo'],
				'todoCompleted' => (int)$row['todo_completed'],
				'todoDue' => (int)$row['todo_due'],
				'isConflict' => (bool)$row['is_conflict'],
				'titleHits' => $this->countHits($title, $words),
			];
		}
		$r->closeCursor();

		if ($missing !== []) {
			$filled = $this->backfill($userId, $missing);
			foreach ($notes as &$n) {
				if (isset($filled[$n['id']])) {
					$n['excerpt'] = $filled[$n['id']]['excerpt'];
				}
			}
			unset($n);
		}
		if ($order !== null) {
			usort($notes, fn ($a, $b) => $order[$a['id']] <=> $order[$b['id']]);
		} elseif ($sort === 'title') {
			usort($notes, fn ($a, $b) => ($desc ? -1 : 1) * strnatcasecmp($a['title'], $b['title']));
		}
		// Stable re-ordering: uncompleted to-dos first, then search hits in the title.
		$keys = [];
		foreach ($notes as $i => $n) {
			$keys[$n['id']] = [
				($filter['todosOnTop'] ?? false) && $n['isTodo'] && !$n['todoCompleted'] ? 0 : 1,
				-$n['titleHits'],
				$i,
			];
		}
		usort($notes, fn ($a, $b) => $keys[$a['id']] <=> $keys[$b['id']]);
		return $notes;
	}

	/** @return array{notes: int, trash: int, conflicts: int} */
	public function noteCounts(string $userId): array {
		$active = $this->countGrouped($userId, ItemParser::TYPE_NOTE, 'is_conflict', false);
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*'))
			->from(self::TABLE)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('item_type', $qb->createNamedParameter(ItemParser::TYPE_NOTE, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->gt('deleted_time', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)));
		$trash = (int)$qb->executeQuery()->fetchOne();
		return ['notes' => $active['0'] ?? 0, 'trash' => $trash, 'conflicts' => $active['1'] ?? 0];
	}

	/** @param list<string> $words */
	private function countHits(string $text, array $words): int {
		$n = 0;
		foreach ($words as $w) {
			if (mb_stripos($text, $w) !== false) {
				$n++;
			}
		}
		return $n;
	}

	/** One note with its tags and the resources it references, or null. */
	public function note(string $userId, string $noteId): ?array {
		$row = $this->find($userId, $noteId);
		if ($row === null || (int)$row['item_type'] !== ItemParser::TYPE_NOTE) {
			return null;
		}
		$meta = $this->meta($row);
		// Locked with Joplin's note lock: the body is cipher text only the Joplin apps can open.
		$locked = (int)($meta['is_locked'] ?? 0) !== 0;
		$body = $locked ? '' : $this->field($row, 'body');
		preg_match_all('/:\/([a-f0-9]{32})/i', $body, $m);
		$ids = array_values(array_unique(array_map('strtolower', $m[1])));

		$resources = [];
		$linkedNotes = [];
		if ($ids !== []) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('item_id', 'item_type', 'title', 'mime', 'file_extension', 'size', 'updated_time', 'meta')
				->from(self::TABLE)
				->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
				->andWhere($qb->expr()->in('item_id', $qb->createNamedParameter($ids, IQueryBuilder::PARAM_STR_ARRAY)));
			$r = $qb->executeQuery();
			while ($res = $r->fetch()) {
				if ((int)$res['item_type'] === ItemParser::TYPE_RESOURCE) {
					$resources[$res['item_id']] = [
						'id' => $res['item_id'],
						'title' => $this->field($res, 'title'),
						'mime' => $this->field($res, 'mime'),
						'fileExtension' => (string)$res['file_extension'] ?: (string)($this->meta($res)['file_extension'] ?? ''),
						'size' => (int)$res['size'],
						'updatedTime' => (int)$res['updated_time'],
					];
				} elseif ((int)$res['item_type'] === ItemParser::TYPE_NOTE) {
					$linkedNotes[$res['item_id']] = ['id' => $res['item_id'], 'title' => $this->field($res, 'title')];
				}
			}
			$r->closeCursor();
		}

		return [
			'id' => $row['item_id'],
			'parentId' => (string)$row['parent_id'],
			'title' => $this->field($row, 'title'),
			'body' => $body,
			'markupLanguage' => (int)$row['markup_language'],
			'createdTime' => (int)($meta['user_created_time'] ?? 0) ?: (int)$row['created_time'],
			'updatedTime' => (int)$row['user_updated_time'] ?: (int)$row['updated_time'],
			'isTodo' => (bool)$row['is_todo'],
			'todoCompleted' => (int)$row['todo_completed'],
			'todoDue' => (int)$row['todo_due'],
			'isConflict' => (bool)$row['is_conflict'],
			'isLocked' => $locked,
			'deletedTime' => (int)$row['deleted_time'],
			// Version marker for edits (Joplin's updated_time, not the user-visible time).
			'baseUpdatedTime' => (int)$row['updated_time'],
			'author' => $this->dec((string)($meta['author'] ?? '')),
			'sourceUrl' => (string)($meta['source_url'] ?? ''),
			'conflictOriginalId' => (string)($meta['conflict_original_id'] ?? ''),
			// Readable by others on the sync target; with end-to-end encryption such notes are not changed here.
			'isSharedInClear' => $this->isSharedInClear($row),
			'latitude' => (float)($meta['latitude'] ?? 0),
			'longitude' => (float)($meta['longitude'] ?? 0),
			'tags' => $this->tagsForNote($userId, $noteId),
			'resources' => (object)$resources,
			'linkedNotes' => (object)$linkedNotes,
			'backlinks' => $this->backlinks($userId, $noteId),
		];
	}

	/**
	 * Notes that link to this note ([text](:/id)), not in the trash, newest first.
	 * @return list<array{id: string, title: string}>
	 */
	public function backlinks(string $userId, string $noteId): array {
		$noteId = strtolower($noteId);
		$qb = $this->db->getQueryBuilder();
		$qb->select('item_id', 'title', 'links')
			->from(self::TABLE)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('item_type', $qb->createNamedParameter(ItemParser::TYPE_NOTE, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('deleted_time', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('is_conflict', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->neq('item_id', $qb->createNamedParameter($noteId)))
			->andWhere($qb->expr()->neq('e2ee', $qb->createNamedParameter(self::PENDING, IQueryBuilder::PARAM_INT)))
			->orderBy('user_updated_time', 'DESC');
		if (!$this->hasSealed($userId)) {
			// Sealed link lists can only be checked after decrypting them (small, unlike bodies).
			$qb->andWhere($qb->expr()->orX(
				$qb->expr()->like('links', $qb->createNamedParameter('% ' . $noteId . ' %')),
				$qb->expr()->isNull('links'),
			));
		}
		$rows = $qb->executeQuery()->fetchAll();
		$missing = array_map(fn ($row) => (string)$row['item_id'], array_filter($rows, fn ($row) => $row['links'] === null));
		$filled = $missing === [] ? [] : $this->backfill($userId, array_values($missing));
		$out = [];
		foreach ($rows as $row) {
			$links = $row['links'] === null ? ($filled[$row['item_id']]['links'] ?? '') : $this->field($row, 'links');
			if (str_contains($links, ' ' . $noteId . ' ')) {
				$out[] = ['id' => $row['item_id'], 'title' => $this->field($row, 'title')];
				if (count($out) >= 100) {
					break;
				}
			}
		}
		return $out;
	}

	/**
	 * Fills excerpt and links of notes stored before these columns existed (sealed ones only
	 * while unlocked, else just computed for this request).
	 * @param list<string> $ids
	 * @return array<string, array{excerpt: string, links: string}>
	 */
	private function backfill(string $userId, array $ids): array {
		$out = [];
		foreach (array_chunk($ids, 500) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('item_id', 'body', 'e2ee')->from(self::TABLE)
				->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
				->andWhere($qb->expr()->in('item_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_STR_ARRAY)));
			foreach ($qb->executeQuery()->fetchAll() as $row) {
				$body = $this->field($row, 'body');
				$values = ['excerpt' => self::excerpt($body), 'links' => self::links($body)];
				$out[(string)$row['item_id']] = $values;
				$sealed = (int)$row['e2ee'] === self::SEALED;
				if ($sealed && !$this->e2ee->isUnlocked($userId)) {
					continue;
				}
				$context = fn (string $column) => E2eeSession::context((string)$row['item_id'], $column);
				$update = $this->db->getQueryBuilder();
				$update->update(self::TABLE)
					->set('excerpt', $update->createNamedParameter($sealed ? $this->e2ee->seal($values['excerpt'], $context('excerpt')) : $this->enc($values['excerpt'])))
					->set('links', $update->createNamedParameter($sealed ? $this->e2ee->seal($values['links'], $context('links')) : $values['links']))
					->where($update->expr()->eq('user_id', $update->createNamedParameter($userId)))
					->andWhere($update->expr()->eq('item_id', $update->createNamedParameter((string)$row['item_id'])));
				$update->executeStatement();
			}
		}
		return $out;
	}

	/**
	 * Ids of the notes and other items a note body links to, as " id1 id2 " (lower case).
	 * Only real links: (:/id), (:/id#anchor) or (:/id "title"), not an id inside other text.
	 */
	public static function links(string $body): string {
		preg_match_all('/\]\(\s*:\/([a-f0-9]{32})(?:#[^)\s]*)?\s*(?:"[^"]*")?\)/i', $body, $m);
		$ids = array_values(array_unique(array_map('strtolower', $m[1])));
		return $ids === [] ? '' : ' ' . implode(' ', $ids) . ' ';
	}

	/** All tags, used or not (for suggestions). */
	public function allTags(string $userId): array {
		$tags = [];
		foreach ($this->select($userId, ItemParser::TYPE_TAG, ['item_id', 'title']) as $row) {
			$tags[] = ['id' => $row['item_id'], 'title' => $this->field($row, 'title')];
		}
		usort($tags, fn ($a, $b) => strnatcasecmp($a['title'], $b['title']));
		return $tags;
	}

	/** Oldest tag with this title, compared case-insensitively like Tag.loadByTitle(). */
	public function findTagByTitle(string $userId, string $title): ?array {
		$want = mb_strtolower(trim($title));
		$found = null;
		foreach ($this->select($userId, ItemParser::TYPE_TAG, ['item_id', 'title', 'created_time']) as $row) {
			if (mb_strtolower(trim($this->field($row, 'title'))) === $want
				&& ($found === null || (int)$row['created_time'] < (int)$found['created_time'])) {
				$found = $row;
			}
		}
		return $found === null ? null : ['id' => $found['item_id'], 'title' => $this->field($found, 'title')];
	}

	/** @return list<string> ids of the note-tag links of a note (optionally only for one tag) */
	public function noteTagIds(string $userId, string $noteId, ?string $tagId = null): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('item_id')->from(self::TABLE)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('item_type', $qb->createNamedParameter(ItemParser::TYPE_NOTE_TAG, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('note_id', $qb->createNamedParameter($noteId)));
		if ($tagId !== null) {
			$qb->andWhere($qb->expr()->eq('tag_id', $qb->createNamedParameter($tagId)));
		}
		$ids = [];
		$r = $qb->executeQuery();
		while ($row = $r->fetch()) {
			$ids[] = (string)$row['item_id'];
		}
		$r->closeCursor();
		return $ids;
	}

	/** @return list<string> ids of the note-tag links of a tag */
	public function tagLinkIds(string $userId, string $tagId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('item_id')->from(self::TABLE)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('item_type', $qb->createNamedParameter(ItemParser::TYPE_NOTE_TAG, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('tag_id', $qb->createNamedParameter($tagId)));
		return array_map(fn ($row) => (string)$row['item_id'], $qb->executeQuery()->fetchAll());
	}

	/** @return list<string> ids of everything in the trash, notes before notebooks */
	public function trashedIds(string $userId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('item_id')->from(self::TABLE)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->in('item_type', $qb->createNamedParameter([ItemParser::TYPE_NOTE, ItemParser::TYPE_FOLDER], IQueryBuilder::PARAM_INT_ARRAY)))
			->andWhere($qb->expr()->gt('deleted_time', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
			->orderBy('item_type');
		return array_map(fn ($row) => (string)$row['item_id'], $qb->executeQuery()->fetchAll());
	}

	/**
	 * Notes and notebooks directly inside a notebook, trashed or not.
	 * @return list<array{id: string, type: int, deletedTime: int, sharedInClear: bool}>
	 */
	public function children(string $userId, string $folderId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('item_id', 'item_type', 'deleted_time', 'e2ee', 'meta')->from(self::TABLE)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->in('item_type', $qb->createNamedParameter([ItemParser::TYPE_NOTE, ItemParser::TYPE_FOLDER], IQueryBuilder::PARAM_INT_ARRAY)))
			->andWhere($qb->expr()->eq('parent_id', $qb->createNamedParameter($folderId)));
		$out = [];
		$r = $qb->executeQuery();
		while ($row = $r->fetch()) {
			$out[] = ['id' => (string)$row['item_id'], 'type' => (int)$row['item_type'], 'deletedTime' => (int)$row['deleted_time'],
				'sharedInClear' => $this->isSharedInClear($row)];
		}
		$r->closeCursor();
		return $out;
	}

	/** Notebooks in the trash, for the Trash view. */
	public function trashedFolders(string $userId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('item_id', 'parent_id', 'title', 'deleted_time')->from(self::TABLE)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('item_type', $qb->createNamedParameter(ItemParser::TYPE_FOLDER, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->gt('deleted_time', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)));
		$out = [];
		$r = $qb->executeQuery();
		while ($row = $r->fetch()) {
			$out[] = ['id' => $row['item_id'], 'parentId' => (string)$row['parent_id'], 'title' => $this->field($row, 'title'), 'deletedTime' => (int)$row['deleted_time']];
		}
		$r->closeCursor();
		usort($out, fn ($a, $b) => strnatcasecmp($a['title'], $b['title']));
		return $out;
	}

	/**
	 * Revisions (history) of a note, oldest first, as Joplin's Revision.allByType().
	 * @return list<array{id: string, parentId: string, itemUpdatedTime: int, updatedTime: int,
	 *                    titleDiff: string, bodyDiff: string, metadataDiff: string, encrypted: bool}>
	 */
	public function revisions(string $userId, string $noteId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('item_id', 'parent_id', 'updated_time', 'meta')->from(self::TABLE)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('item_type', $qb->createNamedParameter(ItemParser::TYPE_REVISION, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('note_id', $qb->createNamedParameter($noteId)));
		$out = [];
		$r = $qb->executeQuery();
		while ($row = $r->fetch()) {
			$meta = $this->meta($row);
			if ((int)($meta['item_type'] ?? 1) !== ItemParser::TYPE_NOTE) {
				continue;
			}
			$out[] = [
				'id' => (string)$row['item_id'],
				'parentId' => (string)$row['parent_id'],
				'itemUpdatedTime' => (int)($meta['item_updated_time'] ?? 0),
				'updatedTime' => (int)$row['updated_time'],
				'titleDiff' => (string)($meta['title_diff'] ?? ''),
				'bodyDiff' => (string)($meta['body_diff'] ?? ''),
				'metadataDiff' => (string)($meta['metadata_diff'] ?? ''),
				'encrypted' => !empty($meta['encryption_applied']),
			];
		}
		$r->closeCursor();
		// Stable sort, like SQLite returns rows with the same time in insertion order.
		usort($out, fn ($a, $b) => $a['itemUpdatedTime'] <=> $b['itemUpdatedTime'] ?: $a['updatedTime'] <=> $b['updatedTime']);
		return $out;
	}

	/** Whether the user has decrypted end-to-end encrypted items (cached per request). */
	public function hasSealed(string $userId): bool {
		if (!isset($this->hasSealed[$userId])) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('item_id')->from(self::TABLE)
				->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
				->andWhere($qb->expr()->eq('e2ee', $qb->createNamedParameter(self::SEALED, IQueryBuilder::PARAM_INT)))
				->setMaxResults(1);
			$r = $qb->executeQuery();
			$this->hasSealed[$userId] = $r->fetch() !== false;
			$r->closeCursor();
		}
		return $this->hasSealed[$userId];
	}

	/**
	 * Encrypted items waiting to be decrypted.
	 * @return list<array{item_id: string, meta: string}>
	 */
	public function pending(string $userId, int $limit): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('item_id', 'meta')->from(self::TABLE)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('e2ee', $qb->createNamedParameter(self::PENDING, IQueryBuilder::PARAM_INT)))
			->orderBy('id')
			->setMaxResults($limit);
		return $qb->executeQuery()->fetchAll();
	}

	public function countPending(string $userId): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*'))->from(self::TABLE)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('e2ee', $qb->createNamedParameter(self::PENDING, IQueryBuilder::PARAM_INT)));
		return (int)$qb->executeQuery()->fetchOne();
	}

	/** Forgets all end-to-end encrypted items of a user (e.g. when the master key changed). */
	public function deleteEncrypted(string $userId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete(self::TABLE)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->gt('e2ee', $qb->createNamedParameter(self::PLAIN, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
		$this->hasSealed[$userId] = false;
	}

	/** Forgets all plain (not end-to-end encrypted) items of a user (encryption was turned on). */
	public function deletePlain(string $userId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete(self::TABLE)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('e2ee', $qb->createNamedParameter(self::PLAIN, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	public function find(string $userId, string $itemId): ?array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(self::TABLE)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('item_id', $qb->createNamedParameter($itemId)));
		$r = $qb->executeQuery();
		$row = $r->fetch();
		$r->closeCursor();
		return $row ?: null;
	}

	private function tagsForNote(string $userId, string $noteId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('t.item_id', 't.title')
			->from(self::TABLE, 'nt')
			->innerJoin('nt', self::TABLE, 't', $qb->expr()->andX(
				$qb->expr()->eq('t.item_id', 'nt.tag_id'),
				$qb->expr()->eq('t.user_id', 'nt.user_id'),
			))
			->where($qb->expr()->eq('nt.user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('nt.item_type', $qb->createNamedParameter(ItemParser::TYPE_NOTE_TAG, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('nt.note_id', $qb->createNamedParameter($noteId)));
		$tags = [];
		$r = $qb->executeQuery();
		while ($row = $r->fetch()) {
			$tags[] = ['id' => $row['item_id'], 'title' => $this->field($row, 'title')];
		}
		$r->closeCursor();
		usort($tags, fn ($a, $b) => strnatcasecmp($a['title'], $b['title']));
		return $tags;
	}

	/** @return list<string> */
	private function noteIdsForTag(string $userId, string $tagId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('note_id')->from(self::TABLE)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('item_type', $qb->createNamedParameter(ItemParser::TYPE_NOTE_TAG, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('tag_id', $qb->createNamedParameter($tagId)));
		$ids = [];
		$r = $qb->executeQuery();
		while ($row = $r->fetch()) {
			$ids[] = (string)$row['note_id'];
		}
		$r->closeCursor();
		return $ids;
	}

	/** @return array<string, int> tag id => number of non-trashed notes */
	private function tagNoteCounts(string $userId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('nt.tag_id')
			->selectAlias($qb->func()->count('*'), 'n')
			->from(self::TABLE, 'nt')
			->innerJoin('nt', self::TABLE, 'n', $qb->expr()->andX(
				$qb->expr()->eq('n.item_id', 'nt.note_id'),
				$qb->expr()->eq('n.user_id', 'nt.user_id'),
			))
			->where($qb->expr()->eq('nt.user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('nt.item_type', $qb->createNamedParameter(ItemParser::TYPE_NOTE_TAG, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('n.deleted_time', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
			->groupBy('nt.tag_id');
		$out = [];
		$r = $qb->executeQuery();
		while ($row = $r->fetch()) {
			$out[(string)$row['tag_id']] = (int)$row['n'];
		}
		$r->closeCursor();
		return $out;
	}

	/**
	 * Counts non-trashed items of one type grouped by a column.
	 * @param bool $withoutConflicts skip conflict copies (for notes)
	 * @return array<string, int>
	 */
	private function countGrouped(string $userId, int $type, string $column, bool $withoutConflicts = true): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select($column)
			->selectAlias($qb->func()->count('*'), 'n')
			->from(self::TABLE)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('item_type', $qb->createNamedParameter($type, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('deleted_time', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->neq('e2ee', $qb->createNamedParameter(self::PENDING, IQueryBuilder::PARAM_INT)))
			->groupBy($column);
		if ($withoutConflicts && $type === ItemParser::TYPE_NOTE) {
			$qb->andWhere($qb->expr()->eq('is_conflict', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)));
		}
		$out = [];
		$r = $qb->executeQuery();
		while ($row = $r->fetch()) {
			$out[(string)$row[$column]] = (int)$row['n'];
		}
		$r->closeCursor();
		return $out;
	}

	/** @return \Generator<array<string, mixed>> */
	private function select(string $userId, int $type, array $columns): \Generator {
		$qb = $this->db->getQueryBuilder();
		$qb->select(...$columns)->from(self::TABLE)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('item_type', $qb->createNamedParameter($type, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('deleted_time', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->neq('e2ee', $qb->createNamedParameter(self::PENDING, IQueryBuilder::PARAM_INT)));
		$r = $qb->executeQuery();
		while ($row = $r->fetch()) {
			yield $row;
		}
		$r->closeCursor();
	}

	/** Joplin folder icons are JSON like {"emoji":"📁"}; only emojis are supported for now. */
	private function folderIcon(string $icon): string {
		if ($icon === '') {
			return '';
		}
		$data = json_decode($icon, true);
		return is_array($data) && is_string($data['emoji'] ?? null) ? $data['emoji'] : '';
	}

	public static function excerpt(string $body): string {
		$body = html_entity_decode($body, ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$text = preg_replace('/!?\[([^\]]*)\]\([^)]*\)/', '$1', $body) ?? $body;
		$text = preg_replace('/<[^>]+>|[#*_`>~|-]{1,}/', ' ', $text) ?? $text;
		$text = trim(preg_replace('/\s+/', ' ', $text) ?? $text);
		return mb_substr($text, 0, 140);
	}
}
