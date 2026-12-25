<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Db;

use OCA\JoplinNC\Service\E2eeSession;
use OCA\JoplinNC\Service\ItemParser;
use OCA\JoplinNC\Service\SearchQuery;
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

	/** The stored version of an item in parsed form, as from ItemParser. $row: a complete one. */
	public function item(array $row): array {
		$item = $this->meta($row);
		$item['title'] = $this->field($row, 'title');
		$item['body'] = $this->field($row, 'body');
		$item['type_'] = (int)$row['item_type'];
		return $item;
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
	 * @param array{folderIds?: list<string>, tagId?: string, query?: string, search?: SearchQuery, view?: string,
	 *              sort?: string, desc?: bool, showCompleted?: bool, todosOnTop?: bool} $filter
	 *   folderIds: restrict to these notebooks (empty = all); search: the query, already parsed; view: 'notes' (default),
	 *   'trash' or 'conflicts'; sort: 'updated' (default), 'created' or 'title'.
	 */
	public function notes(string $userId, array $filter, int $limit = 1000, ?bool &$truncated = null): array {
		$truncated = false;
		$folderIds = $filter['folderIds'] ?? [];
		$tagId = $filter['tagId'] ?? '';
		$view = $filter['view'] ?? 'notes';
		$sort = $filter['sort'] ?? 'updated';
		$desc = $filter['desc'] ?? ($sort !== 'title');
		$search = $filter['search'] ?? SearchQuery::parse((string)($filter['query'] ?? ''));
		$words = $search->words();

		$query = function (array $columns) use ($userId, $folderIds, $view, $filter): IQueryBuilder {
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
			if (!($filter['showCompleted'] ?? true)) {
				$qb->andWhere($qb->expr()->orX(
					$qb->expr()->eq('is_todo', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)),
					$qb->expr()->eq('todo_completed', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)),
				));
			}
			return $qb;
		};

		$columns = ['item_id', 'parent_id', 'title', 'excerpt', 'created_time', 'updated_time', 'user_updated_time', 'deleted_time', 'is_todo', 'todo_completed', 'todo_due', 'is_conflict', 'meta'];
		$timeColumn = $sort === 'created' ? 'created_time' : 'user_updated_time';
		if ($sort === 'title' || $tagId !== '' || !$search->isEmpty()) {
			// First find the notes and their order with as little data as possible, then read the first $limit.
			// Titles are compared in PHP: natural order, after decoding; sealed titles are ciphertext in SQL.
			$needed = ['item_id'];
			$matches = $this->matcher($userId, $search, $needed);
			$hasTag = $tagId === '' ? null : $this->idCheck($this->noteIdsForTags($userId, [$tagId]));
			$qb = $query($sort === 'title' ? array_values(array_unique([...$needed, 'title'])) : $needed);
			if ($sort !== 'title') {
				$qb->orderBy($timeColumn, $desc ? 'DESC' : 'ASC');
			}
			$titles = [];
			$r = $qb->executeQuery();
			while ($row = $r->fetch()) {
				if (($hasTag === null || $hasTag($row)) && $matches($row)) {
					$titles[(string)$row['item_id']] = $sort === 'title' ? $this->field($row, 'title') : '';
				}
			}
			$r->closeCursor();
			if ($sort === 'title') {
				uasort($titles, fn ($a, $b) => ($desc ? -1 : 1) * strnatcasecmp($a, $b));
			}
			$truncated = count($titles) > $limit;
			$found = array_slice(array_keys($titles), 0, $limit);
			$rows = [];
			foreach (array_chunk($found, 500) as $chunk) {
				$qb = $query($columns);
				$qb->andWhere($qb->expr()->in('item_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_STR_ARRAY)));
				$byId = array_column($qb->executeQuery()->fetchAll(), null, 'item_id');
				foreach ($chunk as $id) {
					if (isset($byId[$id])) {
						$rows[] = $byId[$id];
					}
				}
			}
		} else {
			$qb = $query($columns);
			$qb->orderBy($timeColumn, $desc ? 'DESC' : 'ASC');
			$qb->setMaxResults($limit + 1); // one more, to know whether there are more
			$rows = $qb->executeQuery()->fetchAll();
			$truncated = count($rows) > $limit;
			$rows = array_slice($rows, 0, $limit);
		}

		$notes = [];
		$missing = [];
		foreach ($rows as $row) {
			$title = $this->field($row, 'title');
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

		if ($missing !== []) {
			$filled = $this->backfill($userId, $missing);
			foreach ($notes as &$n) {
				if (isset($filled[$n['id']])) {
					$n['excerpt'] = $filled[$n['id']]['excerpt'];
				}
			}
			unset($n);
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

	/**
	 * The check whether a note matches a search. Text is searched by the database where it can read it,
	 * everything else is compared in PHP.
	 *
	 * @param list<string> $columns extended by the columns the check needs
	 * @return callable(array): bool
	 */
	private function matcher(string $userId, SearchQuery $search, array &$columns): callable {
		$checks = $notebooks = [];
		foreach ($search->terms as ['name' => $name, 'value' => $value, 'negated' => $negated]) {
			$check = match ($name) {
				'text', 'title', 'body' => $this->textCheck($userId, $name, (string)$value, $columns),
				'tag' => $this->idCheck($this->noteIdsForTags($userId, $this->idsByField($userId, ItemParser::TYPE_TAG, 'title', (string)$value))),
				'notebook' => $this->notebookCheck($userId, (string)$value, $columns),
				'resource' => $this->linkCheck($userId, $this->idsByField($userId, ItemParser::TYPE_RESOURCE, 'mime', (string)$value), $columns),
				'id' => fn (array $row) => SearchQuery::matches((string)$value, (string)$row['item_id'], true),
				'type' => $this->rowCheck(['is_todo'], $columns, fn (array $row) => (bool)$row['is_todo'] === $value),
				'iscompleted' => $this->rowCheck(['is_todo', 'todo_completed'], $columns,
					fn (array $row) => (bool)$row['is_todo'] && ((int)$row['todo_completed'] !== 0) === $value),
				// Negated means before that time, but still a to-do with a due date.
				'due' => $this->rowCheck(['is_todo', 'todo_due'], $columns,
					fn (array $row) => (bool)$row['is_todo'] && (int)$row['todo_due'] !== 0 && ((int)$row['todo_due'] >= $value) !== $negated),
				'updated' => $this->rowCheck(['user_updated_time', 'updated_time'], $columns,
					fn (array $row) => ((int)$row['user_updated_time'] ?: (int)$row['updated_time']) >= $value),
				'created' => $this->rowCheck(['created_time', 'meta'], $columns,
					fn (array $row) => ((int)($this->meta($row)['user_created_time'] ?? 0) ?: (int)$row['created_time']) >= $value),
				'sourceurl' => $this->rowCheck(['meta'], $columns,
					fn (array $row) => SearchQuery::matches((string)$value, (string)($this->meta($row)['source_url'] ?? ''), true)),
				default => $this->rowCheck(['meta'], $columns, fn (array $row) => (float)($this->meta($row)[$name] ?? 0) >= $value),
			};
			if ($negated && $name !== 'due') {
				$check = fn (array $row) => !$check($row);
			}
			if ($name === 'notebook') {
				$notebooks[$negated ? 'out' : 'in'][] = $check;
			} else {
				$checks[] = $check;
			}
		}
		$any = function (array $checks, array $row): bool {
			foreach ($checks as $check) {
				if ($check($row)) {
					return true;
				}
			}
			return false;
		};
		$all = function (array $checks, array $row): bool {
			foreach ($checks as $check) {
				if (!$check($row)) {
					return false;
				}
			}
			return true;
		};
		// Several notebooks: in one of them, whatever `any:` says about the other filters.
		return fn (array $row) => (!isset($notebooks['in']) || $any($notebooks['in'], $row))
			&& $all($notebooks['out'] ?? [], $row)
			&& ($checks === [] || ($search->any ? $any($checks, $row) : $all($checks, $row)));
	}

	private function rowCheck(array $needs, array &$columns, callable $check): callable {
		$columns = array_values(array_unique([...$columns, ...$needs]));
		return $check;
	}

	/** @param list<string> $noteIds */
	private function idCheck(array $noteIds): callable {
		$ids = array_fill_keys($noteIds, true);
		return fn (array $row) => isset($ids[$row['item_id']]);
	}

	/** Text in the title, the body or, for "text", also recognised by Joplin in an attachment. */
	private function textCheck(string $userId, string $field, string $pattern, array &$columns): callable {
		$fields = $field === 'text' ? ['title', 'body'] : [$field];
		if ($this->hasSealed($userId)) {
			// Sealed (end-to-end encrypted) notes can only be searched after decrypting them.
			$inNote = $this->rowCheck($fields, $columns, function (array $row) use ($fields, $pattern) {
				foreach ($fields as $column) {
					if (SearchQuery::matches($pattern, $this->field($row, $column))) {
						return true;
					}
				}
				return false;
			});
		} else {
			$like = '%' . implode('%', array_map(fn ($part) => $this->db->escapeLikeParameter($this->enc($part)), explode('*', $pattern))) . '%';
			$qb = $this->db->getQueryBuilder();
			$qb->select('item_id')->from(self::TABLE)
				->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
				->andWhere($qb->expr()->eq('item_type', $qb->createNamedParameter(ItemParser::TYPE_NOTE, IQueryBuilder::PARAM_INT)))
				->andWhere($qb->expr()->orX(...array_map(fn ($column) => $qb->expr()->iLike($column, $qb->createNamedParameter($like)), $fields)));
			$inNote = $this->idCheck(array_column($qb->executeQuery()->fetchAll(), 'item_id'));
		}
		$attachments = $field === 'text' ? $this->attachmentsWithText($userId, $pattern) : [];
		if ($attachments === []) {
			return $inNote;
		}
		$inAttachment = $this->linkCheck($userId, $attachments, $columns);
		return fn (array $row) => $inNote($row) || $inAttachment($row);
	}

	/** @return list<string> ids of the attachments in which the Joplin desktop app recognised this text (OCR) */
	private function attachmentsWithText(string $userId, string $pattern): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('item_id', 'meta')->from(self::TABLE)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('item_type', $qb->createNamedParameter(ItemParser::TYPE_RESOURCE, IQueryBuilder::PARAM_INT)));
		if (!$this->hasSealed($userId)) {
			$qb->andWhere($qb->expr()->like('meta', $qb->createNamedParameter('%"ocr\_text":"%')))
				->andWhere($qb->expr()->notLike('meta', $qb->createNamedParameter('%"ocr\_text":""%')));
		}
		$ids = [];
		$r = $qb->executeQuery();
		while ($row = $r->fetch()) {
			if (SearchQuery::matches($pattern, (string)($this->meta($row)['ocr_text'] ?? ''))) {
				$ids[] = (string)$row['item_id'];
			}
		}
		$r->closeCursor();
		return $ids;
	}

	/** Notes that link to one of these items. */
	private function linkCheck(string $userId, array $ids, array &$columns): callable {
		$qb = $this->db->getQueryBuilder();
		$qb->select('item_id')->from(self::TABLE)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('item_type', $qb->createNamedParameter(ItemParser::TYPE_NOTE, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->neq('e2ee', $qb->createNamedParameter(self::PENDING, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->isNull('links'));
		$filled = $this->backfill($userId, array_column($qb->executeQuery()->fetchAll(), 'item_id'));
		$ids = array_fill_keys($ids, true);
		return $this->rowCheck(['links'], $columns, function (array $row) use ($ids, $filled) {
			$links = $row['links'] === null ? ($filled[$row['item_id']]['links'] ?? '') : $this->field($row, 'links');
			return array_intersect_key(array_flip(explode(' ', $links)), $ids) !== [];
		});
	}

	/** Notes in the notebooks with this title, or in a notebook below them. */
	private function notebookCheck(string $userId, string $pattern, array &$columns): callable {
		$folders = [];
		$parents = [];
		foreach ($this->select($userId, ItemParser::TYPE_FOLDER, ['item_id', 'parent_id', 'title']) as $row) {
			$parents[(string)$row['item_id']] = (string)$row['parent_id'];
			if (SearchQuery::matches($pattern, $this->field($row, 'title'), true)) {
				$folders[(string)$row['item_id']] = true;
			}
		}
		do {
			$size = count($folders);
			foreach ($parents as $id => $parent) {
				if (isset($folders[$parent])) {
					$folders[$id] = true;
				}
			}
		} while (count($folders) > $size);
		return $this->rowCheck(['parent_id'], $columns, fn (array $row) => isset($folders[(string)$row['parent_id']]));
	}

	/** @return list<string> ids of the items whose column is like the pattern */
	private function idsByField(string $userId, int $type, string $column, string $pattern): array {
		$ids = [];
		foreach ($this->select($userId, $type, ['item_id', $column]) as $row) {
			if (SearchQuery::matches($pattern, $this->field($row, $column), true)) {
				$ids[] = (string)$row['item_id'];
			}
		}
		return $ids;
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
	 * Fills excerpt and links of notes for which a migration left them empty (sealed ones only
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
	 * Only real links: (:/id), (:/id#anchor) or (:/id "title"), and in HTML src=":/id" or href=":/id"
	 * (images with a size), not an id inside other text.
	 */
	public static function links(string $body): string {
		preg_match_all('/\]\(\s*:\/([a-f0-9]{32})(?:#[^)\s]*)?\s*(?:"[^"]*")?\)/i', $body, $m);
		preg_match_all('/\s(?:src|href)\s*=\s*["\']?:\/([a-f0-9]{32})/i', $body, $html);
		$ids = array_values(array_unique(array_map('strtolower', [...$m[1], ...$html[1]])));
		return $ids === [] ? '' : ' ' . implode(' ', $ids) . ' ';
	}

	/**
	 * Every note outside the trash and the conflicts, by id.
	 * @return array<string, array{parentId: string, title: string, html: bool}>
	 */
	public function noteTitles(string $userId): array {
		$notes = [];
		foreach ($this->select($userId, ItemParser::TYPE_NOTE, ['item_id', 'parent_id', 'title', 'markup_language', 'is_conflict']) as $row) {
			if ((int)$row['is_conflict'] === 0) {
				$notes[(string)$row['item_id']] = ['parentId' => (string)$row['parent_id'], 'title' => $this->field($row, 'title'), 'html' => (int)$row['markup_language'] === 2];
			}
		}
		return $notes;
	}

	/** Which note has which tag. @return list<array{id: string, noteId: string, tagId: string}> */
	public function tagLinks(string $userId): array {
		$links = [];
		foreach ($this->select($userId, ItemParser::TYPE_NOTE_TAG, ['item_id', 'note_id', 'tag_id']) as $row) {
			$links[] = ['id' => (string)$row['item_id'], 'noteId' => (string)$row['note_id'], 'tagId' => (string)$row['tag_id']];
		}
		return $links;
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
	 * To-dos to remind of: not completed, due after $after and at $until at the latest (ms), first due first.
	 * @return list<array{id: string, due: int}>
	 */
	public function dueTodos(string $userId, int $after, int $until, int $limit): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('item_id', 'todo_due')->from(self::TABLE)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('item_type', $qb->createNamedParameter(ItemParser::TYPE_NOTE, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('is_todo', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('todo_completed', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('deleted_time', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('is_conflict', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->gt('todo_due', $qb->createNamedParameter($after, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->lte('todo_due', $qb->createNamedParameter($until, IQueryBuilder::PARAM_INT)))
			->orderBy('todo_due')
			->setMaxResults($limit);
		return array_map(fn ($row) => ['id' => (string)$row['item_id'], 'due' => (int)$row['todo_due']], $qb->executeQuery()->fetchAll());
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

	/** Items that are not decrypted yet. @param list<int> $types only of these types; empty: all */
	public function countPending(string $userId, array $types = []): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*'))->from(self::TABLE)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('e2ee', $qb->createNamedParameter(self::PENDING, IQueryBuilder::PARAM_INT)));
		if ($types !== []) {
			$qb->andWhere($qb->expr()->in('item_type', $qb->createNamedParameter($types, IQueryBuilder::PARAM_INT_ARRAY)));
		}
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
	private function noteIdsForTags(string $userId, array $tagIds): array {
		$ids = [];
		foreach (array_chunk($tagIds, 500) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('note_id')->from(self::TABLE)
				->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
				->andWhere($qb->expr()->eq('item_type', $qb->createNamedParameter(ItemParser::TYPE_NOTE_TAG, IQueryBuilder::PARAM_INT)))
				->andWhere($qb->expr()->in('tag_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_STR_ARRAY)));
			$ids = array_merge($ids, array_column($qb->executeQuery()->fetchAll(), 'note_id'));
		}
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
