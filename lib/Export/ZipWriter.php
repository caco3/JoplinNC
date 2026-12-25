<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Export;

/**
 * Writes a ZIP archive piece by piece, so that it can be sent while it is made: any number of
 * files and any total size (ZIP64 where needed), each file below 4 GB.
 */
class ZipWriter {
	private const LIMIT32 = 0xFFFFFFFF;

	private int $offset = 0;
	private int $count = 0;
	private string $directory = '';

	/**
	 * One file. $name: UTF-8 with "/"; $time: seconds; $pack: worth compressing.
	 * @return list<string> its bytes, in parts so that a large file is not copied
	 */
	public function file(string $name, string $content, int $time, bool $pack = true): array {
		$packed = $pack ? gzdeflate($content) : false;
		$method = $packed === false ? 0 : 8;
		$data = $packed === false ? $content : $packed;
		// Version 2.0, UTF-8 name, method, DOS time, checksum, sizes: the same in both headers.
		$common = pack('vvvVVVV', 20, 0x0800, $method, self::dosTime($time), crc32($content), strlen($data), strlen($content));

		$zip64 = $this->offset >= self::LIMIT32 ? pack('vvP', 1, 8, $this->offset) : '';
		$this->directory .= "PK\x01\x02" . pack('v', 45) . $common . pack('vvvvvVV', strlen($name), strlen($zip64), 0, 0, 0, 0,
			min($this->offset, self::LIMIT32)) . $name . $zip64;
		$this->count++;

		$header = "PK\x03\x04" . $common . pack('vv', strlen($name), 0) . $name;
		$this->offset += strlen($header) + strlen($data);
		return [$header, $data];
	}

	/** The table of contents, at the end of the archive. */
	public function end(): string {
		$size = strlen($this->directory);
		$out = $this->directory;
		if ($this->count >= 0xFFFF || $this->offset >= self::LIMIT32 || $size >= self::LIMIT32) {
			$out .= "PK\x06\x06" . pack('PvvVVPPPP', 44, 45, 45, 0, 0, $this->count, $this->count, $size, $this->offset)
				. "PK\x06\x07" . pack('VPV', 0, $this->offset + $size, 1);
		}
		$count = min($this->count, 0xFFFF);
		return $out . "PK\x05\x06" . pack('vvvvVVv', 0, 0, $count, $count, min($size, self::LIMIT32), min($this->offset, self::LIMIT32), 0);
	}

	private static function dosTime(int $time): int {
		[$year, $month, $day, $hour, $minute, $second] = array_map('intval', explode(' ', gmdate('Y n j G i s', $time)));
		if ($year < 1980 || $year > 2107) {
			return 1 << 21 | 1 << 16; // 1 January 1980
		}
		return ($year - 1980) << 25 | $month << 21 | $day << 16 | $hour << 11 | $minute << 5 | $second >> 1;
	}
}
