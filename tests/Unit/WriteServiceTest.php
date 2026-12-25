<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Tests\Unit;

use OCA\JoplinNC\Db\ItemRepository;
use OCA\JoplinNC\Service\AppSettings;
use OCA\JoplinNC\Service\ClientFactory;
use OCA\JoplinNC\Service\E2eeService;
use OCA\JoplinNC\Service\ItemParser;
use OCA\JoplinNC\Service\ItemSerializer;
use OCA\JoplinNC\Service\JoplinServerClient;
use OCA\JoplinNC\Service\JoplinServerException;
use OCA\JoplinNC\Service\WriteException;
use OCA\JoplinNC\Service\WriteService;
use OCP\Config\IUserConfig;
use PHPUnit\Framework\TestCase;

/**
 * Writes to the sync target: re-read before upload, conflict copies like Joplin's
 * Synchronizer, and the checks before anything is written.
 */
class WriteServiceTest extends TestCase {
	private const USER = 'alice';
	private const BASE = 1_700_000_000_000;

	/** @var array<string, string> remote items: name => content */
	private array $remote = [];
	/** @var array<string, array> local rows: id => parsed item */
	private array $local = [];
	/** @var list<string> calls to the sync target, in order */
	private array $calls = [];
	private ?array $info = ['version' => 3, 'e2ee' => ['value' => false]];
	/** @var array<string, int> local store mode (PLAIN, SEALED) by item id */
	private array $stored = [];
	private bool $unlocked = false;
	private ?JoplinServerException $lockError = null;

	private function service(): WriteService {
		$parser = new ItemParser();
		$client = $this->createMock(JoplinServerClient::class);
		$client->method('getInfo')->willReturnCallback(fn () => $this->info);
		$client->method('getItemContent')->willReturnCallback(function (string $name) {
			$this->calls[] = 'get ' . $name;
			return $this->remote[$name] ?? null;
		});
		$client->method('putItemContent')->willReturnCallback(function (string $name, string $content) {
			$this->calls[] = 'put ' . $name;
			$this->remote[$name] = $content;
		});
		$client->method('acquireLock')->willReturnCallback(function () {
			if ($this->lockError !== null) {
				throw $this->lockError;
			}
			$this->calls[] = 'lock';
			return [];
		});
		$client->method('releaseLock')->willReturnCallback(function () {
			$this->calls[] = 'unlock';
		});
		$clients = $this->createMock(ClientFactory::class);
		$clients->method('forUser')->willReturn($client);
		$clients->method('withRetry')->willReturnCallback(fn ($u, $c, callable $fn) => $fn($c));

		$items = $this->createMock(ItemRepository::class);
		$items->method('find')->willReturnCallback(fn ($u, string $id) => isset($this->local[$id])
			? ['item_id' => $id, 'item_type' => $this->local[$id]['type_'] ?? 1, 'title' => $this->local[$id]['title'], 'body' => $this->local[$id]['body'], 'deleted_time' => $this->local[$id]['deleted_time'] ?? 0, 'parent_id' => '']
			: null);
		$items->method('upsert')->willReturnCallback(function ($u, array $item, int $mode = ItemRepository::PLAIN) {
			$this->local[$item['id']] = $item;
			$this->stored[$item['id']] = $mode;
		});
		$items->method('delete')->willReturnCallback(function ($u, string $id) {
			unset($this->local[$id]);
		});
		$items->method('meta')->willReturnCallback(fn (array $row) => ['id' => $row['item_id'], 'type_' => 1, 'parent_id' => NoteText::id('f'), 'updated_time' => 1]);
		$items->method('field')->willReturnCallback(fn (array $row, string $col) => (string)$row[$col]);
		$items->method('item')->willReturnCallback(fn (array $row) => ['id' => $row['item_id'], 'type_' => 1, 'parent_id' => NoteText::id('f'), 'updated_time' => 1, 'title' => $row['title'], 'body' => $row['body']]);

		$config = $this->createMock(IUserConfig::class);
		$config->method('getValueString')->willReturn(NoteText::id('c'));
		$e2ee = $this->createMock(E2eeService::class);
		$e2ee->method('isUnlocked')->willReturnCallback(fn () => $this->unlocked);

		return new WriteService($clients, $parser, new ItemSerializer(), $items, $config, $e2ee, $this->createMock(AppSettings::class));
	}

	private function remoteNote(string $c, string $title, int $updated, string $body = ''): void {
		$this->remote[NoteText::id($c) . '.md'] = NoteText::note(NoteText::id($c), $title, $updated, $body);
	}

	private function remoteParsed(string $id): array {
		return (new ItemParser())->parse($this->remote[$id . '.md']);
	}

	public function testUpdateUploadsANewerVersionUnderTheLock(): void {
		$this->remoteNote('a', 'Shopping', self::BASE, 'Milk');
		$result = $this->service()->updateNote(self::USER, NoteText::id('a'), ['title' => 'Shopping list', 'body' => 'Milk, bread'], self::BASE);

		$this->assertSame(['id' => NoteText::id('a'), 'conflictId' => ''], $result);
		$stored = $this->remoteParsed(NoteText::id('a'));
		$this->assertSame('Shopping list', $stored['title']);
		$this->assertSame('Milk, bread', $stored['body']);
		$this->assertGreaterThan(self::BASE, $stored['updated_time']);
		$this->assertSame(['lock', 'get ' . NoteText::id('a') . '.md', 'put ' . NoteText::id('a') . '.md', 'unlock'], $this->calls);
		$this->assertSame('Milk, bread', $this->local[NoteText::id('a')]['body']);
	}

	/** Like Note.moveToFolder() and Note.batchDelete() in Joplin: the date the user sees belongs to the content. */
	public function testMovingANoteKeepsItsModificationDate(): void {
		$this->remoteNote('a', 'Old note', self::BASE);
		$this->local[NoteText::id('f')] = ['title' => 'Work', 'body' => '', 'type_' => 2];
		$service = $this->service();
		$times = function (): array {
			$note = $this->remoteParsed(NoteText::id('a'));
			return [$note['updated_time'] > self::BASE, $note['user_updated_time'] === self::BASE];
		};
		foreach ([['parentId' => NoteText::id('f')], ['deleted' => true], ['deleted' => false]] as $change) {
			$this->remoteNote('a', 'Old note', self::BASE);
			$service->updateNote(self::USER, NoteText::id('a'), $change, null);
			$this->assertSame([true, true], $times(), (string)json_encode($change));
		}
		$this->remoteNote('a', 'Old note', self::BASE);
		$this->local[NoteText::id('a')] = $this->remoteParsed(NoteText::id('a'));
		$this->remote[NoteText::id('a') . '.md'] = str_replace('deleted_time: 0', 'deleted_time: 5', $this->remote[NoteText::id('a') . '.md']);
		$service->restoreNote(self::USER, NoteText::id('a'));
		$this->assertSame([true, true], $times(), 'restored');

		$service->updateNote(self::USER, NoteText::id('a'), ['isTodo' => true], null);
		$this->assertSame([true, false], $times(), 'other changes count');
	}

	public function testTextChangedElsewhereBecomesAConflictCopy(): void {
		// Opened at BASE, changed in another Joplin app since.
		$this->remoteNote('a', 'Shopping', self::BASE + 5000, 'Milk, eggs (other app)');
		$result = $this->service()->updateNote(self::USER, NoteText::id('a'), ['body' => 'Milk, bread (mine)'], self::BASE);

		$this->assertSame(NoteText::id('a'), $result['id']);
		$this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $result['conflictId']);
		$this->assertSame('Milk, eggs (other app)', $this->remoteParsed(NoteText::id('a'))['body'], 'the other version stays');
		$copy = $this->remoteParsed($result['conflictId']);
		$this->assertSame('Milk, bread (mine)', $copy['body']);
		$this->assertSame(1, (int)$copy['is_conflict']);
		$this->assertSame(NoteText::id('a'), $copy['conflict_original_id']);
		$this->assertSame('Milk, eggs (other app)', $this->local[NoteText::id('a')]['body']);
	}

	public function testTheConflictCopyOfANoteInTheTrashIsNotInTheTrash(): void {
		$this->remoteNote('a', 'Shopping', self::BASE + 5000, 'Milk');
		$name = NoteText::id('a') . '.md';
		$this->remote[$name] = str_replace('deleted_time: 0', 'deleted_time: ' . self::BASE, $this->remote[$name]);
		$result = $this->service()->updateNote(self::USER, NoteText::id('a'), ['body' => 'Milk, bread (mine)'], self::BASE);
		$copy = $this->remoteParsed($result['conflictId']);
		$this->assertSame(['Milk, bread (mine)', 0], [$copy['body'], (int)$copy['deleted_time']]);
		$this->assertSame(self::BASE, (int)$this->remoteParsed(NoteText::id('a'))['deleted_time'], 'the note itself stays there');
	}

	public function testOtherChangesElsewhereAreNoConflict(): void {
		$this->remoteNote('a', 'Shopping', self::BASE + 5000, 'Milk');
		$result = $this->service()->updateNote(self::USER, NoteText::id('a'), ['todoDue' => 1_900_000_000_000], self::BASE);

		$this->assertSame('', $result['conflictId']);
		$this->assertSame(1_900_000_000_000, (int)$this->remoteParsed(NoteText::id('a'))['todo_due']);
	}

	public function testSameTextAsElsewhereIsNoConflict(): void {
		$this->remoteNote('a', 'Shopping', self::BASE + 5000, 'Milk');
		$result = $this->service()->updateNote(self::USER, NoteText::id('a'), ['body' => 'Milk'], self::BASE);
		$this->assertSame('', $result['conflictId']);
	}

	public function testNoteDeletedElsewhereKeepsTheEditAsConflictCopy(): void {
		$this->local[NoteText::id('a')] = ['id' => NoteText::id('a'), 'title' => 'Shopping', 'body' => 'Milk'];
		$result = $this->service()->updateNote(self::USER, NoteText::id('a'), ['body' => 'Milk and honey'], self::BASE);

		$this->assertSame('', $result['id']);
		$this->assertSame('Milk and honey', $this->remoteParsed($result['conflictId'])['body']);
		$this->assertArrayNotHasKey(NoteText::id('a'), $this->local);
	}

	public function testNoteDeletedElsewhereWithoutTextChangeIsReported(): void {
		$this->local[NoteText::id('a')] = ['id' => NoteText::id('a'), 'title' => 'Shopping', 'body' => 'Milk'];
		try {
			$this->service()->updateNote(self::USER, NoteText::id('a'), ['todoDue' => 5], self::BASE);
			$this->fail('expected WriteException');
		} catch (WriteException $e) {
			$this->assertSame(404, $e->getHttpStatus());
		}
		$this->assertArrayNotHasKey(NoteText::id('a'), $this->local);
		$this->assertContains('unlock', $this->calls, 'the lock is released after an error');
	}

	public function testNothingIsWrittenToALockedEncryptedTarget(): void {
		$this->info = ['version' => 3, 'e2ee' => ['value' => true]];
		$this->remoteNote('a', 'Shopping', self::BASE);
		try {
			$this->service()->updateNote(self::USER, NoteText::id('a'), ['body' => 'x'], self::BASE);
			$this->fail('expected WriteException');
		} catch (WriteException $e) {
			$this->assertSame(423, $e->getHttpStatus());
		}
		$this->assertSame([], $this->calls);
	}

	public function testItemsOfAnEncryptedTargetAreStoredSealed(): void {
		$this->info = ['version' => 3, 'e2ee' => ['value' => true]];
		$this->unlocked = true;
		// Restoring a note that is not in the trash only stores what the target holds.
		$this->remoteNote('a', 'Shopping', self::BASE);
		$this->local[NoteText::id('a')] = ['title' => 'Shopping', 'body' => ''];
		$this->service()->restoreNote(self::USER, NoteText::id('a'));
		$this->assertSame(ItemRepository::SEALED, $this->stored[NoteText::id('a')]);
	}

	public function testTargetNotSetUpOrOfAnotherVersionIsRefused(): void {
		foreach ([null, ['version' => 2]] as $info) {
			$this->info = $info;
			try {
				$this->service()->updateNote(self::USER, NoteText::id('a'), ['body' => 'x'], null);
				$this->fail('expected WriteException');
			} catch (WriteException $e) {
				$this->assertSame(409, $e->getHttpStatus());
			}
		}
		$this->assertSame([], $this->calls);
	}

	public function testTheTextOfALockedNoteIsNotChanged(): void {
		$name = NoteText::id('a') . '.md';
		$this->remoteNote('a', 'Secret', self::BASE, 'JED01000022cipher');
		$this->remote[$name] = str_replace("\ntype_: 1", "\nis_locked: 1\ntype_: 1", $this->remote[$name]);
		foreach ([self::BASE, self::BASE - 1] as $base) {
			try {
				$this->service()->updateNote(self::USER, NoteText::id('a'), ['body' => 'typed'], $base);
				$this->fail('expected a WriteException');
			} catch (WriteException $e) {
				$this->assertSame(409, $e->getHttpStatus());
			}
		}
		$this->assertCount(1, $this->remote, 'no conflict copy in clear either');
		$this->assertSame('JED01000022cipher', $this->remoteParsed(NoteText::id('a'))['body']);

		// Moving it or marking it as a to-do leaves the text alone.
		$this->service()->updateNote(self::USER, NoteText::id('a'), ['isTodo' => true], null);
		$note = $this->remoteParsed(NoteText::id('a'));
		$this->assertSame(['JED01000022cipher', 1, 1], [$note['body'], (int)$note['is_locked'], (int)$note['is_todo']]);
	}

	public function testNothingIsWrittenToDataThatNeedsANewerJoplin(): void {
		$this->remoteNote('a', 'N', self::BASE, 'x');
		foreach (['3.7.0', '3.0.0', '', null] as $version) {
			$this->info = ['version' => 3, 'appMinVersion' => $version];
			$this->assertSame('', $this->service()->updateNote(self::USER, NoteText::id('a'), ['isTodo' => true], null)['conflictId']);
		}
		$this->info = ['version' => 3, 'appMinVersion' => '3.10.0'];
		$this->calls = [];
		try {
			$this->service()->updateNote(self::USER, NoteText::id('a'), ['body' => 'y'], self::BASE);
			$this->fail('expected a WriteException');
		} catch (WriteException $e) {
			$this->assertSame(409, $e->getHttpStatus());
		}
		$this->assertSame([], $this->calls);
	}

	public function testLockHeldByAnUpgradeIsReported(): void {
		$this->remoteNote('a', 'Shopping', self::BASE);
		$this->lockError = new JoplinServerException('locked', 409);
		$this->expectException(WriteException::class);
		$this->expectExceptionMessage('upgrading or repairing');
		$this->service()->updateNote(self::USER, NoteText::id('a'), ['body' => 'x'], self::BASE);
	}

	public function testInvalidIdsAreRejected(): void {
		$this->expectException(WriteException::class);
		$this->service()->updateNote(self::USER, '../etc/passwd', ['body' => 'x'], null);
	}

	public function testTextIsKeptWhenTheNoteAndItsCachedCopyAreGone(): void {
		$result = $this->service()->updateNote(self::USER, NoteText::id('a'), ['title' => 'T', 'body' => 'typed text'], self::BASE);

		$this->assertSame('', $result['id']);
		$copy = $this->remoteParsed($result['conflictId']);
		$this->assertSame(['T', 'typed text', 1, NoteText::id('a')],
			[$copy['title'], $copy['body'], (int)$copy['is_conflict'], $copy['conflict_original_id']]);
	}

	public function testANoteRestoredElsewhereIsNotDeletedPermanently(): void {
		$id = NoteText::id('a');
		$this->local[$id] = ['id' => $id, 'title' => 'N', 'body' => 'old', 'deleted_time' => self::BASE];
		$this->remoteNote('a', 'N', self::BASE + 60_000, 'restored and changed');
		try {
			$this->service()->deleteNotePermanently(self::USER, $id);
			$this->fail('expected a WriteException');
		} catch (WriteException $e) {
			$this->assertSame(409, $e->getHttpStatus());
		}
		$this->assertSame('restored and changed', $this->local[$id]['body']);
	}
}
