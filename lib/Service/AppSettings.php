<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Service;

use OCA\JoplinNC\AppInfo\Application;
use OCP\IAppConfig;

/**
 * Settings of the Nextcloud admin (Administration settings → JoplinNC, or occ config:app:set).
 */
class AppSettings {
	/** draw.io editor used when the admin has not chosen another one. */
	public const DEFAULT_DRAWIO_URL = 'https://embed.diagrams.net/';
	public const DEFAULT_SYNC_INTERVAL = 5;
	public const MIN_SYNC_INTERVAL = 5;
	public const MAX_SYNC_INTERVAL = 1440;
	public const DEFAULT_LOCK_REFRESH = 60;

	public function __construct(
		private IAppConfig $appConfig,
	) {
	}

	/** URL of the draw.io editor, or '' when diagrams are turned off. */
	public function drawioUrl(): string {
		$url = trim($this->appConfig->getValueString(Application::APP_ID, 'drawio_url', self::DEFAULT_DRAWIO_URL));
		return self::validDrawioUrl($url) ? $url : '';
	}

	/** @throws \InvalidArgumentException */
	public function setDrawioUrl(string $url): void {
		$url = trim($url);
		if ($url !== '' && !self::validDrawioUrl($url)) {
			throw new \InvalidArgumentException('The draw.io address must start with https://');
		}
		$this->appConfig->setValueString(Application::APP_ID, 'drawio_url', $url);
	}

	/** Minutes between background syncs. */
	public function syncInterval(): int {
		$minutes = $this->appConfig->getValueInt(Application::APP_ID, 'sync_interval', self::DEFAULT_SYNC_INTERVAL);
		return max(self::MIN_SYNC_INTERVAL, min(self::MAX_SYNC_INTERVAL, $minutes));
	}

	/** @throws \InvalidArgumentException */
	public function setSyncInterval(int $minutes): void {
		if ($minutes < self::MIN_SYNC_INTERVAL || $minutes > self::MAX_SYNC_INTERVAL) {
			throw new \InvalidArgumentException(sprintf('The sync interval must be between %d and %d minutes', self::MIN_SYNC_INTERVAL, self::MAX_SYNC_INTERVAL));
		}
		$this->appConfig->setValueInt(Application::APP_ID, 'sync_interval', $minutes);
	}

	/**
	 * Seconds after which a long change (trashing a large notebook) renews its Joplin sync lock.
	 * Only settable with occ (lock_refresh_seconds); the integration tests use 0 to renew it
	 * before every item. Joplin Server drops a lock after 3 minutes.
	 */
	public function lockRefreshSeconds(): int {
		$seconds = $this->appConfig->getValueInt(Application::APP_ID, 'lock_refresh_seconds', self::DEFAULT_LOCK_REFRESH);
		return max(0, min(120, $seconds));
	}

	/** https://host[:port] of an https URL. */
	public static function origin(string $url): string {
		$p = parse_url($url);
		return 'https://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
	}

	public static function validDrawioUrl(string $url): bool {
		$p = parse_url($url);
		return is_array($p) && ($p['scheme'] ?? '') === 'https' && !empty($p['host'])
			&& !isset($p['user']) && !isset($p['pass']) && !preg_match('/[\s"\'<>]/', $url);
	}

	/** @return array{drawioUrl: string, drawioDefault: string, syncInterval: int} */
	public function toArray(): array {
		return [
			'drawioUrl' => trim($this->appConfig->getValueString(Application::APP_ID, 'drawio_url', self::DEFAULT_DRAWIO_URL)),
			'drawioDefault' => self::DEFAULT_DRAWIO_URL,
			'syncInterval' => $this->syncInterval(),
		];
	}
}
