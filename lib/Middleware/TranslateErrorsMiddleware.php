<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Middleware;

use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Middleware;
use OCP\IL10N;

/**
 * Error messages are written in English throughout the app; this translates every "error" in
 * the JSON answers of JoplinNC into the user's language (l10n/<lang>.json). Messages with
 * variable parts (e.g. the text of a server's own error) have no translation and stay as they are.
 */
class TranslateErrorsMiddleware extends Middleware {
	public function __construct(
		private IL10N $l10n,
	) {
	}

	public function afterController($controller, $methodName, Response $response): Response {
		if ($response instanceof JSONResponse) {
			$data = $response->getData();
			if (is_array($data)) {
				$response->setData($this->translate($data));
			}
		}
		return $response;
	}

	/** Translates the "error" values at any depth (e.g. result.error, sync.error). */
	public function translate(array $data): array {
		foreach ($data as $key => $value) {
			// Only fixed messages: one with a % comes from elsewhere (a server's answer) and would be
			// taken for a format string.
			if ($key === 'error' && is_string($value) && $value !== '' && !str_contains($value, '%')) {
				$data[$key] = $this->l10n->t($value);
			} elseif (is_array($value)) {
				$data[$key] = $this->translate($value);
			}
		}
		return $data;
	}
}
