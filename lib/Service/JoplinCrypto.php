<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Service;

/**
 * Joplin's end-to-end encryption, ported from packages/lib/services/e2ee/EncryptionService.ts
 * and crypto.ts (Joplin 3.x).
 *
 * Encrypted data ("JED01" format): a header with the encryption method and the id of the
 * master key, then chunks of "6 hex digits length + encrypted block". Each block is
 * encrypted on its own:
 * - KeyV1/StringKeyV1 (master keys), StringV1 (notes etc.), FileV1 (attachments):
 *   AES-256-GCM, key = PBKDF2-SHA512(password, 32-byte salt), block = JSON {salt, iv, ct}
 *   with the 16-byte tag at the end of ct. For items the "password" is the master key
 *   (its hex text).
 * - SJCL1a, SJCL1b, SJCL3, SJCL4 (older Joplin versions): SJCL JSON with AES-CCM,
 *   key = PBKDF2-SHA256, 64-bit tag; SJCL1a/1b encrypt escape()d text.
 * - SJCL and SJCL2 used OCB2 mode, which was dropped by Joplin in 2020: not supported.
 *
 * JoplinNC always writes with Joplin's current defaults: StringV1 and FileV1.
 */
class JoplinCrypto {
	public const SJCL = 1;
	public const SJCL2 = 2;
	public const SJCL3 = 3;
	public const SJCL4 = 4;
	public const SJCL1A = 5;
	public const CUSTOM = 6;
	public const SJCL1B = 7;
	public const KEY_V1 = 8;
	public const FILE_V1 = 9;
	/** Joplin's SJCL methods use 101 to 10,000 iterations; far above that is a crafted item (each costs CPU time). */
	private const SJCL_MAX_ITER = 100_000;
	public const STRING_V1 = 10;
	public const STRING_KEY_V1 = 11;

	/** Plain text per block, in bytes (Joplin: 65536 UTF-16 code units / 131072 base64 characters). */
	private const STRING_CHUNK_BYTES = 131072;
	private const FILE_CHUNK_BYTES = 98304;

	/** True when $text is Joplin encrypted data (starts with a valid header identifier). */
	public static function isEncrypted(string $text): bool {
		return str_starts_with($text, 'JED01');
	}

	/** Master key id from the header of encrypted data. */
	public function masterKeyId(string $cipherText): string {
		return $this->header($cipherText)[1];
	}

	/**
	 * Decrypts a master key with the master password; returns its hex text.
	 * @param array{encryption_method: int|string, content: string, checksum?: string} $masterKey
	 * @throws JoplinCryptoException wrongPassword / unsupported
	 */
	public function decryptMasterKey(array $masterKey, #[\SensitiveParameter] string $password): string {
		$method = (int)$masterKey['encryption_method'];
		$content = (string)$masterKey['content'];
		try {
			$plain = match ($method) {
				self::KEY_V1 => bin2hex($this->gcmDecrypt($password, $content, 220000, '')),
				self::STRING_KEY_V1 => self::utf16ToUtf8($this->gcmDecrypt($password, $content, 220000, chr(self::STRING_KEY_V1))),
				self::SJCL3, self::SJCL4 => $this->sjclDecrypt($password, $content),
				self::SJCL1A, self::SJCL1B => self::utf16ToUtf8(self::jsUnescape($this->sjclDecrypt($password, $content))),
				default => throw new JoplinCryptoException('This master key uses an old encryption method. Please upgrade it in the Joplin desktop app (Encryption settings).', 'unsupported'),
			};
		} catch (JoplinCryptoException $e) {
			if ($e->getReason() === 'unsupported') {
				throw $e;
			}
			throw new JoplinCryptoException('Wrong master password.', 'wrongPassword');
		}
		if (!preg_match('/^[0-9a-f]+$/i', $plain)) {
			throw new JoplinCryptoException('Wrong master password.', 'wrongPassword');
		}
		return $plain;
	}

	/**
	 * Decrypts an item (encryption_cipher_text) to its serialized text.
	 * @param callable(string): ?string $keys master key id => decrypted master key (null if not unlocked)
	 */
	public function decryptString(string $cipherText, callable $keys): string {
		[$method, $keyId, $offset] = $this->header($cipherText);
		$key = $this->key($keys, $keyId);
		$utf16 = '';
		foreach ($this->blocks($cipherText, $offset) as $block) {
			$utf16 .= match ($method) {
				self::STRING_V1 => $this->gcmDecrypt($key, $block, 3, ''),
				self::SJCL1A, self::SJCL1B => self::jsUnescape($this->sjclDecrypt($key, $block)),
				self::SJCL3, self::SJCL4 => mb_convert_encoding($this->sjclDecrypt($key, $block), 'UTF-16LE', 'UTF-8'),
				default => throw new JoplinCryptoException('Unsupported encryption method ' . $method, 'unsupported'),
			};
		}
		return self::utf16ToUtf8($utf16);
	}

	/** Decrypts an attachment file; returns its bytes. */
	public function decryptFile(string $cipherText, callable $keys): string {
		[$method, $keyId, $offset] = $this->header($cipherText);
		$key = $this->key($keys, $keyId);
		$raw = '';
		$base64 = '';
		foreach ($this->blocks($cipherText, $offset) as $block) {
			match ($method) {
				self::FILE_V1 => $raw .= $this->gcmDecrypt($key, $block, 3, ''),
				// Older methods encrypted the base64 text of the file.
				self::SJCL1A, self::SJCL1B => $base64 .= self::utf16ToUtf8(self::jsUnescape($this->sjclDecrypt($key, $block))),
				self::SJCL3, self::SJCL4 => $base64 .= $this->sjclDecrypt($key, $block),
				default => throw new JoplinCryptoException('Unsupported encryption method ' . $method, 'unsupported'),
			};
		}
		return $method === self::FILE_V1 ? $raw : (string)base64_decode($base64);
	}

	/** Encrypts an item's serialized text (StringV1). */
	public function encryptString(string $plainText, string $keyId, string $key): string {
		$utf16 = mb_convert_encoding($plainText, 'UTF-16LE', 'UTF-8');
		return $this->encryptChunks(self::STRING_V1, str_split($utf16, self::STRING_CHUNK_BYTES), $keyId, $key);
	}

	/** Encrypts an attachment (FileV1). */
	public function encryptFile(string $content, string $keyId, string $key): string {
		return $this->encryptChunks(self::FILE_V1, str_split($content, self::FILE_CHUNK_BYTES), $keyId, $key);
	}

	/** @param list<string> $chunks */
	private function encryptChunks(int $method, array $chunks, string $keyId, string $key): string {
		if (!preg_match('/^[0-9a-f]{32}$/', $keyId)) {
			throw new JoplinCryptoException('Invalid master key id', 'invalid');
		}
		$out = 'JED01' . sprintf('%06x', 34) . sprintf('%02x', $method) . $keyId;
		foreach ($chunks as $chunk) {
			if ($chunk === '') {
				continue;
			}
			$block = $this->gcmEncrypt($key, $chunk, 3);
			$out .= sprintf('%06x', strlen($block)) . $block;
		}
		return $out;
	}

	/** @return array{0: int, 1: string, 2: int} method, master key id, offset of the first block */
	private function header(string $data): array {
		if (!self::isEncrypted($data)) {
			throw new JoplinCryptoException('Data is not encrypted', 'invalid');
		}
		$size = hexdec(substr($data, 5, 6));
		$md = substr($data, 11, (int)$size);
		if ($size < 34 || strlen($md) !== (int)$size) {
			throw new JoplinCryptoException('Invalid encryption header', 'invalid');
		}
		return [(int)hexdec(substr($md, 0, 2)), strtolower(substr($md, 2, 32)), 11 + (int)$size];
	}

	/** @return \Generator<string> */
	private function blocks(string $data, int $offset): \Generator {
		$n = strlen($data);
		while ($offset < $n) {
			$lengthHex = substr($data, $offset, 6);
			if (strlen($lengthHex) !== 6 || !ctype_xdigit($lengthHex)) {
				throw new JoplinCryptoException('Invalid block size', 'invalid');
			}
			$length = (int)hexdec($lengthHex);
			$offset += 6;
			if ($length === 0) {
				continue;
			}
			$block = substr($data, $offset, $length);
			if (strlen($block) !== $length) {
				throw new JoplinCryptoException('Truncated encrypted data', 'invalid');
			}
			$offset += $length;
			yield $block;
		}
	}

	private function key(callable $keys, string $keyId): string {
		$key = $keys($keyId);
		if ($key === null || $key === '') {
			throw new JoplinCryptoException('Master key ' . $keyId . ' is not unlocked', 'masterKeyNotLoaded');
		}
		return $key;
	}

	private function gcmDecrypt(#[\SensitiveParameter] string $password, string $json, int $iterations, string $aad): string {
		$p = json_decode($json, true);
		if (!is_array($p) || !isset($p['salt'], $p['iv'], $p['ct'])) {
			throw new JoplinCryptoException('Invalid encrypted block', 'invalid');
		}
		$salt = base64_decode((string)$p['salt'], true);
		$iv = base64_decode((string)$p['iv'], true);
		$ct = base64_decode((string)$p['ct'], true);
		if ($salt === false || $iv === false || $ct === false || strlen($ct) < 16) {
			throw new JoplinCryptoException('Invalid encrypted block', 'invalid');
		}
		$key = hash_pbkdf2('sha512', $password, $salt, $iterations, 32, true);
		$plain = openssl_decrypt(substr($ct, 0, -16), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, substr($ct, -16), $aad);
		if ($plain === false) {
			throw new JoplinCryptoException('Decryption failed', 'decryptionFailed');
		}
		return $plain;
	}

	private function gcmEncrypt(string $password, string $data, int $iterations): string {
		$salt = random_bytes(32);
		$iv = random_bytes(12);
		$key = hash_pbkdf2('sha512', $password, $salt, $iterations, 32, true);
		$tag = '';
		$ct = openssl_encrypt($data, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
		if ($ct === false) {
			throw new JoplinCryptoException('Encryption failed', 'encryptionFailed');
		}
		return json_encode(['salt' => base64_encode($salt), 'iv' => base64_encode($iv), 'ct' => base64_encode($ct . $tag)],
			JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
	}

	/** sjcl.json.decrypt() for AES-CCM; returns the plain bytes. */
	private function sjclDecrypt(#[\SensitiveParameter] string $password, string $json): string {
		$p = json_decode($json, true);
		if (!is_array($p) || ($p['mode'] ?? 'ccm') !== 'ccm' || ($p['cipher'] ?? 'aes') !== 'aes') {
			throw new JoplinCryptoException('Unsupported SJCL data (only AES-CCM is supported)', 'unsupported');
		}
		$ks = (int)($p['ks'] ?? 128);
		$ts = (int)($p['ts'] ?? 64);
		$iter = (int)($p['iter'] ?? 10000);
		$iv = base64_decode((string)($p['iv'] ?? ''), true);
		$salt = base64_decode((string)($p['salt'] ?? ''), true);
		$ct = base64_decode((string)($p['ct'] ?? ''), true);
		$adata = base64_decode((string)($p['adata'] ?? ''), true);
		// The iteration count comes from synced data: bounded, so a crafted item cannot stall a request.
		if (!in_array($ks, [128, 192, 256], true) || !in_array($ts, [64, 96, 128], true) || $iter < 1 || $iter > self::SJCL_MAX_ITER
			|| $iv === false || strlen($iv) < 7 || $salt === false || $ct === false || $adata === false || strlen($ct) < $ts / 8) {
			throw new JoplinCryptoException('Invalid SJCL data', 'invalid');
		}
		$key = substr(hash_pbkdf2('sha256', $password, $salt, $iter, 32, true), 0, $ks / 8);
		$tagLength = $ts / 8;
		$data = substr($ct, 0, -$tagLength);
		$tag = substr($ct, -$tagLength);
		// sjcl.mode.ccm: the length field takes L bytes, the nonce the first 15 - L bytes of the IV.
		$ol = strlen($data);
		for ($l = 2; $l < 4 && ($ol >> (8 * $l)) !== 0; $l++) {
		}
		$l = max($l, 15 - strlen($iv));
		$nonce = substr($iv, 0, 15 - $l);
		$plain = openssl_decrypt($data, 'aes-' . $ks . '-ccm', $key, OPENSSL_RAW_DATA, $nonce, $tag, $adata);
		if ($plain === false) {
			throw new JoplinCryptoException('Decryption failed', 'decryptionFailed');
		}
		return $plain;
	}

	/** JavaScript unescape() of ASCII text, as UTF-16LE code units. */
	public static function jsUnescape(string $s): string {
		$out = '';
		$n = strlen($s);
		for ($i = 0; $i < $n; $i++) {
			$c = $s[$i];
			if ($c === '%') {
				if ($i + 5 < $n && $s[$i + 1] === 'u' && ctype_xdigit(substr($s, $i + 2, 4))) {
					$out .= pack('v', hexdec(substr($s, $i + 2, 4)));
					$i += 5;
					continue;
				}
				if ($i + 2 < $n && ctype_xdigit(substr($s, $i + 1, 2))) {
					$out .= pack('v', hexdec(substr($s, $i + 1, 2)));
					$i += 2;
					continue;
				}
			}
			$out .= pack('v', ord($c));
		}
		return $out;
	}

	public static function utf16ToUtf8(string $utf16): string {
		return mb_convert_encoding($utf16, 'UTF-8', 'UTF-16LE');
	}
}
