<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Tests\Unit\Controller;

use OCA\JoplinNC\Controller\PageController;
use OCA\JoplinNC\Service\AppSettings;
use OCP\AppFramework\Http\ContentSecurityPolicy;
use OCP\AppFramework\Services\IInitialState;
use OCP\IAppConfig;

class PageControllerTest extends ControllerTestCase {
	/** @var array<string, mixed> */
	private array $state = [];

	private function controller(string $drawio): PageController {
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(fn ($app, $key, $default = '') => $key === 'drawio_url' ? $drawio : $default);
		$initialState = $this->createMock(IInitialState::class);
		$initialState->method('provideInitialState')->willReturnCallback(function (string $key, $value) {
			$this->state[$key] = $value;
		});
		return new PageController($this->request(), new AppSettings($config), $initialState);
	}

	public function testRendersTheMainTemplate(): void {
		$response = $this->controller('https://drawio.example.com/')->index();
		$this->assertSame('main', $response->getTemplateName());
		$this->assertSame('joplinnc', $response->getApp());
	}

	public function testDrawioAddressGoesToTheFrontendAndTheFrameIsAllowed(): void {
		$response = $this->controller('https://drawio.example.com:8443/editor?x=1')->index();
		$this->assertSame('https://drawio.example.com:8443/editor?x=1', $this->state['drawio']);
		$this->assertInstanceOf(ContentSecurityPolicy::class, $response->getContentSecurityPolicy());
		$this->assertMatchesRegularExpression('#frame-src [^;]*https://drawio\.example\.com:8443(?:[ ;]|$)#', $response->getContentSecurityPolicy()->buildPolicy());
	}

	public function testDiagramsOffAllowsNoFrame(): void {
		$response = $this->controller('')->index();
		$this->assertSame('', $this->state['drawio']);
		$this->assertStringNotContainsString('drawio', $response->getContentSecurityPolicy()->buildPolicy());
	}

	public function testAnInvalidAddressTurnsDiagramsOffToo(): void {
		$this->controller('javascript:alert(1)')->index();
		$this->assertSame('', $this->state['drawio']);
	}
}
