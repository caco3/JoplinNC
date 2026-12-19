<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Tests\Unit;

use OCA\JoplinNC\Service\AppSettings;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class AppSettingsTest extends TestCase {
	public static function drawioUrls(): array {
		return [
			'default' => ['https://embed.diagrams.net/', true],
			'self-hosted with port' => ['https://drawio.example.com:8443/', true],
			'with path and query' => ['https://example.com/drawio/?offline=1', true],
			'http' => ['http://drawio.example.com/', false],
			'javascript' => ['javascript:alert(1)', false],
			'data' => ['data:text/html,x', false],
			'no host' => ['https:///x', false],
			'credentials' => ['https://user:pw@example.com/', false],
			'quote' => ['https://example.com/"onload=', false],
			'space' => ['https://example.com/ x', false],
		];
	}

	#[DataProvider('drawioUrls')]
	public function testDrawioUrlValidation(string $url, bool $valid): void {
		$this->assertSame($valid, AppSettings::validDrawioUrl($url));
	}

	public function testOriginForContentSecurityPolicy(): void {
		$this->assertSame('https://embed.diagrams.net', AppSettings::origin('https://embed.diagrams.net/?x=1'));
		$this->assertSame('https://localhost:8443', AppSettings::origin('https://localhost:8443/'));
	}

	/** @param array<string, mixed> $values */
	private function settings(array $values, array &$written = []): AppSettings {
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(fn ($app, $key, $default = '') => (string)($values[$key] ?? $default));
		$config->method('getValueInt')->willReturnCallback(fn ($app, $key, $default = 0) => (int)($values[$key] ?? $default));
		$config->method('setValueString')->willReturnCallback(function ($app, $key, $value) use (&$written) {
			$written[$key] = $value;
			return true;
		});
		$config->method('setValueInt')->willReturnCallback(function ($app, $key, $value) use (&$written) {
			$written[$key] = $value;
			return true;
		});
		return new AppSettings($config);
	}

	public function testDefaults(): void {
		$s = $this->settings([]);
		$this->assertSame(AppSettings::DEFAULT_DRAWIO_URL, $s->drawioUrl());
		$this->assertSame(5, $s->syncInterval());
		$this->assertSame(60, $s->lockRefreshSeconds());
	}

	public function testStoredValuesAreKeptInRange(): void {
		$this->assertSame(5, $this->settings(['sync_interval' => 1])->syncInterval());
		$this->assertSame(1440, $this->settings(['sync_interval' => 99999])->syncInterval());
		$this->assertSame(0, $this->settings(['lock_refresh_seconds' => -5])->lockRefreshSeconds());
		$this->assertSame(120, $this->settings(['lock_refresh_seconds' => 999])->lockRefreshSeconds());
		// A stored unsafe address turns diagrams off instead of being used.
		$this->assertSame('', $this->settings(['drawio_url' => 'javascript:alert(1)'])->drawioUrl());
		$this->assertSame('', $this->settings(['drawio_url' => ''])->drawioUrl());
	}

	public function testSettersValidate(): void {
		$written = [];
		$s = $this->settings([], $written);
		$s->setDrawioUrl(' https://drawio.example.com/ ');
		$s->setDrawioUrl('');
		$s->setSyncInterval(30);
		$this->assertSame(['drawio_url' => '', 'sync_interval' => 30], $written);
		$this->expectException(\InvalidArgumentException::class);
		$s->setDrawioUrl('http://insecure.example.com/');
	}

	public function testSyncIntervalOutOfRangeIsRejected(): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->settings([])->setSyncInterval(4);
	}
}
