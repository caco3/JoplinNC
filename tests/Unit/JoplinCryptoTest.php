<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Tests\Unit;

use OCA\JoplinNC\Service\E2eeSession;
use OCA\JoplinNC\Service\ItemParser;
use OCA\JoplinNC\Service\ItemSerializer;
use OCA\JoplinNC\Service\JoplinCrypto;
use OCA\JoplinNC\Service\JoplinCryptoException;
use PHPUnit\Framework\TestCase;

/** Against data encrypted by Joplin itself, see tests/fixtures/e2ee/README.md. */
class JoplinCryptoTest extends TestCase {
	private const DIR = __DIR__ . '/../fixtures/e2ee/';
	private const PASSWORD = 'Geheim-Test-1';

	private static ?string $masterKey = null;
	private JoplinCrypto $crypto;
	private ItemParser $parser;

	protected function setUp(): void {
		$this->crypto = new JoplinCrypto();
		$this->parser = new ItemParser();
	}

	private function info(): array {
		return json_decode((string)file_get_contents(self::DIR . 'info.json'), true);
	}

	/** Unlocking costs 220000 PBKDF2 rounds, so it is done once. */
	private function masterKey(): string {
		return self::$masterKey ??= $this->crypto->decryptMasterKey($this->info()['masterKeys'][0], self::PASSWORD);
	}

	private function keys(): callable {
		$id = $this->info()['masterKeys'][0]['id'];
		$key = $this->masterKey();
		return fn (string $want) => $want === $id ? $key : null;
	}

	private function item(string $file): array {
		return $this->parser->parse((string)file_get_contents(self::DIR . $file));
	}

	public function testMasterKeyV1(): void {
		$this->assertMatchesRegularExpression('/^[0-9a-f]{512}$/', $this->masterKey());
	}

	public function testWrongPassword(): void {
		try {
			$this->crypto->decryptMasterKey($this->info()['masterKeys'][0], 'falsch');
			$this->fail('no exception');
		} catch (JoplinCryptoException $e) {
			$this->assertSame('wrongPassword', $e->getReason());
		}
	}

	public function testOcb2MasterKeysAreReportedAsUnsupported(): void {
		$this->expectExceptionMessageMatches('/old encryption method/');
		$this->crypto->decryptMasterKey(['encryption_method' => JoplinCrypto::SJCL2, 'content' => '{}'], 'x');
	}

	public function testDecryptItems(): void {
		$folder = $this->parser->parse($this->crypto->decryptString($this->item('folder.md')['encryption_cipher_text'], $this->keys()));
		$this->assertSame('Geheimprojekt', $folder['title']);
		$this->assertSame(ItemParser::TYPE_FOLDER, $folder['type_']);
		$tag = $this->parser->parse($this->crypto->decryptString($this->item('tag.md')['encryption_cipher_text'], $this->keys()));
		$this->assertSame('vertraulich', $tag['title']);
	}

	public function testDecryptNoteOfTwoBlocksWithEmojiOnTheBoundary(): void {
		$note = $this->parser->parse($this->crypto->decryptString($this->item('note-two-chunks.md')['encryption_cipher_text'], $this->keys()));
		$this->assertSame('Langer Text', $note['title']);
		$this->assertStringContainsString('x😀Ende der Zeile ü', $note['body']);
		$this->assertSame(2000, substr_count($note['body'], 'Ende der Zeile ü'));
	}

	public function testDecryptAttachmentOfTwoBlocks(): void {
		$png = $this->crypto->decryptFile((string)file_get_contents(self::DIR . 'resource.crypted'), $this->keys());
		$this->assertSame(trim((string)file_get_contents(self::DIR . 'resource.sha256')), hash('sha256', $png));
	}

	public function testMissingKey(): void {
		try {
			$this->crypto->decryptString($this->item('tag.md')['encryption_cipher_text'], fn () => null);
			$this->fail('no exception');
		} catch (JoplinCryptoException $e) {
			$this->assertSame('masterKeyNotLoaded', $e->getReason());
		}
	}

	public function testEncryptRoundTripAndFormat(): void {
		$id = $this->info()['masterKeys'][0]['id'];
		$text = str_repeat('a', 65535) . '👋' . "Grüezi\nmitenand";
		$cipher = $this->crypto->encryptString($text, $id, $this->masterKey());
		$this->assertStringStartsWith('JED010000220a' . $id, $cipher);
		$this->assertSame($text, $this->crypto->decryptString($cipher, $this->keys()));
		$this->assertSame('', $this->crypto->decryptString($this->crypto->encryptString('', $id, $this->masterKey()), $this->keys()));
		$blob = random_bytes(250000);
		$this->assertSame($blob, $this->crypto->decryptFile($this->crypto->encryptFile($blob, $id, $this->masterKey()), $this->keys()));
	}

	public function testTamperedDataIsRejected(): void {
		$id = $this->info()['masterKeys'][0]['id'];
		$cipher = $this->crypto->encryptString('secret', $id, $this->masterKey());
		$block = json_decode(substr($cipher, 51), true);
		$ct = base64_decode($block['ct']);
		$ct[0] = chr(ord($ct[0]) ^ 1);
		$block['ct'] = base64_encode($ct);
		$json = json_encode($block, JSON_UNESCAPED_SLASHES);
		$this->expectException(JoplinCryptoException::class);
		$this->crypto->decryptString(substr($cipher, 0, 45) . sprintf('%06x', strlen($json)) . $json, $this->keys());
	}

	public static function sjclMethods(): array {
		return [['SJCL1a', JoplinCrypto::SJCL1A], ['SJCL1b', JoplinCrypto::SJCL1B], ['SJCL3', JoplinCrypto::SJCL3]];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('sjclMethods')]
	public function testOlderSjclMethods(string $name, int $method): void {
		$v = json_decode((string)file_get_contents(self::DIR . 'sjcl-vectors.json'), true);
		$cipher = 'JED01000022' . sprintf('%02x', $method) . str_repeat('c', 32) . sprintf('%06x', strlen($v[$name])) . $v[$name];
		$this->assertSame($v['text'], $this->crypto->decryptString($cipher, fn () => $v['key']));
	}

	public function testSjcl4MasterKey(): void {
		$v = json_decode((string)file_get_contents(self::DIR . 'sjcl-vectors.json'), true);
		$this->assertSame(str_repeat('ab', 256), $this->crypto->decryptMasterKey(['encryption_method' => JoplinCrypto::SJCL4, 'content' => $v['SJCL4mk']], self::PASSWORD));
	}

	/** The iteration count comes from synced data: a huge one is rejected before PBKDF2 runs. */
	public function testHugeSjclIterationCountIsRejected(): void {
		$v = json_decode((string)file_get_contents(self::DIR . 'sjcl-vectors.json'), true);
		$data = json_decode($v['SJCL4mk'], true);
		$data['iter'] = 2_000_000_000;
		$started = microtime(true);
		try {
			$this->crypto->decryptMasterKey(['encryption_method' => JoplinCrypto::SJCL4, 'content' => json_encode($data)], self::PASSWORD);
			$this->fail('no exception');
		} catch (JoplinCryptoException) {
			// Reported like a wrong password; what matters is that PBKDF2 did not run.
			$this->assertLessThan(1, microtime(true) - $started);
		}
	}

	/** JoplinNC's encrypted items have exactly the layout of Joplin's (serializeForSync). */
	public function testEncryptedItemLayoutMatchesJoplin(): void {
		$serializer = new ItemSerializer();
		$raw = (string)file_get_contents(self::DIR . 'folder.md');
		$outer = $this->parser->parse($raw);
		$plain = $this->parser->parse($this->crypto->decryptString($outer['encryption_cipher_text'], $this->keys()));
		$plain['updated_time'] = $outer['updated_time'];
		$this->assertSame($raw, $serializer->serialize($serializer->encryptedItem($plain, $outer['encryption_cipher_text'])));
	}

	public function testDatabaseSeal(): void {
		$key = E2eeSession::deriveDataKey($this->masterKey(), 'alice');
		$this->assertNotSame($key, E2eeSession::deriveDataKey($this->masterKey(), 'bob'));
		$at = E2eeSession::context(str_repeat('a', 32), 'title');
		$sealed = E2eeSession::sealWith($key, 'Grüezi 👋', $at);
		$this->assertTrue(E2eeSession::isSealed($sealed));
		// Base64 can contain "Gr" by chance; the plain text cannot be in it.
		$this->assertStringNotContainsString('Grüezi', $sealed);
		$this->assertStringNotContainsString(base64_encode('Grüezi'), $sealed);
		$this->assertSame('Grüezi 👋', E2eeSession::openWith($key, $sealed, $at));
		$this->assertNull(E2eeSession::openWith(E2eeSession::deriveDataKey($this->masterKey(), 'bob'), $sealed, $at));
	}

	public function testDatabaseSealIsBoundToRowAndColumn(): void {
		$key = E2eeSession::deriveDataKey($this->masterKey(), 'alice');
		$sealed = E2eeSession::sealWith($key, 'secret', E2eeSession::context(str_repeat('a', 32), 'title'));
		// Copied into another row or column, the value does not open.
		$this->assertNull(E2eeSession::openWith($key, $sealed, E2eeSession::context(str_repeat('b', 32), 'title')));
		$this->assertNull(E2eeSession::openWith($key, $sealed, E2eeSession::context(str_repeat('a', 32), 'body')));
		$this->assertNull(E2eeSession::openWith($key, $sealed, ''));
	}

	public function testOldSealFormatIsSealedButNotOpened(): void {
		$key = E2eeSession::deriveDataKey($this->masterKey(), 'alice');
		// Format v1 (0.8 to 0.10): fixed associated data "joplinnc".
		$iv = random_bytes(12);
		$tag = '';
		$ct = openssl_encrypt('old', 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, 'joplinnc', 16);
		$v1 = "\u{E001}v1:" . base64_encode($iv . $ct . $tag);
		$this->assertTrue(E2eeSession::isSealed($v1), 'never shown as plain text');
		$this->assertNull(E2eeSession::openWith($key, $v1, E2eeSession::context(str_repeat('a', 32), 'title')));
	}
}
