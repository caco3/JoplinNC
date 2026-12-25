<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Service;

/**
 * Parses Joplin's sync item format, mirroring BaseItem.unserialize() in
 * packages/lib/models/BaseItem.ts:
 *
 *   <title>
 *   <empty line>
 *   <body (notes only)>
 *   <empty line>
 *   key: value
 *   ...
 *   type_: 1
 */
class ItemParser {
	public const TYPE_NOTE = 1;
	public const TYPE_FOLDER = 2;
	public const TYPE_RESOURCE = 4;
	public const TYPE_TAG = 5;
	public const TYPE_NOTE_TAG = 6;
	public const TYPE_REVISION = 13;

	/** Item types JoplinNC keeps in its database. */
	public const STORED_TYPES = [self::TYPE_NOTE, self::TYPE_FOLDER, self::TYPE_RESOURCE, self::TYPE_TAG, self::TYPE_NOTE_TAG, self::TYPE_REVISION];

	private const TIME_FIELDS = ['created_time', 'updated_time', 'user_created_time', 'user_updated_time'];

	/** Written as JSON string literals (revisions). */
	public const JSON_FIELDS = ['title_diff', 'body_diff'];

	/**
	 * @return array<string, mixed> properties, plus "title" and (for notes) "body"
	 * @throws \InvalidArgumentException on malformed content
	 */
	public function parse(string $content): array {
		// Like BaseItem.unserialize(): split on \n only and trim only the property lines, so a body
		// with Windows line endings (\r\n) keeps them and is written back unchanged.
		$lines = explode("\n", $content);
		$props = [];
		$bodyLines = [];

		for ($i = count($lines) - 1; $i >= 0; $i--) {
			$line = trim($lines[$i]);
			if ($line === '') {
				$bodyLines = array_slice($lines, 0, $i);
				break;
			}
			$p = strpos($line, ':');
			if ($p === false) {
				throw new \InvalidArgumentException('Invalid property line in Joplin item');
			}
			$key = trim(substr($line, 0, $p));
			$props[$key] = trim(substr($line, $p + 1));
		}

		// Read bottom-up; restore the original order so the item can be written back unchanged.
		$props = array_reverse($props, true);

		if (!isset($props['type_']) || $props['type_'] === '') {
			throw new \InvalidArgumentException('Joplin item without type_');
		}
		$type = (int)$props['type_'];

		$item = [];
		foreach ($props as $key => $value) {
			if (in_array($key, self::JSON_FIELDS, true) && $value !== '') {
				// Revision diffs are JSON strings in the file (BaseItem.unserialize_format()).
				$value = json_decode($value);
				if (!is_string($value)) {
					throw new \InvalidArgumentException('Invalid ' . $key . ' in Joplin item');
				}
			}
			$item[$key] = $this->unescape($key, $value);
		}
		$item['type_'] = $type;

		if ($bodyLines !== []) {
			$titleLines = array_splice($bodyLines, 0, 2);
			$item['title'] = $titleLines[0];
		} else {
			$item['title'] = '';
		}
		if ($type === self::TYPE_NOTE) {
			$item['body'] = implode("\n", $bodyLines);
		}

		$id = (string)($item['id'] ?? '');
		if (!preg_match('/^[a-f0-9]{32}$/i', $id)) {
			throw new \InvalidArgumentException('Joplin item with invalid id');
		}
		$item['id'] = strtolower($id);

		foreach (self::TIME_FIELDS as $field) {
			if (array_key_exists($field, $item)) {
				$item[$field] = $this->parseTime((string)$item[$field]);
			}
		}
		return $item;
	}

	/** "2024-01-02T10:11:12.345Z" → milliseconds since epoch (0 if empty). */
	public function parseTime(string $value): int {
		if ($value === '') {
			return 0;
		}
		if (ctype_digit($value)) {
			return (int)$value;
		}
		$dt = \DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s.v\Z', $value, new \DateTimeZone('UTC'))
			?: \DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s\Z', $value, new \DateTimeZone('UTC'));
		if ($dt === false) {
			$ts = strtotime($value);
			return $ts === false ? 0 : $ts * 1000;
		}
		// Not format('Uv'): before 1970 the milliseconds count up from a negative second.
		return $dt->getTimestamp() * 1000 + (int)$dt->format('v');
	}

	private function unescape(string $key, string $value): string {
		if (str_ends_with($key, '_')) {
			return $value; // private property, e.g. type_
		}
		// Same replacement order as BaseItem.unserialize_format()
		$value = str_replace('\n', "\n", $value);
		$value = str_replace('\r', "\r", $value);
		$value = str_replace("\\\n", '\n', $value);
		return str_replace("\\\r", '\r', $value);
	}
}
