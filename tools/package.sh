#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Builds the frontend and packs the app as build/joplinnc-<version>.tar.gz (App Store layout: joplinnc/...).
# DEV=1 (CI builds) names it joplinnc-<version>+<commits>-<hash>.tar.gz: <commits> counts the commits since
# the tag v<version>, or, without that tag, since the commit that set the version in appinfo/info.xml.
# Only the file name changes: info.xml keeps the plain version, which Nextcloud and the App Store need.
set -euo pipefail
ROOT=$(cd "$(dirname "$0")/.." && pwd)
cd "$ROOT"
VERSION=$(sed -n 's:.*<version>\(.*\)</version>.*:\1:p' appinfo/info.xml | head -1)
[ "${SKIP_BUILD:-}" = 1 ] || npm run build --silent
rm -rf build/joplinnc && mkdir -p build/joplinnc
rsync -a \
	--exclude '.git*' --exclude '.github' --exclude 'build' --exclude 'node_modules' --exclude 'vendor' --exclude 'src' \
	--exclude 'tests' --exclude 'tools' --exclude 'docs' --exclude '*.md' --exclude 'package*.json' --exclude 'composer.*' \
	--exclude 'phpunit.xml' --exclude '.phpunit.cache' --exclude '*.map' --exclude 'vite.config.js' --exclude 'vitest.config.js' --exclude 'vite.lazy.js' --exclude 'eslint.config.mjs' \
	./ build/joplinnc/
cp README.md CHANGELOG.md SECURITY.md LICENSE build/joplinnc/
NAME=$VERSION
if [ "${DEV:-}" = 1 ]; then
	if git rev-parse -q --verify "refs/tags/v$VERSION" >/dev/null; then
		BASE=$(git rev-list -n 1 "v$VERSION")
	else
		BASE=$(git log -1 --format=%H -G"<version>$VERSION</version>" -- appinfo/info.xml)
	fi
	COUNT=$( [ -n "$BASE" ] && git rev-list --count "$BASE..HEAD" || git rev-list --count HEAD)
	NAME="$VERSION+$COUNT-$(git rev-parse --short=8 HEAD)"
fi
tar -czf "build/joplinnc-$NAME.tar.gz" -C build joplinnc
echo "build/joplinnc-$NAME.tar.gz"
