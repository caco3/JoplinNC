<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Tests\Unit;

use OCA\JoplinNC\Db\ItemRepository;
use OCA\JoplinNC\Service\E2eeSession;
use OCA\JoplinNC\Service\JoplinCryptoException;
use OCP\IDBConnection;
use OCP\ISession;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;

/** Decrypted end-to-end encrypted notes are stored sealed; reading them back needs the row. */
class SealedStorageTest extends TestCase {
	private const ID = 'a0000000000000000000000000000001';
	private const OTHER = 'b0000000000000000000000000000002';

	/** @var array<string, mixed> */
	private array $sessionData = [];
	private string $uid = 'alice';

	private function session(): E2eeSession {
		$session = $this->createMock(ISession::class);
		$session->method('get')->willReturnCallback(fn ($k) => $this->sessionData[$k] ?? null);
		$session->method('set')->willReturnCallback(function ($k, $v) {
			$this->sessionData[$k] = $v;
		});
		$session->method('remove')->willReturnCallback(function ($k) {
			unset($this->sessionData[$k]);
		});
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturnCallback(fn () => $this->uid);
		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);
		return new E2eeSession($session, $userSession);
	}

	private function unlocked(): E2eeSession {
		$e2ee = $this->session();
		$master = str_repeat('11', 32);
		$e2ee->store('alice', ['mk' => $master], 'mk', E2eeSession::deriveDataKey($master, 'alice'));
		return $e2ee;
	}

	private function repository(E2eeSession $e2ee, bool $utf8mb4 = true): ItemRepository {
		$db = $this->createMock(IDBConnection::class);
		$db->method('supports4ByteText')->willReturn($utf8mb4);
		return new ItemRepository($db, $e2ee);
	}

	public function testSealNeedsAnUnlockedSession(): void {
		$this->expectException(JoplinCryptoException::class);
		$this->session()->seal('x', E2eeSession::context(self::ID, 'title'));
	}

	public function testFieldOpensTheValueSealedForThisRowAndColumn(): void {
		$e2ee = $this->unlocked();
		$items = $this->repository($e2ee);
		$row = ['item_id' => self::ID, 'title' => $e2ee->seal('Geheim 🔒', E2eeSession::context(self::ID, 'title'))];

		$this->assertSame('Geheim 🔒', $items->field($row, 'title'));
		// Moved to another note, or into another column, it reads as empty.
		$this->assertSame('', $items->field(['item_id' => self::OTHER, 'title' => $row['title']], 'title'));
		$this->assertSame('', $items->field(['item_id' => self::ID, 'body' => $row['title']], 'body'));
		// Without the row, a sealed value is never opened.
		$this->assertSame('', $items->dec($row['title']));
	}

	public function testMetaIsOpenedWithItsRow(): void {
		$e2ee = $this->unlocked();
		$items = $this->repository($e2ee);
		$meta = $e2ee->seal('{"author":"Alice"}', E2eeSession::context(self::ID, 'meta'));

		$this->assertSame(['author' => 'Alice'], $items->meta(['item_id' => self::ID, 'meta' => $meta]));
		$this->assertSame([], $items->meta(['item_id' => self::OTHER, 'meta' => $meta]));
	}

	public function testLockedOrOtherUserReadsNothing(): void {
		$e2ee = $this->unlocked();
		$sealed = $e2ee->seal('text', E2eeSession::context(self::ID, 'body'));
		$this->uid = 'bob';
		$this->assertNull($e2ee->dataKey());
		$this->assertNull($e2ee->open($sealed, E2eeSession::context(self::ID, 'body')));
		$this->uid = 'alice';
		$e2ee->clear();
		$this->assertFalse($e2ee->isUnlocked('alice'));
		$this->assertSame('', $this->repository($e2ee)->field(['item_id' => self::ID, 'body' => $sealed], 'body'));
	}

	public function testSessionUnlockedBeforeTheSealUpdateCountsAsLocked(): void {
		$master = str_repeat('11', 32);
		// What a 0.10 session holds: no seal version.
		$this->sessionData['joplinnc_e2ee'] = ['uid' => 'alice', 'keys' => ['mk' => $master], 'active' => 'mk', 'dataKey' => base64_encode(E2eeSession::deriveDataKey($master, 'alice'))];

		$this->assertFalse($this->session()->isUnlocked('alice'));
		$this->assertTrue($this->unlocked()->isUnlocked('alice'));
	}

	public function testFourByteCharactersAreEscapedWithoutUtf8mb4(): void {
		$items = $this->repository($this->session(), false);
		$stored = $items->enc('Hi 👋 ');
		$this->assertStringNotContainsString('👋', $stored);
		$this->assertSame('Hi 👋 ', $items->dec($stored));
		$this->assertSame('Hi 👋 ', $items->field(['item_id' => self::ID, 'title' => $stored], 'title'));
	}
}
