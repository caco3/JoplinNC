<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

// Unit tests run without Nextcloud: the public API (OCP) comes from the nextcloud/ocp package,
// the few server-internal types it refers to from tests/stubs.
require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/stubs/oc.php';
require_once __DIR__ . '/stubs/oc_server.php';
require_once __DIR__ . '/stubs/uploaded_file.php';
