<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Service;

/** A write was refused; the message is shown to the user. */
class WriteException extends \RuntimeException {
	public function __construct(string $message, private int $httpStatus = 400) {
		parent::__construct($message);
	}

	public function getHttpStatus(): int {
		return $this->httpStatus;
	}
}
