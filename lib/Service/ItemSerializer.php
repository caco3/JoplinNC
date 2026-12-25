<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Service;

/**
 * Writes Joplin's sync item format, mirroring BaseItem.serialize() and
 * BaseItem.serialize_format() in packages/lib/models/BaseItem.ts.
 * The inverse of ItemParser: serialize(parse($x)) === $x for items written by Joplin.
 */
class ItemSerializer {
	private const TIME_FIELDS = ['created_time', 'updated_time', 'sync_time', 'user_updated_time', 'user_created_time'];

	/**
	 * Property order of new items, as Joplin 3.x writes them (Note/Folder/Tag/NoteTag.fieldNames()).
	 * Existing items keep the order they were received in.
	 */
	public const FIELDS = [
		ItemParser::TYPE_NOTE => [
			'id', 'parent_id', 'created_time', 'updated_time', 'is_conflict', 'latitude', 'longitude', 'altitude',
			'author', 'source_url', 'is_todo', 'todo_due', 'todo_completed', 'source', 'source_application',
			'application_data', 'order', 'user_created_time', 'user_updated_time', 'encryption_cipher_text',
			'encryption_applied', 'markup_language', 'is_shared', 'share_id', 'conflict_original_id', 'master_key_id',
			'user_data', 'deleted_time', 'is_locked', 'extracted_resource_ids',
		],
		ItemParser::TYPE_FOLDER => [
			'id', 'created_time', 'updated_time', 'user_created_time', 'user_updated_time', 'encryption_cipher_text',
			'encryption_applied', 'parent_id', 'is_shared', 'share_id', 'master_key_id', 'icon', 'user_data', 'deleted_time',
		],
		ItemParser::TYPE_RESOURCE => [
			'id', 'mime', 'filename', 'created_time', 'updated_time', 'user_created_time', 'user_updated_time',
			'file_extension', 'encryption_cipher_text', 'encryption_applied', 'encryption_blob_encrypted', 'size',
			'is_shared', 'share_id', 'master_key_id', 'user_data', 'blob_updated_time', 'ocr_text', 'ocr_details',
			'ocr_status', 'ocr_error', 'ocr_driver_id', 'is_locked',
		],
		ItemParser::TYPE_TAG => [
			'id', 'created_time', 'updated_time', 'user_created_time', 'user_updated_time', 'encryption_cipher_text',
			'encryption_applied', 'is_shared', 'parent_id', 'user_data',
		],
		ItemParser::TYPE_NOTE_TAG => [
			'id', 'note_id', 'tag_id', 'created_time', 'updated_time', 'user_created_time', 'user_updated_time',
			'encryption_cipher_text', 'encryption_applied', 'is_shared',
		],
		ItemParser::TYPE_REVISION => [
			'id', 'parent_id', 'item_type', 'item_id', 'item_updated_time', 'title_diff', 'body_diff', 'metadata_diff',
			'encryption_cipher_text', 'encryption_applied', 'updated_time', 'created_time', 'is_locked',
		],
	];

	/** Values of a new note's properties that are not empty or 0. */
	public const NOTE_DEFAULTS = [
		'latitude' => '0.00000000',
		'longitude' => '0.00000000',
		'altitude' => '0.0000',
		'source' => 'joplinnc',
		'source_application' => 'net.cozic.joplinnc',
		'markup_language' => 1,
	];

	/**
	 * @param array<string, mixed> $item parsed item (as from ItemParser), with title/body and type_
	 */
	public function serialize(array $item): string {
		$type = (int)$item['type_'];
		$parts = [];
		// Note-tag links and revisions have no title field.
		if (array_key_exists('title', $item) && !in_array($type, [ItemParser::TYPE_NOTE_TAG, ItemParser::TYPE_REVISION], true)) {
			$parts[] = (string)$item['title'];
		}
		if ($type === ItemParser::TYPE_NOTE && (string)($item['body'] ?? '') !== '') {
			$parts[] = (string)$item['body'];
		}
		$props = [];
		foreach ($item as $key => $value) {
			if ($key === 'title' || $key === 'body' || $key === 'type_') {
				continue;
			}
			$props[] = $key . ': ' . $this->format($key, $value);
		}
		$props[] = 'type_: ' . $type;
		$parts[] = implode("\n", $props);
		return implode("\n\n", $parts);
	}

	/**
	 * A complete new item of the given type: every Joplin property in Joplin's order, then $values.
	 * @param array<string, mixed> $values
	 */
	public function newItem(int $type, array $values): array {
		$item = $type === ItemParser::TYPE_NOTE_TAG ? [] : ['title' => ''];
		if ($type === ItemParser::TYPE_NOTE) {
			$item['body'] = '';
		}
		foreach (self::FIELDS[$type] as $field) {
			$item[$field] = $type === ItemParser::TYPE_NOTE ? (self::NOTE_DEFAULTS[$field] ?? '') : '';
		}
		foreach ($values as $key => $value) {
			$item[$key] = $value;
		}
		foreach (['is_conflict', 'is_todo', 'todo_due', 'todo_completed', 'encryption_applied', 'is_shared', 'deleted_time', 'order',
			'encryption_blob_encrypted', 'size', 'blob_updated_time', 'ocr_status', 'is_locked', 'item_type', 'item_updated_time'] as $intField) {
			if (array_key_exists($intField, $item) && $item[$intField] === '') {
				$item[$intField] = 0;
			}
		}
		$item['type_'] = $type;
		return $item;
	}

	/**
	 * The item as uploaded to an encrypted target (BaseItem.serializeForSync()): all properties
	 * empty except ids and times, the rest is in encryption_cipher_text.
	 */
	public function encryptedItem(array $item, string $cipherText): array {
		$type = (int)$item['type_'];
		$keep = ['id', 'note_id', 'tag_id', 'parent_id', 'share_id', 'updated_time', 'deleted_time', 'is_locked', 'extracted_resource_ids'];
		$out = [];
		foreach (self::FIELDS[$type] as $field) {
			$out[$field] = in_array($field, $keep, true) && array_key_exists($field, $item) ? $item[$field] : '';
		}
		$out['encryption_cipher_text'] = $cipherText;
		$out['encryption_applied'] = 1;
		$out['type_'] = $type;
		return $out;
	}

	/** Same as BaseItem.serialize_format(). */
	private function format(string $key, mixed $value): string {
		if (in_array($key, self::TIME_FIELDS, true)) {
			$ms = (int)$value;
			if ($ms === 0) {
				return '';
			}
			// Rounded down, so that the milliseconds stay positive before 1970 too.
			$seconds = (int)floor($ms / 1000);
			$value = gmdate('Y-m-d\TH:i:s', $seconds) . sprintf('.%03dZ', $ms - $seconds * 1000);
		} elseif (in_array($key, ItemParser::JSON_FIELDS, true)) {
			if ($value === null || $value === '') {
				return '';
			}
			// Like JSON.stringify() of a string.
			$value = json_encode((string)$value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
				| JSON_UNESCAPED_LINE_TERMINATORS | JSON_THROW_ON_ERROR);
		} elseif ($value === null) {
			$value = '';
		} elseif (is_bool($value)) {
			$value = $value ? '1' : '0';
		} else {
			$value = (string)$value;
		}
		$value = str_replace('\n', '\\\\n', $value);
		$value = str_replace('\r', '\\\\r', $value);
		$value = str_replace("\n", '\n', $value);
		return str_replace("\r", '\r', $value);
	}
}
