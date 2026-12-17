#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Runs in the cli container: creates the test notes in one sync target.
#   seed.sh joplinserver | webdav | webdav-e2ee | demo
# demo: the notes for the README screenshots (screenshots.mjs), end-to-end encrypted in a WebDAV folder.
# Each target gets a Joplin profile in /data/<target> that the tests use later to check changes.
set -euo pipefail
TARGET=$1
P=/data/$TARGET
NC_PASS=Test-Admin-2026
j() { joplin --profile "$P" "$@" 2>&1 | grep -v -E 'punycode|trace-deprecation' || true; }
jj() { joplin --profile "$P" "$@"; }

mkdir -p "$P"
jj config locale en_GB >/dev/null
case "$TARGET" in
	joplinserver)
		jj config sync.target 9 >/dev/null
		jj config sync.9.path http://joplin:22300 >/dev/null
		jj config sync.9.username admin@localhost >/dev/null
		jj config sync.9.password admin >/dev/null
		;;
	webdav|webdav-e2ee|demo)
		FOLDER=Joplin-$TARGET
		curl -fs -u "admin:$NC_PASS" -X MKCOL "http://nextcloud/remote.php/dav/files/admin/$FOLDER" >/dev/null || true
		jj config sync.target 6 >/dev/null
		jj config sync.6.path "http://nextcloud/remote.php/dav/files/admin/$FOLDER" >/dev/null
		jj config sync.6.username admin >/dev/null
		jj config sync.6.password "$NC_PASS" >/dev/null
		;;
	*) echo "unknown target $TARGET"; exit 2 ;;
esac

j sync
if [ "$TARGET" = demo ]; then
	exec bash /seed/demo.sh "$P"
fi
if [ "$TARGET" = webdav-e2ee ]; then
	j e2ee enable --password 'Test-Master-1'
fi
j import "/seed/Test Notebook" --format md
j use "Test Notebook"
# Attached here instead of linked in the Markdown: the Markdown import does not always resolve links.
j attach "With image" /seed/attachments/mountains.png
j attach "With image" /seed/attachments/notes.csv
j mktodo "Buy milk"
j set "Buy milk" todo_due 1893456000000
j mktodo "Done task"
j done "Done task"
j tag add important "Markdown basics"
j tag add travel "With image"
j mknote "To be trashed"
j rmnote -f "To be trashed"
j sync
j sync
echo "seeded $TARGET"
