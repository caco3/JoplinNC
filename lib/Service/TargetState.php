<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Service;

use OCP\Files\IAppData;
use OCP\Files\NotFoundException;

/**
 * Per-user listing of a file-based sync target from the last sync (item name => ETag),
 * kept in the app data folder; too large for user preferences.
 */
class TargetState {
	public function __construct(
		private IAppData $appData,
	) {
	}

	/** @return array<string, string> */
	public function load(string $userId): array {
		try {
			$data = json_decode($this->appData->getFolder('state')->getFile($this->fileName($userId))->getContent(), true);
			return is_array($data) ? array_map('strval', $data) : [];
		} catch (NotFoundException) {
			return [];
		}
	}

	/** @param array<string, string> $state */
	public function save(string $userId, array $state): void {
		try {
			$folder = $this->appData->getFolder('state');
		} catch (NotFoundException) {
			$folder = $this->appData->newFolder('state');
		}
		$json = json_encode($state, JSON_THROW_ON_ERROR);
		try {
			$folder->getFile($this->fileName($userId))->putContent($json);
		} catch (NotFoundException) {
			$folder->newFile($this->fileName($userId), $json);
		}
	}

	public function clear(string $userId): void {
		try {
			$this->appData->getFolder('state')->getFile($this->fileName($userId))->delete();
		} catch (NotFoundException) {
		}
	}

	private function fileName(string $userId): string {
		return 'webdav-' . md5($userId) . '.json';
	}
}
