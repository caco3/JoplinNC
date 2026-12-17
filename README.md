# JoplinNC

Read and edit your **Joplin** notes inside Nextcloud, from Joplin Server or a WebDAV / Nextcloud sync folder.

JoplinNC is a Nextcloud app that acts as a Joplin client *on the server*. Nextcloud syncs your notes from your Joplin sync target in the background and keeps them in its database. The browser only shows them. So the app opens instantly in any browser, including on public computers, and leaves no copy of your notes behind.

> **Status:** early development. Reading works. Editing works and has been tested against a live Joplin Server and a WebDAV folder shared with the Joplin CLI, but is new. Keep backups.

![Notebooks, note list and a note with an image and a checklist](docs/screenshots/overview.png)

<table>
<tr>
<td width="50%"><img src="docs/screenshots/editor.png" alt="Markdown editor with live preview"><br>Markdown editor with live preview</td>
<td width="50%"><img src="docs/screenshots/search.png" alt="Search across all notes with highlighted matches"><br>Search across all notes, matches highlighted</td>
</tr>
<tr>
<td><img src="docs/screenshots/todos.png" alt="To-dos with due dates, overdue in red"><br>To-dos with due dates</td>
<td><img src="docs/screenshots/history.png" alt="Note history with the changes to an older version"><br>Note history, shared with the Joplin apps</td>
</tr>
<tr>
<td><img src="docs/screenshots/unlock.png" alt="Master password prompt for end-to-end encrypted notes"><br>End-to-end encryption: master password once per session</td>
<td><img src="docs/screenshots/phone-list.png" width="45%" alt="Note list on a phone"> <img src="docs/screenshots/phone-note.png" width="45%" alt="A note on a phone"><br>On a phone</td>
</tr>
</table>

<sub>Screenshots taken in the integration test environment with invented demo notes (`tests/integration/screenshots.sh`).</sub>

## Features

- Syncs with **Joplin Server** or a **WebDAV / Nextcloud** sync folder (the same one your Joplin apps use)
- Notebook tree, note list and note side by side, like the Joplin desktop app (one pane on phones)
- Notes rendered with Joplin's own renderer: Markdown, tables, code highlighting, math (KaTeX), checklists, images and attachments
- Search across all notes, with matches highlighted in the note
- Sorting, to-dos with due dates, tags, Conflicts and Trash views
- Markdown editor (CodeMirror) with live preview; saves automatically
- Create notes, notebooks and to-dos; tick checklist items in the rendered note
- Add and remove tags; attach files and images (button, paste or drag and drop)
- draw.io diagrams: create them in the editor, click a diagram to change it. Compatible with the Joplin draw.io plugin, so the diagrams can also be edited in Joplin desktop
- Move notes to another notebook; move notes and whole notebooks to the trash and back; delete for good
- Note history: older versions saved by Joplin (and by JoplinNC before it changes a note) can be viewed and restored; the history is shared with the Joplin apps
- Links between notes: pick a note to link to while editing; each note lists the notes that link to it ("Linked from")
- End-to-end encrypted notes (Joplin E2EE): unlock with the master password once per session, then read, search and edit as usual; changes are encrypted before upload
- Links to notebooks and notes work with reload, bookmarks, the back button and new tabs

## How it compares

At the time of writing (December 2026), these are the ways to use Joplin notes in a browser.

✅ good · ⚠️ limited or watch out · ❌ poor or missing · ❔ not checked by us (corrections welcome)

(Joplin 3.x itself no longer uses sync locks, so their absence is not counted against any option.) Joplix was tested hands-on in a test Nextcloud with invented notes (December 2026); timings come from a small test server and will be lower on real hardware, but grow with the number of notes.

| | **JoplinNC** | **Joplin web app, hosted** (Joplin Cloud) | **Joplin web app, self-hosted** | **Joplix** 2026.11.65 (Nextcloud app) |
|---|---|---|---|---|
| **What runs where** | ✅ Joplin client on the Nextcloud server; the browser only shows the result | ⚠️ Full Joplin client (the mobile app) in the browser, with all notes | ⚠️ Same as the hosted web app | ⚠️ PHP on the Nextcloud server reads Joplin's sync files directly from a folder in your Nextcloud files; search runs in the browser |
| **What you need** | ✅ A Nextcloud, and Joplin Server or a WebDAV / Nextcloud sync folder (whatever your Joplin apps already sync to) | ⚠️ A paid Joplin Cloud plan; runs at app.joplincloud.com | ⚠️ Build the web app from the Joplin sources and host it yourself (HTTPS and cross-origin isolation headers; not officially documented). No subscription; syncs with your own Joplin Server | ⚠️ A Nextcloud, and all your Joplin apps must sync to that Nextcloud folder (WebDAV). No Joplin Server support. Not in the App Store; Nextcloud 35 needs `--force` |
| **First load on a new or public PC** | ✅ Instant: the server already has every note. About 220 KB of app code (compressed), plus about 500 KB when the first note is opened | ❌ Must first sync **all** notes into the browser before it can be used. Takes minutes for larger collections | ❌ Same as the hosted web app | ⚠️ Fast with few notes, but sends the full text of **all** notes to the browser on every load (3000 notes: 0.9 MB compressed, first note after 29 s on our small test server) |
| **Later loads** | ✅ Instant. The server syncs in the background (every 5 minutes by default), when the page opens and on demand (≈ 0.1 s when nothing changed) | ✅ Syncs the changes since the last visit, if the browser still has the data | ✅ Same as the hosted web app | ❌ The full text of all notes again on every load; the server re-reads every note on each request (3000 notes: about 11 s to open a note, 18 s to save one) |
| **Notes left on the computer** | ✅ None: notes are never stored in the browser, and responses are marked `no-store` | ❌ A full, unencrypted copy of all notes stays in the browser's storage until the site data is cleared | ❌ Same as the hosted web app | ❌ The full text of all notes and the last 30 opened notes stay in the browser's localStorage until you log out of Nextcloud |
| **Sync safety** | ✅ Re-reads each note before saving and makes conflict copies exactly like Joplin, so no change is silently lost | ✅ Same as all Joplin apps (it *is* a Joplin app) | ✅ Same as the hosted web app | ⚠️ No conflict copies: if a note changed elsewhere, saving is refused and you have to copy your text by hand. Keeps backup copies inside the Joplin sync folder that are never cleaned up |
| **End-to-end encryption** | ✅ Supported: the master password is asked once per session and kept only in it; notes stay encrypted in the Nextcloud database. While unlocked, the Nextcloud server decrypts the notes to show them | ✅ Supported (keys are entered in the browser) | ✅ Supported | ❌ Not supported |
| **Where your notes are readable** | ⚠️ Joplin Server **and** the Nextcloud server (database) | ⚠️ The sync target and every browser that was used | ⚠️ Your sync target and every browser that was used | ⚠️ The Nextcloud server: the sync folder, plus a full-text index and backup copies of edited notes in your files |
| **Login** | ✅ Nextcloud login (with Nextcloud's 2FA); the Joplin Server password stays on the server, encrypted, and never reaches the browser | ⚠️ Sync target login in the browser | ⚠️ Sync target login in the browser; can be put behind your own reverse proxy login | ✅ Nextcloud login (with Nextcloud's 2FA); no Joplin password needed, it reads your files directly |
| **Layout** | ✅ Desktop-like, three panes | ⚠️ Mobile app layout | ⚠️ Mobile app layout | ✅ Desktop-like, three columns (German only) |
| **Editing** | ✅ Markdown editor with live preview, rendered with Joplin's own renderer (tables, math, code highlighting); to-dos, tags, attachments, trash, draw.io diagrams, note links and backlinks, note history | ✅ Joplin's own editors | ✅ Joplin's own editors | ⚠️ Plain text field with a toolbar, no side-by-side preview. Own simple renderer (no tables, math or HTML); to-dos are shown as normal notes; no trash |

### Security notes

- **Trust:** JoplinNC is a good fit when you already trust your Nextcloud server with your files. Without end-to-end encryption, the Nextcloud server stores a readable copy of your notes, and its administrators could read them.
- **End-to-end encryption:** with Joplin's E2EE on, the Nextcloud database only holds encrypted notes. Notes that arrive while you are away are stored as Joplin encrypted them; once decrypted, their content is stored sealed with a key derived from your master key (AES-256-GCM). Titles, text, attachments and all other note properties stay encrypted; ids, the notebook structure, time stamps and to-do flags are stored readable for sorting (Joplin itself keeps ids and time stamps readable too). The master password is asked once per Nextcloud session and the unlocked key is kept only in that session (Nextcloud encrypts session data with a key held by your browser); log out or press *Lock* to forget it. While unlocked, the Nextcloud server decrypts notes to show them, so it must be trusted during use. Master keys from before 2020 (OCB2) are not supported: upgrade them in Joplin desktop.
- **Credentials:** the Joplin Server password is stored with Nextcloud's encryption (`ICrypto`) and is never sent to the browser.
- **Rendering:** note HTML is sanitised (DOMPurify) and shown in a sandboxed frame that cannot run scripts. Attachments are served with `nosniff`, and only images, PDF, audio and video are shown inline. Everything else is downloaded.
- **Disconnecting** (*Connection → Disconnect*) deletes everything JoplinNC stored in Nextcloud for you: notes, attachments, sync state, keys and the stored password. Nothing is changed on Joplin Server or in the WebDAV folder. Uninstalling the app does the same for all users.
- **Public computers:** close the tab and log out of Nextcloud when you are done. Only the app's program code ends up in the browser cache, never notes or attachments.

## Requirements

- Nextcloud 33–35, PHP 8.2+
- A Joplin sync target the Nextcloud server can reach (Joplin sync data version 3, i.e. Joplin 2.x and later):
  - **Joplin Server**: its URL, e-mail and password
  - **WebDAV / Nextcloud**: the WebDAV URL of the folder Joplin syncs to (for a Nextcloud: `https://cloud.example.com/remote.php/dav/files/<user>/<folder>`), user name and password (an app password if you use two-factor authentication). It can be this same Nextcloud
- With end-to-end encryption: all Joplin apps on version 3.1 or later (JoplinNC writes with Joplin's current encryption methods)
- If the sync target is on a local network address (e.g. `192.168.x.x`, or `localhost` for this same Nextcloud behind a local name), the Nextcloud admin must allow that: `occ config:system:set allow_local_remote_servers --value true --type boolean`. Nextcloud blocks such connections by default to protect against server-side request forgery.

### Admin settings

*Administration settings → Additional settings → JoplinNC*:

- **draw.io diagrams**: on or off, and the address of the draw.io editor. By default it is loaded from `https://embed.diagrams.net/`; the diagram itself is passed to the editor inside the browser and is not uploaded to diagrams.net. You can run your own copy, for example with the `jgraph/drawio` Docker image.
- **Background sync interval** (5–1440 minutes, default 5).

The same with occ: `occ config:app:set joplinnc drawio_url --value https://drawio.example.com/` (`''` turns diagrams off), `occ config:app:set joplinnc sync_interval --value 15 --type integer`.

## Roadmap

- [x] **End-to-end encryption**: read and write encrypted notes, master password per session (like KeePassNC)
- [ ] **Joplin sync folder in the same Nextcloud** read directly through Nextcloud's file API (works today over WebDAV; directly it would need no password and be faster)
- [x] Note history (Joplin revisions): view and restore older versions
- [x] Insert links to other notes; show backlinks
- [ ] Translations
- [ ] Release on the Nextcloud App Store (prepared, see [docs/APPSTORE.md](docs/APPSTORE.md))

## Not affiliated

JoplinNC is an independent project. It is not affiliated with or endorsed by the Joplin project or Nextcloud GmbH. "Joplin" and "Nextcloud" are used only to describe what the app works with.

## Development

This app is developed with AI assistance (Claude), reviewed and tested by a human.

```
npm ci && npm run build
npm test                                     # frontend unit tests (Vitest)
composer install && vendor/bin/phpunit       # PHP unit tests
tools/package.sh                             # build/joplinnc-<version>.tar.gz
tools/deploy.sh <ssh-host> [nextcloud-dir]   # build, rsync to a Nextcloud and enable the app
```

```
tests/integration/run.sh                     # integration tests: Nextcloud + Joplin Server + Joplin CLI in Docker
tests/integration/screenshots.sh             # retake the README screenshots (needs Chrome)
```

GitHub Actions runs the unit tests (PHP 8.2–8.4) and the integration tests on every push and attaches the app package to the run.
Pushing a tag `v<version>` that matches `appinfo/info.xml` publishes a release with the package (and, once set up, on the App Store: [docs/APPSTORE.md](docs/APPSTORE.md)).
All tests are listed in [tests/README.md](tests/README.md). Changes: [CHANGELOG.md](CHANGELOG.md).

## License

AGPL-3.0-or-later, see [LICENSE](LICENSE).
