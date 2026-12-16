# JoplinNC

Read and edit your **Joplin Server** notes inside Nextcloud.

JoplinNC is a Nextcloud app that acts as a Joplin client *on the server*. Nextcloud syncs your notes from Joplin Server in the background and keeps them in its database. The browser only shows them. So the app opens instantly in any browser, including on public computers, and leaves no copy of your notes behind.

> **Status:** early development. Reading works. Editing works and has been tested against a live Joplin Server, but is new. Keep backups.

## Features

- Notebook tree, note list and note side by side, like the Joplin desktop app (one pane on phones)
- Notes rendered with Joplin's own renderer: Markdown, tables, code highlighting, math (KaTeX), checklists, images and attachments
- Search across all notes, with matches highlighted in the note
- Sorting, to-dos with due dates, tags, Conflicts and Trash views
- Markdown editor (CodeMirror) with live preview; saves automatically
- Create notes, notebooks and to-dos; tick checklist items in the rendered note; move to another notebook, to the trash and back
- Links to notebooks and notes work with reload, bookmarks, the back button and new tabs

## How it compares

At the time of writing (December 2026), these are the ways to use Joplin notes in a browser. "Not checked" means we have not verified it; corrections are welcome.

| | **JoplinNC** | **Official Joplin web app** | **Joplix** (Nextcloud app) | **Joplin desktop app streamed to the browser** (e.g. in a remote-desktop container) |
|---|---|---|---|---|
| What runs where | Joplin client runs on the Nextcloud server; browser shows the result | Full Joplin client runs in the browser | Nextcloud app (not checked in detail) | Desktop app runs on a server; browser shows a remote screen |
| **First load on a new or public PC** | Instant: the server already has every note. Downloads about 220 KB of app code (compressed), plus about 500 KB when the first note is opened | Must first sync **all** notes into the browser before it is usable. Minutes for larger collections | Not checked | Instant once the remote session runs; needs a running desktop per user |
| **Later loads** | Instant; the server syncs every 5 minutes, on page open and on demand (≈ 0.1 s when nothing changed) | Syncs changes since the last visit (if the browser still has the data) | Not checked | Instant |
| **Notes left on the computer** | None: notes are never stored in the browser and responses are marked `no-store` | Full copy of all notes in the browser's storage until it is cleared | Not checked | None |
| **Sync safety** | Uses Joplin's sync lock and makes conflict copies exactly like Joplin does, so no change is silently lost | Same as all Joplin apps (it *is* a Joplin app) | Ignores Joplin's sync locks (checked in version 2026.11.65) | Same as all Joplin apps |
| **End-to-end encryption** | Not supported: E2EE must be off; writing is refused when E2EE is on | Supported (keys are entered in the browser) | Not supported | Supported |
| **Where your notes are readable** | Joplin Server and the Nextcloud server (database) | Joplin Server and the browser | Joplin Server and the Nextcloud server (presumably) | Joplin Server and the streaming server |
| **Login** | Nextcloud login (with Nextcloud's 2FA); the Joplin password stays on the server, encrypted | Joplin Server login in the browser | Nextcloud login | Login to the streaming service |
| Layout | Desktop-like, three panes | Mobile app layout | Not checked | Exactly the desktop app |

### Security notes

- **Trust:** JoplinNC is a good fit when you already trust your Nextcloud server with your files. The Nextcloud server stores a readable copy of your notes, and its administrators could read them. If that is not acceptable, use Joplin's end-to-end encryption with a Joplin client instead.
- **Credentials:** the Joplin Server password is stored with Nextcloud's encryption (`ICrypto`) and is never sent to the browser.
- **Rendering:** note HTML is sanitised (DOMPurify) and shown in a sandboxed frame that cannot run scripts. Attachments are served with `nosniff`, and only images, PDF, audio and video are shown inline. Everything else is downloaded.
- **Public computers:** close the tab and log out of Nextcloud when you are done. Only the app's program code ends up in the browser cache, never notes or attachments.

## Requirements

- Nextcloud 33–35, PHP 8.2+
- A Joplin Server that the Nextcloud server can reach (Joplin sync data version 3, i.e. Joplin 2.x and later)
- End-to-end encryption in Joplin must be **off**

Planned: WebDAV sync targets (for people without a Joplin Server), and Joplin sync folders stored in the same Nextcloud.

## Not affiliated

JoplinNC is an independent project. It is not affiliated with or endorsed by the Joplin project or Nextcloud GmbH. "Joplin" and "Nextcloud" are used only to describe what the app works with.

## Development

This app is developed with AI assistance (Claude), reviewed and tested by a human.

```
npm ci && npm run build
tools/deploy.sh [ssh-host] [nextcloud-dir]   # build, rsync to a Nextcloud and enable the app
```

## License

AGPL-3.0-or-later, see [LICENSE](LICENSE).
