<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Tests\Unit;

use OCA\JoplinNC\Db\ItemRepository;
use OCA\JoplinNC\Service\AppSettings;
use OCA\JoplinNC\Service\ClientFactory;
use OCA\JoplinNC\Service\E2eeService;
use OCA\JoplinNC\Service\E2eeSession;
use OCA\JoplinNC\Service\ItemParser;
use OCA\JoplinNC\Service\ItemSerializer;
use OCA\JoplinNC\Service\JoplinServerClient;
use OCA\JoplinNC\Service\JoplinServerException;
use OCA\JoplinNC\Service\WriteService;
use OCA\JoplinNC\Tests\Unit\Db\FakeDatabase;
use OCP\Config\IUserConfig;
use OCP\ISession;
use OCP\IUserSession;

/**
 * A sync target without encryption in memory, with the real WriteService and ItemRepository (on an
 * in-memory SQLite) on top: for tests of changes that depend on several stored items.
 */
trait MemoryTarget {
	private const USER = 'alice';
	private const BASE = 1_700_000_000_000;

	/** @var array<string, string> items on the target: name => content */
	private array $remote = [];
	/** @var list<string> calls to the target, in order */
	private array $calls = [];
	/** The target fails when it is asked for this item. */
	private string $broken = '';
	private FakeDatabase $db;
	private ItemRepository $items;
	private WriteService $writer;

	protected function setUp(): void {
		$this->db = new FakeDatabase(fn (string $class) => $this->createMock($class));
		$this->items = new ItemRepository($this->db->connection(), new E2eeSession($this->createMock(ISession::class), $this->createMock(IUserSession::class)));

		$client = $this->createMock(JoplinServerClient::class);
		$client->method('getInfo')->willReturn(['version' => 3, 'e2ee' => ['value' => false]]);
		$client->method('acquireLock')->willReturnCallback(function () {
			$this->calls[] = 'lock';
			return [];
		});
		$client->method('releaseLock')->willReturnCallback(function () {
			$this->calls[] = 'unlock';
		});
		$client->method('getItemContent')->willReturnCallback(function (string $name) {
			if ($this->broken !== '' && $name === $this->broken . '.md') {
				throw new JoplinServerException('The server does not answer');
			}
			return $this->remote[$name] ?? null;
		});
		$client->method('putItemContent')->willReturnCallback(function (string $name, string $content) {
			$this->calls[] = 'put ' . $name;
			$this->remote[$name] = $content;
		});
		$client->method('deleteItem')->willReturnCallback(function (string $name) {
			$this->calls[] = 'delete ' . $name;
			unset($this->remote[$name]);
		});
		$clients = $this->createMock(ClientFactory::class);
		$clients->method('forUser')->willReturn($client);
		$clients->method('withRetry')->willReturnCallback(fn ($u, $c, callable $fn) => $fn($c));
		$config = $this->createMock(IUserConfig::class);
		$config->method('getValueString')->willReturn(NoteText::id('c'));
		$settings = $this->createMock(AppSettings::class);
		$settings->method('lockRefreshSeconds')->willReturn(60);
		$this->writer = new WriteService($clients, new ItemParser(), new ItemSerializer(), $this->items, $config, $this->createMock(E2eeService::class), $settings);
	}

	/** 32 characters that end with $n. */
	private static function id(int|string $n): string {
		return str_pad((string)$n, 32, '0', STR_PAD_LEFT);
	}

	/** Puts an item on the target and into the database, as after a sync. @param array<string, mixed> $props */
	private function put(int $type, int|string $n, array $props = []): string {
		$item = $this->newItem($type, $n, $props);
		$this->remote[$item['id'] . '.md'] = (new ItemSerializer())->serialize($item);
		$this->items->upsert(self::USER, $item);
		return $item['id'];
	}

	/** Changes an item on the target only, like another Joplin app before the next sync. @param array<string, mixed> $props */
	private function changeElsewhere(string $id, array $props): void {
		$this->remote[$id . '.md'] = (new ItemSerializer())->serialize($props + ['updated_time' => self::BASE + 5000] + $this->remoteItem($id));
	}

	/** @param array<string, mixed> $props */
	private function newItem(int $type, int|string $n, array $props): array {
		return (new ItemSerializer())->newItem($type, $props + [
			'id' => self::id($n), 'created_time' => self::BASE, 'updated_time' => self::BASE, 'user_created_time' => self::BASE, 'user_updated_time' => self::BASE,
		]);
	}

	private function folder(int|string $n, string $title, string $parentId = '', array $props = []): string {
		return $this->put(ItemParser::TYPE_FOLDER, $n, $props + ['title' => $title, 'parent_id' => $parentId]);
	}

	private function note(int|string $n, string $title, string $parentId, array $props = []): string {
		return $this->put(ItemParser::TYPE_NOTE, $n, $props + ['title' => $title, 'body' => 'Text of ' . $title, 'parent_id' => $parentId]);
	}

	private function tag(int|string $n, string $title): string {
		return $this->put(ItemParser::TYPE_TAG, $n, ['title' => $title]);
	}

	private function link(int|string $n, string $noteId, string $tagId): string {
		return $this->put(ItemParser::TYPE_NOTE_TAG, $n, ['note_id' => $noteId, 'tag_id' => $tagId]);
	}

	private function remoteItem(string $id): ?array {
		return isset($this->remote[$id . '.md']) ? (new ItemParser())->parse($this->remote[$id . '.md']) : null;
	}
}
