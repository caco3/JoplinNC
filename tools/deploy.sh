#!/usr/bin/env bash
# Deploy the app to a Nextcloud over SSH and enable it: uploads build/joplinnc from tools/package.sh.
# Usage: tools/deploy.sh <ssh-host> [nextcloud-dir]
# The host can also be set with JOPLINNC_DEPLOY_HOST.
set -euo pipefail

HOST=${1:-${JOPLINNC_DEPLOY_HOST:-}}
if [ -z "$HOST" ]; then
	echo "Usage: $0 <ssh-host> [nextcloud-dir]" >&2
	exit 1
fi
NC_DIR=${2:-www/nextcloud}
APP_ID=joplinnc
ROOT=$(cd "$(dirname "$0")/.." && pwd)

# The version comes from git: uncommitted changes would be deployed under the version of the last commit,
# and browsers would keep the old scripts (Nextcloud's cache-buster is the version).
if [ -n "$(git -C "$ROOT" status --porcelain)" ] && [ "${ALLOW_DIRTY:-}" != 1 ]; then
	echo "Uncommitted changes: commit first (or ALLOW_DIRTY=1)." >&2
	exit 1
fi
"$ROOT/tools/package.sh" >/dev/null

rsync -rlt --delete --chmod=D755,F644 "$ROOT/build/joplinnc/" "$HOST:$NC_DIR/apps/$APP_ID/"

ssh "$HOST" "cd $NC_DIR && php -d memory_limit=512M occ app:enable $APP_ID && php -d memory_limit=512M occ upgrade --no-interaction | tail -3 && php -d memory_limit=512M occ app:list --enabled | grep -A0 ' $APP_ID:'"
