<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Tests\Unit;

use OCA\JoplinNC\Service\AppSettings;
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
}
