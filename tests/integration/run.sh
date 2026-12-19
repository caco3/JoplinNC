#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Runs the integration tests: packs the app, starts Nextcloud + Joplin Server + Joplin CLI,
# seeds the test notes and checks syncing and changes in all directions.
#   tests/integration/run.sh [joplinserver] [joplinserver-e2ee] [webdav] [webdav-e2ee] [folder]
# KEEP=1 leaves the containers running afterwards (Nextcloud on http://localhost:8090,
# user admin / Test-Admin-2026); SKIP_PACKAGE=1 uses the existing build/joplinnc.
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
ROOT=$(cd "$HERE/../.." && pwd)
COMPOSE=(docker compose -f "$HERE/docker-compose.yml")

if [ "${SKIP_PACKAGE:-0}" != 1 ]; then
	(cd "$ROOT" && tools/package.sh) || exit 1
fi
"${COMPOSE[@]}" down -v --remove-orphans >/dev/null 2>&1
"${COMPOSE[@]}" up -d --build --wait || { "${COMPOSE[@]}" logs --tail 100; exit 1; }

node "$HERE/run.mjs" "$@"
STATUS=$?

if [ $STATUS -ne 0 ]; then
	mkdir -p "$HERE/results"
	"${COMPOSE[@]}" logs --no-color > "$HERE/results/containers.log" 2>&1
	"${COMPOSE[@]}" exec -T -u www-data nextcloud sh -c 'cat data/nextcloud.log 2>/dev/null' > "$HERE/results/nextcloud.log" 2>&1
fi
if [ "${KEEP:-0}" != 1 ]; then
	"${COMPOSE[@]}" down -v >/dev/null 2>&1
fi
exit $STATUS
