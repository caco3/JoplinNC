<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Service;

use OCP\Files\IAppData;
use OCP\Files\NotFoundException;
use OCP\Files\SimpleFS\ISimpleFolder;

/**
 * Server-side cache of attachment (resource) blobs in the app data folder,
 * one sub-folder per user. Nothing is cached in the browser.
 */
class ResourceCache {
	public function __construct(
		private IAppData $appData,
	) {
	}

	public function get(string $userId, string $resourceId): ?string {
		try {
			return $this->folder($userId)->getFile($resourceId)->getContent();
		} catch (NotFoundException) {
			return null;
		}
	}

	public function put(string $userId, string $resourceId, string $content): void {
		$folder = $this->folder($userId);
		try {
			$folder->getFile($resourceId)->putContent($content);
		} catch (NotFoundException) {
			$folder->newFile($resourceId, $content);
		}
	}

	public function invalidate(string $userId, string $resourceId): void {
		try {
			$this->folder($userId)->getFile($resourceId)->delete();
		} catch (NotFoundException) {
		}
	}

	public function clearUser(string $userId): void {
		try {
			$this->appData->getFolder($this->folderName($userId))->delete();
		} catch (NotFoundException) {
		}
	}

	private function folder(string $userId): ISimpleFolder {
		$name = $this->folderName($userId);
		try {
			return $this->appData->getFolder($name);
		} catch (NotFoundException) {
			return $this->appData->newFolder($name);
		}
	}

	private function folderName(string $userId): string {
		return 'resources-' . md5($userId);
	}
}
