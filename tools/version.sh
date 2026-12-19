#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# The app version comes from git, never from a file: the last tag v<x.y.z> plus the commits since.
#   tools/version.sh          app version for appinfo/info.xml: x.y.z on the tag, x.y.z-<commits> after it
#   tools/version.sh --name   for file names: x.y.z on the tag, x.y.z+<commits>-<hash> after it (8 characters
#                             of the commit); "-dirty" is added when there are uncommitted changes
#   tools/version.sh --tag    the tag x.y.z alone
# info.xml must match the App Store schema (x.y.z or x.y.z-<pre-release>): no "+" there. Nextcloud
# compares versions with PHP's version_compare, for which x.y.z-3 is newer than x.y.z and older than
# the next tag, so every commit is an upgrade and gets a new script cache-buster.
set -euo pipefail
cd "$(dirname "$0")/.."

describe=$(git describe --tags --long --match 'v[0-9]*.[0-9]*.[0-9]*' 2>/dev/null) || {
	echo "No version tag v<x.y.z> found in the git history (a shallow clone needs fetch-depth: 0)." >&2
	exit 1
}
# v0.11.1-3-g5ff6662
tag=${describe%-*-g*}
tag=${tag#v}
rest=${describe#"v$tag-"}
count=${rest%%-g*}
hash=$(git rev-parse --short=8 HEAD)

case "${1:-}" in
	--name)
		if [ "$count" = 0 ]; then name=$tag; else name=$tag+$count-$hash; fi
		[ -z "$(git status --porcelain --untracked-files=no)" ] || name=$name-dirty
		echo "$name"
		;;
	--tag) echo "$tag" ;;
	'') if [ "$count" = 0 ]; then echo "$tag"; else echo "$tag-$count"; fi ;;
	*) echo "Usage: $0 [--name|--tag]" >&2; exit 2 ;;
esac
