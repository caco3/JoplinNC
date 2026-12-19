<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

// Server-internal interfaces that public OCP interfaces extend (signatures as in Nextcloud 33).

namespace OC\Hooks;

if (!interface_exists(Emitter::class)) {
	interface Emitter {
		/** @param string $scope @param string $method @param callable $callback */
		public function listen($scope, $method, callable $callback);

		/** @param string $scope optional @param string $method optional @param callable $callback optional */
		public function removeListener($scope = null, $method = null, ?callable $callback = null);
	}
}
