<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Service;

use OCA\JoplinNC\AppInfo\Application;
use OCA\JoplinNC\Db\ItemRepository;
use OCP\Config\IUserConfig;
use Psr\Log\LoggerInterface;

/**
 * End-to-end encrypted sync targets.
 *
 * - Sync always works, also in the background: encrypted items are stored as received
 *   ("pending", ItemRepository::PENDING).
 * - The user unlocks with the Joplin master password once per Nextcloud session. The
 *   decrypted master keys stay in the session only (E2eeSession).
 * - While unlocked, pending items are decrypted and stored "sealed": their content is
 *   encrypted in the database with a key derived from the master key, so at rest the
 *   notes are as safe as on the sync target. Lists, search and history work on the
 *   decrypted data in memory.
 * - Changes made in JoplinNC are encrypted before upload, like Joplin does
 *   (BaseItem.serializeForSync()).
 */
class E2eeService {
	private const INFO_KEY = 'e2ee_info';
	private const DATA_KEY_ID = 'e2ee_data_key_id';

	public function __construct(
		private ClientFactory $clients,
		private JoplinCrypto $crypto,
		private E2eeSession $session,
		private ItemRepository $items,
		private ItemParser $parser,
		private IUserConfig $userConfig,
		private TargetState $targetState,
		private LoggerInterface $logger,
		private ResourceCache $resourceCache,
	) {
	}

	/** Remembers the encryption settings of the sync target (from its info.json). */
	public function rememberInfo(string $userId, ?array $info): void {
		$value = json_encode([
			'enabled' => !empty($info['e2ee']['value']),
			'active' => (string)($info['activeMasterKeyId']['value'] ?? ''),
			'masterKeys' => array_values(array_map(fn ($k) => [
				'id' => (string)($k['id'] ?? ''),
				'encryption_method' => (int)($k['encryption_method'] ?? 0),
				'content' => (string)($k['content'] ?? ''),
			], is_array($info['masterKeys'] ?? null) ? $info['masterKeys'] : [])),
		], JSON_UNESCAPED_SLASHES);
		$previous = $this->userConfig->getValueString($userId, Application::APP_ID, self::INFO_KEY, '', true);
		if ($value === $previous) {
			return;
		}
		$this->userConfig->setValueString($userId, Application::APP_ID, self::INFO_KEY, (string)$value, true);
		if ($previous !== '' && !$this->info($userId, $previous)['enabled'] && !empty($info['e2ee']['value'])) {
			$this->forgetPlainText($userId);
		}
	}

	/**
	 * Encryption was turned on in a Joplin app: the plain-text copies stored so far must not stay
	 * until Joplin happens to upload each item again. Everything is read again, encrypted.
	 */
	private function forgetPlainText(string $userId): void {
		$this->logger->info('JoplinNC: end-to-end encryption was turned on for ' . $userId . ': reading all items again');
		// A sync running now must not save its cursor over the reset (SyncService::EPOCH).
		$this->userConfig->setValueString($userId, Application::APP_ID, SyncService::EPOCH, bin2hex(random_bytes(8)), true);
		$this->items->deletePlain($userId);
		$this->resourceCache->clearUser($userId);
		$this->userConfig->setValueString($userId, Application::APP_ID, 'cursor', '', true);
		$this->targetState->clear($userId);
	}

	/** @return array{enabled: bool, active: string, masterKeys: list<array{id: string, encryption_method: int, content: string}>} */
	public function info(string $userId, ?string $json = null): array {
		$info = json_decode($json ?? $this->userConfig->getValueString($userId, Application::APP_ID, self::INFO_KEY, '', true), true);
		return [
			'enabled' => !empty($info['enabled']),
			'active' => (string)($info['active'] ?? ''),
			'masterKeys' => is_array($info['masterKeys'] ?? null) ? $info['masterKeys'] : [],
		];
	}

	/** Encryption is used: it is enabled on the target, or encrypted items were received. */
	public function isUsed(string $userId): bool {
		$info = $this->info($userId);
		return $info['enabled'] || ($info['masterKeys'] !== [] && ($this->items->countPending($userId) > 0 || $this->items->hasSealed($userId)));
	}

	public function activeKeyId(string $userId): string {
		return $this->session->activeKeyId($userId);
	}

	public function isUnlocked(string $userId): bool {
		return $this->session->isUnlocked($userId);
	}

	/** @return array{enabled: bool, unlocked: bool, pending: int} */
	public function status(string $userId): array {
		return [
			'enabled' => $this->isUsed($userId),
			'unlocked' => $this->session->isUnlocked($userId),
			'pending' => $this->items->countPending($userId),
		];
	}

	/**
	 * Unlocks the master keys with the master password, for this session.
	 * @throws JoplinCryptoException wrong password, unsupported key, …
	 */
	public function unlock(string $userId, #[\SensitiveParameter] string $password): void {
		try {
			$client = $this->clients->forUser($userId);
			$this->rememberInfo($userId, $this->clients->withRetry($userId, $client, fn (SyncTarget $c) => $c->getInfo()));
		} catch (\Throwable $e) {
			// Offline: use the settings from the last sync.
			$this->logger->info('JoplinNC: could not refresh info.json before unlocking: ' . $e->getMessage());
		}
		$info = $this->info($userId);
		if ($info['masterKeys'] === []) {
			throw new JoplinCryptoException('No master key found. Sync first, or set up encryption in a Joplin app.', 'noMasterKey');
		}

		$keys = [];
		$unsupported = null;
		foreach ($info['masterKeys'] as $mk) {
			try {
				$keys[$mk['id']] = $this->crypto->decryptMasterKey($mk, $password);
			} catch (JoplinCryptoException $e) {
				if ($e->getReason() === 'unsupported') {
					$unsupported ??= $e;
				}
			}
		}
		$active = $info['active'] !== '' ? $info['active'] : (string)array_key_first($keys);
		if (!isset($keys[$active])) {
			if ($keys === [] && $unsupported !== null) {
				throw $unsupported;
			}
			throw new JoplinCryptoException('Wrong master password.', 'wrongPassword');
		}

		// The database seal depends on the active master key and the seal format: when one of
		// them changed, read all encrypted items again.
		$sealedWith = $this->userConfig->getValueString($userId, Application::APP_ID, self::DATA_KEY_ID, '', true);
		$sealNow = 'v' . E2eeSession::SEAL_VERSION . ':' . $active;
		if ($sealedWith !== '' && $sealedWith !== $sealNow) {
			// A sync running now would save its cursor over the reset below (SyncService::EPOCH).
			$this->userConfig->setValueString($userId, Application::APP_ID, SyncService::EPOCH, bin2hex(random_bytes(8)), true);
			$this->items->deleteEncrypted($userId);
			$this->userConfig->setValueString($userId, Application::APP_ID, 'cursor', '', true);
			$this->targetState->clear($userId);
		}
		$this->userConfig->setValueString($userId, Application::APP_ID, self::DATA_KEY_ID, $sealNow, true);
		$this->session->store($userId, $keys, $active, E2eeSession::deriveDataKey($keys[$active], $userId));
	}

	public function lock(): void {
		$this->session->clear();
	}

	/**
	 * Decrypts an encrypted item as received from the sync target (BaseItem.decrypt()).
	 * @throws JoplinCryptoException
	 */
	public function decryptItem(string $userId, array $outer): array {
		$plainText = $this->crypto->decryptString((string)$outer['encryption_cipher_text'], $this->keyLookup($userId));
		$item = $this->parser->parse($plainText);
		if ($item['id'] !== $outer['id']) {
			throw new JoplinCryptoException('Encrypted item has a wrong id', 'invalid');
		}
		$item['updated_time'] = $outer['updated_time'];
		$item['encryption_cipher_text'] = '';
		$item['encryption_applied'] = 0;
		return $item;
	}

	/**
	 * Stores an encrypted item: decrypted right away while unlocked, otherwise kept until
	 * the user unlocks.
	 */
	public function store(string $userId, array $outer): void {
		if ($this->session->isUnlocked($userId)) {
			try {
				$this->items->upsert($userId, $this->decryptItem($userId, $outer), ItemRepository::SEALED);
				return;
			} catch (JoplinCryptoException|\InvalidArgumentException $e) {
				$this->logger->info('JoplinNC: cannot decrypt ' . $outer['id'] . ' yet: ' . $e->getMessage());
			}
		}
		$this->items->upsert($userId, $outer, ItemRepository::PENDING);
	}

	/**
	 * Decrypts pending items while unlocked.
	 * @return int items still pending
	 */
	public function processPending(string $userId, ?float $maxSeconds = null): int {
		if (!$this->session->isUnlocked($userId)) {
			return $this->items->countPending($userId);
		}
		$started = microtime(true);
		$skipped = [];
		while (true) {
			$rows = $this->items->pending($userId, 200 + count($skipped));
			$todo = array_filter($rows, fn ($r) => !isset($skipped[$r['item_id']]));
			if ($todo === []) {
				break;
			}
			foreach ($todo as $row) {
				$outer = json_decode((string)$row['meta'], true);
				try {
					if (!is_array($outer)) {
						throw new \InvalidArgumentException('invalid row');
					}
					$this->items->upsert($userId, $this->decryptItem($userId, $outer), ItemRepository::SEALED);
				} catch (JoplinCryptoException|\InvalidArgumentException $e) {
					// E.g. encrypted with another master key that this password does not open.
					$skipped[$row['item_id']] = true;
					$this->logger->warning('JoplinNC: cannot decrypt item ' . $row['item_id'] . ': ' . $e->getMessage());
				}
			}
			if ($maxSeconds !== null && microtime(true) - $started > $maxSeconds) {
				break;
			}
		}
		return $this->items->countPending($userId);
	}

	/** Master key id an item received from the sync target is encrypted with. */
	public function masterKeyIdOf(array $outer): string {
		return $this->crypto->masterKeyId((string)$outer['encryption_cipher_text']);
	}

	/** Encrypts an item's serialized text with the active master key, or with another unlocked one. */
	public function encryptString(string $userId, string $plainText, string $masterKeyId = ''): string {
		[$id, $key] = $this->key($userId, $masterKeyId);
		return $this->crypto->encryptString($plainText, $id, $key);
	}

	public function encryptFile(string $userId, string $content): string {
		[$id, $key] = $this->key($userId);
		return $this->crypto->encryptFile($content, $id, $key);
	}

	public function decryptFile(string $userId, string $content): string {
		return $this->crypto->decryptFile($content, $this->keyLookup($userId));
	}

	/**
	 * @param string $id '' for the active master key
	 * @return array{0: string, 1: string}
	 */
	private function key(string $userId, string $id = ''): array {
		$id = $id !== '' ? $id : $this->session->activeKeyId($userId);
		$key = $this->session->masterKeys($userId)[$id] ?? null;
		if ($key === null) {
			throw new JoplinCryptoException('The notes are locked.', 'locked');
		}
		return [$id, $key];
	}

	private function keyLookup(string $userId): callable {
		$keys = $this->session->masterKeys($userId);
		return fn (string $id) => $keys[$id] ?? null;
	}
}
