#!/usr/bin/env bash
# Deploy the app to a Nextcloud over SSH and enable it.
# Usage: tools/deploy.sh [ssh-host] [nextcloud-dir]
# The SSH host is required.
set -euo pipefail

HOST=${1:?Usage: tools/deploy.sh <ssh-host> [nextcloud-dir]}
NC_DIR=${2:-www/nextcloud}
APP_ID=joplinnc
ROOT=$(cd "$(dirname "$0")/.." && pwd)

rsync -rlt --delete --chmod=D755,F644 \
	--exclude '.git' --exclude '.github' --exclude 'node_modules' --exclude 'src' \
	--exclude 'tests' --exclude 'tools' --exclude '*.md' --exclude 'package*.json' \
	"$ROOT/" "$HOST:$NC_DIR/apps/$APP_ID/"

ssh "$HOST" "cd $NC_DIR && php -d memory_limit=512M occ app:enable $APP_ID && php -d memory_limit=512M occ app:list --enabled | grep -A0 ' $APP_ID:'"
