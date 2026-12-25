<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Export;

/** Notes as Markdown files: safe file names and the YAML front matter of Joplin's "MD + front matter" export. */
class MarkdownFile {
	/** Like Joplin: long paths are a problem on Windows; the full title is in the front matter. */
	private const MAX_NAME = 50;

	/**
	 * A file or folder name for a title that works on every system and in links, and is not in
	 * $taken yet (lower-case names in the same folder); it is added there.
	 * @param array<string, true> $taken
	 */
	public static function name(string $title, string $extension, array &$taken): string {
		$name = preg_replace('/[\x00-\x1f\x7f:*?"<>|\/\\\\#%\[\]]/u', '_', $title) ?? '';
		$name = rtrim(mb_substr(ltrim($name), 0, self::MAX_NAME), ' .');
		if (str_starts_with($name, '.')) {
			$name = '_' . substr($name, 1); // a hidden file, which programs (and an import) skip
		}
		if ($name === '') {
			$name = 'Untitled';
		} elseif (preg_match('/^(con|prn|aux|nul|com\d|lpt\d)$/i', $name)) {
			$name = '_' . $name;
		}
		for ($n = 1, $unique = $name; isset($taken[mb_strtolower($unique . $extension)]); $n++) {
			$unique = $name . '-' . $n;
		}
		$taken[mb_strtolower($unique . $extension)] = true;
		return $unique . $extension;
	}

	/** A path as the target of a Markdown link. */
	public static function link(string $path): string {
		return strtr($path, [' ' => '%20', '(' => '%28', ')' => '%29']);
	}

	/**
	 * @param array<string, mixed> $note Joplin's properties
	 * @param list<string> $tags titles
	 */
	public static function content(array $note, array $tags): string {
		$date = fn (string $key) => (int)($note[$key] ?? 0) === 0 ? '' : gmdate('Y-m-d H:i:s\Z', (int)floor($note[$key] / 1000));
		$lines = [
			'title' => self::yaml((string)$note['title']),
			'updated' => $date('user_updated_time'),
			'created' => $date('user_created_time'),
			'source' => self::yaml((string)($note['source_url'] ?? '')),
			'author' => self::yaml((string)($note['author'] ?? '')),
		];
		if ((float)($note['latitude'] ?? 0) !== 0.0 || (float)($note['longitude'] ?? 0) !== 0.0 || (float)($note['altitude'] ?? 0) !== 0.0) {
			foreach (['latitude', 'longitude', 'altitude'] as $key) {
				$lines[$key] = (string)$note[$key];
			}
		}
		if (!empty($note['is_todo'])) {
			$lines['completed?'] = empty($note['todo_completed']) ? 'no' : 'yes';
			$lines['due'] = $date('todo_due');
		}
		$out = "---\n";
		foreach (array_filter($lines, fn (string $value) => $value !== '') as $key => $value) {
			$out .= "$key: $value\n";
		}
		if ($tags !== []) {
			$out .= "tags:\n";
			foreach ($tags as $tag) {
				$out .= '  - ' . self::yaml($tag) . "\n";
			}
		}
		return $out . "---\n\n" . ($note['body'] ?? '');
	}

	/** A text as a YAML value on one line: as it is where that is unambiguous, otherwise in double quotes. */
	private static function yaml(string $text): string {
		if ($text === '' || (preg_match('/^[\p{L}\p{N}](?:[\p{L}\p{N}\p{M} _.,()\/+-]|:(?=\S))*(?<! )$/uD', $text)
			&& !preg_match('/^([\d.,:+ e-]+|true|false|yes|no|on|off|null)$/iD', $text))) {
			return $text;
		}
		// JSON strings are YAML strings.
		return json_encode($text, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
	}
}
