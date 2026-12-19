<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Service;

use OCP\Files\IAppData;
use OCP\Files\NotFoundException;

/**
 * Per-user state of the sync kept in the app data folder (too large for user preferences):
 * the listing of a file-based sync target from the last sync (item name => ETag), and the
 * ids seen so far by a full re-read of a Joplin Server (see SyncService, mark and sweep).
 */
class TargetState {
	public function __construct(
		private IAppData $appData,
	) {
	}

	/** @return array<string, string> */
	public function load(string $userId): array {
		return $this->read($this->fileName($userId, 'webdav'));
	}

	/** @param array<string, string> $state */
	public function save(string $userId, array $state): void {
		$this->write($this->fileName($userId, 'webdav'), $state);
	}

	/** @return array<string, true> ids seen by the full re-read in progress */
	public function loadSeen(string $userId): array {
		return array_map(fn () => true, $this->read($this->fileName($userId, 'seen')));
	}

	/** @param array<string, true> $ids */
	public function saveSeen(string $userId, array $ids): void {
		$this->write($this->fileName($userId, 'seen'), array_map(fn () => '1', $ids));
	}

	public function clearSeen(string $userId): void {
		$this->delete($this->fileName($userId, 'seen'));
	}

	/** Forgets all of it. */
	public function clear(string $userId): void {
		$this->delete($this->fileName($userId, 'webdav'));
		$this->clearSeen($userId);
	}

	/** @return array<string, string> */
	private function read(string $name): array {
		try {
			$data = json_decode($this->appData->getFolder('state')->getFile($name)->getContent(), true);
			return is_array($data) ? array_map('strval', $data) : [];
		} catch (NotFoundException) {
			return [];
		}
	}

	private function write(string $name, array $data): void {
		try {
			$folder = $this->appData->getFolder('state');
		} catch (NotFoundException) {
			$folder = $this->appData->newFolder('state');
		}
		// ETags come from the server: an odd byte in one must not break the sync for good.
		$json = json_encode((object)$data, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
		try {
			$folder->getFile($name)->putContent($json);
		} catch (NotFoundException) {
			$folder->newFile($name, $json);
		}
	}

	private function delete(string $name): void {
		try {
			$this->appData->getFolder('state')->getFile($name)->delete();
		} catch (NotFoundException) {
		}
	}

	private function fileName(string $userId, string $kind): string {
		return $kind . '-' . md5($userId) . '.json';
	}
}
