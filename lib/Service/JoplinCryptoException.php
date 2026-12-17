<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Service;

/** Encryption error; getReason(): wrongPassword, unsupported, invalid, masterKeyNotLoaded, decryptionFailed, … */
class JoplinCryptoException extends \RuntimeException {
	public function __construct(string $message, private string $reason) {
		parent::__construct($message);
	}

	public function getReason(): string {
		return $this->reason;
	}
}
