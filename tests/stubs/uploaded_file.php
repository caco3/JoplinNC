<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

// is_uploaded_file() is true only for files PHP itself received in an upload. The controller calls it unqualified, so
// this function in its namespace takes over in the unit tests: files in $allowed count as uploaded.

namespace OCA\JoplinNC\Controller;

if (!function_exists(__NAMESPACE__ . '\\is_uploaded_file')) {
	function is_uploaded_file(string $filename): bool {
		return in_array($filename, \OCA\JoplinNC\Tests\Unit\Controller\UploadedFiles::$allowed, true);
	}
}
