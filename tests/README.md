# Tests

| Level | Where | Runs in | Command |
|---|---|---|---|
| PHP unit tests | `tests/Unit/` | CI (PHP 8.2, 8.3, 8.4) | `vendor/bin/phpunit` |
| JavaScript unit tests | `tests/js/` | CI | `npm test` |
| Lint (ESLint, Nextcloud rules) | `src/`, `tests/` | CI | `npm run lint` |
| Integration tests | `tests/integration/` | CI (workflow "Integration") | `tests/integration/run.sh` |
| Round trip on real sync data | `tests/roundtrip.php` | by hand | `php tests/roundtrip.php <folder>` |

All test data is invented. Never add real notes.

## PHP unit tests (`tests/Unit/`)

**ClientFactoryTest**: client per sync target kind, stored session reused, login without one, one re-login on an expired session (HTTP 403, Joplin Server only), other errors not retried
**SyncJobTest** (`tests/Unit/BackgroundJob/`): interval from the admin setting (clamped), every connected user synced with a time budget, users without a server skipped, one user's exception or sync error does not stop the others

**ReminderTest, ReminderJobTest** (`tests/Unit/`, `tests/Unit/BackgroundJob/`): notifications for due to-dos: only when turned on, once each, nothing from before, only open to-dos of that user, limited after a break; the text has the current title (none for locked end-to-end encrypted notes) and disappears when the to-do is completed, deleted or due at another time; one user's failure does not stop the others
**ItemRepositoryTest** (`tests/Unit/Db/`, on an in-memory SQLite: `FakeDatabase` / `FakeQuery` implement the part of Nextcloud's `IDBConnection` and `IQueryBuilder` that the repository uses, and create the table as the migrations do; values come back as strings like from MySQL; SQLite's `LIKE` is case-insensitive for ASCII only, so the real databases are checked by the integration tests)
- storing: columns, meta without title and body, excerpt and links of notes, replacing an item, the same id for two users, revisions remember their note, one retry after a concurrent write and a rollback after the second failure, 4-byte characters without utf8mb4
- counts, notebooks (natural order, counts, icons, trash), children, trashed notebooks, tags (only used ones, counts, not for notes in the trash), tag lookup by title
- note list: no trash, conflicts or pending notes, only the user's own; trash and conflicts views; notebook and tag filters; search (all words, title or body, case, `%` and `_` as plain characters, title hits first; every search filter, on plain and on sealed notes; text recognised in attachments); hide completed to-dos, open to-dos first; sort by time and title with order; limit and the truncated flag (also for title sorting); times and flags; excerpts for notes stored before they existed
- one note with tags, attachments, linked notes and backlinks (not from the trash, conflicts, itself; at most 100); revisions oldest first
- end-to-end encryption: pending items (count, list, delete by kind), sealed notes are ciphertext in the database and readable while unlocked, searched and sorted after decrypting, sealed backlinks, nothing readable while locked

**Controller tests** (`tests/Unit/Controller/`, with the requests, the database and the sync target replaced by fakes; `\OC::$server` is a small test container, `FakeHttp` scripts the HTTP answers)
- *ConnectionControllerTest*: get never returns password or session; the target is locked after the first sync; bad addresses, missing user or password are refused before any request; Joplin Server, WebDAV and folder connections are tested first and stored only when the test passes (a wrong password, an unreachable server, a missing `info.json` or folder store nothing); a failed change keeps the working connection and the cache; after the first sync another account, address or kind is refused (409); another target before the first sync clears the cache and the keys; test; disconnect deletes all local data and sends no request; rate limit and sensitive-parameter attributes
- *NotesControllerTest*: state (counts, settings, e2ee, sync) and settings (merged with the stored ones, invalid values fall back, unknown keys ignored, corrupt storage replaced); sync needs a connection and runs at most 20 s; notebook, sub-notebook (any depth, cycles harmless), tag, search (cut at 200 characters), view, sort and order are passed to the repository, unknown values fall back, the limit stays between 1 and 1000; note, revisions; attachments: cached or fetched from the target and cached, 404 / 502 / 423 (locked), encrypted blobs decrypted, only safe types inline (SVG, HTML, JavaScript and header-injection types are downloaded or sent as octet-stream), download names without path, quotes or control characters, hex-only ids in the routes, every route for logged-in users and only the attachment without CSRF token
- *EditControllerTest*: create, update (only the given fields; title or body need the edited version; an empty title is a change), trash, restore, delete for good; conflict copies reported with their id; tags; notebooks; revisions; a refused write shows its message and status (404, 409, 423, 400), a failing Joplin Server is 502 and logged, nobody logged in is 401 and writes nothing; several notes at once: every action, a note that fails does not stop the others, unknown actions and more than 100 notes refused; notebooks moved, tags renamed and deleted, trash emptied; uploads: stored with the trimmed title, a missing file, an error code, a file PHP did not receive (a client-sent path is never read) and a file over 100 MB are refused, exactly 100 MB is accepted (`is_uploaded_file()` is replaced by `tests/stubs/uploaded_file.php`); every route is for logged-in users, none is a GET, ids are hex only
- *ExportControllerTest*: the archive is streamed, nothing is exported while notes are locked (423) or before the first sync has finished (409), what is known to be missing is passed on, errors before the first byte have a status, only for logged-in users with the request token
- *E2eeControllerTest*: unlock decrypts a first part; a wrong master password is 403 and throttled; other errors are 409 and not throttled; lock; decrypt; `no-store`
- *AdminControllerTest*: both settings saved and returned; one at a time; empty address turns draw.io off; no `https://` or an interval outside 5–1440 is 400 and stores nothing; admin only
- *PageControllerTest*: main template; draw.io address goes to the frontend and into the frame CSP; off or invalid means no frame

**ItemParserTest**: reading Joplin sync items
- note title, body and properties; times become milliseconds; note without body
- to-do fields; escaped properties are unescaped; items without title (tags, resources…)
- folder and resource; Windows line endings
- malformed items and items without type are rejected
- revision diffs are JSON strings, and must be

**ItemSerializerTest**: writing Joplin sync items
- every fixture item is written back byte for byte (`tests/fixtures/items/`)
- new items use Joplin's property order; new note round trip; note-tag has no title line

**RevisionMetadataTest**: note history (Joplin revisions)
- metadata diff like Joplin; user times equal to item times are left out
- diff and apply; apply ignores line breaks like Joplin
- merge follows the parent chain only and refuses encrypted revisions
- text patches keep Joplin's format; garbage patches are rejected

**JoplinCryptoTest**: end-to-end encryption, against data made by the Joplin terminal app (`tests/fixtures/e2ee/`)
- KeyV1 master key; wrong password; old OCB2 master keys reported as unsupported
- decrypt notebook and tag; note of two blocks with an emoji on the block boundary
- attachment of two blocks (checked by SHA-256); missing master key
- encrypt round trip and format; tampered data is rejected
- older SJCL methods (1a, 1b, 3) and an SJCL4 master key; a huge SJCL iteration count is rejected at once
- encrypted item layout is byte-identical to Joplin's
- database seal (encryption at rest); a sealed value opens only for its row and column; the old seal format is recognised but not opened

**SealedStorageTest**: decrypted notes stored sealed (`E2eeSession`, `ItemRepository`)
- sealing needs an unlocked session; a value opens only with its item id and column, never without the row
- meta opened with its row; nothing readable when locked or for another user
- a session unlocked before the seal format changed counts as locked
- 4-byte characters escaped without utf8mb4

**SyncServiceTest**: sync into the local store, with in-memory fakes for the target and the database
- a full read of a Joplin Server removes local items that are gone (mark and sweep), only after the last page, also across several syncs
- an incremental sync does not sweep; `resyncRequired` starts a full read with sweep
- items changed locally while the full read runs are kept; items deleted in the full delta are removed
- WebDAV: a full read removes local items that are gone; deletions are taken from the listing
- reset forgets the sweep state

**NextcloudFolderClientTest**: sync folder in the own Nextcloud files, with a fake file tree
- reads info.json, items and attachments; the listing has files with ETags but no folders
- writes (creating `.resource/` when needed) and deletes
- only Joplin item names accepted; a missing folder is reported
- paths normalised; paths leaving the folder (`..`, control characters) rejected; files above the download limit not read

**CredentialStoreTest**
- password stored encrypted; the own-files folder needs no password and keeps none; unknown kind counts as Joplin Server; clear removes everything

**TranslateErrorsMiddlewareTest**
- `error` messages translated at any depth of a JSON response; unknown messages, messages with `%` and other responses unchanged

**WebDavClientTest**
- listing has files only; falls back to the modification time without ETag
- invalid XML rejected; external XML entities ignored

**WriteServiceTest**: writes to the sync target, with a fake target and database
- an update is uploaded newer than the remote version, under the sync lock (released also after errors); moving a note, also to the trash and back, keeps the modification date the user sees
- text changed in another app since the note was opened: own text uploaded as a conflict copy (`is_conflict`, `conflict_original_id`), the other version kept; other changes, or the same text, are no conflict
- note deleted elsewhere: an edit becomes a conflict copy, otherwise 404
- nothing written to a locked encrypted target (423), a target not set up or of another sync version (409); lock held by an upgrade reported; invalid ids rejected
- with end-to-end encryption, what is read from the target is stored sealed, never as plain text

**SearchQueryTest**
- words, phrases (also with the quote still open), negation, wildcards, every filter; dates in the user's time zone, relative ones, dates that do not exist
- an unknown filter or an invalid value is searched as text; the words to mark in a note

**OrganiseTest** (with *MemoryTarget*: the real `WriteService` and `ItemRepository` on an in-memory SQLite, and a sync target in memory)
- notebooks: created in a notebook, moved (not into themselves, their sub-notebooks or the trash)
- tags: renamed (not to the name of another tag), deleted with their links, the notes stay
- several notes at once under one sync lock; to-dos completed
- trash emptied, all of it or one notebook: only what is still in the trash on the sync target; stops when the time is up and says how many are left
- a conflict copy moved to a notebook becomes a normal note
- a note created with tags and properties (times, author, place, …), under one sync lock

**Export tests** (`tests/Unit/Export/`)
- *ArchiveTest*: tar and ZIP files are read back with PHP's own classes, with long names and more files than the old ZIP format allows; file names of notes (forbidden characters, reserved names, length, unique also without case); front matter as Joplin writes it
- *ExportServiceTest*: JEX items as Joplin serialises them; only what belongs to the notebook or notes that are exported, without trash and conflict copies; Markdown files with relative links to notes and attachments; what is missing or disappears meanwhile is listed in the archive

**MergeTest**: a note changed elsewhere, saved by a browser that can merge: nothing is written and the other version returned; a conflict copy without that, or when the note was moved to the trash

**AttachmentNameTest**
- file names of served attachments: control characters and path separators replaced; an extension that is not letters and digits (a line break would drop the `Content-Disposition` header) left out

**AppLifecycleTest**
- background job syncs every connected user, survives one user's failure, uses the admin's interval
- admin settings saved and validated (400 on an invalid address)
- uninstalling deletes the items, the app data folders and all settings (also without the table)
- a deleted user's local copy is removed

**AppSettingsTest**
- draw.io address validation; origin for the Content Security Policy
- defaults; stored values kept in range (sync interval, lock renewal); unsafe stored draw.io address turns diagrams off; setters validate

## JavaScript unit tests (`tests/js/`)

**renderer.test.js**: Markdown, checklists and math; code blocks and front matter highlighted; scripts, event handlers and `javascript:` links removed; attachments linked through the app; highlight.js and KaTeX stay unloaded (code and maths as text) until a note needs them

**api.test.js**: app routes and query parameters; server errors become an Error with message and status; network errors (status 0); attachment upload as a form

**editor.test.js**: text and change events; placeholder; replace all (counting only real changes); merged text taken over without moving the cursor or adding it to the undo history; pasted files handed to the caller, pasted text left to the editor; formatting with the keyboard, not also triggering shortcuts of Nextcloud; find and replace

**revisions.test.js**: same JSON format as Joplin; empty and legacy patches; each version rebuilt from its parent chain; missing parent (history limit); encrypted revisions and their descendants marked; diff against the newest revision; nothing saved when unchanged; first revision of a note

**drawio.test.js**: links written like the Joplin draw.io plugin; diagrams found but not other images; only links to the edited diagram replaced; resource id of a clicked diagram

**format.test.js**: every formatting command on a selection, a word or an empty line, and taken back; bold and italic together; lists changed into other lists

**templates.test.js**: variables, own date formats, week numbers; title and tags from the settings of the Joplin plugin, other front matter kept

**print.test.js**: title and text in a frame without scripts, the title as name of the PDF, one frame however often it is called

**archive.test.js, frontMatter.test.js, importer.test.js, export.test.js**: ZIP (also ZIP64 and old encodings) and tar files read, damaged ones refused; front matter of Joplin and other programs; notebooks, notes, tags and attachments of JEX files and Markdown archives, links between them, also by name (Obsidian) but not in code; other encodings; several files with the same items; damaged, unused and password-protected files reported; the header kept when something in it has no place; notes created in portions, again after a connection error, stopped when locked or cancelled; an incomplete export is noticed

**merge.test.js**: changes in different lines merged, in the same or neighbouring lines and next to equal lines not; random edits (no line lost or restored); title and body on their own; saving: once, on top of the other version, as a conflict copy, giving up when the note keeps changing

**l10n.test.js**: every UI string translated in each language; placeholders kept; generated `.js` files up to date

**util.test.js**: tick and untick the n-th checklist item (skipping code blocks, changing nothing else); overdue to-dos; byte sizes; Joplin note links (escaping, fallback to the id)

**components/** (`@vue/test-utils` on jsdom; `tests/js/setup.js` adds what jsdom lacks, such as `ResizeObserver`; `@nextcloud/vue` is processed by Vite, see `vitest.config.js`): the API, the router and the logged-in user are mocked
- *UnlockView*: unlocks, decrypts what is pending until done or no progress, shows a wrong password, empty password not submitted
- *AdminSettings*: loads and saves the settings (trimmed address, interval as number, empty address when diagrams are off), shows server and network errors
- *NoteLinkDialog*: recent notes, the edited note left out, at most 50, search after a pause, outdated answers ignored, keyboard selection, pick
- *HistoryDialog*: versions newest first, encrypted and unreadable versions, nothing to restore for the current or an equal version, the current text saved before restoring, read-only mode
- *FolderItem*: sub-notebooks, expand state, count, select / create / rename / move / trash passed up
- *NoteList*: titles, count, empty and error states, notebook names, links, due dates, sort direction, search, sync error card, trashed notebooks, selecting several notes (range with Shift, all, actions per view), emptying the trash, deleting a tag
- *ExportDialog, ImportDialog*: formats, what was found, the notebook to import into, progress, cancelling, what is missing and errors
- *PromptDialog*: the text is selected, trimmed and passed up, an empty or unchanged one is not
- *DiagramDialog*: draw.io protocol (init, save, export, exit), SVG or PNG, errors on saving, messages from other origins or windows ignored, Escape
- *SettingsDialog*: three kinds of target, connect / test and save / disconnect, locked fields after the first sync, http:// warning, folder defaults, "this Nextcloud" for WebDAV, reminders once connected, administration link for admins only
- *NoteView*: states (loading, error, none selected, editor), rendering in a sandboxed frame without scripts, plain-text fallback, outdated renderings ignored, header (notebook, tags, due date, source only for http(s), location), read-only trash and conflict copies, attachments and backlinks, due date, restoring a version, clicks in the rendered note (Markdown tasks only, attachments, note links, web links, anchors, malformed ids), diagrams (open, save, failure), search highlighting (literal words, no pattern, after a pause)
- *NoteEditor*: autosave after a pause, one save at a time, save on closing, retry and the Done button staying open on errors, merging with changes made elsewhere, conflicts, deleted notes, old text saved to the history first, uploads and links, links to notes, diagrams, the formatting toolbar, preview (layouts, pause, clicks), warning when leaving with unsaved text
- *App*: loading, address (`#/folder/…/note/…`) read and written, the back button, list queries per view, search pause, settings, notebooks (create, rename, move, trash, restore, expand), tags (rename, delete), notes from templates, duplicating a note, several notes at once in small batches, emptying the trash, opening notes (last one wins), sync rounds and errors, sync on focus, locking and unlocking, every change of a note (update, conflict, trash, restore, delete, tags, move), connection changes; the page shells of `@nextcloud/vue` and the child components are stubbed

## Integration tests (`tests/integration/`)

`run.sh` packs the app and starts three containers with Docker Compose:

- **nextcloud**: Nextcloud 35 (SQLite) with the packed JoplinNC mounted as app, on http://localhost:8090 (admin / Test-Admin-2026)
- **joplin**: Joplin Server 3.7.6 (admin@localhost / admin)
- **cli**: the Joplin terminal app 3.7.1, which plays the user's other Joplin apps

The terminal app seeds each sync target with the notes in `seed/Test Notebook/` (Markdown with umlauts, emoji, table and checklist; math and code; a PNG and a text attachment; a long note of more than one encryption block; a sub-notebook) plus two to-dos (one with due date, one done), tags and a note in the trash.

It also adds three notes with draw.io diagrams in the format of the Joplin draw.io plugin (`seed/drawio/`, made by `make.py`):
- **Diagram simple**: two boxes and an arrow (SVG)
- **Diagram complex**: two pages, a swimlane, a decision, umlauts, emoji and HTML labels (SVG), plus a diagram saved as PNG
- **Diagram with picture**: a diagram that contains a PNG picture

The same scenario runs against these sync targets:

| Scenario | Sync target |
|---|---|
| `joplinserver` | Joplin Server |
| `joplinserver-e2ee` | Joplin Server, second account with Joplin end-to-end encryption (master password `Test-Master-1`) |
| `webdav` | WebDAV folder in Nextcloud |
| `webdav-e2ee` | WebDAV folder with Joplin end-to-end encryption (master password `Test-Master-1`) |
| `folder` | Folder in the admin's own Nextcloud files, read through the file API (the terminal app syncs to it over WebDAV) |

Checks in each scenario:

1. **Setup**: app enabled, installed version matches the packed `info.xml` (version from git), sync target seeded (for `joplinserver-e2ee` also the second account is created)
2. **Connect and sync**: URLs with credentials or a query are rejected (`folder`: paths leaving the own files rejected, a missing folder fails the test); connection test passes; first sync completes without error; another kind of sync target, another address or account refused (409) until disconnecting; a wrong password is not stored: connection and notes stay
3. **E2EE only**: encrypted target detected and notes locked; no notes listed while locked; wrong master password rejected (403); unlock decrypts everything
4. **Seeded data in JoplinNC**: notebook hierarchy; all seeded notes; note in the trash; Markdown content (umlauts, emoji, table, checklist); tag; to-do with due date; completed to-do; long note; note in sub-notebook; both attachments served unchanged (SHA-256), the image inline with its type and the CSV as an `application/octet-stream` download; full-text search
5. **draw.io diagrams**: links in plugin format; every diagram served unchanged with the right type (SVG, PNG); the embedded diagram is kept (SVG `content` attribute, PNG text chunk); the embedded PNG picture and both pages of the complex diagram are there
6. **Changes in JoplinNC**: create note, also with tags and properties in one request; edit title and body; complete a to-do; add a tag; create a notebook; move a note; move a note to the trash; delete a note permanently; upload an attachment (served unchanged right away, also with E2EE) and link it; edit a diagram like the draw.io editor (new attachment titled `drawio-{"sketch":false}`, link replaced); backlink shown, and gone once the link is removed; search filters (notebook, tag, title, type, date, negation) and the words to mark; note list: limit with the `truncated` flag, the first notes of the title order, excerpts instead of bodies; save a version and rebuild it from the note history
7. **Changes arrive in Joplin** (terminal app syncs and reads them): created note; edited title and body; completed to-do; moved note; tag; trashed note; permanently deleted note gone; new notebook; attachment downloaded and readable; edited diagram linked and downloaded unchanged
8. **Changes in Joplin arrive in JoplinNC**: changed note; new note; deleted note gone
9. **Conflict**: editing an outdated note keeps the own text as a conflict copy; copy in the Conflicts view; the other version stays in the note; Joplin sees the copy as a conflict; for a browser that can merge, the other version is returned and nothing written, and Joplin gets the merged text
10. **Older version**: the sync target gets an older version of a note just saved in JoplinNC (written there directly); the sync completes and shows what the target holds
11. **Sync lock renewal**: a notebook with 25 notes is trashed with the lock renewed before every note (`lock_refresh_seconds` 0); Joplin sees the notes in the trash
12. **Organising**: notebook created in a notebook and moved to the top level, not into itself; several notes moved and tagged at once; tag renamed, another one deleted; trash emptied; Joplin sees all of it
13. **Reminders**: turned on, one notification with title and link for a to-do that becomes due, without the title in a session that is not unlocked (E2EE), gone when the to-do is completed
14. **Export and import**: a new profile of the Joplin app imports the JEX file; Markdown files have the front matter and the text, attachments are unchanged and linked by their path, nothing is missing; notes imported with chosen ids, once when sent twice; Joplin gets them
15. **Mark and sweep**: a stray local note (a copied database row) is removed by a full re-read, all other notes stay; with E2EE, the copied sealed values cannot be read in the other row
16. **Browser** (`webdav` only, `browser.mjs`, Chrome or Chromium via puppeteer-core, user language British English; `BROWSER=0` skips it): code highlighted, maths and diagram shown; the opened note stays in the address after loading; search words marked; saving a diagram from the note view with a fake draw.io editor (new attachment linked, draw.io data kept), and the error in the editor when the upload fails (note unchanged); editor preview: link to a heading scrolls, external link opens outside the preview, scroll position kept while typing; a change made elsewhere is merged into the open editor; the note laid out for printing; an exported note imported again from the ZIP file; hint when only the first notes are listed; error when the first load fails; warning for an `http://` sync target; no script errors
17. **E2EE only**: database holds no plain text of the notes (also not of the note from the conflict check); lock; nothing readable after locking; writing refused while locked (423)
18. **Encryption turned on in Joplin** (scenarios without E2EE): detected; no notes listed until unlocked; the plain copies are gone from the database; unlock; notes readable again
19. **Disconnect**: connection settings removed; no notes listed; database rows, stored credentials, sync state and attachment cache deleted; the sync target is unchanged (fingerprint of all items on Joplin Server, or of all files and ETags in the WebDAV folder, before and after)

The report is written to `tests/integration/results/results.md` (in CI: job summary and artifact). On failure the container logs and the Nextcloud log are saved there too.

```sh
tests/integration/run.sh                 # all scenarios
tests/integration/run.sh webdav-e2ee     # one scenario
KEEP=1 tests/integration/run.sh          # leave the containers running afterwards
SKIP_PACKAGE=1 tests/integration/run.sh  # use the existing build/joplinnc
```

## Manual tests done during development

- Joplin desktop and terminal app read every change made by JoplinNC (notes, to-dos, tags, notebooks, attachments, draw.io diagrams, revisions, encrypted items)
- `tests/roundtrip.php` on a full Joplin Server backup: every item written back byte for byte
- E2EE on a test VM: all items of the encrypted test target decrypted; a 3-block attachment written by JoplinNC decrypted by `joplin e2ee decrypt-file`
- Browser tests with Puppeteer: unlock screen, editor, history, links and backlinks, phone layout (the README screenshots, `screenshots.sh`)
