<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Service;

use OCA\JoplinNC\AppInfo\Application;
use OCP\App\IAppManager;
use OCP\Files\IRootFolder;
use OCP\Http\Client\IClientService;

/**
 * Creates the sync target client for a user. For Joplin Server it reuses the stored
 * session and logs in again when it has expired.
 */
class ClientFactory {
	public function __construct(
		private IClientService $clientService,
		private IAppManager $appManager,
		private CredentialStore $credentials,
		private IRootFolder $rootFolder,
	) {
	}

	public function forUser(string $userId): SyncTarget {
		if (!$this->credentials->isConfigured($userId)) {
			throw new JoplinServerException('No Joplin connection configured.');
		}
		if ($this->credentials->getKind($userId) === SyncTarget::KIND_FOLDER) {
			return $this->folder($userId, $this->credentials->getServerUrl($userId));
		}
		if ($this->credentials->getKind($userId) === SyncTarget::KIND_WEBDAV) {
			return new WebDavClient(
				$this->clientService,
				$this->credentials->getServerUrl($userId),
				$this->credentials->getEmail($userId),
				$this->credentials->getPassword($userId),
			);
		}
		$client = new JoplinServerClient(
			$this->clientService,
			$this->credentials->getServerUrl($userId),
			$this->appManager->getAppVersion(Application::APP_ID),
		);
		$session = $this->credentials->getSessionId($userId);
		if ($session !== '') {
			$client->setSessionId($session);
		} else {
			$this->login($userId, $client);
		}
		return $client;
	}

	/**
	 * Runs $fn with a logged-in client; on an expired session (HTTP 403),
	 * logs in again once and retries.
	 * @template T
	 * @param callable(SyncTarget): T $fn
	 * @return T
	 */
	public function withRetry(string $userId, SyncTarget $client, callable $fn): mixed {
		try {
			return $fn($client);
		} catch (JoplinServerException $e) {
			if ($e->getHttpStatus() !== 403 || !$client instanceof JoplinServerClient) {
				throw $e;
			}
			$this->login($userId, $client);
			return $fn($client);
		}
	}

	/** The sync folder $path in the files of $userId (never another user's). */
	public function folder(string $userId, string $path): NextcloudFolderClient {
		return new NextcloudFolderClient($this->rootFolder, $userId, $path);
	}

	private function login(string $userId, JoplinServerClient $client): void {
		$session = $client->login($this->credentials->getEmail($userId), $this->credentials->getPassword($userId));
		$this->credentials->setSessionId($userId, $session);
	}
}
