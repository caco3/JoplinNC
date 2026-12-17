<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Controller;

use OCA\JoplinNC\AppInfo\Application;
use OCA\JoplinNC\Service\AppSettings;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\ContentSecurityPolicy;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\IRequest;
use OCP\Util;

class PageController extends Controller {
	public function __construct(
		IRequest $request,
		private AppSettings $settings,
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

		// draw.io runs in a frame from the address the admin chose ('' turns diagrams off).
		$drawio = $this->settings->drawioUrl();
		$this->initialState->provideInitialState('drawio', $drawio);
		if ($drawio !== '') {
			$csp = new ContentSecurityPolicy();
			$csp->addAllowedFrameDomain(AppSettings::origin($drawio));
			$response->setContentSecurityPolicy($csp);
		}
		return $response;
	}
}
