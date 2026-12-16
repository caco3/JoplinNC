# JoplinNC

Read and edit your **Joplin Server** notes inside Nextcloud.

JoplinNC is a Nextcloud app that acts as a Joplin client on the server: Nextcloud syncs your notes from Joplin Server in the background and keeps them in its database, so the app opens instantly in any browser, including public computers, without downloading all notes into the browser first.

> **Status:** early development (phase 0: connection test). Not ready for use.

## Planned features

- Notebook tree, note list and note side by side; one pane on phones
- Notes rendered like in the Joplin desktop app
- Fast search across all notes
- Editing with Joplin's sync locks and conflict notes, so nothing is lost
- Nothing stored in the browser (made for public computers)

## Requirements

- Nextcloud 33–35, PHP 8.2+
- A Joplin Server reachable from the Nextcloud server
- End-to-end encryption in Joplin must be **off** (support may come later)

## Not affiliated

JoplinNC is an independent project. It is not affiliated with or endorsed by the Joplin project or Nextcloud GmbH. "Joplin" and "Nextcloud" are used only to describe what the app works with.

## Development

This app is developed with AI assistance (Claude), reviewed and tested by a human.

```
tools/deploy.sh [ssh-host] [nextcloud-dir]   # rsync to a Nextcloud and enable the app
```

## License

AGPL-3.0-or-later, see [LICENSE](LICENSE).
