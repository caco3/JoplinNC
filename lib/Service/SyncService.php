<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Service;

use OCA\JoplinNC\AppInfo\Application;
use OCA\JoplinNC\Db\ItemRepository;
use OCP\Config\IUserConfig;
use OCP\DB\Exception as DbException;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use Psr\Log\LoggerInterface;

/**
 * Sync from the sync target into the local item cache.
 *
 * Follows Joplin's Synchronizer for the "remote → local" step. Joplin Server: walk the
 * delta API from the stored cursor, fetch every changed item and apply deletions; the
 * cursor is saved after each page, so an interrupted sync continues where it stopped.
 * WebDAV: list the folder and fetch the files whose ETag changed since the last listing
 * (like Joplin's basicDelta, but with ETags instead of second-precision timestamps).
 *
 * A full re-read (first sync, SCAN_VERSION, resyncRequired, E2EE re-keying) only reports
 * what exists; items deleted meanwhile would stay. So it also sweeps: once the whole target
 * has been read, local items it did not contain are removed (except those changed locally
 * after the re-read began).
 */
class SyncService {
	private const LOCK_PREFIX = 'joplinnc/sync/';
	/**
	 * Raise to read all items again once after an update (see rescanIfOutdated()).
	 * 3: up to 0.11.0, a write conflict with end-to-end encryption could store the decrypted note as
	 * plain text; reading it again stores it sealed.
	 */
	private const SCAN_VERSION = 3;
	/**
	 * Changed by reset() and by E2EE re-keying. A sync that is running at that moment (the
	 * background job can run for minutes) notices it before its next write and stops.
	 */
	public const EPOCH = 'sync_epoch';
	/** Ids (JSON list) of items the database refused; tried again with every sync (see storeItem()). */
	private const REJECTED = 'rejected_items';
	/** Failures that say nothing about the item: the sync stops and is repeated. */
	private const DB_TROUBLE = [DbException::REASON_CONNECTION_LOST, DbException::REASON_DEADLOCK, DbException::REASON_LOCK_WAIT_TIMEOUT,
		DbException::REASON_DATABASE_OBJECT_NOT_FOUND, DbException::REASON_SERVER];
	/** More refused items than this in one sync: the database has a problem, not the items. */
	private const MAX_REJECTED = 20;
	/** Start (ms) of the full re-read of a Joplin Server in progress; empty when none. */
	private const SWEEP_SINCE = 'sweep_since';

	/** @var array<string, true> items to read again at the end of this sync (see applyItem()) */
	private array $deferred = [];
	/** @var array<string, true>|null items the database refused, null outside a sync */
	private ?array $rejected = null;

	public function __construct(
		private ClientFactory $clients,
		private ItemRepository $items,
		private ItemParser $parser,
		private ResourceCache $resourceCache,
		private IUserConfig $userConfig,
		private ILockingProvider $locking,
		private LoggerInterface $logger,
		private TargetState $targetState,
		private E2eeService $e2ee,
		private CredentialStore $credentials,
	) {
	}

	/**
	 * @param float|null $maxSeconds stop after the page during which this time ran out
	 * @return array{done: bool, changed: int, error: string, busy: bool}
	 */
	public function sync(string $userId, ?float $maxSeconds = null): array {
		$lock = self::LOCK_PREFIX . $userId;
		try {
			$this->locking->acquireLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
		} catch (LockedException) {
			return ['done' => false, 'changed' => 0, 'error' => '', 'busy' => true];
		}

		$started = microtime(true);
		$changed = 0;
		$done = false;
		$generation = $this->generation($userId);
		try {
			$client = $this->clients->forUser($userId);
			$this->rescanIfOutdated($userId);
			$this->e2ee->rememberInfo($userId, $this->clients->withRetry($userId, $client, fn (SyncTarget $c) => $c->getInfo()));
			$this->deferred = [];
			$this->rejected = [];
			$retried = $this->retryRejected($userId, $client, $generation);
			if ($client instanceof FolderTarget) {
				[$done, $changed] = $this->syncWebDav($userId, $client, $generation, $started, $maxSeconds);
			} else {
				[$done, $changed] = $this->syncJoplinServer($userId, $client, $generation, $started, $maxSeconds);
			}
			$changed += $retried + $this->rereadDeferred($userId, $client, $generation);
			// Items received before the user unlocked (e.g. by the background job).
			$this->ensureCurrent($userId, $generation);
			$this->e2ee->processPending($userId, $maxSeconds);
			$this->ensureCurrent($userId, $generation);

			$this->setState($userId, 'last_sync', (string)time());
			if ($done) {
				$this->setState($userId, 'last_success', (string)time());
			}
			$error = $this->rejected === [] ? '' : 'Some notes could not be stored in the Nextcloud database and are missing here. The Nextcloud log has the details.';
			$this->setState($userId, 'last_error', $error);
			return ['done' => $done, 'changed' => $changed, 'error' => $error, 'busy' => false];
		} catch (JoplinServerException $e) {
			$this->setState($userId, 'last_sync', (string)time());
			$this->setState($userId, 'last_error', $e->getMessage());
			return ['done' => false, 'changed' => $changed, 'error' => $e->getMessage(), 'busy' => false];
		} catch (SyncCancelledException) {
			// Disconnected, switched target or reset while this sync ran: what it stored since then
			// belongs to the old state. Start over (or, after a disconnect, leave nothing behind).
			$this->logger->info('JoplinNC: sync for ' . $userId . ' stopped: the connection changed meanwhile');
			$this->reset($userId);
			return ['done' => false, 'changed' => 0, 'error' => '', 'busy' => false];
		} finally {
			$this->rejected = null;
			$this->locking->releaseLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}

	/** @return array{0: bool, 1: int} done, changed */
	private function syncJoplinServer(string $userId, SyncTarget $client, string $generation, float $started, ?float $maxSeconds): array {
		$changed = 0;
		$done = false;
		$cursor = $this->getState($userId, 'cursor');
		if ($cursor === '') {
			$this->beginSweep($userId);
		}
		$seen = $this->getState($userId, self::SWEEP_SINCE) === '' ? null : $this->targetState->loadSeen($userId);
		while (true) {
			try {
				$page = $this->clients->withRetry($userId, $client, fn (SyncTarget $c) => $c->delta($cursor === '' ? null : $cursor));
			} catch (JoplinServerException $e) {
				if ($e->getErrorCode() !== 'resyncRequired' || $cursor === '') {
					throw $e;
				}
				// The server can no longer answer from this cursor: start over.
				$this->logger->info('JoplinNC: resync required for ' . $userId);
				$cursor = '';
				$this->beginSweep($userId);
				$seen = [];
				continue;
			}

			$changed += $this->applyPage($userId, $client, $generation, $page['items']);
			$this->ensureCurrent($userId, $generation);
			if ($seen !== null) {
				foreach ($page['items'] as $d) {
					if (preg_match('/^([a-f0-9]{32})\.md$/i', (string)($d['item_name'] ?? ''), $m)) {
						$id = strtolower($m[1]);
						if ((int)($d['type'] ?? 0) === 3) {
							unset($seen[$id]);
						} else {
							$seen[$id] = true;
						}
					}
				}
				$this->targetState->saveSeen($userId, $seen);
			}
			$cursor = $page['cursor'];
			$this->setState($userId, 'cursor', $cursor);

			if (!$page['has_more']) {
				$done = true;
				if ($seen !== null) {
					$changed += $this->sweep($userId, $seen, (int)$this->getState($userId, self::SWEEP_SINCE), $generation);
					$this->setState($userId, self::SWEEP_SINCE, '');
					$this->targetState->clearSeen($userId);
				}
				break;
			}
			if ($maxSeconds !== null && microtime(true) - $started > $maxSeconds) {
				break;
			}
		}
		return [$done, $changed];
	}

	/** @return array{0: bool, 1: int} done, changed */
	private function syncWebDav(string $userId, FolderTarget $client, string $generation, float $started, ?float $maxSeconds): array {
		$listedAt = (int)(microtime(true) * 1000);
		$listing = $this->clients->withRetry($userId, $client, fn (FolderTarget $c) => $c->listRoot());
		$known = $this->targetState->load($userId);
		$changed = 0;

		if ($known === []) {
			// Full re-read: the listing is complete, so whatever it lacks is gone.
			$present = [];
			foreach (array_keys($listing) as $name) {
				if (preg_match('/^([a-f0-9]{32})\.md$/i', $name, $m)) {
					$present[strtolower($m[1])] = true;
				}
			}
			$changed += $this->sweep($userId, $present, $listedAt, $generation);
		}

		// Files that are gone were deleted by another client.
		foreach (array_keys($known) as $name) {
			if (!isset($listing[$name])) {
				// Case-insensitive like the change check below (ids are stored in lower case).
				if (preg_match('/^([a-f0-9]{32})\.md$/i', $name, $m)) {
					$this->forget($userId, strtolower($m[1]));
					$changed++;
				}
				unset($known[$name]);
			}
		}

		$todo = [];
		foreach ($listing as $name => $version) {
			if (preg_match('/^[a-f0-9]{32}\.md$/i', $name) && ($known[$name] ?? null) !== $version['etag']) {
				$todo[] = $name;
			}
		}
		$done = true;
		foreach (array_chunk($todo, 40) as $batch) {
			if ($maxSeconds !== null && microtime(true) - $started > $maxSeconds) {
				$done = false;
				break;
			}
			$contents = $this->clients->withRetry($userId, $client, fn (FolderTarget $c) => $c->getMany($batch));
			$this->ensureCurrent($userId, $generation);
			foreach ($contents as $name => $content) {
				if ($content !== null && $this->applyItem($userId, strtolower(substr($name, 0, 32)), $content)) {
					$changed++;
				}
				if ($content !== null) {
					$known[$name] = $listing[$name]['etag'];
				}
			}
			$this->targetState->save($userId, $known); // keep progress if the request is cut off
		}
		$this->targetState->save($userId, $known);
		return [$done, $changed];
	}

	/**
	 * Older versions skipped some item types (revisions before 0.7). When this is the case,
	 * all items are read again once; the notes already stored are kept meanwhile.
	 */
	private function rescanIfOutdated(string $userId): void {
		if ((int)$this->getState($userId, 'scan_version') >= self::SCAN_VERSION) {
			return;
		}
		$this->setState($userId, 'cursor', '');
		$this->targetState->clear($userId);
		$this->setState($userId, 'scan_version', (string)self::SCAN_VERSION);
	}

	/** Forget everything for this user (cache and cursor); the next sync starts from scratch. */
	public function reset(string $userId): void {
		// First, so that a sync running in another process stops before its next write.
		// Not after a disconnect: that would leave a setting behind.
		if ($this->credentials->isConfigured($userId)) {
			$this->setState($userId, self::EPOCH, bin2hex(random_bytes(8)));
		}
		$this->items->deleteAll($userId);
		$this->resourceCache->clearUser($userId);
		$this->targetState->clear($userId);
		foreach (['cursor', 'last_sync', 'last_success', 'last_error', 'scan_version', 'e2ee_info', 'e2ee_data_key_id', self::SWEEP_SINCE, self::REJECTED] as $key) {
			$this->userConfig->deleteUserConfig($userId, Application::APP_ID, $key);
		}
	}

	/** @return array{lastSync: int, lastSuccess: int, error: string, initialized: bool} */
	public function state(string $userId): array {
		return [
			'lastSync' => (int)$this->getState($userId, 'last_sync'),
			'lastSuccess' => (int)$this->getState($userId, 'last_success'),
			'error' => $this->getState($userId, 'last_error'),
			'initialized' => $this->getState($userId, 'last_success') !== '',
		];
	}

	/**
	 * @param list<array<string, mixed>> $deltaItems
	 * @return int number of changed items
	 */
	private function applyPage(string $userId, SyncTarget $client, string $generation, array $deltaItems): int {
		// Only the last change per item matters within a page.
		$latest = [];
		foreach ($deltaItems as $d) {
			$name = (string)($d['item_name'] ?? '');
			if (!preg_match('/^([a-f0-9]{32})\.md$/i', $name, $m)) {
				continue; // info.json, locks/, temp/, .resource/ blobs, …
			}
			$latest[strtolower($m[1])] = (int)($d['type'] ?? 0);
		}

		$changed = 0;
		foreach ($latest as $id => $changeType) {
			if ($changeType === 3) {
				$this->forget($userId, $id);
				$changed++;
				continue;
			}
			$content = $this->clients->withRetry($userId, $client, fn (SyncTarget $c) => $c->getItemContent($id . '.md'));
			$this->ensureCurrent($userId, $generation);
			if ($content === null) {
				$this->forget($userId, $id); // deleted since the delta was produced
				$changed++;
				continue;
			}
			if ($this->applyItem($userId, $id, $content)) {
				$changed++;
			}
		}
		return $changed;
	}

	/**
	 * Parses an item and stores it; false if it was skipped.
	 * Without $force, an item older than the stored one is not stored but read again at the end
	 * (rereadDeferred()): the user's change was saved while this sync was downloading.
	 */
	private function applyItem(string $userId, string $id, string $content, bool $force = false): bool {
		try {
			$item = $this->parser->parse($content);
		} catch (\InvalidArgumentException $e) {
			$this->logger->warning('JoplinNC: skipping malformed item ' . $id . ': ' . $e->getMessage());
			return false;
		}
		if (!in_array($item['type_'], ItemParser::STORED_TYPES, true)) {
			return false; // master keys, …
		}
		$stored = $force ? null : $this->items->updatedTime($userId, $id);
		if ($stored !== null && $stored > (int)($item['updated_time'] ?? 0)) {
			$this->deferred[$id] = true;
			return false;
		}
		if ($item['type_'] === ItemParser::TYPE_RESOURCE) {
			$this->resourceCache->invalidate($userId, $id);
		}
		return $this->storeItem($userId, $item);
	}

	/**
	 * Stores an item. When the database refuses this one (for example a character it cannot store), the sync
	 * goes on with the others: before, it stopped at the same item every time, and nothing after it arrived.
	 * The id is remembered before the cursor moves on, so the item is not forgotten either. When the database
	 * itself has a problem, remembering the id fails as well, or too many items are refused: then the sync
	 * stops, and the next one continues from the old cursor.
	 */
	private function storeItem(string $userId, array $item): bool {
		$id = (string)$item['id'];
		try {
			if (!empty($item['encryption_applied'])) {
				$this->e2ee->store($userId, $item);
			} else {
				$this->items->upsert($userId, $item);
			}
		} catch (DbException $e) {
			if ($this->rejected === null || in_array($e->getReason(), self::DB_TROUBLE, true)
				|| count($this->rejected) >= self::MAX_REJECTED) {
				throw $e;
			}
			$this->logger->error('JoplinNC: the database refused item ' . $id . ' of ' . $userId . '; the sync continues without it', ['exception' => $e]);
			$this->rejected[$id] = true;
			$this->setState($userId, self::REJECTED, (string)json_encode(array_keys($this->rejected)));
			return false;
		}
		return true;
	}

	/** Number of items that are missing here because the database refused them. */
	public function countRejected(string $userId): int {
		$ids = json_decode($this->getState($userId, self::REJECTED), true);
		return is_array($ids) ? count($ids) : 0;
	}

	/** Reads the items again that the database refused in an earlier sync. */
	private function retryRejected(string $userId, SyncTarget $client, string $generation): int {
		$ids = json_decode($this->getState($userId, self::REJECTED), true);
		if (!is_array($ids) || $ids === []) {
			return 0;
		}
		$changed = 0;
		// All of them stay on the list until they are read: this may end early, e.g. without a connection.
		$this->rejected = array_fill_keys($ids, true);
		foreach ($ids as $id) {
			$content = $this->clients->withRetry($userId, $client, fn (SyncTarget $c) => $c->getItemContent($id . '.md'));
			$this->ensureCurrent($userId, $generation);
			unset($this->rejected[$id]);
			if ($content !== null && $this->applyItem($userId, (string)$id, $content, true)) {
				$changed++;
			}
		}
		$this->setState($userId, self::REJECTED, $this->rejected === [] ? '' : (string)json_encode(array_keys($this->rejected ?? [])));
		return $changed;
	}

	/**
	 * Items skipped because the stored copy was newer: what the sync target holds now is
	 * authoritative (normally the user's change, which was uploaded before it was stored).
	 */
	private function rereadDeferred(string $userId, SyncTarget $client, string $generation): int {
		$changed = 0;
		foreach (array_keys($this->deferred) as $id) {
			$content = $this->clients->withRetry($userId, $client, fn (SyncTarget $c) => $c->getItemContent($id . '.md'));
			$this->ensureCurrent($userId, $generation);
			if ($content === null) {
				$this->forget($userId, $id);
				$changed++;
			} elseif ($this->applyItem($userId, $id, $content, true)) {
				$changed++;
			}
		}
		$this->deferred = [];
		return $changed;
	}

	/** Starts the mark phase of a full re-read of a Joplin Server. */
	private function beginSweep(string $userId): void {
		$this->setState($userId, self::SWEEP_SINCE, (string)(int)(microtime(true) * 1000));
		$this->targetState->clearSeen($userId);
	}

	/**
	 * Removes local items that a complete read of the sync target did not contain. Items
	 * changed at or after $since (ms) are kept: JoplinNC may have just uploaded them.
	 * @param array<string, true> $present
	 * @return int items removed
	 */
	private function sweep(string $userId, array $present, int $since, string $generation): int {
		$this->ensureCurrent($userId, $generation);
		$removed = 0;
		foreach ($this->items->updatedTimes($userId) as $id => $updated) {
			if (!isset($present[$id]) && $updated < $since) {
				$this->forget($userId, $id);
				$removed++;
			}
		}
		if ($removed > 0) {
			$this->logger->info('JoplinNC: removed ' . $removed . ' items of ' . $userId . ' that are no longer on the sync target');
		}
		return $removed;
	}

	private function forget(string $userId, string $id): void {
		$this->items->delete($userId, $id);
		$this->resourceCache->invalidate($userId, $id);
	}

	/**
	 * What a sync writes for: the connection (target, URL, account) and the reset epoch, read
	 * fresh from the database, since another request may have changed them meanwhile.
	 */
	private function generation(string $userId): string {
		$this->userConfig->clearCache($userId);
		if (!$this->credentials->isConfigured($userId)) {
			return '';
		}
		return implode("\n", [
			$this->credentials->getKind($userId),
			$this->credentials->getServerUrl($userId),
			$this->credentials->getEmail($userId),
			$this->getState($userId, self::EPOCH),
		]);
	}

	/** @throws SyncCancelledException */
	private function ensureCurrent(string $userId, string $generation): void {
		if ($this->generation($userId) !== $generation) {
			throw new SyncCancelledException();
		}
	}

	private function getState(string $userId, string $key): string {
		return $this->userConfig->getValueString($userId, Application::APP_ID, $key, '', true);
	}

	private function setState(string $userId, string $key, string $value): void {
		$this->userConfig->setValueString($userId, Application::APP_ID, $key, $value, true);
	}
}
