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
	/** Marks a sealed database value: private-use character + version. */
	public const SEAL_PREFIX = "\u{E001}v1:";

	private ?array $cache = null;

	public function __construct(
		private ISession $session,
		private IUserSession $userSession,
	) {
	}

	/** @param array<string, string> $keys master key id => decrypted master key (hex) */
	public function store(string $userId, array $keys, string $activeKeyId, string $dataKey): void {
		$this->cache = ['uid' => $userId, 'keys' => $keys, 'active' => $activeKeyId, 'dataKey' => base64_encode($dataKey)];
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
		return $value !== null && str_starts_with($value, self::SEAL_PREFIX);
	}

	public function seal(string $plain): string {
		$key = $this->dataKey();
		if ($key === null) {
			throw new JoplinCryptoException('The notes are locked.', 'locked');
		}
		return self::sealWith($key, $plain);
	}

	/** Opens a sealed value; null when locked or the value cannot be opened. */
	public function open(string $sealed): ?string {
		$key = $this->dataKey();
		return $key === null ? null : self::openWith($key, $sealed);
	}

	public static function sealWith(string $key, string $plain): string {
		$iv = random_bytes(12);
		$tag = '';
		$ct = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, 'joplinnc', 16);
		return self::SEAL_PREFIX . base64_encode($iv . $ct . $tag);
	}

	public static function openWith(string $key, string $sealed): ?string {
		$raw = base64_decode(substr($sealed, strlen(self::SEAL_PREFIX)), true);
		if ($raw === false || strlen($raw) < 28) {
			return null;
		}
		$plain = openssl_decrypt(substr($raw, 12, -16), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, -16), 'joplinnc');
		return $plain === false ? null : $plain;
	}

	private function data(string $userId): ?array {
		if ($this->cache === null) {
			$value = $this->session->get(self::KEY);
			$this->cache = is_array($value) ? $value : [];
		}
		if (($this->cache['uid'] ?? null) !== $userId || empty($this->cache['keys'])) {
			return null;
		}
		return $this->cache;
	}
}
