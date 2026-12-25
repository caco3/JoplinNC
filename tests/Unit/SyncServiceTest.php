<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Tests\Unit;

use OCA\JoplinNC\Db\ItemRepository;
use OCA\JoplinNC\Service\ClientFactory;
use OCA\JoplinNC\Service\CredentialStore;
use OCA\JoplinNC\Service\E2eeService;
use OCA\JoplinNC\Service\ItemParser;
use OCA\JoplinNC\Service\JoplinServerClient;
use OCA\JoplinNC\Service\JoplinServerException;
use OCA\JoplinNC\Service\ResourceCache;
use OCA\JoplinNC\Service\SyncService;
use OCA\JoplinNC\Service\SyncTarget;
use OCA\JoplinNC\Service\TargetState;
use OCA\JoplinNC\Service\WebDavClient;
use OCP\Config\IUserConfig;
use OCP\DB\Exception as DbException;
use OCP\Lock\ILockingProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The sync from the target into the local store, with the target, the database and the
 * settings replaced by in-memory fakes.
 */
class SyncServiceTest extends TestCase {
	private const USER = 'alice';

	/** @var array<string, array<string, mixed>> local items: id => parsed item */
	private array $local = [];
	/** @var array<string, string> user settings */
	private array $config = [];
	/** @var array<string, array<string, string>> TargetState files */
	private array $state = [];
	/** @var array<string, string> remote items: id => content */
	private array $remote = [];

	/** @var array<string, DbException> items the database refuses: id => its error */
	private array $refuse = [];
	/** @var list<string> items that cannot be read because the connection fails */
	private array $unreachable = [];

	private ClientFactory $clients;
	private SyncTarget $client;

	private static function id(string $c): string {
		return NoteText::id($c);
	}

	private static function note(string $id, string $title, int $updatedMs): string {
		return NoteText::note($id, $title, $updatedMs);
	}

	private function service(): SyncService {
		$items = $this->createMock(ItemRepository::class);
		$items->method('upsert')->willReturnCallback(function (string $u, array $item) {
			if (isset($this->refuse[$item['id']])) {
				throw $this->refuse[$item['id']];
			}
			$this->local[$item['id']] = $item;
		});
		$items->method('updatedTime')->willReturnCallback(fn (string $u, string $id) => isset($this->local[$id]) ? (int)$this->local[$id]['updated_time'] : null);
		$items->method('updatedTimes')->willReturnCallback(fn () => array_map(fn ($i) => (int)$i['updated_time'], $this->local));
		$items->method('delete')->willReturnCallback(function (string $u, string $id) {
			unset($this->local[$id]);
		});
		$items->method('deleteAll')->willReturnCallback(function () {
			$this->local = [];
		});

		$config = $this->createMock(IUserConfig::class);
		$config->method('getValueString')->willReturnCallback(fn ($u, $app, $key, $default = '') => $this->config[$key] ?? $default);
		$config->method('setValueString')->willReturnCallback(function ($u, $app, $key, $value) {
			$this->config[$key] = $value;
			return true;
		});
		$config->method('deleteUserConfig')->willReturnCallback(function ($u, $app, $key) {
			unset($this->config[$key]);
		});

		$state = $this->createMock(TargetState::class);
		$state->method('load')->willReturnCallback(fn () => $this->state['webdav'] ?? []);
		$state->method('save')->willReturnCallback(function ($u, array $s) {
			$this->state['webdav'] = $s;
		});
		$state->method('loadSeen')->willReturnCallback(fn () => $this->state['seen'] ?? []);
		$state->method('saveSeen')->willReturnCallback(function ($u, array $s) {
			$this->state['seen'] = $s;
		});
		$state->method('clearSeen')->willReturnCallback(function () {
			unset($this->state['seen']);
		});
		$state->method('clear')->willReturnCallback(function () {
			$this->state = [];
		});

		$this->clients = $this->createMock(ClientFactory::class);
		$this->clients->method('forUser')->willReturnCallback(fn () => $this->client);
		$this->clients->method('withRetry')->willReturnCallback(fn ($u, $c, callable $fn) => $fn($c));

		$credentials = $this->createMock(CredentialStore::class);
		$credentials->method('isConfigured')->willReturn(true);
		$credentials->method('getKind')->willReturn('test');
		$credentials->method('getServerUrl')->willReturn('https://example.com');
		$credentials->method('getEmail')->willReturn('alice@example.com');

		return new SyncService(
			$this->clients,
			$items,
			new ItemParser(),
			$this->createMock(ResourceCache::class),
			$config,
			$this->createMock(ILockingProvider::class),
			$this->createMock(LoggerInterface::class),
			$state,
			$this->createMock(E2eeService::class),
			$credentials,
		);
	}

	/**
	 * A Joplin Server whose delta lists the remote items, $pageSize per page; with a cursor,
	 * only the items listed in $changes.
	 * @param list<array{0: string, 1: int}> $changes id, change type (1 created, 3 deleted)
	 */
	private function joplinServer(int $pageSize = 100, array $changes = [], bool $resync = false): void {
		$client = $this->createMock(JoplinServerClient::class);
		$client->method('getItemContent')->willReturnCallback(function (string $name) {
			if (in_array(substr($name, 0, 32), $this->unreachable, true)) {
				throw new JoplinServerException('offline');
			}
			return $this->remote[substr($name, 0, 32)] ?? null;
		});
		$client->method('delta')->willReturnCallback(function (?string $cursor) use ($pageSize, $changes, $resync) {
			if ($cursor !== null && $resync) {
				throw new JoplinServerException('resync', 400, 'resyncRequired');
			}
			$all = $cursor === null || str_starts_with($cursor, 'full')
				? array_map(fn ($id) => [$id, 1], array_keys($this->remote))
				: $changes;
			$offset = $cursor !== null && str_starts_with($cursor, 'full') ? (int)substr($cursor, 4) : 0;
			$page = array_slice($all, $offset, $pageSize);
			$more = $offset + $pageSize < count($all);
			return [
				'items' => array_map(fn ($c) => ['item_name' => $c[0] . '.md', 'type' => $c[1]], $page),
				'cursor' => $more ? 'full' . ($offset + $pageSize) : 'end',
				'has_more' => $more,
			];
		});
		$this->client = $client;
	}

	private function webDav(): void {
		$client = $this->createMock(WebDavClient::class);
		$client->method('listRoot')->willReturnCallback(function () {
			$out = [];
			foreach ($this->remote as $id => $content) {
				$out[$id . '.md'] = ['etag' => md5($content)];
			}
			return $out;
		});
		$client->method('getItemContent')->willReturnCallback(fn (string $name) => $this->remote[substr($name, 0, 32)] ?? null);
		$client->method('getMany')->willReturnCallback(function (array $names) {
			$out = [];
			foreach ($names as $name) {
				$out[$name] = $this->remote[substr($name, 0, 32)] ?? null;
			}
			return $out;
		});
		$this->client = $client;
	}

	private function oldNote(string $c, string $title): void {
		$this->remote[self::id($c)] = self::note(self::id($c), $title, 1_700_000_000_000);
	}

	/** A local copy of an item that is no longer on the target. */
	private function staleLocal(string $c, int $updatedMs = 1_600_000_000_000): void {
		$this->local[self::id($c)] = ['id' => self::id($c), 'type_' => 1, 'updated_time' => $updatedMs];
	}

	public function testFullReadOfJoplinServerRemovesItemsThatAreGone(): void {
		$this->oldNote('a', 'Kept');
		$this->oldNote('b', 'Also kept');
		$this->staleLocal('c');
		$this->joplinServer();

		$result = $this->service()->sync(self::USER);

		$this->assertTrue($result['done']);
		$this->assertSame([self::id('a'), self::id('b')], array_keys($this->local));
		$this->assertSame('', $this->config['sweep_since']);
		$this->assertArrayNotHasKey('seen', $this->state);
	}

	public function testSweepWaitsForTheLastPageAcrossSyncs(): void {
		foreach (['a', 'b', 'c', 'd'] as $c) {
			$this->oldNote($c, "Note $c");
		}
		$this->staleLocal('e');
		$this->joplinServer(pageSize: 1);
		$sync = $this->service();

		// Out of time after the first page: nothing is swept yet.
		$first = $sync->sync(self::USER, 0.0);
		$this->assertFalse($first['done']);
		$this->assertArrayHasKey(self::id('e'), $this->local);
		$this->assertSame([self::id('a') => true], $this->state['seen']);

		$second = $sync->sync(self::USER);
		$this->assertTrue($second['done']);
		$this->assertArrayNotHasKey(self::id('e'), $this->local);
		$this->assertCount(4, $this->local);
	}

	public function testIncrementalSyncDoesNotSweep(): void {
		$this->oldNote('a', 'Changed');
		$this->staleLocal('c');
		$this->config['cursor'] = 'end';
		$this->config['scan_version'] = '99';
		$this->joplinServer(changes: [[self::id('a'), 1]]);

		$this->service()->sync(self::USER);

		$this->assertArrayHasKey(self::id('c'), $this->local, 'only a full read can tell what is gone');
		$this->assertArrayHasKey(self::id('a'), $this->local);
	}

	public function testResyncRequiredStartsAFullReadWithSweep(): void {
		$this->oldNote('a', 'Kept');
		$this->staleLocal('c');
		$this->config['cursor'] = 'old';
		$this->config['scan_version'] = '99';
		$this->joplinServer(resync: true);

		$this->service()->sync(self::USER);

		$this->assertSame([self::id('a')], array_keys($this->local));
	}

	public function testItemsChangedLocallyDuringTheFullReadAreKept(): void {
		$this->oldNote('a', 'Kept');
		// Just saved in JoplinNC, not yet in the delta that is being read.
		$this->staleLocal('n', (int)(microtime(true) * 1000) + 60_000);
		$this->joplinServer();

		$this->service()->sync(self::USER);

		$this->assertArrayHasKey(self::id('n'), $this->local);
	}

	public function testDeletionsInTheFullDeltaAreNotKept(): void {
		$this->oldNote('a', 'Kept');
		$this->local[self::id('a')] = ['id' => self::id('a'), 'type_' => 1, 'updated_time' => 1];
		$this->joplinServer();
		$service = $this->service();
		$service->sync(self::USER);

		// Next full read: the delta lists "a" as deleted.
		unset($this->remote[self::id('a')]);
		$this->config['cursor'] = '';
		$this->joplinServer(changes: []);
		$client = $this->createMock(JoplinServerClient::class);
		$client->method('delta')->willReturn(['items' => [['item_name' => self::id('a') . '.md', 'type' => 3]], 'cursor' => 'end', 'has_more' => false]);
		$this->client = $client;
		$service->sync(self::USER);

		$this->assertSame([], $this->local);
	}

	public function testFullReadOfWebDavRemovesItemsThatAreGone(): void {
		$this->oldNote('a', 'Kept');
		$this->staleLocal('c');
		$this->webDav();

		$this->service()->sync(self::USER);

		$this->assertSame([self::id('a')], array_keys($this->local));
	}

	public function testWebDavDeletionsAreAppliedFromTheListing(): void {
		$this->oldNote('a', 'Kept');
		$this->oldNote('b', 'Deleted later');
		$this->webDav();
		$service = $this->service();
		$service->sync(self::USER);
		$this->assertCount(2, $this->local);

		unset($this->remote[self::id('b')]);
		$service->sync(self::USER);

		$this->assertSame([self::id('a')], array_keys($this->local));
	}

	public function testResetForgetsTheSweep(): void {
		$this->config['sweep_since'] = '123';
		$this->state['seen'] = [self::id('a') => true];
		$this->joplinServer();

		$this->service()->reset(self::USER);

		$this->assertArrayNotHasKey('sweep_since', $this->config);
		$this->assertSame([], $this->state);
	}

	private function dbError(int $reason): DbException {
		return new class($reason) extends DbException {
			public function __construct(private int $why) {
				parent::__construct('refused');
			}
			public function getReason(): int {
				return $this->why;
			}
		};
	}

	public static function targets(): array {
		return ['Joplin Server' => ['joplinServer'], 'WebDAV' => ['webDav']];
	}

	#[DataProvider('targets')]
	public function testAnItemTheDatabaseRefusesDoesNotStopTheOthers(string $target): void {
		$this->oldNote('a', 'refused');
		$this->oldNote('b', 'fine');
		$this->$target();
		$this->refuse[self::id('a')] = $this->dbError(DbException::REASON_DRIVER);

		$service = $this->service();
		$result = $service->sync(self::USER);
		$this->assertTrue($result['done']);
		$this->assertSame([self::id('b')], array_keys($this->local));
		$this->assertStringContainsString('could not be stored', $result['error']);
		$this->assertSame($result['error'], $service->state(self::USER)['error']);

		// Still refused in the next sync: still said so.
		$this->assertStringContainsString('could not be stored', $service->sync(self::USER)['error']);

		// Stored once the database takes it, although it did not change on the target.
		$this->refuse = [];
		$result = $service->sync(self::USER);
		$this->assertSame(['', 1], [$result['error'], $result['changed']]);
		$this->assertEqualsCanonicalizing([self::id('a'), self::id('b')], array_keys($this->local));
		$this->assertSame('', $this->config['rejected_items']);
	}

	public function testARefusedItemThatIsGoneFromTheTargetIsForgotten(): void {
		$this->oldNote('a', 'refused');
		$this->joplinServer();
		$this->refuse[self::id('a')] = $this->dbError(DbException::REASON_DRIVER);
		$service = $this->service();
		$service->sync(self::USER);
		$this->remote = [];
		$this->assertSame('', $service->sync(self::USER)['error']);
	}

	/** The cursor is past them already: an item missing on the list would never be read again. */
	public function testRefusedItemsAreRememberedWhenTheConnectionFails(): void {
		foreach (['a', 'b', 'c'] as $c) {
			$this->oldNote($c, 'refused');
			$this->refuse[self::id($c)] = $this->dbError(DbException::REASON_DRIVER);
		}
		$this->joplinServer();
		$service = $this->service();
		$service->sync(self::USER);
		$this->unreachable = [self::id('b')];
		$this->assertSame('offline', $service->sync(self::USER)['error']);

		$this->unreachable = [];
		$this->refuse = [];
		$this->assertSame(['', 3], [($result = $service->sync(self::USER))['error'], $result['changed']]);
		$this->assertCount(3, $this->local);
	}

	public function testATroubledDatabaseStopsTheSyncAndKeepsTheCursor(): void {
		$this->oldNote('a', 'x');
		$this->joplinServer();
		$this->refuse[self::id('a')] = $this->dbError(DbException::REASON_CONNECTION_LOST);
		$service = $this->service();
		try {
			$service->sync(self::USER);
			$this->fail('expected the database error');
		} catch (DbException) {
			$this->assertSame('', $this->config['cursor'] ?? '');
			$this->assertArrayNotHasKey('rejected_items', $this->config);
		}
		$this->refuse = [];
		$service->sync(self::USER);
		$this->assertArrayHasKey(self::id('a'), $this->local);
	}

	public function testManyRefusedItemsStopTheSync(): void {
		for ($i = 0; $i < 25; $i++) {
			$id = sprintf('%032x', $i + 1);
			$this->remote[$id] = self::note($id, 'n', 1_700_000_000_000);
			$this->refuse[$id] = $this->dbError(DbException::REASON_DRIVER);
		}
		$this->joplinServer();
		$this->expectException(DbException::class);
		$this->service()->sync(self::USER);
	}
}
