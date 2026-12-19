<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Service;

use OCP\ISession;
use OCP\IUserSession;

/**
 * The unlocked Joplin master keys of the logged-in user, kept only in their Nextcloud
 * session (Nextcloud encrypts session data with a passphrase held in the browser's
 * cookie). Nothing is stored elsewhere: after logout or session expiry the notes are
 * locked again.
 *
 * Also holds the "data key" (derived from the active master key) that seals the decrypted
 * notes in the database, see ItemRepository.
 */
class E2eeSession {
	private const KEY = 'joplinnc_e2ee';
	/** Starts every sealed database value: private-use character + "v" + version. */
	private const SEAL_MARK = "\u{E001}v";
	/**
	 * Current format. v2 binds each value to its row and column (associated data), so a
	 * value cannot be moved to another row; v1 (0.8 to 0.10) did not and is no longer opened.
	 */
	public const SEAL_VERSION = 2;
	public const SEAL_PREFIX = self::SEAL_MARK . '2:';

	private ?array $cache = null;

	public function __construct(
		private ISession $session,
		private IUserSession $userSession,
	) {
	}

	/** @param array<string, string> $keys master key id => decrypted master key (hex) */
	public function store(string $userId, array $keys, string $activeKeyId, string $dataKey): void {
		$this->cache = ['uid' => $userId, 'keys' => $keys, 'active' => $activeKeyId, 'dataKey' => base64_encode($dataKey), 'seal' => self::SEAL_VERSION];
		$this->session->set(self::KEY, $this->cache);
	}

	public function clear(): void {
		$this->cache = [];
		$this->session->remove(self::KEY);
	}

	public function isUnlocked(string $userId): bool {
		return $this->data($userId) !== null;
	}

	/** @return array<string, string> */
	public function masterKeys(string $userId): array {
		return $this->data($userId)['keys'] ?? [];
	}

	public function activeKeyId(string $userId): string {
		return (string)($this->data($userId)['active'] ?? '');
	}

	/** Data key of the logged-in user, or null when locked (or outside a user request). */
	public function dataKey(): ?string {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return null;
		}
		$data = $this->data($user->getUID());
		return $data === null ? null : (string)base64_decode((string)$data['dataKey']);
	}

	/** Data key for a master key: HKDF, bound to the user. */
	public static function deriveDataKey(string $masterKeyHex, string $userId): string {
		return hash_hkdf('sha256', (string)hex2bin($masterKeyHex), 32, 'joplinnc-db-v1', $userId);
	}

	public static function isSealed(?string $value): bool {
		// Any version: a value of an older format must not be taken for plain text.
		return $value !== null && str_starts_with($value, self::SEAL_MARK);
	}

	/** Where a sealed value belongs: its item and column (the user is part of the key). */
	public static function context(string $itemId, string $column): string {
		return $itemId . '/' . $column;
	}

	public function seal(string $plain, string $context): string {
		$key = $this->dataKey();
		if ($key === null) {
			throw new JoplinCryptoException('The notes are locked.', 'locked');
		}
		return self::sealWith($key, $plain, $context);
	}

	/** Opens a sealed value; null when locked or the value cannot be opened here. */
	public function open(string $sealed, string $context): ?string {
		$key = $this->dataKey();
		return $key === null ? null : self::openWith($key, $sealed, $context);
	}

	/** AES-256-GCM; $context (see context()) is authenticated as associated data. */
	public static function sealWith(string $key, string $plain, string $context): string {
		$iv = random_bytes(12);
		$tag = '';
		$ct = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, self::aad($context), 16);
		return self::SEAL_PREFIX . base64_encode($iv . $ct . $tag);
	}

	/** Null for a wrong key, a value sealed for another row or column, or an old format. */
	public static function openWith(string $key, string $sealed, string $context): ?string {
		if (!str_starts_with($sealed, self::SEAL_PREFIX)) {
			return null;
		}
		$raw = base64_decode(substr($sealed, strlen(self::SEAL_PREFIX)), true);
		if ($raw === false || strlen($raw) < 28) {
			return null;
		}
		$plain = openssl_decrypt(substr($raw, 12, -16), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, -16), self::aad($context));
		return $plain === false ? null : $plain;
	}

	private static function aad(string $context): string {
		return 'joplinnc-v' . self::SEAL_VERSION . '|' . $context;
	}

	private function data(string $userId): ?array {
		if ($this->cache === null) {
			$value = $this->session->get(self::KEY);
			$this->cache = is_array($value) ? $value : [];
		}
		// A session unlocked before an update to the seal format counts as locked: unlocking
		// again re-reads the encrypted items in the new format (E2eeService::unlock).
		if (($this->cache['uid'] ?? null) !== $userId || empty($this->cache['keys'])
			|| ($this->cache['seal'] ?? 1) !== self::SEAL_VERSION) {
			return null;
		}
		return $this->cache;
	}
}
