<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Export;

/** Writes a tar archive (ustar) piece by piece, so that it can be sent while it is made. */
class TarWriter {
	/**
	 * One file. $name: ASCII, up to 100 characters; $time: seconds.
	 * @return list<string> its bytes, in parts so that a large file is not copied
	 */
	public function file(string $name, string $content, int $time): array {
		$header = str_pad($name, 100, "\0")
			. "0000644\0" . "0000000\0" . "0000000\0"
			. sprintf("%011o\0", strlen($content)) . sprintf("%011o\0", max(0, $time))
			. '        ' // the checksum counts as spaces
			. '0' . str_repeat("\0", 100) . "ustar\0" . '00' . str_repeat("\0", 32 + 32 + 8 + 8 + 155 + 12);
		$header = substr_replace($header, sprintf("%06o\0 ", array_sum(unpack('C*', $header))), 148, 8);
		return [$header, $content, str_repeat("\0", (512 - strlen($content) % 512) % 512)];
	}

	public function end(): string {
		return str_repeat("\0", 1024);
	}
}
