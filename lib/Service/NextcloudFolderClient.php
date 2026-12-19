<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Service;

use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\Lock\LockedException;

/**
 * The Joplin sync folder in the user's own Nextcloud files, read and written through Nextcloud's
 * file API: the same layout as Joplin's WebDAV/Nextcloud sync target, but without HTTP requests
 * and without a password. Only the files of the user the sync runs for can be reached.
 */
class NextcloudFolderClient implements FolderTarget {
	private ?Folder $folder = null;

	/**
	 * @param string $path folder in the user's files, e.g. /Joplin (see normalizePath())
	 */
	public function __construct(
		private IRootFolder $rootFolder,
		private string $userId,
		private string $path,
	) {
	}

	/**
	 * A folder path in the user's files: leading slash, no trailing slash, no "." or ".." parts.
	 * @throws \InvalidArgumentException
	 */
	public static function normalizePath(string $path): string {
		$parts = array_values(array_filter(explode('/', str_replace('\\', '/', trim($path))), fn ($p) => $p !== ''));
		if ($parts === []) {
			throw new \InvalidArgumentException('Please enter the folder Joplin syncs to, e.g. /Joplin');
		}
		foreach ($parts as $part) {
			if ($part === '.' || $part === '..' || preg_match('/[\x00-\x1f]/', $part)) {
				throw new \InvalidArgumentException('The folder name is not valid.');
			}
		}
		return '/' . implode('/', $parts);
	}

	public function kind(): string {
		return self::KIND_FOLDER;
	}

	public function getInfo(): ?array {
		$raw = $this->getItemContent('info.json');
		if ($raw === null) {
			return null;
		}
		$info = json_decode($raw, true);
		if (!is_array($info)) {
			throw new JoplinServerException('info.json in the sync folder is not valid JSON.');
		}
		return $info;
	}

	public function getItemContent(string $name): ?string {
		$file = $this->file($name);
		if ($file === null) {
			return null;
		}
		DownloadLimit::check($file->getSize());
		try {
			return $file->getContent();
		} catch (NotFoundException) {
			return null;
		} catch (NotPermittedException|LockedException $e) {
			throw new JoplinServerException('Cannot read ' . $name . ' in the sync folder: ' . $e->getMessage());
		}
	}

	public function getMany(array $names): array {
		$out = [];
		foreach ($names as $name) {
			$out[$name] = $this->getItemContent($name);
		}
		return $out;
	}

	public function putItemContent(string $name, string $content): void {
		self::checkName($name);
		try {
			$folder = $this->folder();
			$dir = dirname($name);
			if ($dir !== '.') {
				$folder = $folder->nodeExists($dir) ? $folder->get($dir) : $folder->newFolder($dir);
				if (!$folder instanceof Folder) {
					throw new JoplinServerException($dir . ' in the sync folder is not a folder.');
				}
			}
			$base = basename($name);
			if ($folder->nodeExists($base)) {
				$file = $folder->get($base);
				if (!$file instanceof File) {
					throw new JoplinServerException($name . ' in the sync folder is not a file.');
				}
				$file->putContent($content);
			} else {
				$folder->newFile($base, $content);
			}
		} catch (NotFoundException|NotPermittedException|LockedException $e) {
			throw new JoplinServerException('Cannot write ' . $name . ' in the sync folder: ' . $e->getMessage());
		}
	}

	public function deleteItem(string $name): void {
		$file = $this->file($name);
		if ($file === null) {
			return;
		}
		try {
			$file->delete();
		} catch (NotFoundException) {
		} catch (NotPermittedException|LockedException $e) {
			throw new JoplinServerException('Cannot delete ' . $name . ' in the sync folder: ' . $e->getMessage());
		}
	}

	/** Joplin 3.x does not lock file-based sync targets. */
	public function acquireLock(int $type, int $clientType, string $clientId): array {
		return [];
	}

	public function releaseLock(int $type, int $clientType, string $clientId): void {
	}

	public function listRoot(): array {
		$files = [];
		try {
			foreach ($this->folder()->getDirectoryListing() as $node) {
				if ($node instanceof File) {
					$files[$node->getName()] = ['etag' => $node->getEtag(), 'modified' => $node->getMTime()];
				}
			}
		} catch (NotFoundException|NotPermittedException $e) {
			throw new JoplinServerException('Cannot list the sync folder: ' . $e->getMessage());
		}
		return $files;
	}

	/** @throws JoplinServerException */
	private function folder(): Folder {
		if ($this->folder !== null) {
			return $this->folder;
		}
		try {
			$node = $this->rootFolder->getUserFolder($this->userId)->get(self::normalizePath($this->path));
		} catch (NotFoundException|NotPermittedException|\InvalidArgumentException) {
			throw new JoplinServerException('The folder ' . $this->path . ' was not found in your files.', 404);
		}
		if (!$node instanceof Folder) {
			throw new JoplinServerException($this->path . ' is not a folder.', 404);
		}
		return $this->folder = $node;
	}

	/** The file of a sync item, or null when it does not exist. */
	private function file(string $name): ?File {
		self::checkName($name);
		try {
			$node = $this->folder()->get($name);
		} catch (NotFoundException) {
			return null;
		} catch (NotPermittedException $e) {
			throw new JoplinServerException('Cannot read ' . $name . ' in the sync folder: ' . $e->getMessage());
		}
		return $node instanceof File ? $node : null;
	}

	/** Item names are fixed by Joplin's layout; anything else is refused. */
	private static function checkName(string $name): void {
		if (!preg_match('#^(info\.json|[a-f0-9]{32}\.md|\.resource/[a-f0-9]{32})$#i', $name)) {
			throw new JoplinServerException('Invalid item name: ' . $name);
		}
	}
}
