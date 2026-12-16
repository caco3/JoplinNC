<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Db;

use OCA\JoplinNC\Service\ItemParser;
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

	public function __construct(
		private IDBConnection $db,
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

	public function dec(?string $text): string {
		$text = (string)$text;
		if (!$this->escape4Byte || !str_contains($text, self::ESC)) {
			return $text;
		}
		return preg_replace_callback('/\x{E000}([0-9A-F]{1,6});/u', fn ($m) => mb_chr((int)hexdec($m[1]), 'UTF-8'), $text) ?? $text;
	}

	/** Inserts or replaces one parsed Joplin item. */
	public function upsert(string $userId, array $item): void {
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
		$meta = $item;
		unset($meta['title'], $meta['body']);
		// Default JSON escaping keeps this ASCII-only, so it is safe without utf8mb4.
		$row['meta'] = json_encode($meta, JSON_UNESCAPED_SLASHES);

		$this->db->beginTransaction();
		try {
			$this->delete($userId, $item['id']);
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
			$meta = json_decode((string)$row['meta'], true) ?: [];
			$folders[] = [
				'id' => $row['item_id'],
				'parentId' => (string)$row['parent_id'],
				'title' => $this->dec($row['title']),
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
				$tags[] = ['id' => $row['item_id'], 'title' => $this->dec($row['title']), 'noteCount' => $n];
			}
		}
		usort($tags, fn ($a, $b) => strnatcasecmp($a['title'], $b['title']));
		return $tags;
	}

	/**
	 * Note list. $folderId '' = all notes; $tagId filters by tag; $query searches title and body.
	 * @param list<string> $folderIds restrict to these notebooks (empty = all)
	 */
	public function notes(string $userId, array $folderIds, string $tagId, string $query, int $limit = 1000): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('item_id', 'parent_id', 'title', 'body', 'updated_time', 'user_updated_time', 'is_todo', 'todo_completed', 'todo_due', 'is_conflict')
			->from(self::TABLE)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('item_type', $qb->createNamedParameter(ItemParser::TYPE_NOTE, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('deleted_time', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
			->orderBy('user_updated_time', 'DESC')
			->setMaxResults($limit);
		if ($folderIds !== []) {
			$qb->andWhere($qb->expr()->in('parent_id', $qb->createNamedParameter($folderIds, IQueryBuilder::PARAM_STR_ARRAY)));
		}
		if ($tagId !== '') {
			$noteIds = $this->noteIdsForTag($userId, $tagId);
			if ($noteIds === []) {
				return [];
			}
			$qb->andWhere($qb->expr()->in('item_id', $qb->createNamedParameter($noteIds, IQueryBuilder::PARAM_STR_ARRAY)));
		}
		foreach (preg_split('/\s+/', trim($query)) ?: [] as $word) {
			if ($word === '') {
				continue;
			}
			$like = '%' . $this->db->escapeLikeParameter($this->enc($word)) . '%';
			$qb->andWhere($qb->expr()->orX(
				$qb->expr()->iLike('title', $qb->createNamedParameter($like)),
				$qb->expr()->iLike('body', $qb->createNamedParameter($like)),
			));
		}

		$notes = [];
		$r = $qb->executeQuery();
		while ($row = $r->fetch()) {
			$notes[] = [
				'id' => $row['item_id'],
				'parentId' => (string)$row['parent_id'],
				'title' => $this->dec($row['title']),
				'excerpt' => $this->excerpt($this->dec($row['body'])),
				'updatedTime' => (int)$row['user_updated_time'] ?: (int)$row['updated_time'],
				'isTodo' => (bool)$row['is_todo'],
				'todoCompleted' => (int)$row['todo_completed'],
				'todoDue' => (int)$row['todo_due'],
				'isConflict' => (bool)$row['is_conflict'],
			];
		}
		$r->closeCursor();
		return $notes;
	}

	/** One note with its tags and the resources it references, or null. */
	public function note(string $userId, string $noteId): ?array {
		$row = $this->find($userId, $noteId);
		if ($row === null || (int)$row['item_type'] !== ItemParser::TYPE_NOTE) {
			return null;
		}
		$body = $this->dec($row['body']);
		preg_match_all('/:\/([a-f0-9]{32})/i', $body, $m);
		$ids = array_values(array_unique(array_map('strtolower', $m[1])));

		$resources = [];
		$linkedNotes = [];
		if ($ids !== []) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('item_id', 'item_type', 'title', 'mime', 'file_extension', 'size', 'updated_time')
				->from(self::TABLE)
				->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
				->andWhere($qb->expr()->in('item_id', $qb->createNamedParameter($ids, IQueryBuilder::PARAM_STR_ARRAY)));
			$r = $qb->executeQuery();
			while ($res = $r->fetch()) {
				if ((int)$res['item_type'] === ItemParser::TYPE_RESOURCE) {
					$resources[$res['item_id']] = [
						'id' => $res['item_id'],
						'title' => $this->dec($res['title']),
						'mime' => (string)$res['mime'],
						'fileExtension' => (string)$res['file_extension'],
						'size' => (int)$res['size'],
						'updatedTime' => (int)$res['updated_time'],
					];
				} elseif ((int)$res['item_type'] === ItemParser::TYPE_NOTE) {
					$linkedNotes[$res['item_id']] = ['id' => $res['item_id'], 'title' => $this->dec($res['title'])];
				}
			}
			$r->closeCursor();
		}

		return [
			'id' => $row['item_id'],
			'parentId' => (string)$row['parent_id'],
			'title' => $this->dec($row['title']),
			'body' => $body,
			'markupLanguage' => (int)$row['markup_language'],
			'createdTime' => (int)$row['created_time'],
			'updatedTime' => (int)$row['user_updated_time'] ?: (int)$row['updated_time'],
			'isTodo' => (bool)$row['is_todo'],
			'todoCompleted' => (int)$row['todo_completed'],
			'todoDue' => (int)$row['todo_due'],
			'isConflict' => (bool)$row['is_conflict'],
			'tags' => $this->tagsForNote($userId, $noteId),
			'resources' => (object)$resources,
			'linkedNotes' => (object)$linkedNotes,
		];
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
			$tags[] = ['id' => $row['item_id'], 'title' => $this->dec($row['title'])];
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

	/** @return array<string, int> */
	private function countGrouped(string $userId, int $type, string $column): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select($column)
			->selectAlias($qb->func()->count('*'), 'n')
			->from(self::TABLE)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('item_type', $qb->createNamedParameter($type, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('deleted_time', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
			->groupBy($column);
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
			->andWhere($qb->expr()->eq('deleted_time', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)));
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

	private function excerpt(string $body): string {
		$body = html_entity_decode($body, ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$text = preg_replace('/!?\[([^\]]*)\]\([^)]*\)/', '$1', $body) ?? $body;
		$text = preg_replace('/<[^>]+>|[#*_`>~|-]{1,}/', ' ', $text) ?? $text;
		$text = trim(preg_replace('/\s+/', ' ', $text) ?? $text);
		return mb_substr($text, 0, 140);
	}
}
