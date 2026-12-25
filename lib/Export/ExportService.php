<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Export;

use OCA\JoplinNC\Db\ItemRepository;
use OCA\JoplinNC\Service\AttachmentService;
use OCA\JoplinNC\Service\ItemParser;
use OCA\JoplinNC\Service\ItemSerializer;
use OCA\JoplinNC\Service\JoplinCryptoException;
use OCA\JoplinNC\Service\JoplinServerException;

/**
 * Exports notebooks and notes with their attachments and tags, in two formats of the Joplin apps:
 * JEX (complete, for Joplin) and Markdown files with front matter in a ZIP archive (for anything
 * else). Made and sent piece by piece: only one note or attachment is in memory at a time.
 * Not exported, like in Joplin: the trash, conflict copies and the note history.
 */
class ExportService {
	/** File in the archive that lists what is missing in it. The browser looks for it (src/export.js). */
	public const PROBLEMS = 'not-exported.txt';

	private const UNREADABLE = 'Deleted or locked during the export: ';

	public function __construct(
		private ItemRepository $items,
		private ItemSerializer $serializer,
		private AttachmentService $attachments,
	) {
	}

	/**
	 * What to export: the given notes; or a notebook with everything in it; or everything.
	 * @param list<string> $noteIds
	 * @return array{folders: array<string, array>, notes: array<string, array{parentId: string, title: string, html: bool}>} by id
	 */
	public function select(string $userId, string $folderId = '', array $noteIds = []): array {
		$notes = $this->items->noteTitles($userId);
		if ($noteIds !== []) {
			return ['folders' => [], 'notes' => array_intersect_key($notes, array_flip($noteIds))];
		}
		$folders = array_column($this->items->folders($userId), null, 'id');
		if ($folderId === '') {
			return ['folders' => $folders, 'notes' => $notes];
		}
		$inside = array_filter($folders, function (array $folder) use ($folders, $folderId) {
			for ($depth = 0; $folder !== null && $depth < 100; $depth++) {
				if ($folder['id'] === $folderId) {
					return true;
				}
				$folder = $folders[$folder['parentId']] ?? null;
			}
			return false;
		});
		return ['folders' => $inside, 'notes' => array_filter($notes, fn (array $note) => isset($inside[$note['parentId']]))];
	}

	/**
	 * A JEX file: a tar archive of the items as Joplin serializes them, and the attachments.
	 * @param array{folders: array<string, array>, notes: array<string, array>} $selection from select()
	 * @param list<string> $problems what is known to be missing
	 * @return \Generator<string>
	 */
	public function jex(string $userId, array $selection, array $problems = []): \Generator {
		$tar = new TarWriter();
		foreach ($selection['folders'] as $id => $info) {
			$folder = $this->item($userId, (string)$id);
			if ($folder === null) {
				$problems[] = self::UNREADABLE . 'notebook ' . $info['title'];
				continue;
			}
			// The exported notebook is at the top; otherwise Joplin puts it into a new one.
			$folder['parent_id'] = isset($selection['folders'][$folder['parent_id'] ?? '']) ? $folder['parent_id'] : '';
			yield from $this->tarItem($tar, $folder);
		}
		$linked = [];
		foreach ($selection['notes'] as $id => $info) {
			$note = $this->item($userId, (string)$id);
			if ($note === null) {
				$problems[] = self::UNREADABLE . 'note ' . $info['title'];
				continue;
			}
			yield from $this->tarItem($tar, $note);
			$linked += $this->linkedIds($note);
		}
		foreach (array_keys($linked) as $id) {
			$resource = $this->resource($userId, (string)$id, $problems);
			if ($resource !== null) {
				[$item, $content] = $resource;
				unset($resource);
				$item['file_extension'] = self::extension($item) ?: 'bin'; // Joplin looks for <id>.<extension>
				yield from $this->tarItem($tar, $item);
				yield from $tar->file("resources/$id.{$item['file_extension']}", $content, time());
				unset($content); // before the next one is loaded
			}
		}
		$tags = [];
		foreach ($this->items->tagLinks($userId) as $link) {
			if (isset($selection['notes'][$link['noteId']]) && ($item = $this->item($userId, $link['id'])) !== null) {
				yield from $this->tarItem($tar, $item);
				$tags[$link['tagId']] = true;
			}
		}
		foreach (array_keys($tags) as $id) {
			if (($item = $this->item($userId, (string)$id)) !== null) {
				yield from $this->tarItem($tar, $item);
			} else {
				$problems[] = self::UNREADABLE . 'tag ' . $id;
			}
		}
		if ($problems !== []) {
			yield from $tar->file(self::PROBLEMS, implode("\n", $problems) . "\n", time());
		}
		yield $tar->end();
	}

	/**
	 * A ZIP archive with a folder per notebook, a Markdown (or HTML) file per note and the
	 * attachments in "_resources". Links between them are relative paths.
	 * @param array{folders: array<string, array>, notes: array<string, array>} $selection from select()
	 * @param list<string> $problems what is known to be missing
	 * @return \Generator<string>
	 */
	public function markdown(string $userId, array $selection, array $problems = []): \Generator {
		$zip = new ZipWriter();
		$taken = ['' => ['_resources' => true, self::PROBLEMS => true]]; // names used, by folder
		$folderPaths = [];
		$pathOf = function (string $id, int $depth = 0) use (&$pathOf, &$folderPaths, &$taken, $selection): string {
			$folder = $selection['folders'][$id] ?? null;
			if ($folder === null || $depth > 100) {
				return '';
			}
			if (!isset($folderPaths[$id])) {
				$parent = $pathOf($folder['parentId'], $depth + 1);
				$taken[$parent] ??= [];
				$folderPaths[$id] = $parent . MarkdownFile::name($folder['title'], '', $taken[$parent]) . '/';
			}
			return $folderPaths[$id];
		};
		foreach ($selection['folders'] as $id => $folder) {
			$path = $pathOf((string)$id);
			if ($folder['icon'] !== '') {
				yield from $zip->file($path . '_folder.yml', "icon:\n  type: emoji\n  emoji: {$folder['icon']}\n", time());
			}
		}
		$notePaths = [];
		foreach ($selection['notes'] as $id => $info) {
			$folder = $pathOf($info['parentId']);
			$taken[$folder] ??= [];
			$notePaths[$id] = $folder . MarkdownFile::name($info['title'], $info['html'] ? '.html' : '.md', $taken[$folder]);
		}

		$tagTitles = array_column($this->items->allTags($userId), 'title', 'id');
		$tags = [];
		foreach ($this->items->tagLinks($userId) as $link) {
			if (isset($notePaths[$link['noteId']], $tagTitles[$link['tagId']])) {
				$tags[$link['noteId']][] = $tagTitles[$link['tagId']];
			}
		}

		$resourcePaths = []; // '' for a link to nothing we know
		foreach ($notePaths as $id => $path) {
			$note = $this->item($userId, (string)$id);
			if ($note === null || !empty($note['is_locked'])) {
				$problems[] = ($note === null ? self::UNREADABLE . 'note ' : 'Locked note: ') . $path;
				continue;
			}
			$up = str_repeat('../', substr_count($path, '/'));
			$links = [];
			foreach (array_keys($this->linkedIds($note)) as $linkedId) {
				$linkedId = (string)$linkedId;
				$target = $notePaths[$linkedId] ?? $resourcePaths[$linkedId] ??= $this->resourcePath($userId, $linkedId, $taken);
				if ($target !== '') {
					$links[$linkedId] = MarkdownFile::link($up . $target);
				}
			}
			$note['body'] = preg_replace_callback('/:\/([a-f0-9]{32})/i', fn (array $m) => $links[strtolower($m[1])] ?? $m[0], $note['body']);
			$noteTags = $tags[$id] ?? [];
			sort($noteTags);
			yield from $zip->file($path, MarkdownFile::content($note, $noteTags), intdiv((int)($note['user_updated_time'] ?? 0), 1000));
		}
		foreach (array_filter($resourcePaths) as $id => $path) {
			$resource = $this->resource($userId, (string)$id, $problems);
			if ($resource !== null) {
				yield from $zip->file($path, $resource[1], time(), false);
				unset($resource); // before the next one is loaded
			}
		}
		if ($problems !== []) {
			yield from $zip->file(self::PROBLEMS, implode("\n", $problems) . "\n", time());
		}
		yield $zip->end();
	}

	/** An item in plain form; null when it is gone meanwhile, or cannot be decrypted (the notes were locked meanwhile). */
	private function item(string $userId, string $id): ?array {
		$row = $this->items->find($userId, $id);
		if ($row === null) {
			return null;
		}
		$item = $this->items->item($row);
		if (($item['id'] ?? '') !== $id) {
			return null;
		}
		// Decrypted here, and not part of a share or encrypted for whoever imports it.
		foreach (['encryption_applied' => 0, 'encryption_blob_encrypted' => 0, 'encryption_cipher_text' => '', 'master_key_id' => '',
			'is_shared' => 0, 'share_id' => ''] as $key => $value) {
			if (array_key_exists($key, $item)) {
				$item[$key] = $value;
			}
		}
		return $item;
	}

	/** @return list<string> */
	private function tarItem(TarWriter $tar, array $item): array {
		return $tar->file($item['id'] . '.md', $this->serializer->serialize($item), intdiv((int)($item['updated_time'] ?? 0), 1000));
	}

	/** @return array<string, true> ids of everything a note links to: attachments and other notes */
	private function linkedIds(array $note): array {
		// The text of a locked note cannot be read; it lists its attachments apart.
		$text = !empty($note['is_locked'])
			? preg_replace('/[a-f0-9]{32}/i', ':/$0', (string)($note['extracted_resource_ids'] ?? ''))
			: $note['body'];
		preg_match_all('/:\/([a-f0-9]{32})/i', $text, $m);
		return array_fill_keys(array_map('strtolower', $m[1]), true);
	}

	/** @return array{0: array, 1: string}|null the attachment and its content */
	private function resource(string $userId, string $id, array &$problems): ?array {
		$row = $this->items->find($userId, $id);
		if ($row === null || (int)$row['item_type'] !== ItemParser::TYPE_RESOURCE) {
			return null; // a link to another note
		}
		try {
			$content = $this->attachments->content($userId, $row, false);
			$error = 'not found on the sync target';
		} catch (JoplinServerException|JoplinCryptoException $e) {
			$content = null;
			$error = $e->getMessage();
		}
		if ($content === null) {
			$problems[] = "Attachment $id, " . $this->items->field($row, 'title') . ': ' . $error;
			return null;
		}
		$item = $this->item($userId, $id);
		if ($item === null) {
			$problems[] = self::UNREADABLE . 'attachment ' . $id;
			return null;
		}
		return [$item, $content];
	}

	/** Path in the ZIP archive for an attachment; '' if there is none with this id. */
	private function resourcePath(string $userId, string $id, array &$taken): string {
		$row = $this->items->find($userId, $id);
		if ($row === null || (int)$row['item_type'] !== ItemParser::TYPE_RESOURCE) {
			return '';
		}
		$item = $this->items->item($row);
		$extension = self::extension($item);
		$extension = $extension === '' ? '' : '.' . $extension;
		$name = (string)$item['title'];
		if ($extension !== '' && str_ends_with(strtolower($name), strtolower($extension))) {
			$name = substr($name, 0, -strlen($extension));
		}
		$taken['_resources/'] ??= [];
		return '_resources/' . MarkdownFile::name($name === '' ? $id : $name, $extension, $taken['_resources/']);
	}

	/** The file extension of an attachment, if it is one: it comes from the sync target like the title. */
	private static function extension(array $item): string {
		$extension = (string)($item['file_extension'] ?? '');
		return preg_match('/^[A-Za-z0-9]{1,10}$/D', $extension) ? $extension : '';
	}
}
