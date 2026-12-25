# Changelog

All notable changes to JoplinNC. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), versions follow [Semantic Versioning](https://semver.org/).

## [Unreleased]

### Added
- Notebooks: create sub-notebooks and move notebooks into others or to the top level (menu of a notebook)
- Tags: rename and delete them (menu of a tag)
- Trash: empty it, or delete a single notebook in it for good
- Select several notes (list options → Select notes, with Shift for a range) to move, tag, complete, trash, restore or delete them at once
- A conflict copy that is moved to a notebook becomes a normal note, like in the Joplin apps
- Search with the filters of the Joplin apps: `title:`, `body:`, `tag:`, `notebook:`, `type:`, `iscompleted:`, `created:`, `updated:`, `due:`, `resource:`, `sourceurl:`, `id:`, `latitude:` and so on, `-` to exclude, `any:1`, `"exact phrases"` and `*`
- The search also finds notes by the text that the Joplin desktop app recognised in their images and PDFs (OCR)
- Lists of more than 1000 notes: *Show more* loads the next ones
- A note changed here and in another Joplin app at the same time: changes in different lines are merged, like in the Joplin apps; a conflict copy is only made when both changed the same lines
- Editor: a toolbar for bold, italic, headings, lists, checklists, quotes, links, code, tables and lines, with the shortcuts of Joplin (Ctrl+B, Ctrl+I, Ctrl+K, Ctrl+`)
- Editor: find and replace in the note (Ctrl+F)
- Templates, compatible with the Joplin plugin: notes with the tag `template` are offered under *New*, with variables such as `{{date}}` and the settings `template_title` and `template_tags`
- Print a note or save it as PDF (note menu)
- Duplicate a note with its tags (note menu)
- **Reminders:** a Nextcloud notification when a to-do is due, in the browser and in the Nextcloud apps (off by default, see Settings → Reminders). Titles of end-to-end encrypted notes are not part of it while they are locked.
- **Import and export:** all notes, a notebook or single notes as JEX file of the Joplin apps or as Markdown files in a ZIP archive; import of both, also of Markdown files from other programs (Settings → Import and export, and the menus of notebooks and notes)

### Fixed
- Text that could not be saved yet is no longer lost when you go back in the browser, open the same note again, create another note, enter a new password in the settings, a refresh fails, or the notes are locked meanwhile (session expired): the editor stays open, and after unlocking the text is saved.
- A note deleted for good in another Joplin app while you edit it: your text is saved as a conflict copy, also when a sync removed the note here already.
- *Delete permanently* checks the sync target first: a note restored in another Joplin app since the last sync is no longer deleted.
- A note moved to the trash in another Joplin app while you edit it: the conflict copy with your text is listed under *Conflicts*. Before, it was in the trash too, and nowhere to be found.
- A note locked in Joplin (note lock) shows that it is locked instead of its cipher text, and its text cannot be overwritten here.
- Nothing is written to sync data that needs a newer Joplin version (`appMinVersion` in `info.json`), like in the Joplin apps.
- One item that the Nextcloud database refuses no longer stops the sync for good: the other notes arrive, the error is shown, and the item is tried again with every sync.
- Timers of the page are stopped when it is closed (made a test fail now and then).
- Dates before 1970 (imported notes, for example) are read and written back exactly; with a fraction of a second they were damaged when the note was saved here.
- Moving notes and notebooks, also to the trash and back, no longer changes the modification date you see, like in the Joplin apps.
- End-to-end encryption with a Joplin Server: a note in an encrypted shared notebook is saved with the key of the share, so the others can still read it. Published notes, and notes in notebooks shared without encryption, are shown but not changed, and a notebook with such notes cannot be moved to the trash here: saving them here encrypted them with your own key and broke them for everyone else.

### Changed
- The Integration workflow cancels the run of an older commit when a newer one is pushed to the same branch, and does not run for commits that only change Markdown files or `docs/`.

## 0.23.0 – 2026-12-22

### Changed
- Tests: unit tests for all controllers, for `ItemRepository` (on an in-memory SQLite), for the background job and for `ClientFactory`: 350 tests. Component tests (Vitest with `@vue/test-utils`) for all Vue components.
- `tools/preview-appinfo.py` shows the texts of `info.xml` as a page.
- README: JoplinNC is in the Nextcloud App Store: link at the top, install and update instructions, comparison table.

## 0.22.0 – 2026-12-22

### Changed
- App Store listing: the screenshot of the settings dialog is added. The README screenshots are retaken (new app name and Settings button) and the README explains how to connect.
- Integration tests: no rate limit in the test Nextcloud, and the Joplin terminal app is synced again until encryption shows up (a flaky check).

## 0.21.0 – 2026-12-20

### Changed
- The apps menu shows the full name JoplinNC instead of "Joplin".
- The connection dialog is now Nextcloud's settings dialog (*Settings* at the bottom of the navigation) with a sidebar: *Sync target* and *Connection*; it shows the JoplinNC version.
- Sync target: the three kinds are listed one below the other, each with a short explanation of what it is and what it needs. Once notes were synced, the kind can only be changed after disconnecting; the server refuses it too.
- Texts about disconnecting say what happens: JoplinNC clears its cache of your notes and attachments; the notes on the sync target are not touched.
- No sync error is shown after disconnecting; the error card says "Sync failed" for every kind of sync target.
- The "Joplin syncs to this Nextcloud" helper in the WebDAV settings looks like a button; the WebDAV explanation says that it also works with this Nextcloud, where "Folder in my files" is simpler and faster.
- Settings: the connection is tested before it is stored, so a wrong password or address never replaces a working connection (nor clears the cache). After the first sync only the password can be changed: another address or account, like another kind, needs a disconnect first (the server refuses it too). The button says *Connect*, or *Test and save* for a new password, and appears only when there is something to save; the *Test* button is gone. Like Nextcloud's own settings, the dialog closes with ×.
- Settings: admins see a section *For all users* with a link to the administration settings (draw.io, background sync interval).
- README: how to install and update the app (`occ upgrade` after replacing the files).
- Release archives are named `joplinnc-<x.y.z>.tar.gz` again; only builds between releases carry `+<commits>-<commit>`, and `-dirty` marks a build with uncommitted changes.
- The App Store workflow checks the version inside the archive before signing it, shows the App Store's error message, and can publish a nightly.

## 0.20.0 – 2026-12-19

### Changed
- The version comes from git: the tag `v<x.y.z>` is the release, each later commit is `x.y.z-<commits>` (so every update is an upgrade and browsers load the new scripts). Packages are named `joplinnc-<x.y.z>+<commits>-<commit>.tar.gz`, also those GitHub Actions builds for every push.
- A pushed tag creates the GitHub release; publishing on the App Store is a separate workflow started by hand.
- `tools/deploy.sh` uploads the packed app and refuses uncommitted changes.

## 0.11.1 – 2026-12-19

### Security
- With end-to-end encryption, a note that ran into a write conflict (or was restored or moved to the trash a second time) could stay in the database as plain text. It is now stored sealed like every other note; existing rows are read again once after the update.
- Attachments: a crafted file extension from the sync target could remove the `Content-Disposition` header, so that an SVG was shown as a page of this Nextcloud. Extensions are now letters and digits only, file names never contain control characters.
- Downloads from the sync target are limited to 250 MB per item, so a server that sends gigabytes cannot stop the background sync of all users.
- Saving and testing a connection is limited to 20 times in 10 minutes per user (each test logs in to the given server).
- Changing the sync target locks the notes: the unlocked keys belonged to the old one.
- Passwords are marked as sensitive parameters, so they never appear in stack traces.
- SJCL-encrypted items with more than 100,000 key iterations are refused (Joplin uses at most 10,000).
- The draw.io editor runs in a sandboxed frame: it can no longer navigate the JoplinNC page.
- Links in notes: a `data-resource-id` that is not a Joplin id no longer sends a request; ticking a checkbox written in raw HTML no longer ticks a Markdown task.
- Build: Node's `crypto` is never polyfilled into the browser bundle (Dependabot alert for `elliptic`; it was not in the bundle before either).

### Fixed
- Names and messages with `&`, `<` or `"` were shown HTML-escaped (`A &amp; B`).
- English is shown for users set to British English instead of the browser's language.
- Server error texts that contain `%` are shown unchanged instead of being taken for a format string.

## 0.11.0 – 2026-12-19

### Changed
- Notes open faster the first time: code highlighting (highlight.js) and maths (KaTeX) are loaded only for notes that contain code or maths. The note renderer shrinks from about 517 KB to 242 KB (compressed).
- End-to-end encryption: each decrypted value stored in the database is now bound to its note and column, so it cannot be moved to another row by someone with database access. After the update, JoplinNC asks for the master password once more and reads the encrypted items again.

### Added
- New sync target **Folder in my files**: if your Joplin apps sync to this same Nextcloud, JoplinNC reads the Joplin sync folder directly through Nextcloud's file API. No password, no HTTP requests, faster than WebDAV.
- German translation, informal (`de`) and formal (`de_DE`), including the server's error messages and the App Store description.
- The connection dialog warns when the sync target uses `http://` instead of `https://`.
- A full re-read of the sync target (first sync, `resyncRequired`, after an update or when the encryption key changed) now also removes local items that no longer exist there.
- `occ config:app:set joplinnc lock_refresh_seconds` (default 60) sets how often long changes renew the Joplin sync lock.
- ESLint with Nextcloud's rules (`npm run lint`, also in CI).
- Tests: unit tests for the sync (mark and sweep), the sealed storage, the app settings, the own-files folder, the credential store, the error translation, the translations, `api.js` and the editor; a `folder` integration scenario; integration checks for an older version arriving after a save, the sync lock renewal, mark and sweep, encryption turned on in a Joplin app, and browser checks (diagram saving and its error, editor preview links and scroll position, the "only the first notes" hint, the error on a failed first load, the `http://` warning).

### Fixed
- Search words in the open note are marked once typing pauses instead of on every key.
- Reloading the page with a note open removed the note from the address, so a second reload or a bookmark showed the list only.

## 0.10.1 – 2026-12-19

### Changed
- The note list loads much faster with large collections: it shows a stored excerpt instead of loading every note body, and shows at most 1000 notes with a hint to search or pick a notebook for the others.
- Backlinks ("Linked from") and links are found from a stored list of each note's links, also fast with end-to-end encryption. Existing notes are updated when they are first needed.

### Added
- Integration tests: Joplin Server with end-to-end encryption (second account); notes with simple and complex draw.io diagrams, a diagram saved as PNG and one containing a PNG picture; editing a diagram from JoplinNC. Joplin Server's login rate limit is turned off in the test server.
- Deleting a Nextcloud user deletes the notes, attachments and sync state JoplinNC stored for them.

### Fixed
- Switching to another note while the editor was still saving could lose the change without a message, or turn your own text into a conflict copy. The editor now finishes saving first, and stays open with the error if saving failed.
- A note could switch to another one when a slow background refresh answered late.
- Disconnecting, or changing the sync target, while a background sync was running could bring notes back afterwards. Switching to another account on the same server now also starts from scratch.
- With end-to-end encryption, an attachment uploaded in JoplinNC could not be opened until the next sync, and was kept unencrypted in the attachment cache meanwhile.
- One user's sync error no longer stops the background sync of the other users.
- A sync no longer overwrites a note you saved in JoplinNC a moment before with the older version it was still downloading; the note is read again at the end of the sync.
- Turning on end-to-end encryption in a Joplin app now removes the plain-text copies JoplinNC had stored; everything is read again, encrypted.
- Moving a large notebook to the trash, or restoring one, keeps the Joplin Server sync lock and finishes even if the browser stops waiting.
- Saving a diagram opened from the note view now waits for the note to be saved and reports errors in the draw.io editor; a second save no longer starts from the old note.
- A failed first load shows an error instead of an empty list; failed background refreshes no longer cause errors in the console.
- Links in the editor preview open in a new tab instead of inside the preview, and the preview keeps its scroll position while typing.
- Joplin items with Windows line endings in the body are kept unchanged, like in Joplin.
- WebDAV: a note file whose name has upper-case letters is removed when it is deleted.
- Attachments other than images, PDF, audio and video are downloaded with their file name again: they were shown in the browser without a name, because Nextcloud's response replaced the header.

### Security
- Requests to Joplin Server and WebDAV no longer follow redirects (the session id or password could be sent to the redirect target); the error names the address to enter instead.
- Server URLs with a user name, password, query or fragment are rejected.
- Attachments that are not images, audio, video or PDF are sent as `application/octet-stream`; only exact image, audio, video and PDF types are shown inline.
- A crafted encrypted item with a huge key derivation iteration count is rejected instead of keeping the server busy.
- Note rendering uses patched versions of markdown-it (14.3), linkify-it (5.0), KaTeX (0.18) and moment (2.31) instead of the versions pinned by Joplin's renderer (quadratic-time denial of service on crafted notes, KaTeX prototype-pollution hardening). Build tools updated as well (glob, minimatch, semver).

## 0.9.0 – 2026-12-17

### Changed
- Disconnecting deletes everything JoplinNC stored in Nextcloud for the user: synced notes, attachment cache, sync state, encryption keys and credentials. Nothing is changed on Joplin Server or the WebDAV folder. The app asks for confirmation first.
- Uninstalling the app deletes the stored notes, caches and settings of all users.
- App Store metadata: SPDX licence, screenshots, longer description.

### Added
- Integration tests with Nextcloud, Joplin Server and the Joplin terminal app in Docker (also in GitHub Actions).
- Release workflow that builds and signs the App Store archive.

## 0.8.0 – 2026-12-17

### Added
- Joplin end-to-end encryption: notes, notebooks, tags and attachments are decrypted after entering the master password, which is asked once per session and never stored. Changes are encrypted before upload. Decrypted notes are stored sealed in the database.

## 0.7.0 – 2026-12-17

### Added
- Note history from Joplin revisions; saving a version from JoplinNC.

## 0.6.7 – 2026-12-17

### Added
- Note links and backlinks.

## 0.6.5 – 2026-12-17

### Added
- WebDAV and Nextcloud folders as sync targets.

## 0.5.4 – 2026-12-17

### Added
- Admin settings: draw.io editor address and background sync interval.

## 0.4.2 – 2026-12-17

### Added
- draw.io diagrams, compatible with the Joplin draw.io plugin.

## 0.3.6 – 2026-12-17

### Added
- Tags, attachments, notebook trash and permanent delete.

## 0.3.2 – 2026-12-17

### Added
- Editing notes and notebooks.

## 0.2.1 – 2026-12-16

### Added
- List options, search highlighting, attachments and deep links.

## 0.1.0 – 2026-12-16

### Added
- Read-only sync from Joplin Server into the Nextcloud database and a desktop-like interface.
