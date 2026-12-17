<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Service;

/**
 * The metadata part of Joplin note revisions (everything except title and body), following
 * packages/lib/models/Revision.ts and RevisionService.noteMetadata_(). Title and body diffs
 * are made and applied in the browser with the same diff library Joplin uses.
 */
class RevisionMetadata {
	private const EXCLUDED = ['type_', 'title', 'body', 'created_time', 'updated_time', 'encryption_applied',
		'encryption_cipher_text', 'is_conflict', 'user_data'];

	/** Note properties that Joplin's database returns as numbers. */
	private const NUMERIC = ['latitude', 'longitude', 'altitude', 'is_todo', 'todo_due', 'todo_completed', 'order',
		'user_created_time', 'user_updated_time', 'markup_language', 'is_shared', 'deleted_time', 'is_locked'];

	/** Same as RevisionService.noteMetadata_() for a parsed note item. */
	public static function ofNote(array $note): array {
		$md = [];
		foreach ($note as $key => $value) {
			if (in_array($key, self::EXCLUDED, true)) {
				continue;
			}
			$md[$key] = in_array($key, self::NUMERIC, true) ? self::number($value) : $value;
		}
		if (($note['user_updated_time'] ?? null) == ($note['updated_time'] ?? null)) {
			unset($md['user_updated_time']);
		}
		if (($note['user_created_time'] ?? null) == ($note['created_time'] ?? null)) {
			unset($md['user_created_time']);
		}
		return $md;
	}

	/** Revision.applyObjectPatch() */
	public static function apply(array $object, string $patch): array {
		$parsed = json_decode(str_replace(["\n", "\r"], '', $patch), true);
		if (!is_array($parsed)) {
			throw new \InvalidArgumentException('Invalid revision metadata');
		}
		foreach ((array)($parsed['new'] ?? []) as $key => $value) {
			$object[$key] = $value;
		}
		foreach ((array)($parsed['deleted'] ?? []) as $key) {
			unset($object[$key]);
		}
		return $object;
	}

	/** Revision.createObjectPatch() */
	public static function diff(array $old, array $new): string {
		$out = ['new' => new \stdClass(), 'deleted' => []];
		foreach ($new as $key => $value) {
			if (array_key_exists($key, $old) && self::same($old[$key], $value)) {
				continue;
			}
			$out['new']->{$key} = $value;
		}
		foreach ($old as $key => $value) {
			if (!array_key_exists($key, $new)) {
				$out['deleted'][] = (string)$key;
			}
		}
		return json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
	}

	public static function isEmpty(string $patch): bool {
		$parsed = json_decode($patch, true);
		return empty($parsed['new']) && empty($parsed['deleted']);
	}

	/**
	 * Metadata of a revision: the patches of its ancestors applied in order, like
	 * Revision.mergeDiffs(). $revisions as ItemRepository::revisions() returns them.
	 */
	public static function merged(array $revisions, string $revisionId): array {
		$index = null;
		foreach ($revisions as $i => $rev) {
			if ($rev['id'] === $revisionId) {
				$index = $i;
			}
		}
		if ($index === null) {
			throw new \InvalidArgumentException('Unknown revision');
		}
		$chain = [$index];
		$parentId = $revisions[$index]['parentId'];
		for ($i = $index - 1; $i >= 0; $i--) {
			if ($revisions[$i]['id'] !== $parentId) {
				continue;
			}
			$chain[] = $i;
			$parentId = $revisions[$i]['parentId'];
		}
		$md = [];
		foreach (array_reverse($chain) as $i) {
			if ($revisions[$i]['encrypted']) {
				throw new \InvalidArgumentException('Encrypted revision');
			}
			$md = self::apply($md, $revisions[$i]['metadataDiff'] !== '' ? $revisions[$i]['metadataDiff'] : '{}');
		}
		return $md;
	}

	/**
	 * Checks a text patch made by diff-match-patch (Revision.createTextPatch(), a JSON list)
	 * and returns it in the form Joplin writes.
	 */
	public static function textPatch(string $patch): string {
		$parsed = json_decode($patch, true);
		if (!str_starts_with(ltrim($patch), '[') || !is_array($parsed) || !array_is_list($parsed)) {
			throw new \InvalidArgumentException('Invalid text patch');
		}
		foreach ($parsed as $p) {
			if (!is_array($p) || !isset($p['diffs']) || !is_array($p['diffs'])) {
				throw new \InvalidArgumentException('Invalid text patch');
			}
			foreach ($p['diffs'] as $d) {
				if (!is_array($d) || count($d) !== 2 || !in_array($d[0] ?? null, [-1, 0, 1], true) || !is_string($d[1] ?? null)) {
					throw new \InvalidArgumentException('Invalid text patch');
				}
			}
		}
		return json_encode($parsed, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
	}

	private static function same(mixed $a, mixed $b): bool {
		if (is_numeric($a) && is_numeric($b) && !is_string($a) && !is_string($b)) {
			return $a == $b;
		}
		return $a === $b;
	}

	private static function number(mixed $value): int|float|string {
		if (is_int($value) || is_float($value)) {
			return $value;
		}
		if (!is_numeric($value)) {
			return (string)$value;
		}
		$n = $value + 0;
		return is_float($n) && floor($n) === $n && abs($n) < 2 ** 53 ? (int)$n : $n;
	}
}
