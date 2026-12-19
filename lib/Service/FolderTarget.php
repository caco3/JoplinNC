<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Service;

/**
 * A sync target that is a plain folder of files (WebDAV, or a folder in the same Nextcloud):
 * no delta API, changes are found by listing the folder and comparing ETags.
 */
interface FolderTarget extends SyncTarget {
	/**
	 * Files directly in the sync folder (sub-folders such as .resource/ are left out).
	 * @return array<string, array{etag: string, modified: int}> name => version
	 * @throws JoplinServerException
	 */
	public function listRoot(): array;

	/**
	 * @param list<string> $names
	 * @return array<string, ?string> name => content (null if missing)
	 * @throws JoplinServerException
	 */
	public function getMany(array $names): array;
}
