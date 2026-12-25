<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Service;

use OCA\JoplinNC\Db\ItemRepository;

/** Contents of attachments: from the cache on this server or the sync target, decrypted. */
class AttachmentService {
	public function __construct(
		private ClientFactory $clients,
		private ResourceCache $cache,
		private ItemRepository $items,
		private E2eeService $e2ee,
	) {
	}

	/**
	 * @param array $row of the attachment, from ItemRepository::find()
	 * @param bool $keep store it in the cache if it is not there yet
	 * @return string|null null: not on the sync target
	 * @throws JoplinServerException the sync target does not answer
	 * @throws JoplinCryptoException encrypted, and the notes are locked
	 */
	public function content(string $userId, array $row, bool $keep = true): ?string {
		$id = (string)$row['item_id'];
		$content = $this->cache->get($userId, $id);
		if ($content === null) {
			$client = $this->clients->forUser($userId);
			$content = $this->clients->withRetry($userId, $client, fn (SyncTarget $c) => $c->getItemContent('.resource/' . $id));
			if ($content === null) {
				return null;
			}
			if ($keep) {
				$this->cache->put($userId, $id, $content);
			}
		}
		// The cache keeps the blob as stored on the sync target, i.e. encrypted.
		return empty($this->items->meta($row)['encryption_blob_encrypted']) ? $content : $this->e2ee->decryptFile($userId, $content);
	}
}
