<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Controller;

use OCA\JoplinNC\AppInfo\Application;
use OCA\JoplinNC\Service\E2eeService;
use OCA\JoplinNC\Service\JoplinCryptoException;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\BruteForceProtection;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UseSession;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Unlocking end-to-end encrypted notes with the Joplin master password, per session.
 */
class E2eeController extends Controller {
	/** Seconds spent decrypting right after unlocking; the rest follows with the next sync. */
	private const DECRYPT_SECONDS = 20;

	public function __construct(
		IRequest $request,
		private IUserSession $userSession,
		private E2eeService $e2ee,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	#[UseSession]
	#[BruteForceProtection(action: 'joplinnc_unlock')]
	#[FrontpageRoute(verb: 'POST', url: '/api/e2ee/unlock')]
	public function unlock(#[\SensitiveParameter] string $password = ''): JSONResponse {
		$userId = (string)$this->userSession->getUser()?->getUID();
		try {
			$this->e2ee->unlock($userId, $password);
		} catch (JoplinCryptoException $e) {
			$response = $this->json(['error' => $e->getMessage(), 'reason' => $e->getReason()],
				$e->getReason() === 'wrongPassword' ? Http::STATUS_FORBIDDEN : Http::STATUS_CONFLICT);
			if ($e->getReason() === 'wrongPassword') {
				$response->throttle(['reason' => 'wrong master password']);
			}
			return $response;
		}
		$this->e2ee->processPending($userId, self::DECRYPT_SECONDS);
		return $this->json(['e2ee' => $this->e2ee->status($userId)]);
	}

	#[NoAdminRequired]
	#[UseSession]
	#[FrontpageRoute(verb: 'POST', url: '/api/e2ee/lock')]
	public function lock(): JSONResponse {
		$this->e2ee->lock();
		return $this->json(['e2ee' => $this->e2ee->status((string)$this->userSession->getUser()?->getUID())]);
	}

	/** Decrypts more of the items that arrived while locked. */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/e2ee/decrypt')]
	public function decrypt(): JSONResponse {
		$userId = (string)$this->userSession->getUser()?->getUID();
		$this->e2ee->processPending($userId, self::DECRYPT_SECONDS);
		return $this->json(['e2ee' => $this->e2ee->status($userId)]);
	}

	private function json(array $data, int $status = Http::STATUS_OK): JSONResponse {
		$response = new JSONResponse($data, $status);
		$response->addHeader('Cache-Control', 'no-store');
		return $response;
	}
}
