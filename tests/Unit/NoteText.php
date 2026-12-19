<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Tests\Unit;

/** Builds Joplin sync items (invented notes) for the tests. */
final class NoteText {
	public static function id(string $c): string {
		return str_repeat($c, 32);
	}

	public static function time(int $ms): string {
		return gmdate('Y-m-d\TH:i:s', intdiv($ms, 1000)) . sprintf('.%03dZ', $ms % 1000);
	}

	/** A note as stored on the sync target. */
	public static function note(string $id, string $title, int $updatedMs, string $body = '', string $parentId = ''): string {
		$time = self::time($updatedMs);
		$body = $body === '' ? "Body of $title" : $body;
		$parentId = $parentId === '' ? self::id('f') : $parentId;
		return "$title\n\n$body\n\nid: $id\nparent_id: $parentId\ncreated_time: $time\nupdated_time: $time\n"
			. "is_conflict: 0\nlatitude: 0.00000000\nlongitude: 0.00000000\naltitude: 0.0000\nauthor: \nsource_url: \nis_todo: 0\n"
			. "todo_due: 0\ntodo_completed: 0\nsource: joplin\nsource_application: net.cozic.joplin-desktop\napplication_data: \n"
			. "order: 0\nuser_created_time: $time\nuser_updated_time: $time\nencryption_cipher_text: \nencryption_applied: 0\n"
			. "markup_language: 1\nis_shared: 0\nshare_id: \nconflict_original_id: \nmaster_key_id: \nuser_data: \ndeleted_time: 0\ntype_: 1";
	}
}
