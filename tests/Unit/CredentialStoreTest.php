<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Tests\Unit;

use OCA\JoplinNC\Service\CredentialStore;
use OCA\JoplinNC\Service\SyncTarget;
use OCP\Config\IUserConfig;
use OCP\Security\ICrypto;
use PHPUnit\Framework\TestCase;

class CredentialStoreTest extends TestCase {
	/** @var array<string, string> */
	private array $config = [];

	private function store(): CredentialStore {
		$config = $this->createMock(IUserConfig::class);
		$config->method('getValueString')->willReturnCallback(fn ($u, $a, $key, $d = '') => $this->config[$key] ?? $d);
		$config->method('setValueString')->willReturnCallback(function ($u, $a, $key, $value) {
			$this->config[$key] = $value;
			return true;
		});
		$config->method('deleteUserConfig')->willReturnCallback(function ($u, $a, $key) {
			unset($this->config[$key]);
		});
		$crypto = $this->createMock(ICrypto::class);
		$crypto->method('encrypt')->willReturnCallback(fn (string $v) => 'enc:' . $v);
		$crypto->method('decrypt')->willReturnCallback(fn (string $v) => substr($v, 4));
		return new CredentialStore($config, $crypto);
	}

	public function testPasswordIsStoredEncrypted(): void {
		$store = $this->store();
		$store->save('alice', 'https://joplin.example.com/', 'alice@example.com', 'secret');
		$this->assertSame('enc:secret', $this->config['password']);
		$this->assertSame('secret', $store->getPassword('alice'));
		$this->assertSame('https://joplin.example.com', $store->getServerUrl('alice'));
		$this->assertSame(SyncTarget::KIND_JOPLIN_SERVER, $store->getKind('alice'));
		$this->assertTrue($store->isConfigured('alice'));
	}

	public function testFolderInTheOwnFilesNeedsNoPasswordAndKeepsNone(): void {
		$store = $this->store();
		$store->save('alice', 'https://joplin.example.com', 'alice@example.com', 'secret');
		$store->save('alice', '/Joplin', 'alice', '', SyncTarget::KIND_FOLDER);
		$this->assertSame(SyncTarget::KIND_FOLDER, $store->getKind('alice'));
		$this->assertTrue($store->isConfigured('alice'));
		$this->assertArrayNotHasKey('password', $this->config, 'the old password is not kept');
	}

	public function testUnknownKindIsJoplinServerAndClearRemovesAll(): void {
		$this->assertSame(SyncTarget::KIND_JOPLIN_SERVER, CredentialStore::kind('ftp'));
		$store = $this->store();
		$store->save('alice', 'https://dav.example.com', 'alice', 'pw', SyncTarget::KIND_WEBDAV);
		$store->setSessionId('alice', 'sid');
		$store->clear('alice');
		$this->assertSame([], $this->config);
		$this->assertFalse($store->isConfigured('alice'));
	}
}
