<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Service;

/**
 * Error talking to Joplin Server. The message is safe to show to the user
 * (it never contains credentials or session ids).
 */
class JoplinServerException extends \Exception {
	public function __construct(
		string $message,
		private int $httpStatus = 0,
		private string $errorCode = '',
	) {
		parent::__construct($message);
	}

	public function getHttpStatus(): int {
		return $this->httpStatus;
	}

	/** Joplin Server's own error code, e.g. "resyncRequired". */
	public function getErrorCode(): string {
		return $this->errorCode;
	}
}
