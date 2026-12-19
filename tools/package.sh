#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Builds the frontend and packs the app as build/joplinnc-<name>.tar.gz (App Store layout: joplinnc/...):
# joplinnc-0.20.0.tar.gz on a tag, joplinnc-0.20.0+3-5ff66621.tar.gz three commits later (tools/version.sh --name).
# The version comes from git (tools/version.sh) and is written into the packed appinfo/info.xml;
# the one in the repository stays at 0.0.0. build/joplinnc is also what tools/deploy.sh uploads.
set -euo pipefail
ROOT=$(cd "$(dirname "$0")/.." && pwd)
cd "$ROOT"
VERSION=$(tools/version.sh)
NAME=$(tools/version.sh --name)
[ "${SKIP_BUILD:-}" = 1 ] || npm run build --silent
rm -rf build/joplinnc && mkdir -p build/joplinnc
rsync -a \
	--exclude '.git*' --exclude '.github' --exclude 'build' --exclude 'node_modules' --exclude 'vendor' --exclude 'src' \
	--exclude 'tests' --exclude 'tools' --exclude 'docs' --exclude '*.md' --exclude 'package*.json' --exclude 'composer.*' \
	--exclude 'phpunit.xml' --exclude '.phpunit.cache' --exclude '*.map' --exclude 'vite.config.js' --exclude 'vitest.config.js' --exclude 'vite.lazy.js' --exclude 'eslint.config.mjs' \
	./ build/joplinnc/
cp README.md CHANGELOG.md SECURITY.md LICENSE build/joplinnc/
sed -i "s|<version>[^<]*</version>|<version>$VERSION</version>|" build/joplinnc/appinfo/info.xml
grep -q "<version>$VERSION</version>" build/joplinnc/appinfo/info.xml || { echo "version not set in info.xml" >&2; exit 1; }
rm -f build/joplinnc-*.tar.gz
tar -czf "build/joplinnc-$NAME.tar.gz" -C build joplinnc
echo "build/joplinnc-$NAME.tar.gz"
