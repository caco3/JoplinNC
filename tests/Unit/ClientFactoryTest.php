<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Tests\Unit;

use OCA\JoplinNC\Service\ClientFactory;
use OCA\JoplinNC\Service\CredentialStore;
use OCA\JoplinNC\Service\JoplinServerClient;
use OCA\JoplinNC\Service\JoplinServerException;
use OCA\JoplinNC\Service\NextcloudFolderClient;
use OCA\JoplinNC\Service\SyncTarget;
use OCA\JoplinNC\Service\WebDavClient;
use OCA\JoplinNC\Tests\Unit\Controller\FakeHttp;
use OCP\App\IAppManager;
use OCP\Config\IUserConfig;
use OCP\Files\IRootFolder;
use OCP\Security\ICrypto;
use PHPUnit\Framework\TestCase;

class ClientFactoryTest extends TestCase {
	/** @var array<string, string> */
	private array $config = [];
	private CredentialStore $credentials;
	private FakeHttp $http;
	/** @var list<array{0: int, 1: string}> answers for the next requests; the last one repeats */
	private array $answers = [];

	protected function setUp(): void {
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
		$this->credentials = new CredentialStore($config, $crypto);

		$this->http = new FakeHttp($this->createMock(...), function (string $method, string $url) {
			return count($this->answers) > 1 ? array_shift($this->answers) : $this->answers[0];
		});
	}

	private function factory(): ClientFactory {
		$apps = $this->createMock(IAppManager::class);
		$apps->method('getAppVersion')->willReturn('1.2.3');
		return new ClientFactory($this->http->service(), $apps, $this->credentials, $this->createMock(IRootFolder::class));
	}

	private function session(string $id): array {
		return [200, json_encode(['id' => $id, 'user_id' => 'u1'])];
	}

	public function testNothingConfiguredIsAnError(): void {
		$this->expectException(JoplinServerException::class);
		$this->factory()->forUser('alice');
	}

	public function testFolderKindNeedsNoNetwork(): void {
		$this->credentials->save('alice', '/Joplin', 'alice', '', SyncTarget::KIND_FOLDER);
		$client = $this->factory()->forUser('alice');
		$this->assertInstanceOf(NextcloudFolderClient::class, $client);
		$this->http->assertNoRequests();
	}

	public function testWebDavKindGetsItsCredentials(): void {
		$this->credentials->save('alice', 'https://dav.example/remote.php/dav/files/alice/Joplin/', 'alice', 'pw', SyncTarget::KIND_WEBDAV);
		$this->assertInstanceOf(WebDavClient::class, $this->factory()->forUser('alice'));
		$this->http->assertNoRequests();
	}

	public function testJoplinServerReusesTheStoredSession(): void {
		$this->credentials->save('alice', 'https://joplin.example', 'alice@example.com', 'pw');
		$this->credentials->setSessionId('alice', 'stored-session');
		$this->answers = [[200, '{"status":"ok"}']];
		$client = $this->factory()->forUser('alice');
		$this->assertInstanceOf(JoplinServerClient::class, $client);
		$this->http->assertNoRequests();
		$client->delta(null);
		$this->assertSame('stored-session', $this->http->requests[0]['options']['headers']['X-API-AUTH'] ?? null);
	}

	public function testJoplinServerLogsInWithoutASessionAndStoresIt(): void {
		$this->credentials->save('alice', 'https://joplin.example', 'alice@example.com', 'pw');
		$this->answers = [$this->session('fresh')];
		$this->factory()->forUser('alice');
		$this->assertCount(1, $this->http->to('api/sessions'));
		$this->assertSame('fresh', $this->credentials->getSessionId('alice'));
		$body = $this->http->requests[0]['options']['body'] ?? json_encode($this->http->requests[0]['options']['json'] ?? []);
		$this->assertStringContainsString('1.2.3', is_string($body) ? $body : json_encode($body));
	}

	public function testWithRetryReturnsTheResultWithoutLoginWhenAllWorks(): void {
		$client = $this->createMock(SyncTarget::class);
		$this->answers = [$this->session('x')];
		$this->assertSame('r', $this->factory()->withRetry('alice', $client, fn () => 'r'));
		$this->http->assertNoRequests();
	}

	public function testWithRetryLogsInAgainOnceOnAnExpiredSession(): void {
		$this->credentials->save('alice', 'https://joplin.example', 'alice@example.com', 'pw');
		$this->credentials->setSessionId('alice', 'old');
		$this->answers = [$this->session('renewed')];
		$client = new JoplinServerClient($this->http->service(), 'https://joplin.example', '1.2.3');
		$calls = 0;
		$result = $this->factory()->withRetry('alice', $client, function () use (&$calls) {
			if (++$calls === 1) {
				throw new JoplinServerException('Forbidden', 403);
			}
			return 'ok';
		});
		$this->assertSame('ok', $result);
		$this->assertSame(2, $calls);
		$this->assertSame('renewed', $this->credentials->getSessionId('alice'));
	}

	public function testWithRetryTriesOnlyOnce(): void {
		$this->credentials->save('alice', 'https://joplin.example', 'alice@example.com', 'pw');
		$this->answers = [$this->session('renewed')];
		$client = new JoplinServerClient($this->http->service(), 'https://joplin.example', '1.2.3');
		$calls = 0;
		$this->expectException(JoplinServerException::class);
		try {
			$this->factory()->withRetry('alice', $client, function () use (&$calls) {
				$calls++;
				throw new JoplinServerException('Forbidden', 403);
			});
		} finally {
			$this->assertSame(2, $calls);
		}
	}

	public function testOtherErrorsAreNotRetried(): void {
		$client = new JoplinServerClient($this->http->service(), 'https://joplin.example', '1.2.3');
		$calls = 0;
		try {
			$this->factory()->withRetry('alice', $client, function () use (&$calls) {
				$calls++;
				throw new JoplinServerException('Server error', 500);
			});
			$this->fail('expected an exception');
		} catch (JoplinServerException $e) {
			$this->assertSame(500, $e->getHttpStatus());
		}
		$this->assertSame(1, $calls);
		$this->http->assertNoRequests();
	}

	public function testForbiddenOnOtherTargetsIsNotRetried(): void {
		$client = $this->createMock(SyncTarget::class);
		$calls = 0;
		try {
			$this->factory()->withRetry('alice', $client, function () use (&$calls) {
				$calls++;
				throw new JoplinServerException('Forbidden', 403);
			});
			$this->fail('expected an exception');
		} catch (JoplinServerException) {
		}
		$this->assertSame(1, $calls);
		$this->http->assertNoRequests();
	}

	public function testFolderClientIsBoundToTheGivenUser(): void {
		$this->assertInstanceOf(NextcloudFolderClient::class, $this->factory()->folder('alice', '/Joplin'));
	}
}
