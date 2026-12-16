<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Controller;

use OCA\JoplinNC\AppInfo\Application;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\ContentSecurityPolicy;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\IAppConfig;
use OCP\IRequest;
use OCP\Util;

class PageController extends Controller {
	/** Diagram editor used when the admin has not set `drawio_url`. */
	public const DEFAULT_DRAWIO_URL = 'https://embed.diagrams.net/';

	public function __construct(
		IRequest $request,
		private IAppConfig $appConfig,
		private IInitialState $initialState,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'GET', url: '/')]
	public function index(): TemplateResponse {
		Util::addScript(Application::APP_ID, 'joplinnc-main');
		$response = new TemplateResponse(Application::APP_ID, 'main');

		// draw.io runs in a frame. The admin can point it to a self-hosted copy, or set '' to turn it off:
		// occ config:app:set joplinnc drawio_url --value https://drawio.example.com/
		$drawio = $this->drawioUrl();
		$this->initialState->provideInitialState('drawio', $drawio);
		if ($drawio !== '') {
			$csp = new ContentSecurityPolicy();
			$csp->addAllowedFrameDomain($this->origin($drawio));
			$response->setContentSecurityPolicy($csp);
		}
		return $response;
	}

	private function drawioUrl(): string {
		$url = trim($this->appConfig->getValueString(Application::APP_ID, 'drawio_url', self::DEFAULT_DRAWIO_URL));
		if ($url === '') {
			return '';
		}
		$parts = parse_url($url);
		if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])) {
			return '';
		}
		return $url;
	}

	private function origin(string $url): string {
		$p = parse_url($url);
		return 'https://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
	}
}
