<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Service;

use OCA\JoplinNC\AppInfo\Application;
use OCP\Config\IUserConfig;
use OCP\Security\ICrypto;

/**
 * Per-user sync target settings (Joplin Server or WebDAV). The password and the session
 * id are encrypted with Nextcloud's ICrypto and never sent to the browser.
 */
class CredentialStore {
	public function __construct(
		private IUserConfig $userConfig,
		private ICrypto $crypto,
	) {
	}

	public function isConfigured(string $userId): bool {
		return $this->getServerUrl($userId) !== ''
			&& $this->getEmail($userId) !== ''
			&& $this->getValue($userId, 'password') !== '';
	}

	/** SyncTarget::KIND_JOPLIN_SERVER or SyncTarget::KIND_WEBDAV */
	public function getKind(string $userId): string {
		return $this->getValue($userId, 'target') === SyncTarget::KIND_WEBDAV ? SyncTarget::KIND_WEBDAV : SyncTarget::KIND_JOPLIN_SERVER;
	}

	public function getServerUrl(string $userId): string {
		return $this->getValue($userId, 'server_url');
	}

	public function getEmail(string $userId): string {
		return $this->getValue($userId, 'email');
	}

	public function getPassword(string $userId): string {
		return $this->decrypt($this->getValue($userId, 'password'));
	}

	public function getSessionId(string $userId): string {
		return $this->decrypt($this->getValue($userId, 'session_id'));
	}

	public function setSessionId(string $userId, string $sessionId): void {
		$this->setValue($userId, 'session_id', $sessionId === '' ? '' : $this->crypto->encrypt($sessionId));
	}

	/** Saves new settings. An empty password keeps the stored one. */
	public function save(string $userId, string $serverUrl, string $email, string $password, string $kind = SyncTarget::KIND_JOPLIN_SERVER): void {
		$this->setValue($userId, 'target', $kind === SyncTarget::KIND_WEBDAV ? SyncTarget::KIND_WEBDAV : SyncTarget::KIND_JOPLIN_SERVER);
		$this->setValue($userId, 'server_url', rtrim(trim($serverUrl), '/'));
		$this->setValue($userId, 'email', trim($email));
		if ($password !== '') {
			$this->setValue($userId, 'password', $this->crypto->encrypt($password));
		}
		// Credentials changed: the old session may belong to another account.
		$this->setSessionId($userId, '');
	}

	public function clear(string $userId): void {
		foreach (['target', 'server_url', 'email', 'password', 'session_id'] as $key) {
			$this->userConfig->deleteUserConfig($userId, Application::APP_ID, $key);
		}
	}

	private function getValue(string $userId, string $key): string {
		return $this->userConfig->getValueString($userId, Application::APP_ID, $key, '', true);
	}

	private function setValue(string $userId, string $key, string $value): void {
		$this->userConfig->setValueString($userId, Application::APP_ID, $key, $value, true, IUserConfig::FLAG_SENSITIVE);
	}

	private function decrypt(string $value): string {
		if ($value === '') {
			return '';
		}
		try {
			return $this->crypto->decrypt($value);
		} catch (\Exception) {
			return '';
		}
	}
}
