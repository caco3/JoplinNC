#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Builds the frontend and packs the app as build/joplinnc-<version>.tar.gz (App Store layout: joplinnc/...).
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
tar -czf "build/joplinnc-$VERSION.tar.gz" -C build joplinnc
echo "build/joplinnc-$VERSION.tar.gz"
