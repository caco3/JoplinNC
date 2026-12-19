<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Controller;

use OCA\JoplinNC\AppInfo\Application;
use OCA\JoplinNC\Service\ClientFactory;
use OCA\JoplinNC\Service\CredentialStore;
use OCA\JoplinNC\Service\E2eeService;
use OCA\JoplinNC\Service\FolderTarget;
use OCA\JoplinNC\Service\JoplinServerClient;
use OCA\JoplinNC\Service\JoplinServerException;
use OCA\JoplinNC\Service\NextcloudFolderClient;
use OCA\JoplinNC\Service\SyncService;
use OCA\JoplinNC\Service\SyncTarget;
use OCA\JoplinNC\Service\WebDavClient;
use OCP\App\IAppManager;
use OCP\Config\IUserConfig;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UseSession;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\JSONResponse;
use OCP\Http\Client\IClientService;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Tests the connection to the sync target (Joplin Server, WebDAV or a folder in the own files) end to end and stores it once it works.
 */
class ConnectionController extends Controller {
	/** Upper bound for the delta scan in the connection test. */
	private const MAX_DELTA_PAGES = 50;

	public function __construct(
		IRequest $request,
		private IUserSession $userSession,
		private CredentialStore $credentials,
		private IClientService $clientService,
		private IAppManager $appManager,
		private SyncService $sync,
		private E2eeService $e2ee,
		private IUserConfig $userConfig,
		private ClientFactory $clients,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/connection')]
	public function get(): JSONResponse {
		$userId = $this->userId();
		return new JSONResponse([
			'configured' => $this->credentials->isConfigured($userId),
			'target' => $this->credentials->getKind($userId),
			'serverUrl' => $this->credentials->getServerUrl($userId),
			'email' => $this->credentials->getEmail($userId),
			// Once notes were synced, the kind of target is fixed until the user disconnects.
			'targetLocked' => $this->targetLocked($userId),
		]);
	}

	/** True when notes were synced from the configured target: another kind needs a disconnect first. */
	private function targetLocked(string $userId): bool {
		return $this->credentials->isConfigured($userId) && $this->sync->state($userId)['initialized'];
	}

	#[NoAdminRequired]
	#[UseSession]
	// Each call logs in to the given server: not a way to try passwords against other servers.
	#[UserRateLimit(limit: 20, period: 600)]
	#[FrontpageRoute(verb: 'POST', url: '/api/connection')]
	public function save(string $serverUrl = '', string $email = '', #[\SensitiveParameter] string $password = '', string $target = SyncTarget::KIND_JOPLIN_SERVER): JSONResponse {
		$userId = $this->userId();
		$kind = CredentialStore::kind($target);
		$webdav = $kind === SyncTarget::KIND_WEBDAV;
		if ($kind === SyncTarget::KIND_FOLDER) {
			// A folder in the user's own files: no address, account or password.
			try {
				$serverUrl = NextcloudFolderClient::normalizePath($serverUrl);
			} catch (\InvalidArgumentException $e) {
				return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
			}
			$email = $userId;
			$password = '';
		} else {
			$serverUrl = trim($serverUrl);
			// No user:password@, query or fragment: the app appends its own paths to this URL.
			$parts = parse_url($serverUrl);
			if (!preg_match('#^https?://[^\s/@?\#]+(/[^\s?\#]*)?$#i', $serverUrl) || !is_array($parts) || isset($parts['user'])) {
				return new JSONResponse(['error' => $webdav
					? 'Please enter the WebDAV URL of your Joplin sync folder, e.g. https://cloud.example.com/remote.php/dav/files/alice/Joplin'
					: 'Please enter the Joplin Server URL, e.g. https://joplin.example.com'], Http::STATUS_BAD_REQUEST);
			}
			if (trim($email) === '') {
				return new JSONResponse(['error' => $webdav ? 'Please enter your WebDAV user name.' : 'Please enter your Joplin Server e-mail address.'], Http::STATUS_BAD_REQUEST);
			}
		}
		// Another account on the same server is another sync target too (its own notes and cursor).
		$sameTarget = $this->credentials->getKind($userId) === $kind
			&& $this->credentials->getServerUrl($userId) === rtrim($serverUrl, '/')
			&& $this->credentials->getEmail($userId) === trim($email);
		if ($this->targetLocked($userId) && !$sameTarget) {
			// After the first sync only the password can change. Switching would clear the synced notes: that is
			// what "Disconnect" is for, and it asks first.
			return new JSONResponse(['error' => 'To use another sync target, disconnect first.'], Http::STATUS_CONFLICT);
		}
		if ($kind !== SyncTarget::KIND_FOLDER && $password === '' && (!$sameTarget || $this->credentials->getPassword($userId) === '')) {
			return new JSONResponse(['error' => 'Please enter the password.'], Http::STATUS_BAD_REQUEST);
		}
		// Test first: only a connection that works replaces the stored one (and clears the cache of another target).
		[$result, $sessionId] = $this->check(
			$userId,
			$kind,
			rtrim($serverUrl, '/'),
			trim($email),
			$password !== '' ? $password : $this->credentials->getPassword($userId),
		);
		if (!$result['ok']) {
			return new JSONResponse($result);
		}
		if (!$sameTarget && $this->credentials->isConfigured($userId)) {
			// Another sync target: the cached notes and the unlocked keys belong to the old one.
			$this->e2ee->lock();
			$this->sync->reset($userId);
		}
		$this->credentials->save($userId, $serverUrl, $email, $password, $kind);
		if ($sessionId !== '') {
			$this->credentials->setSessionId($userId, $sessionId);
		}
		return new JSONResponse($result);
	}

	/**
	 * Disconnects: deletes everything JoplinNC stored for the user (synced items, attachment
	 * cache, sync state, E2EE keys, credentials and preferences). Only local data is removed; nothing is
	 * sent to Joplin Server or the WebDAV folder.
	 */
	#[NoAdminRequired]
	#[UseSession]
	#[FrontpageRoute(verb: 'DELETE', url: '/api/connection')]
	public function delete(): JSONResponse {
		$userId = $this->userId();
		$this->e2ee->lock();
		$this->sync->reset($userId);
		$this->credentials->clear($userId);
		// Also the Joplin client id and the list preferences.
		foreach ($this->userConfig->getKeys($userId, Application::APP_ID) as $key) {
			$this->userConfig->deleteUserConfig($userId, Application::APP_ID, $key);
		}
		return new JSONResponse(['configured' => false]);
	}

	/**
	 * Ping, log in, read info.json and count the items via the delta API.
	 * Read-only: nothing is written to Joplin Server.
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 20, period: 600)]
	#[FrontpageRoute(verb: 'POST', url: '/api/connection/test')]
	public function test(): JSONResponse {
		$userId = $this->userId();
		if (!$this->credentials->isConfigured($userId)) {
			return new JSONResponse(['error' => 'No Joplin Server connection configured yet.'], Http::STATUS_BAD_REQUEST);
		}
		[$result, $sessionId] = $this->check(
			$userId,
			$this->credentials->getKind($userId),
			$this->credentials->getServerUrl($userId),
			$this->credentials->getEmail($userId),
			$this->credentials->getPassword($userId),
		);
		if ($sessionId !== '') {
			$this->credentials->setSessionId($userId, $sessionId);
		}
		return new JSONResponse($result);
	}

	/**
	 * Tests a sync target with the given settings; stores nothing.
	 *
	 * @return array{0: array<string, mixed>, 1: string} the result for the browser, and the Joplin Server session id ('' if none)
	 */
	private function check(string $userId, string $kind, string $serverUrl, string $email, #[\SensitiveParameter] string $password): array {
		if ($kind === SyncTarget::KIND_WEBDAV) {
			return [$this->testFolder(new WebDavClient($this->clientService, $serverUrl, $email, $password)), ''];
		}
		if ($kind === SyncTarget::KIND_FOLDER) {
			return [$this->testFolder($this->clients->folder($userId, $serverUrl)), ''];
		}

		$steps = [];
		$client = new JoplinServerClient(
			$this->clientService,
			$serverUrl,
			$this->appManager->getAppVersion(Application::APP_ID),
		);

		try {
			$started = microtime(true);
			$ping = $client->ping();
			$steps[] = ['step' => 'ping', 'ok' => true, 'detail' => (string)($ping['message'] ?? 'ok'), 'ms' => $this->ms($started)];

			$started = microtime(true);
			$sessionId = $client->login($email, $password);
			$steps[] = ['step' => 'login', 'ok' => true, 'detail' => 'Logged in', 'ms' => $this->ms($started)];

			$started = microtime(true);
			$info = $client->getInfo();
			$infoSummary = $info === null ? null : [
				'syncVersion' => $info['version'] ?? null,
				'e2ee' => (bool)($info['e2ee']['value'] ?? false),
				'appMinVersion' => $info['appMinVersion'] ?? null,
				'masterKeys' => is_array($info['masterKeys'] ?? null) ? count($info['masterKeys']) : 0,
			];
			$steps[] = ['step' => 'info', 'ok' => $info !== null, 'detail' => $info === null ? 'info.json not found' : 'info.json read', 'ms' => $this->ms($started)];

			$started = microtime(true);
			$cursor = null;
			$pages = 0;
			$counts = ['items' => 0, 'deleted' => 0, 'resources' => 0, 'locks' => 0, 'other' => 0];
			do {
				$page = $client->delta($cursor);
				$pages++;
				foreach ($page['items'] as $item) {
					$name = (string)($item['item_name'] ?? '');
					if ((int)($item['type'] ?? 0) === 3) {
						$counts['deleted']++;
					} elseif (str_starts_with($name, 'locks/')) {
						$counts['locks']++;
					} elseif (str_starts_with($name, '.resource/')) {
						$counts['resources']++;
					} elseif (str_ends_with($name, '.md')) {
						$counts['items']++;
					} else {
						$counts['other']++;
					}
				}
				$cursor = $page['cursor'];
			} while ($page['has_more'] && $pages < self::MAX_DELTA_PAGES);
			$steps[] = [
				'step' => 'delta',
				'ok' => true,
				'detail' => sprintf('%d page(s)%s', $pages, $page['has_more'] ? ' (stopped early)' : ''),
				'ms' => $this->ms($started),
			];

			return [[
				'ok' => true,
				'steps' => $steps,
				'info' => $infoSummary,
				'counts' => $counts,
			], $sessionId];
		} catch (JoplinServerException $e) {
			$steps[] = ['step' => 'error', 'ok' => false, 'detail' => $e->getMessage()];
			return [['ok' => false, 'steps' => $steps, 'error' => $e->getMessage()], ''];
		}
	}

	/**
	 * List the sync folder (WebDAV or in this Nextcloud) and read info.json. Read-only.
	 *
	 * @return array<string, mixed>
	 */
	private function testFolder(FolderTarget $client): array {
		$steps = [];
		try {
			$started = microtime(true);
			$files = $client->listRoot();
			$items = count(array_filter(array_keys($files), fn (string $n) => (bool)preg_match('/^[a-f0-9]{32}\.md$/i', $n)));
			$steps[] = ['step' => 'list', 'ok' => true, 'detail' => $items . ' item(s) in the folder', 'ms' => $this->ms($started)];

			$started = microtime(true);
			$info = $client->getInfo();
			$steps[] = ['step' => 'info', 'ok' => $info !== null, 'detail' => $info === null ? 'info.json not found: is this the folder Joplin syncs to?' : 'info.json read', 'ms' => $this->ms($started)];
			return [
				'ok' => $info !== null,
				'steps' => $steps,
				'info' => $info === null ? null : [
					'syncVersion' => $info['version'] ?? null,
					'e2ee' => (bool)($info['e2ee']['value'] ?? false),
					'appMinVersion' => $info['appMinVersion'] ?? null,
					'masterKeys' => is_array($info['masterKeys'] ?? null) ? count($info['masterKeys']) : 0,
				],
				'counts' => ['items' => $items, 'deleted' => 0, 'resources' => 0, 'locks' => 0, 'other' => count($files) - $items],
				'error' => $info === null ? 'info.json not found: is this the folder Joplin syncs to?' : null,
			];
		} catch (JoplinServerException $e) {
			$steps[] = ['step' => 'error', 'ok' => false, 'detail' => $e->getMessage()];
			return ['ok' => false, 'steps' => $steps, 'error' => $e->getMessage()];
		}
	}

	private function userId(): string {
		$user = $this->userSession->getUser();
		if ($user === null) {
			throw new \RuntimeException('Not logged in');
		}
		return $user->getUID();
	}

	private function ms(float $started): int {
		return (int)round((microtime(true) - $started) * 1000);
	}
}
