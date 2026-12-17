#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Runs in the cli container, called by seed.sh demo: creates the invented notes for the README
# screenshots (Demo/), end-to-end encrypted. Built with single commands rather than the Markdown
# import, which places notebooks and links unreliably.
set -euo pipefail
P=$1
D=/seed/Demo
j() { joplin --profile "$P" "$@" 2>&1 | grep -v -E 'punycode|trace-deprecation' || true; }

j e2ee enable --password 'Demo-Master-1'
j e2ee status | grep -q 'Enabled' || { echo "E2EE not enabled"; exit 1; }

j mkbook Personal
j mkbook Recipes -p Personal
j mkbook Travel -p Personal
j mkbook "Reading list"
j mkbook Work
j mkbook Projects -p Work

# note <notebook> <file below Demo/>: title from the file name, body without the "# Title" line
note() {
	local title body
	title=$(basename "$2" .md)
	body=$(tail -n +3 "$D/$2")
	j use "$1"
	j mknote "$title"
	j set "$title" body "$body"
}
note Travel "Personal/Travel/Hiking weekend in the Alps.md"
j attach "Hiking weekend in the Alps" /seed/demo-attachments/mountains.png
j tag add travel "Hiking weekend in the Alps"
j tag add important "Hiking weekend in the Alps"
note Recipes "Personal/Recipes/Pizza dough.md"
note Recipes "Personal/Recipes/Lemon cake.md"
j tag add cooking "Pizza dough"
j tag add cooking "Lemon cake"
note "Reading list" "Reading list/Books for 2027.md"
note Work "Work/Team meeting.md"
j tag add work "Team meeting"
note Projects "Work/Projects/Website relaunch.md"
j tag add work "Website relaunch"

j use Personal
j mktodo "Renew passport"
j set "Renew passport" todo_due 1797000000000
j set "Renew passport" body "The old one expires in March. Bring a photo and the old passport to the town hall."
j tag add important "Renew passport"
j mktodo "Book the mountain hut"
j set "Book the mountain hut" todo_due 1893456000000
j mktodo "Pay the insurance bill"
j done "Pay the insurance bill"

j sync
j sync
echo "seeded demo"
