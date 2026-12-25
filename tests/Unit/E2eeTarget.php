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
use OCA\JoplinNC\Service\JoplinCrypto;
use OCA\JoplinNC\Service\JoplinServerClient;
use OCA\JoplinNC\Service\ResourceCache;
use OCA\JoplinNC\Service\TargetState;
use OCA\JoplinNC\Service\WriteService;
use OCP\Config\IUserConfig;
use OCP\ISession;
use OCP\IUser;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * An end-to-end encrypted sync target in memory, with the real WriteService, E2eeService and
 * encryption on top: for tests about what ends up on the target, and encrypted with which key.
 */
trait E2eeTarget {
	private const USER = 'alice';
	private const BASE = 1_700_000_000_000;
	/** The active master key, and one of a shared notebook. */
	private const KEY = '11111111111111111111111111111111';
	private const SHARE_KEY = '22222222222222222222222222222222';

	/** @var array<string, string> items on the target: name => content */
	private array $remote = [];
	/** @var array<string, string> user settings of the app */
	private array $config = [];
	/** @var array<string, int> how items were stored in the database: id => PLAIN, SEALED, … */
	private array $stored = [];
	private array $info = ['version' => 3, 'e2ee' => ['value' => true], 'activeMasterKeyId' => ['value' => self::KEY]];
	/** @var array<string, mixed> */
	private array $sessionData = [];
	private E2eeService $e2ee;
	/** @var array<string, array<string, mixed>> database rows, by id */
	private array $rows = [];
	/** @var array<string, list<array<string, mixed>>> what is in a notebook, by its id */
	private array $children = [];

	/** @return array<string, string> master key id => decrypted key */
	private static function keys(): array {
		return [self::KEY => str_repeat('a1', 256), self::SHARE_KEY => str_repeat('b2', 256)];
	}

	private function writer(): WriteService {
		$session = $this->createMock(ISession::class);
		$session->method('get')->willReturnCallback(fn ($k) => $this->sessionData[$k] ?? null);
		$session->method('set')->willReturnCallback(function ($k, $v) {
			$this->sessionData[$k] = $v;
		});
		$session->method('remove')->willReturnCallback(function ($k) {
			unset($this->sessionData[$k]);
		});
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn(self::USER);
		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);
		$e2eeSession = new E2eeSession($session, $userSession);
		$e2eeSession->store(self::USER, self::keys(), self::KEY, E2eeSession::deriveDataKey(self::keys()[self::KEY], self::USER));

		$client = $this->createMock(JoplinServerClient::class);
		$client->method('getInfo')->willReturnCallback(fn () => $this->info);
		$client->method('getItemContent')->willReturnCallback(fn (string $name) => $this->remote[$name] ?? null);
		$client->method('putItemContent')->willReturnCallback(function (string $name, string $content) {
			$this->remote[$name] = $content;
		});
		$clients = $this->createMock(ClientFactory::class);
		$clients->method('forUser')->willReturn($client);
		$clients->method('withRetry')->willReturnCallback(fn ($u, $c, callable $fn) => $fn($c));
		$items = $this->createMock(ItemRepository::class);
		$items->method('upsert')->willReturnCallback(function ($u, array $item, int $mode = ItemRepository::PLAIN) {
			$this->stored[$item['id']] = $mode;
		});
		$items->method('find')->willReturnCallback(fn ($u, string $id) => $this->rows[$id] ?? null);
		$items->method('children')->willReturnCallback(fn ($u, string $id) => $this->children[$id] ?? []);
		$config = $this->createMock(IUserConfig::class);
		$config->method('getValueString')->willReturnCallback(fn ($u, $app, $key, $default = '') => $this->config[$key] ?? $default);
		$config->method('setValueString')->willReturnCallback(function ($u, $app, $key, $value) {
			$this->config[$key] = $value;
			return true;
		});
		$config->method('deleteUserConfig')->willReturnCallback(function ($u, $app, $key) {
			unset($this->config[$key]);
		});
		$this->e2ee = new E2eeService($clients, new JoplinCrypto(), $e2eeSession, $items, new ItemParser(), $config,
			$this->createMock(TargetState::class), $this->createMock(LoggerInterface::class), $this->createMock(ResourceCache::class));
		return new WriteService($clients, new ItemParser(), new ItemSerializer(), $items, $config, $this->e2ee, $this->createMock(AppSettings::class));
	}

	/** Puts a note on the target; $key '' for a plain one. @param array<string, mixed> $props */
	private function putNote(string $c, string $body, array $props = [], string $key = self::KEY): string {
		$id = NoteText::id($c);
		$note = array_merge((new ItemParser())->parse(NoteText::note($id, 'Title', self::BASE, $body)), $props);
		$text = (new ItemSerializer())->serialize($note);
		if ($key !== '') {
			$text = (new ItemSerializer())->serialize((new ItemSerializer())->encryptedItem($note,
				(new JoplinCrypto())->encryptString($text, $key, self::keys()[$key])));
		}
		$this->remote[$id . '.md'] = $text;
		return $id;
	}

	/** The note as another Joplin app with only this master key reads it; null if it cannot. */
	private function readWith(string $key, string $id): ?array {
		$outer = (new ItemParser())->parse($this->remote[$id . '.md']);
		if (empty($outer['encryption_applied'])) {
			return $outer;
		}
		if ((new JoplinCrypto())->masterKeyId($outer['encryption_cipher_text']) !== $key) {
			return null;
		}
		return (new ItemParser())->parse((new JoplinCrypto())->decryptString($outer['encryption_cipher_text'], fn ($id) => $id === $key ? self::keys()[$key] : null));
	}
}
