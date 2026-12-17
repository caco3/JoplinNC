<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Controller;

use OCA\JoplinNC\AppInfo\Application;
use OCA\JoplinNC\Service\AppSettings;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/** Admin settings. No #[NoAdminRequired]: only Nextcloud admins can call this. */
class AdminController extends Controller {
	public function __construct(
		IRequest $request,
		private AppSettings $settings,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[FrontpageRoute(verb: 'POST', url: '/api/admin/settings')]
	public function save(?string $drawioUrl = null, ?int $syncInterval = null): JSONResponse {
		try {
			if ($drawioUrl !== null) {
				$this->settings->setDrawioUrl($drawioUrl);
			}
			if ($syncInterval !== null) {
				$this->settings->setSyncInterval($syncInterval);
			}
		} catch (\InvalidArgumentException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
		return new JSONResponse(['settings' => $this->settings->toArray()]);
	}
}
