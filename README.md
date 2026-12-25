# JoplinNC

Read and edit your **Joplin** notes inside Nextcloud, from Joplin Server, a WebDAV sync folder or the Joplin sync folder in your own Nextcloud files.

**[Get it from the Nextcloud App Store](https://apps.nextcloud.com/apps/joplinnc)** · [Install and update](#install-and-update)

JoplinNC is a Nextcloud app that acts as a Joplin client *on the server*. Nextcloud syncs your notes from your Joplin sync target in the background and keeps them in its database. The browser only shows them. So the app opens instantly in any browser, including on public computers, and leaves no copy of your notes behind.

**Why JoplinNC**

- **Direct line to your Joplin Server:** JoplinNC talks to Joplin Server through its API, just like the Joplin apps do. Your notes stay where they are and your Joplin apps keep their sync target; there is no need to move everything into a Nextcloud folder. (A WebDAV / Nextcloud sync folder works too.)
- **Fast:** the Nextcloud server keeps your notes in sync in the background and fetches only what changed (Joplin Server's delta API; about 0.1 s when nothing changed). The app opens at once, on any computer, also with thousands of notes, because nothing has to be downloaded into the browser first.
- **Easy setup:** enable the app, enter the Joplin Server address, your e-mail and password. No second domain, no build, nothing to install in the browser.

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
<td><img src="docs/screenshots/settings.png" alt="Settings dialog with the sync target and the connection"><br>Settings: sync target (Joplin Server, WebDAV or a folder in your files) and connection</td>
<td><img src="docs/screenshots/unlock.png" alt="Master password prompt for end-to-end encrypted notes"><br>End-to-end encryption: master password once per session</td>
</tr>
<tr>
<td colspan="2"><img src="docs/screenshots/phone-list.png" width="22%" alt="Note list on a phone"> <img src="docs/screenshots/phone-note.png" width="22%" alt="A note on a phone"><br>On a phone</td>
</tr>
</table>

<sub>Screenshots taken in the integration test environment with invented demo notes (`tests/integration/screenshots.sh`).</sub>

## Features

- Syncs with **Joplin Server**, a **WebDAV / Nextcloud** sync folder, or reads the Joplin sync folder **directly from your Nextcloud files** (the same one your Joplin apps use)
- English and German (informal and formal)
- Notebook tree, note list and note side by side, like the Joplin desktop app (one pane on phones)
- Notes rendered with Joplin's own renderer: Markdown, tables, code highlighting, math (KaTeX), checklists, images and attachments
- Search across all notes, with matches highlighted in the note, the search filters of the Joplin apps (see [Searching](#searching)), and the text Joplin recognised in images and PDFs
- Sorting, to-dos with due dates, tags, Conflicts and Trash views
- Markdown editor (CodeMirror) with a formatting toolbar, find and replace, and live preview; saves automatically, and merges what you change in another Joplin app meanwhile
- Create notes, to-dos, notebooks and sub-notebooks; rename notebooks and move them into others; tick checklist items in the rendered note
- Add, remove, rename and delete tags; attach files and images (button, paste or drag and drop)
- draw.io diagrams: create them in the editor, click a diagram to change it. Compatible with the Joplin draw.io plugin, so the diagrams can also be edited in Joplin desktop
- Templates: notes with the tag `template` (see [Templates](#templates)); duplicate notes
- Print a note or save it as PDF
- Import and export as JEX file of the Joplin apps or as Markdown files (see [Import and export](#import-and-export))
- Move notes to another notebook; move notes and whole notebooks to the trash and back; delete for good, or empty the trash
- Select several notes to move, tag, complete, trash, restore or delete them at once
- Note history: older versions saved by Joplin (and by JoplinNC before it changes a note) can be viewed and restored; the history is shared with the Joplin apps
- Links between notes: pick a note to link to while editing; each note lists the notes that link to it ("Linked from")
- End-to-end encrypted notes (Joplin E2EE): unlock with the master password once per session, then read, search and edit as usual; changes are encrypted before upload
- Links to notebooks and notes work with reload, bookmarks, the back button and new tabs

## How it compares

At the time of writing (December 2026), these are the ways to use Joplin notes in a browser on your own server. JoplinNC is the only one that is a Nextcloud app **and** syncs directly with a Joplin Server; with a WebDAV folder it works too.

✅ yes / good · ⚠️ limited or watch out · ❌ no / poor · ❔ not checked by us (corrections welcome) · – does not apply  
Speed: 🚀 fast · 🐌 slow · 🚀🐌 fast with few notes, slow with many

The numbers in the first column point to the [notes below the table](#notes-on-the-comparison).

| | **JoplinNC** | **Joplin web app** (self-hosted) | **Joplix** 2026.11.65 (Nextcloud app) | **Joplin for Nextcloud** 1.5 (`joplin_nc_app`) <sup>[8](#n8)</sup> | **Note4ALL** 0.1 (Nextcloud app) <sup>[9](#n9)</sup> |
|---|:-:|:-:|:-:|:-:|:-:|
| ***Setup*** | | | | | |
| Works with Joplin Server <sup>[1](#n1)</sup> | ✅ | ✅ | ❌ | ❌ | ❌ |
| Works with a WebDAV / Nextcloud sync folder | ✅ | ❔ | ✅ | ✅ | ✅ |
| Your Joplin apps keep their current sync target <sup>[1](#n1)</sup> | ✅ | ✅ | ⚠️ | ⚠️ | ⚠️ |
| Works without a Nextcloud | ❌ | ✅ | ❌ | ❌ | ❌ |
| Easy to install <sup>[2](#n2)</sup> | ✅ | ❌ | ⚠️ | ✅ | ⚠️ |
| In the Nextcloud App Store | ✅ | – | ❌ | ✅ | ✅ |
| Made by the Joplin project | ❌ | ✅ | ❌ | ❌ | ⚠️ |
| ***Speed*** <sup>[3](#n3)</sup> | | | | | |
| First load on a new or public PC | 🚀 | 🐌 | 🚀🐌 | ❔ | 🐌 |
| Later loads | 🚀 | 🚀 | 🐌 | ❔ | 🚀 |
| Opening and saving notes in a large collection | 🚀 | 🚀 | 🐌 | ❔ | 🚀 |
| ***Privacy and security*** | | | | | |
| No notes left on the computer <sup>[4](#n4)</sup> | ✅ | ❌ | ❌ | ❔ | ❌ |
| Notes readable only on the sync target <sup>[5](#n5)</sup> | ❌ | ❌ | ❌ | ❌ | ❌ |
| End-to-end encryption <sup>[6](#n6)</sup> | ✅ | ✅ | ❌ | ❌ | ✅ |
| Log in with the Nextcloud account (and its 2FA) | ✅ | ❌ | ✅ | ✅ | ✅ |
| Sync password never reaches the browser | ✅ | ❌ | ✅ | ✅ | ✅ |
| ***Sync safety*** | | | | | |
| Re-reads a note before saving it | ✅ | ✅ | ✅ | ❔ | ✅ |
| Conflict copies like the Joplin apps <sup>[7](#n7)</sup> | ✅ | ✅ | ❌ | ❌ | ✅ |
| Leaves no extra files in the sync folder | ✅ | ✅ | ❌ | ❌ | ✅ |
| ***Interface*** | | | | | |
| Desktop-like layout (notebooks, list, note side by side) | ✅ | ❌ | ✅ | ✅ | ❌ |
| Usable on a phone | ✅ | ✅ | ❔ | ❔ | ✅ |
| Translated into other languages | ❌ | ✅ | ❌ | ❌ | ✅ |
| ***Notes*** | | | | | |
| Markdown editor with live preview side by side | ✅ | ❔ | ❌ | ❔ | ❔ |
| Joplin's renderer (tables, math, code highlighting, HTML) | ✅ | ✅ | ❌ | ❌ | ✅ |
| To-dos with due dates | ✅ | ✅ | ❌ | ❌ | ✅ |
| Tags | ✅ | ✅ | ❔ | ❌ | ✅ |
| Attachments and images | ✅ | ✅ | ❔ | ❌ | ✅ |
| Trash | ✅ | ✅ | ❌ | ⚠️ | ✅ |
| draw.io diagrams (Joplin draw.io plugin format) | ✅ | ❔ | ❔ | ❌ | ❔ |
| Links between notes | ✅ | ✅ | ❔ | ❔ | ✅ |
| Backlinks ("Linked from") | ✅ | ❔ | ❔ | ❔ | ❔ |
| Note history | ✅ | ❔ | ❔ | ❔ | ❔ |

#### Notes on the comparison

(Joplin 3.x itself no longer uses sync locks, so their absence is not counted against any option.) Joplix was tested hands-on in a test Nextcloud with invented notes (December 2026); timings come from a small test server and will be lower on real hardware, but grow with the number of notes.

**What runs where:** JoplinNC is a Joplin client on the Nextcloud server; the browser only shows the result. The Joplin web app is the full Joplin client (the mobile app) running in the browser, with all notes. Joplix is PHP on the Nextcloud server that reads Joplin's sync files directly from a folder in your Nextcloud files; its search runs in the browser.

1. <a id="n1"></a>The Joplin web app syncs with your own Joplin Server. Joplix only reads a Nextcloud folder, so all your Joplin apps must sync to that folder (WebDAV).
2. <a id="n2"></a>The Joplin web app has to be built from the Joplin sources and hosted with HTTPS and cross-origin isolation headers; this is not officially documented. Joplix is not in the App Store, and Nextcloud 35 needs `--force` to enable it. JoplinNC is in the [App Store](https://apps.nextcloud.com/apps/joplinnc).
3. <a id="n3"></a>JoplinNC: the server already has every note, so the app opens at once: about 220 KB of app code (compressed), plus about 500 KB when the first note is opened. It syncs in the background (every 5 minutes by default), when the page opens and on demand (≈ 0.1 s when nothing changed). The Joplin web app must first sync **all** notes into the browser, which takes minutes for larger collections; later visits only sync the changes, if the browser still has the data. Joplix sends the full text of **all** notes to the browser on every load and re-reads every note on each request (3000 notes: 0.9 MB compressed, first note after 29 s, about 11 s to open a note and 18 s to save one).
4. <a id="n4"></a>JoplinNC never stores notes in the browser and marks its responses `no-store`. The Joplin web app keeps a full, unencrypted copy of all notes in the browser's storage until the site data is cleared. Joplix keeps the full text of all notes and the last 30 opened notes in the browser's localStorage until you log out of Nextcloud.
5. <a id="n5"></a>JoplinNC: Joplin Server or the sync folder **and** the Nextcloud database. Joplin web app: the sync target and every browser that was used. Joplix: the Nextcloud server (the sync folder, plus a full-text index and backup copies of edited notes in your files). With end-to-end encryption, JoplinNC's database holds the notes only encrypted (see the [security notes](#security-notes)).
6. <a id="n6"></a>JoplinNC asks for the master password once per session and keeps it only in that session; the notes stay encrypted in the Nextcloud database, and while unlocked the Nextcloud server decrypts them to show them. The Joplin web app takes the keys in the browser.
7. <a id="n7"></a>If a note changed elsewhere, JoplinNC saves your version as a conflict copy exactly like the Joplin apps, so no change is silently lost. Joplix refuses to save and you have to copy your text by hand; it also keeps backup copies inside the Joplin sync folder that are never cleaned up.

8. <a id="n8"></a>**Joplin for Nextcloud** ([reidellawfirm/joplin-nc-app](https://github.com/reidellawfirm/joplin-nc-app), GPL-3.0, Nextcloud 34–35): read from its README and source code, not tested hands-on. The admin selects the Nextcloud folder the Joplin apps sync to; the app reads the sync files from there and renders Markdown with its own renderer (marked), so to-dos, tags, attachments and encrypted notes are not handled. Despite "strictly read-only" in its README, version 1.5 can create, edit and delete notes and notebooks; deleted items are moved to a folder `.joplin_nc_app-trash` inside the sync folder, and there is no conflict handling.
9. <a id="n9"></a>**Note4ALL** ([notDIRK/note4all](https://github.com/notDIRK/note4all)): read from its README, not tested hands-on. It ships the official Joplin web app (so it behaves like the "Joplin web app" column) inside Nextcloud, pre-configured to sync with the folder `Joplin/` in your Nextcloud files; Joplin Server is not supported. For isolation it needs a second host name for your Nextcloud (DNS, certificate, `trusted_domains`, web server rule), or a weaker opt-in to run on the Nextcloud address. Like the web app, it keeps all notes in the browser.

The Joplin web app can be put behind your own reverse proxy login. Joplix needs no Joplin password: it reads your files directly. Its interface is in German only.

### Security notes

- **Trust:** JoplinNC is a good fit when you already trust your Nextcloud server with your files. Without end-to-end encryption, the Nextcloud server stores a readable copy of your notes, and its administrators could read them.
- **End-to-end encryption:** with Joplin's E2EE on, the Nextcloud database only holds encrypted notes. Notes that arrive while you are away are stored as Joplin encrypted them; once decrypted, their content is stored sealed with a key derived from your master key (AES-256-GCM). Titles, text, attachments and all other note properties stay encrypted; ids, the notebook structure, time stamps and to-do flags are stored readable for sorting (Joplin itself keeps ids and time stamps readable too). The master password is asked once per Nextcloud session and the unlocked key is kept only in that session (Nextcloud encrypts session data with a key held by your browser); log out or press *Lock* to forget it. While unlocked, the Nextcloud server decrypts notes to show them, so it must be trusted during use. Master keys from before 2020 (OCB2) are not supported: upgrade them in Joplin desktop.
- **Credentials:** the Joplin Server password is stored with Nextcloud's encryption (`ICrypto`) and is never sent to the browser.
- **Rendering:** note HTML is sanitised (DOMPurify) and shown in a sandboxed frame that cannot run scripts. Attachments are served with `nosniff`, and only images, PDF, audio and video are shown inline. Everything else is downloaded.
- **Disconnecting** (*Settings → Connection → Disconnect*) clears JoplinNC's cache of your notes and attachments in Nextcloud and forgets the sync state, keys and the stored password. Nothing is changed on Joplin Server or in the WebDAV folder. Uninstalling the app does the same for all users.
- **Public computers:** close the tab and log out of Nextcloud when you are done. Only the app's program code ends up in the browser cache, never notes or attachments.

## Install and update

Nextcloud 33–35.

**From the App Store** (recommended): open *Apps* as an administrator, search for *JoplinNC* (category *Organization*) and click *Download and enable*, or run `php occ app:install joplinnc`. Nextcloud then shows updates in *Apps* like for any other app.

**By hand:** download `joplinnc-<version>.tar.gz` from the [releases](https://github.com/caco3/JoplinNC/releases), unpack it into `apps/` (or `custom_apps/`) and enable *JoplinNC* under *Apps*, or `php occ app:enable joplinnc`.

### Updating

Installed from the App Store, the app is updated like any other (*Apps → Updates*, or `php occ app:update joplinnc`). Installed by hand, replace the app's folder with the new version, then run the upgrade on the command line:

```sh
php occ upgrade        # in a container: ./occ upgrade, from the Nextcloud folder
```

Until then Nextcloud shows "Update required" and blocks the web interface. This is normal after any app update, since the
version in `appinfo/info.xml` differs from the installed one. If the browser upgrade is turned off in `config.php`
(message "Please use the command line updater"), `occ upgrade` is the only way. If it stays in maintenance mode afterwards:
`php occ maintenance:mode --off`.

## Requirements

- Nextcloud 33–35, PHP 8.2+
- A Joplin sync target the Nextcloud server can reach (Joplin sync data version 3, i.e. Joplin 2.x and later):
  - **Joplin Server**: its URL, e-mail and password
  - **WebDAV / Nextcloud**: the WebDAV URL of the folder Joplin syncs to (for a Nextcloud: `https://cloud.example.com/remote.php/dav/files/<user>/<folder>`), user name and password (an app password if you use two-factor authentication). It can be this same Nextcloud, but then *Folder in my files* is simpler and faster
  - **Folder in my files**: if your Joplin apps sync to this same Nextcloud, just the folder in your files (e.g. `/Joplin`). JoplinNC reads it through Nextcloud's file API: no password, no HTTP requests, faster than WebDAV
- With end-to-end encryption: all Joplin apps on version 3.1 or later (JoplinNC writes with Joplin's current encryption methods)
- If the sync target is on a local network address (e.g. `192.168.x.x`, or `localhost` for this same Nextcloud behind a local name), the Nextcloud admin must allow that: `occ config:system:set allow_local_remote_servers --value true --type boolean`. Nextcloud blocks such connections by default to protect against server-side request forgery.

### Connecting

Open JoplinNC and click *Settings* at the bottom of the navigation. Pick the sync target, enter its details and click *Connect*: the connection is tested first and stored only if it works. After the first sync only the password can be changed (for example after a password reset); another kind of sync target, address or account needs a disconnect first, so the notes of two sources are never mixed.

### Searching

Every word has to be in the title or the text of a note, or in the text the Joplin desktop app recognised in its attachments; also inside other words. The [filters of the Joplin apps](https://joplinapp.org/help/apps/search/) work too:

| Filter | Finds |
| --- | --- |
| `"exact phrase"`, `-word` | the words in this order; notes without the word |
| `title:word`, `body:word` | only in the title or the text |
| `tag:work`, `tag:proj*`, `-tag:*` | notes with the tag, with a tag that begins with it, without any tag |
| `notebook:Trips` | in this notebook and its sub-notebooks; several notebooks: in one of them |
| `type:todo`, `type:note`, `iscompleted:0`, `iscompleted:1` | to-dos or other notes; open or completed to-dos |
| `created:20261224`, `updated:202612`, `due:2027` | since that day, month or year; with `-` before it |
| `created:day-1`, `updated:week-0`, `due:month+1` | since the start of yesterday, this week, next month |
| `resource:image/*`, `resource:application/pdf` | notes with such an attachment |
| `sourceurl:https://example.com/*`, `id:…`, `latitude:46`, `longitude:7`, `altitude:1000` | the properties of a note (coordinates: this value or higher) |
| `any:1` | one of the words and filters is enough (the notebooks stay required) |

A filter with an invalid value is searched as text.

### Templates

Notes with the tag `template` are listed in the *New* menu of the note list. A new note gets the title and text of the template, with these variables filled in, as in the Joplin plugin [Note Templates](https://github.com/joplin/plugin-templates): `{{date}}`, `{{time}}`, `{{datetime}}`, `{{bowm}}` and `{{bows}}` (first day of the week, Monday or Sunday), and `{{#custom_datetime}}YYYY-MM-DD{{/custom_datetime}}` for a format of your own. The title and tags of the new note can be set at the beginning of the template; variables the plugin would ask for stay as they are:

```
---
template_title: Meeting {{date}}
template_tags: work, meeting
---
```

### Reminders

Turn on *Settings → Reminders* to get a Nextcloud notification when a to-do is due: in the browser, and in the Nextcloud apps on your phone and computer. It comes with the next run of Nextcloud's background jobs, so within about 5 minutes with the recommended cron setup. A to-do that reaches Nextcloud only after its due time is not reported. With end-to-end encryption, JoplinNC knows the due time of a to-do that is new or was changed in another Joplin app only after you unlocked your notes once, and the notification has no title while your notes are locked.

### Import and export

*Settings → Import and export* exports everything; the menus of a notebook and a note, and the selection of several notes, export only these. There are two formats:

- **Joplin (JEX)**: the archive format of the Joplin apps, with notebooks, notes with all their properties, tags and attachments.
- **Markdown (ZIP)**: a folder for each notebook and a Markdown file for each note, with its properties at the beginning (front matter, as in Joplin's *MD - Markdown + Front Matter*), and the attachments in `_resources`. Links between the notes and to attachments work in other programs, too.

The trash, conflict copies and the note history are not exported. The file is **not encrypted**, also when your notes are end-to-end encrypted (they have to be unlocked for it). If something could not be read, an attachment missing on the sync target for example, the file contains the rest and a list `not-exported.txt`, and JoplinNC tells you. There is no export before the first sync has finished.

Import reads JEX files, single Markdown, text and HTML files, and ZIP archives with Markdown files, folders and attachments, for example from Joplin or Obsidian. The browser reads the file and sends its notes in portions to your Nextcloud, so also large files work. Everything is created anew: notes that you have are never changed, and a file imported twice makes copies. If the import ends early, it says how many notes were created.

- **Links:** paths between the files become links between the notes, also links by name as in Obsidian (`[[Note#Heading|text]]`, `![[picture.png|300]]`). An embedded note becomes a link to it. What has no matching file stays as it is.
- **Properties** at the beginning of a Markdown file (title, dates, tags, author, source, to-do, position) become those of the note. If one of them has no place in Joplin, the whole header stays in the text, too.
- **Text files** may be UTF-8, UTF-16 or in the encoding of old Windows programs (Windows-1252).
- **Not imported**, and listed in the dialog: files that cannot be read, locked or encrypted notes, and files that no note links to. The trash and conflict copies in a JEX file and the settings folders of programs (`.obsidian` for example) are left out silently. A ZIP archive must not have a password.

### Admin settings

*Administration settings → Additional settings → JoplinNC*:

- **draw.io diagrams**: on or off, and the address of the draw.io editor. By default it is loaded from `https://embed.diagrams.net/`; the diagram itself is passed to the editor inside the browser and is not uploaded to diagrams.net. You can run your own copy, for example with the `jgraph/drawio` Docker image.
- **Background sync interval** (5–1440 minutes, default 5).

The same with occ: `occ config:app:set joplinnc drawio_url --value https://drawio.example.com/` (`''` turns diagrams off), `occ config:app:set joplinnc sync_interval --value 15 --type integer`.

## Roadmap

- [x] **End-to-end encryption**: read and write encrypted notes, master password per session (like KeePassNC)
- [x] **Joplin sync folder in the same Nextcloud** read directly through Nextcloud's file API (no password, faster than WebDAV)
- [x] Note history (Joplin revisions): view and restore older versions
- [x] Insert links to other notes; show backlinks
- [x] Translations: German (`de` informal, `de_DE` formal); more languages welcome, see [l10n/README.md](l10n/README.md)
- [x] Release on the [Nextcloud App Store](https://apps.nextcloud.com/apps/joplinnc) (since 0.22.0; how a release is made: [docs/APPSTORE.md](docs/APPSTORE.md))

### Open todos

From the code review and security audit of December 2026; the other findings are fixed (see [CHANGELOG.md](CHANGELOG.md)).

**Sync**
- [x] After a full re-read of the sync target (`SCAN_VERSION`, `resyncRequired`), remove local items that no longer exist there (mark and sweep); today only deletions reported by the delta or the WebDAV listing are applied.
- [x] Bind each sealed database value to its row (user, item id, column) as associated data, so sealed values cannot be swapped between rows by someone with database access.
- [x] Warn when a sync target is set up with `http://` instead of `https://` (the Joplin password or session id travels in clear).

**Tests**
- [x] Integration checks for: turning on end-to-end encryption in a Joplin app (plain copies are removed), the sync lock renewal while trashing a large notebook, a sync that sees an older version of a note just saved in JoplinNC.
- [x] Browser tests for: saving a diagram from the note view (and its error), the "only the first 1000 notes" hint, links and scroll position in the editor preview, the error shown when the first load fails.
- [x] Unit test coverage: ≈ 29 % of PHP lines at 0.11 (was 15 %); since then all controllers, `ItemRepository` (on an in-memory SQLite), the background job and `ClientFactory` got unit tests (350 PHP tests), and all Vue components got component tests (288 frontend tests in total). The percentage has not been measured again. Only the migrations have no unit tests; the integration tests run them (on SQLite), and the browser checks of the integration tests, which reach ≈ 73 % of the PHP lines together with the unit tests, cover the rest.
- [x] Set up ESLint (`eslint.config.mjs`, Nextcloud's rules; `npm run lint`, in CI).

**Frontend**
- [x] Debounce the search highlighting in the note view while typing a search.
- [x] The renderer chunk is ≈ 500 KB compressed (mostly Joplin's renderer, KaTeX and highlight.js); load rarely used parts only when a note needs them (0.11: highlight.js and KaTeX load on demand; the chunk is now ≈ 242 KB).

**Maintenance**
- [x] Look at the open Dependabot alerts on GitHub and update the affected npm packages (0.10.1: patched renderer packages via npm `overrides`; the one left, `elliptic`, has no fixed release and is only used by the build).
- [ ] Drop the `overrides` in `package.json` once `@joplin/renderer` ships patched markdown-it, glob and moment versions itself (checked December 2026: even 3.8.2 still pins markdown-it 13.0.2, glob 11.1.0 and moment 2.30.1; only its KaTeX 0.18.7 is new enough).

## Not affiliated

JoplinNC is an independent project. It is not affiliated with or endorsed by the Joplin project or Nextcloud GmbH. "Joplin" and "Nextcloud" are used only to describe what the app works with.

## Development

This app is developed with AI assistance (Claude), reviewed and tested by the author.

```
npm ci && npm run build
npm test                                     # frontend unit tests (Vitest)
composer install && vendor/bin/phpunit       # PHP unit tests
tools/version.sh                             # version from git: 0.11.1 on the tag v0.11.1, 0.11.1-3 three commits later
tools/package.sh                             # build/joplinnc-0.11.1+3-5ff66621.tar.gz (version written into its info.xml)
tools/deploy.sh <ssh-host> [nextcloud-dir]   # package, rsync to a Nextcloud and enable the app (committed changes only)
```

```
tests/integration/run.sh                     # integration tests: Nextcloud + Joplin Server + Joplin CLI in Docker
tests/integration/screenshots.sh             # retake the README screenshots (needs Chrome)
```

GitHub Actions runs the unit tests (PHP 8.2–8.4) and the integration tests on every push and attaches the app package to the run.
The version is never set by hand: it comes from the last tag `v<x.y.z>` and the commits since (`appinfo/info.xml` in the repository says 0.0.0).
Pushing a tag `v<version>` publishes a GitHub release with the package; publishing on the App Store is started by hand ([docs/APPSTORE.md](docs/APPSTORE.md)).
All tests are listed in [tests/README.md](tests/README.md). Changes: [CHANGELOG.md](CHANGELOG.md).

## License

AGPL-3.0-or-later, see [LICENSE](LICENSE).
