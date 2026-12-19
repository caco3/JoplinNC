<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Service;

/**
 * A Joplin sync target: Joplin Server, or a WebDAV folder (e.g. Nextcloud) in Joplin's sync layout:
 *   <id>.md        sync items
 *   .resource/<id> attachment blobs
 *   info.json      sync target metadata
 * Item names are relative to the target root.
 */
interface SyncTarget {
	public const KIND_JOPLIN_SERVER = 'joplinserver';
	public const KIND_WEBDAV = 'webdav';
	/** The Joplin sync folder in the user's own Nextcloud files (NextcloudFolderClient). */
	public const KIND_FOLDER = 'folder';

	public function kind(): string;

	/**
	 * Sync target metadata (sync version, encryption, minimum app version), or null if no Joplin
	 * client has initialised the target yet.
	 * @throws JoplinServerException
	 */
	public function getInfo(): ?array;

	/** Raw content of an item, or null if it does not exist. @throws JoplinServerException */
	public function getItemContent(string $name): ?string;

	/** @throws JoplinServerException */
	public function putItemContent(string $name, string $content): void;

	/** Deleting a missing item is not an error. @throws JoplinServerException */
	public function deleteItem(string $name): void;

	/**
	 * Joplin sync lock. Only Joplin Server has a lock API; Joplin 3.x does not lock file-based targets.
	 * @throws JoplinServerException
	 */
	public function acquireLock(int $type, int $clientType, string $clientId): array;

	public function releaseLock(int $type, int $clientType, string $clientId): void;
}
