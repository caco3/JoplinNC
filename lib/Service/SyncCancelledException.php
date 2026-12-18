<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Service;

/**
 * A running sync noticed that the user disconnected, switched the sync target or reset the
 * sync meanwhile: it must stop writing (see SyncService::generation()).
 */
class SyncCancelledException extends \RuntimeException {
}
