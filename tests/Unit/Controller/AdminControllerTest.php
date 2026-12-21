<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Tests\Unit\Controller;

use OCA\JoplinNC\Controller\AdminController;
use OCA\JoplinNC\Service\AppSettings;
use OCP\AppFramework\Http;
use OCP\IAppConfig;
use ReflectionMethod;

class AdminControllerTest extends ControllerTestCase {
	/** @var array<string, mixed> */
	private array $config = [];

	private function controller(): AdminController {
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(fn ($app, $key, $default = '') => (string)($this->config[$key] ?? $default));
		$config->method('getValueInt')->willReturnCallback(fn ($app, $key, $default = 0) => (int)($this->config[$key] ?? $default));
		$config->method('setValueString')->willReturnCallback(function ($app, $key, $value) {
			$this->config[$key] = $value;
			return true;
		});
		$config->method('setValueInt')->willReturnCallback(function ($app, $key, $value) {
			$this->config[$key] = $value;
			return true;
		});
		return new AdminController($this->request(), new AppSettings($config));
	}

	public function testSavesBothSettingsAndReturnsThem(): void {
		$response = $this->controller()->save('https://drawio.example.com/', 15);
		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['drawioUrl' => 'https://drawio.example.com/', 'drawioDefault' => AppSettings::DEFAULT_DRAWIO_URL, 'syncInterval' => 15], $response->getData()['settings']);
		$this->assertSame('https://drawio.example.com/', $this->config['drawio_url']);
		$this->assertSame(15, $this->config['sync_interval']);
	}

	public function testOnlyTheGivenSettingChanges(): void {
		$this->controller()->save(null, 30);
		$this->assertSame(['sync_interval' => 30], $this->config);
	}

	public function testEmptyDrawioAddressTurnsDiagramsOff(): void {
		$response = $this->controller()->save('');
		$this->assertSame('', $response->getData()['settings']['drawioUrl']);
		$this->assertSame('', $this->config['drawio_url']);
	}

	public function testRejectsAnAddressWithoutHttps(): void {
		$response = $this->controller()->save('http://drawio.example.com/');
		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertStringContainsString('https://', $response->getData()['error']);
		$this->assertSame([], $this->config, 'nothing is stored');
	}

	public function testRejectsAnIntervalOutsideTheLimits(): void {
		foreach ([AppSettings::MIN_SYNC_INTERVAL - 1, AppSettings::MAX_SYNC_INTERVAL + 1, 0, -5] as $minutes) {
			$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller()->save(null, $minutes)->getStatus(), (string)$minutes);
		}
		$this->assertSame([], $this->config);
	}

	public function testOnlyAdminsCanCallIt(): void {
		// Without #[NoAdminRequired] Nextcloud answers 403 for everyone but admins.
		$method = new ReflectionMethod(AdminController::class, 'save');
		$names = array_map(fn ($a) => $a->getName(), $method->getAttributes());
		$this->assertNotContains('OCP\\AppFramework\\Http\\Attribute\\NoAdminRequired', $names);
	}
}
