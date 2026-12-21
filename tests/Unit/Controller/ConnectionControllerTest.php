<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Tests\Unit\Controller;

use OCA\JoplinNC\Controller\ConnectionController;
use OCA\JoplinNC\Service\ClientFactory;
use OCA\JoplinNC\Service\CredentialStore;
use OCA\JoplinNC\Service\E2eeService;
use OCA\JoplinNC\Service\JoplinServerException;
use OCA\JoplinNC\Service\NextcloudFolderClient;
use OCA\JoplinNC\Service\SyncService;
use OCA\JoplinNC\Service\SyncTarget;
use OCP\App\IAppManager;
use OCP\AppFramework\Http;
use OCP\Config\IUserConfig;
use OCP\Security\ICrypto;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;

class ConnectionControllerTest extends ControllerTestCase {
	private const JOPLIN = 'https://joplin.example.com';
	private const WEBDAV = 'https://cloud.example.com/remote.php/dav/files/alice/Joplin';

	/** @var array<string, string> the user's settings */
	private array $config = [];
	private bool $initialized = false;
	private CredentialStore $credentials;
	private SyncService $sync;
	private E2eeService $e2ee;
	private ClientFactory $clients;
	private ?FakeHttp $http = null;
	/** @var NextcloudFolderClient&\PHPUnit\Framework\MockObject\MockObject */
	private NextcloudFolderClient $folder;

	protected function setUp(): void {
		parent::setUp();
		$this->config = [];
		$this->initialized = false;
		$this->http = null;

		$config = $this->createMock(IUserConfig::class);
		$config->method('getValueString')->willReturnCallback(fn ($u, $a, $key, $d = '') => $this->config[$key] ?? $d);
		$config->method('setValueString')->willReturnCallback(function ($u, $a, $key, $value) {
			$this->config[$key] = $value;
			return true;
		});
		$config->method('deleteUserConfig')->willReturnCallback(function ($u, $a, $key) {
			unset($this->config[$key]);
		});
		$config->method('getKeys')->willReturnCallback(fn () => array_keys($this->config));
		$this->userConfig = $config;
		$crypto = $this->createMock(ICrypto::class);
		$crypto->method('encrypt')->willReturnCallback(fn (string $v) => 'enc:' . $v);
		$crypto->method('decrypt')->willReturnCallback(fn (string $v) => substr($v, 4));
		$this->credentials = new CredentialStore($config, $crypto);

		$this->sync = $this->createMock(SyncService::class);
		$this->sync->method('state')->willReturnCallback(fn () => ['lastSync' => 0, 'lastSuccess' => 0, 'error' => '', 'initialized' => $this->initialized]);
		$this->e2ee = $this->createMock(E2eeService::class);
		$this->folder = $this->createMock(NextcloudFolderClient::class);
		$this->clients = $this->createMock(ClientFactory::class);
		$this->clients->method('folder')->willReturn($this->folder);
	}

	private IUserConfig $userConfig;

	/** @param callable(string, string, array<string, mixed>): array{0: int, 1: string} $route */
	private function controller(callable $route): ConnectionController {
		$this->http = new FakeHttp(fn (string $class) => $this->createMock($class), $route);
		$apps = $this->createMock(IAppManager::class);
		$apps->method('getAppVersion')->willReturn('0.22.0');
		return new ConnectionController(
			$this->request(), $this->session(), $this->credentials, $this->http->service(), $apps,
			$this->sync, $this->e2ee, $this->userConfig, $this->clients,
		);
	}

	/** A Joplin Server that accepts one password and holds three notes and a resource. */
	private function joplinServer(string $password = 'secret', bool $encrypted = false): callable {
		return function (string $method, string $url, array $options) use ($password, $encrypted): array {
			$path = substr($url, strlen(self::JOPLIN) + 1);
			if (!str_starts_with($url, self::JOPLIN . '/')) {
				throw new \RuntimeException('Cannot connect to ' . $url);
			}
			if ($path === 'api/ping') {
				return [200, json_encode(['status' => 'ok', 'message' => 'Joplin Server is running'])];
			}
			if ($path === 'api/sessions') {
				$body = json_decode($options['body'], true);
				return $body['password'] === $password
					? [200, json_encode(['id' => 'session-1', 'user_id' => 'u1'])]
					: [403, json_encode(['error' => 'Invalid email or password'])];
			}
			if (str_ends_with($path, 'info.json:/content')) {
				return [200, json_encode(['version' => 3, 'e2ee' => ['value' => $encrypted], 'masterKeys' => $encrypted ? [['id' => 'k']] : []])];
			}
			if (str_starts_with($path, 'api/items/root::/delta')) {
				return [200, json_encode(['items' => [
					['item_name' => str_repeat('a', 32) . '.md', 'type' => 1],
					['item_name' => str_repeat('b', 32) . '.md', 'type' => 1],
					['item_name' => str_repeat('c', 32) . '.md', 'type' => 3],
					['item_name' => '.resource/' . str_repeat('d', 32), 'type' => 1],
					['item_name' => 'locks/1_1_x', 'type' => 1],
				], 'cursor' => 'c1', 'has_more' => false])];
			}
			return [404, '{}'];
		};
	}

	private function connectJoplin(ConnectionController $c, string $password = 'secret', string $url = self::JOPLIN, string $email = 'alice@example.com'): \OCP\AppFramework\Http\JSONResponse {
		return $c->save($url, $email, $password);
	}

	/** Alice is connected to Joplin Server (and has synced if $synced). */
	private function connected(bool $synced = false): void {
		$this->credentials->save(self::USER, self::JOPLIN, 'alice@example.com', 'secret');
		$this->initialized = $synced;
	}

	// ---------------------------------------------------------------- get

	public function testGetWithoutAConnection(): void {
		$data = $this->controller($this->joplinServer())->get()->getData();
		$this->assertFalse($data['configured']);
		$this->assertSame('', $data['serverUrl']);
		$this->assertFalse($data['targetLocked']);
	}

	public function testGetNeverReturnsThePasswordOrSession(): void {
		$this->connected();
		$this->credentials->setSessionId(self::USER, 'session-1');
		$response = $this->controller($this->joplinServer())->get();
		$data = $response->getData();
		$this->assertTrue($data['configured']);
		$this->assertSame(SyncTarget::KIND_JOPLIN_SERVER, $data['target']);
		$this->assertSame(self::JOPLIN, $data['serverUrl']);
		$this->assertSame('alice@example.com', $data['email']);
		$this->assertStringNotContainsString('secret', json_encode($data));
		$this->assertStringNotContainsString('session-1', json_encode($data));
	}

	public function testTargetIsLockedOnlyAfterTheFirstSync(): void {
		$this->connected(false);
		$this->assertFalse($this->controller($this->joplinServer())->get()->getData()['targetLocked']);
		$this->initialized = true;
		$this->assertTrue($this->controller($this->joplinServer())->get()->getData()['targetLocked']);
	}

	// ---------------------------------------------------------------- save: input

	public static function badAddresses(): array {
		return [
			'not a URL' => ['joplin.example.com'],
			'other scheme' => ['ftp://joplin.example.com'],
			'user and password' => ['https://bob:secret@joplin.example.com'],
			'query' => ['https://joplin.example.com/?x=1'],
			'fragment' => ['https://joplin.example.com/#x'],
			'space' => ['https://joplin.example.com/a b'],
			'empty' => [''],
		];
	}

	#[DataProvider('badAddresses')]
	public function testRejectsABadAddressBeforeAnyRequest(string $url): void {
		$c = $this->controller($this->joplinServer());
		$response = $c->save($url, 'alice@example.com', 'secret');
		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertStringContainsString('Joplin Server URL', $response->getData()['error']);
		$this->http->assertNoRequests();
		$this->assertSame([], $this->config);
	}

	public function testWebdavAddressErrorNamesWebdav(): void {
		$response = $this->controller($this->joplinServer())->save('nope', 'alice', 'secret', SyncTarget::KIND_WEBDAV);
		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertStringContainsString('WebDAV URL', $response->getData()['error']);
	}

	public function testRejectsAMissingUserName(): void {
		$response = $this->controller($this->joplinServer())->save(self::JOPLIN, '  ', 'secret');
		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertStringContainsString('e-mail', $response->getData()['error']);
		$this->assertSame([], $this->config);
	}

	public function testANewConnectionNeedsAPassword(): void {
		$response = $this->controller($this->joplinServer())->save(self::JOPLIN, 'alice@example.com', '');
		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame('Please enter the password.', $response->getData()['error']);
		$this->http->assertNoRequests();
	}

	public function testAnotherAccountNeedsAPasswordEvenIfOneIsStored(): void {
		$this->connected();
		$response = $this->controller($this->joplinServer())->save(self::JOPLIN, 'bob@example.com', '');
		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame('secret', $this->credentials->getPassword(self::USER), 'the stored password is not tried on another account');
	}

	// ---------------------------------------------------------------- save: Joplin Server

	public function testConnectsToJoplinServerAndStoresTheConnection(): void {
		$response = $this->connectJoplin($this->controller($this->joplinServer()), 'secret', self::JOPLIN . '/');
		$data = $response->getData();
		$this->assertTrue($data['ok'], json_encode($data));
		$this->assertSame(['items' => 2, 'deleted' => 1, 'resources' => 1, 'locks' => 1, 'other' => 0], $data['counts']);
		$this->assertSame(['ping', 'login', 'info', 'delta'], array_column($data['steps'], 'step'));
		$this->assertFalse($data['info']['e2ee']);
		$this->assertSame(self::JOPLIN, $this->credentials->getServerUrl(self::USER), 'without the trailing slash');
		$this->assertSame('alice@example.com', $this->credentials->getEmail(self::USER));
		$this->assertSame('secret', $this->credentials->getPassword(self::USER));
		$this->assertSame('enc:secret', $this->config['password'], 'stored encrypted');
		$this->assertSame('session-1', $this->credentials->getSessionId(self::USER));
		$this->assertStringNotContainsString('secret', json_encode($data), 'the answer has no password');
	}

	public function testReportsEncryptionOfTheSyncTarget(): void {
		$data = $this->connectJoplin($this->controller($this->joplinServer('secret', true)))->getData();
		$this->assertTrue($data['info']['e2ee']);
		$this->assertSame(1, $data['info']['masterKeys']);
	}

	public function testTheLoginSendsAppAndVersion(): void {
		$this->connectJoplin($this->controller($this->joplinServer()));
		$login = json_decode($this->http->to('api/sessions')[0]['options']['body'], true);
		$this->assertSame(['email' => 'alice@example.com', 'password' => 'secret', 'platform' => 'nextcloud', 'type' => 'joplinnc', 'version' => '0.22.0'], $login);
	}

	public function testAWrongPasswordStoresNothing(): void {
		$data = $this->connectJoplin($this->controller($this->joplinServer()), 'wrong')->getData();
		$this->assertFalse($data['ok']);
		$this->assertStringContainsString('Invalid email or password', $data['error']);
		$this->assertSame([], $this->config, 'tested first: a failing connection is not stored');
		$this->e2ee->expects($this->never())->method('lock');
	}

	public function testAServerThatCannotBeReachedStoresNothing(): void {
		$data = $this->connectJoplin($this->controller($this->joplinServer()), 'secret', 'https://elsewhere.example.com')->getData();
		$this->assertFalse($data['ok']);
		$this->assertStringContainsString('Cannot reach Joplin Server', $data['error']);
		$this->assertSame([], $this->config);
	}

	public function testAServerThatIsNotJoplinStoresNothing(): void {
		$data = $this->controller(fn () => [200, '<html>Welcome</html>'])->save(self::JOPLIN, 'alice@example.com', 'secret')->getData();
		$this->assertFalse($data['ok']);
		$this->assertStringContainsString('Is the URL correct?', $data['error']);
		$this->assertSame([], $this->config);
	}

	// ---------------------------------------------------------------- save: changing a connection

	public function testAFailedChangeKeepsTheWorkingConnectionAndTheCache(): void {
		$this->connected(true);
		$this->sync->expects($this->never())->method('reset');
		$this->e2ee->expects($this->never())->method('lock');
		$data = $this->controller($this->joplinServer())->save(self::JOPLIN, 'alice@example.com', 'wrong')->getData();
		$this->assertFalse($data['ok']);
		$this->assertSame('secret', $this->credentials->getPassword(self::USER));
	}

	public function testANewPasswordForTheSameTargetKeepsTheCache(): void {
		$this->connected(true);
		$this->sync->expects($this->never())->method('reset');
		$this->e2ee->expects($this->never())->method('lock');
		$data = $this->controller($this->joplinServer('new-secret'))->save(self::JOPLIN, 'alice@example.com', 'new-secret')->getData();
		$this->assertTrue($data['ok']);
		$this->assertSame('new-secret', $this->credentials->getPassword(self::USER));
	}

	public function testAnEmptyPasswordTestsAndKeepsTheStoredOne(): void {
		$this->connected(true);
		$data = $this->controller($this->joplinServer())->save(self::JOPLIN, 'alice@example.com', '')->getData();
		$this->assertTrue($data['ok'], 'the stored password is used for the test');
		$this->assertSame('secret', $this->credentials->getPassword(self::USER));
	}

	public function testAnotherServerBeforeTheFirstSyncClearsTheCacheAndTheKeys(): void {
		$this->connected(false);
		$this->sync->expects($this->once())->method('reset')->with(self::USER);
		$this->e2ee->expects($this->once())->method('lock');
		$data = $this->controller($this->joplinServer())->save(self::JOPLIN, 'other@example.com', 'secret')->getData();
		$this->assertTrue($data['ok']);
		$this->assertSame('other@example.com', $this->credentials->getEmail(self::USER));
	}

	public function testAfterTheFirstSyncAnotherTargetIsRefused(): void {
		$this->connected(true);
		$this->sync->expects($this->never())->method('reset');
		foreach ([
			'another account' => [self::JOPLIN, 'bob@example.com', 'secret', SyncTarget::KIND_JOPLIN_SERVER],
			'another address' => ['https://joplin.example.org', 'alice@example.com', 'secret', SyncTarget::KIND_JOPLIN_SERVER],
			'another kind' => [self::WEBDAV, 'alice', 'secret', SyncTarget::KIND_WEBDAV],
			'a folder' => ['/Joplin', '', '', SyncTarget::KIND_FOLDER],
		] as $name => [$url, $email, $password, $kind]) {
			$response = $this->controller($this->joplinServer())->save($url, $email, $password, $kind);
			$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus(), $name);
			$this->assertSame('To use another sync target, disconnect first.', $response->getData()['error'], $name);
			$this->http->assertNoRequests();
		}
		$this->assertSame(self::JOPLIN, $this->credentials->getServerUrl(self::USER));
		$this->assertSame('alice@example.com', $this->credentials->getEmail(self::USER));
	}

	public function testTheSameTargetIsRecognisedDespiteSlashAndSpaces(): void {
		$this->connected(true);
		$response = $this->controller($this->joplinServer())->save(self::JOPLIN . '/', ' alice@example.com ', 'secret');
		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertTrue($response->getData()['ok']);
	}

	// ---------------------------------------------------------------- save: WebDAV

	private const LISTING = '<?xml version="1.0"?><d:multistatus xmlns:d="DAV:">'
		. '<d:response><d:href>/remote.php/dav/files/alice/Joplin/</d:href><d:propstat><d:prop><d:resourcetype><d:collection/></d:resourcetype></d:prop></d:propstat></d:response>'
		. '<d:response><d:href>/remote.php/dav/files/alice/Joplin/info.json</d:href><d:propstat><d:prop><d:getetag>"1"</d:getetag><d:resourcetype/></d:prop></d:propstat></d:response>'
		. '<d:response><d:href>/remote.php/dav/files/alice/Joplin/aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.md</d:href><d:propstat><d:prop><d:getetag>"2"</d:getetag><d:resourcetype/></d:prop></d:propstat></d:response>'
		. '</d:multistatus>';

	private function webdavServer(string $password = 'secret', bool $withInfo = true): callable {
		return function (string $method, string $url, array $options) use ($password, $withInfo): array {
			if ($options['auth'] !== ['alice', $password]) {
				return [401, ''];
			}
			if ($method === 'PROPFIND') {
				return [207, self::LISTING];
			}
			if ($method === 'GET' && str_ends_with($url, '/info.json')) {
				return $withInfo ? [200, json_encode(['version' => 3])] : [404, ''];
			}
			return [404, ''];
		};
	}

	public function testConnectsToAWebdavFolder(): void {
		$response = $this->controller($this->webdavServer())->save(self::WEBDAV, 'alice', 'secret', SyncTarget::KIND_WEBDAV);
		$data = $response->getData();
		$this->assertTrue($data['ok'], json_encode($data));
		$this->assertSame(1, $data['counts']['items']);
		$this->assertSame(SyncTarget::KIND_WEBDAV, $this->credentials->getKind(self::USER));
		$this->assertSame('secret', $this->credentials->getPassword(self::USER));
		$this->assertSame('', $this->credentials->getSessionId(self::USER), 'WebDAV has no session');
	}

	public function testAWebdavFolderWithoutInfoJsonIsNotAJoplinSyncFolder(): void {
		$data = $this->controller($this->webdavServer('secret', false))->save(self::WEBDAV, 'alice', 'secret', SyncTarget::KIND_WEBDAV)->getData();
		$this->assertFalse($data['ok']);
		$this->assertStringContainsString('info.json not found', $data['error']);
		$this->assertSame([], $this->config);
	}

	public function testAWrongWebdavPasswordStoresNothing(): void {
		$data = $this->controller($this->webdavServer())->save(self::WEBDAV, 'alice', 'wrong', SyncTarget::KIND_WEBDAV)->getData();
		$this->assertFalse($data['ok']);
		$this->assertStringContainsString('rejected the user name or password', $data['error']);
		$this->assertSame([], $this->config);
	}

	// ---------------------------------------------------------------- save: folder in the own files

	public function testConnectsToAFolderInTheOwnFiles(): void {
		$this->folder->method('listRoot')->willReturn([
			'info.json' => ['etag' => '1', 'modified' => 1],
			str_repeat('a', 32) . '.md' => ['etag' => '2', 'modified' => 1],
			'readme.txt' => ['etag' => '3', 'modified' => 1],
		]);
		$this->folder->method('getInfo')->willReturn(['version' => 3, 'e2ee' => ['value' => false]]);
		$response = $this->controller($this->joplinServer())->save('Joplin/', 'ignored', 'ignored', SyncTarget::KIND_FOLDER);
		$data = $response->getData();
		$this->assertTrue($data['ok'], json_encode($data));
		$this->assertSame(1, $data['counts']['items']);
		$this->assertSame(2, $data['counts']['other']);
		$this->assertSame(SyncTarget::KIND_FOLDER, $this->credentials->getKind(self::USER));
		$this->assertSame('/Joplin', $this->credentials->getServerUrl(self::USER), 'normalised');
		$this->assertSame(self::USER, $this->credentials->getEmail(self::USER), 'the own account, whatever was sent');
		$this->assertSame('', $this->credentials->getPassword(self::USER));
		$this->http->assertNoRequests();
	}

	public function testAMissingFolderFailsTheTestAndStoresNothing(): void {
		$this->folder->method('listRoot')->willThrowException(new JoplinServerException('The folder /Nope was not found in your files.'));
		$data = $this->controller($this->joplinServer())->save('/Nope', '', '', SyncTarget::KIND_FOLDER)->getData();
		$this->assertFalse($data['ok']);
		$this->assertStringContainsString('not found', $data['error']);
		$this->assertSame([], $this->config);
	}

	public function testAFolderWithoutInfoJsonIsRefused(): void {
		$this->folder->method('listRoot')->willReturn([]);
		$this->folder->method('getInfo')->willReturn(null);
		$data = $this->controller($this->joplinServer())->save('/Joplin', '', '', SyncTarget::KIND_FOLDER)->getData();
		$this->assertFalse($data['ok']);
		$this->assertStringContainsString('is this the folder Joplin syncs to?', $data['error']);
		$this->assertSame([], $this->config);
	}

	public function testAFolderPathLeavingTheOwnFilesIsRejected(): void {
		foreach (['/Joplin/../..', '/../etc', '..'] as $path) {
			$response = $this->controller($this->joplinServer())->save($path, '', '', SyncTarget::KIND_FOLDER);
			$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus(), $path);
		}
		$this->assertSame([], $this->config);
	}

	// ---------------------------------------------------------------- test

	public function testTestNeedsAConnection(): void {
		$response = $this->controller($this->joplinServer())->test();
		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->http->assertNoRequests();
	}

	public function testTestUsesTheStoredConnectionAndKeepsTheSession(): void {
		$this->connected(true);
		$data = $this->controller($this->joplinServer())->test()->getData();
		$this->assertTrue($data['ok']);
		$this->assertSame('session-1', $this->credentials->getSessionId(self::USER));
	}

	public function testTestReportsAFailureWithoutChangingTheConnection(): void {
		$this->connected(true);
		$this->credentials->save(self::USER, self::JOPLIN, 'alice@example.com', 'changed-elsewhere');
		$data = $this->controller($this->joplinServer())->test()->getData();
		$this->assertFalse($data['ok']);
		$this->assertSame(self::JOPLIN, $this->credentials->getServerUrl(self::USER));
	}

	// ---------------------------------------------------------------- delete

	public function testDisconnectDeletesEverythingLocalAndNothingRemote(): void {
		$this->connected(true);
		$this->credentials->setSessionId(self::USER, 'session-1');
		$this->config['joplin_client_id'] = 'x';
		$this->config['show_completed'] = '1';
		$this->e2ee->expects($this->once())->method('lock');
		$this->sync->expects($this->once())->method('reset')->with(self::USER);
		$c = $this->controller($this->joplinServer());
		$response = $c->delete();
		$this->assertSame(['configured' => false], $response->getData());
		$this->assertSame([], $this->config, 'credentials, session, client id and preferences');
		$this->assertFalse($this->credentials->isConfigured(self::USER));
		$this->http->assertNoRequests();
	}

	public function testAfterDisconnectingAnotherTargetCanBeChosen(): void {
		$this->connected(true);
		$this->controller($this->joplinServer())->delete();
		$this->initialized = false;
		$data = $this->controller($this->webdavServer())->save(self::WEBDAV, 'alice', 'secret', SyncTarget::KIND_WEBDAV)->getData();
		$this->assertTrue($data['ok']);
		$this->assertSame(SyncTarget::KIND_WEBDAV, $this->credentials->getKind(self::USER));
	}

	// ---------------------------------------------------------------- protection

	public function testSavingAndTestingAreRateLimitedAndOnlyForLoggedInUsers(): void {
		foreach (['save', 'test'] as $name) {
			$attributes = array_map(fn ($a) => $a->getName(), (new ReflectionMethod(ConnectionController::class, $name))->getAttributes());
			$this->assertContains('OCP\\AppFramework\\Http\\Attribute\\UserRateLimit', $attributes, $name);
			$this->assertContains('OCP\\AppFramework\\Http\\Attribute\\NoAdminRequired', $attributes, $name);
		}
	}

	public function testThePasswordParameterIsMarkedSensitive(): void {
		$parameter = (new ReflectionMethod(ConnectionController::class, 'save'))->getParameters()[2];
		$this->assertSame('password', $parameter->getName());
		$this->assertNotEmpty($parameter->getAttributes(\SensitiveParameter::class));
	}

	public function testNotLoggedInIsAnError(): void {
		$apps = $this->createMock(IAppManager::class);
		$c = new ConnectionController($this->request(), $this->session(false), $this->credentials, (new FakeHttp(fn (string $class) => $this->createMock($class), fn () => [200, '{}']))->service(), $apps, $this->sync, $this->e2ee, $this->userConfig, $this->clients);
		$this->expectException(\RuntimeException::class);
		$c->get();
	}
}
