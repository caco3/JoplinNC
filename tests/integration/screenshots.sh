#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Takes the README screenshots in a fresh test environment (see screenshots.mjs).
# CHROME=<path> selects the browser (default /usr/bin/google-chrome); KEEP=1 leaves the containers running.
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
ROOT=$(cd "$HERE/../.." && pwd)
COMPOSE=(docker compose -f "$HERE/docker-compose.yml")

(cd "$ROOT" && tools/package.sh) || exit 1
"${COMPOSE[@]}" down -v --remove-orphans >/dev/null 2>&1
"${COMPOSE[@]}" up -d --build --wait || exit 1
"${COMPOSE[@]}" exec -T -u www-data nextcloud php occ app:enable joplinnc >/dev/null
"${COMPOSE[@]}" exec -T -u www-data nextcloud php occ config:system:set allow_local_remote_servers --value true --type boolean >/dev/null
node "$HERE/screenshots.mjs"
STATUS=$?
[ "${KEEP:-0}" = 1 ] || "${COMPOSE[@]}" down -v >/dev/null 2>&1
exit $STATUS
