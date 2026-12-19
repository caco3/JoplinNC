<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Service;

/**
 * Upper bound for anything read from a sync target. Every user can choose the server, so a
 * server that sends gigabytes must not exhaust the memory of the background job (a fatal error
 * there would stop the sync of all users after this one).
 */
final class DownloadLimit {
	/** Joplin Server refuses items above 200 MB by default; attachments are the largest items. */
	public const MAX_BYTES = 250 * 1024 * 1024;

	public const MESSAGE = 'The sync target sent more than 250 MB for one item.';

	/** Guzzle option that aborts a download above MAX_BYTES (announced or actually received). */
	public static function guzzleOptions(): array {
		return [
			'progress' => static function ($total, $downloaded): void {
				if ($total > self::MAX_BYTES || $downloaded > self::MAX_BYTES) {
					throw new \RuntimeException(self::MESSAGE);
				}
			},
		];
	}

	/** @throws JoplinServerException */
	public static function check(int|float|false $size): void {
		if ($size !== false && $size > self::MAX_BYTES) {
			throw new JoplinServerException(self::MESSAGE);
		}
	}
}
