<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

// \OCP\Server::get() and some OCP helpers (Response::getHeaders, Util::addScript) reach services through
// \OC::$server. Tests set it to a small container (tests/Unit/Controller/TestServer.php).

namespace {
	if (!class_exists('OC', false)) {
		class OC {
			/** @var object|null */
			public static $server = null;
		}
	}
}

namespace OC {
	if (!class_exists(AppScriptDependency::class, false)) {
		/** What OCP\Util::addScript() records for an app's scripts. */
		class AppScriptDependency {
			/** @param string[] $deps */
			public function __construct(private string $id, private array $deps = []) {
			}

			public function addDep(string $dep): void {
				$this->deps[] = $dep;
			}
		}
	}
}
