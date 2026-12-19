#!/usr/bin/env bash
# Deploy the app to a Nextcloud over SSH and enable it.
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

(cd "$ROOT" && npm run build --silent)

rsync -rlt --delete --delete-excluded --chmod=D755,F644 \
	--exclude '.git' --exclude '.github' --exclude 'node_modules' --exclude 'src' \
	--exclude 'tests' --exclude 'tools' --exclude 'docs' --exclude '*.md' --exclude 'package*.json' --exclude '*.map' --exclude 'vite.config.js' \
	--exclude 'vitest.config.js' --exclude 'vite.lazy.js' --exclude 'eslint.config.mjs' --exclude 'vendor' --exclude 'composer.*' --exclude 'build' \
	"$ROOT/" "$HOST:$NC_DIR/apps/$APP_ID/"

ssh "$HOST" "cd $NC_DIR && php -d memory_limit=512M occ app:enable $APP_ID && php -d memory_limit=512M occ upgrade --no-interaction | tail -3 && php -d memory_limit=512M occ app:list --enabled | grep -A0 ' $APP_ID:'"
