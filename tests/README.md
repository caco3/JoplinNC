# Tests

| Level | Where | Runs in | Command |
|---|---|---|---|
| PHP unit tests | `tests/Unit/` | CI (PHP 8.2, 8.3, 8.4) | `vendor/bin/phpunit` |
| JavaScript unit tests | `tests/js/` | CI | `npm test` |
| Integration tests | `tests/integration/` | CI (workflow "Integration") | `tests/integration/run.sh` |
| Round trip on real sync data | `tests/roundtrip.php` | by hand | `php tests/roundtrip.php <folder>` |

All test data is invented. Never add real notes.

## PHP unit tests (`tests/Unit/`)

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
- database seal (encryption at rest)

**WebDavClientTest**
- listing has files only; falls back to the modification time without ETag
- invalid XML rejected; external XML entities ignored

**AppSettingsTest**
- draw.io address validation; origin for the Content Security Policy

## JavaScript unit tests (`tests/js/`)

**renderer.test.js**: Markdown, checklists and math; scripts, event handlers and `javascript:` links removed; attachments linked through the app

**revisions.test.js**: same JSON format as Joplin; empty and legacy patches; each version rebuilt from its parent chain; missing parent (history limit); encrypted revisions and their descendants marked; diff against the newest revision; nothing saved when unchanged; first revision of a note

**drawio.test.js**: links written like the Joplin draw.io plugin; diagrams found but not other images; only links to the edited diagram replaced; resource id of a clicked diagram

**util.test.js**: tick and untick the n-th checklist item (skipping code blocks, changing nothing else); overdue to-dos; byte sizes; Joplin note links (escaping, fallback to the id)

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

The same scenario runs against three sync targets:

| Scenario | Sync target |
|---|---|
| `joplinserver` | Joplin Server |
| `joplinserver-e2ee` | Joplin Server, second account with Joplin end-to-end encryption (master password `Test-Master-1`) |
| `webdav` | WebDAV folder in Nextcloud |
| `webdav-e2ee` | WebDAV folder with Joplin end-to-end encryption (master password `Test-Master-1`) |

Checks in each scenario:

1. **Setup**: app enabled, installed version matches `info.xml`, sync target seeded (for `joplinserver-e2ee` also the second account is created)
2. **Connect and sync**: URLs with credentials or a query are rejected; connection test passes; first sync completes without error
3. **E2EE only**: encrypted target detected and notes locked; no notes listed while locked; wrong master password rejected (403); unlock decrypts everything
4. **Seeded data in JoplinNC**: notebook hierarchy; all seeded notes; note in the trash; Markdown content (umlauts, emoji, table, checklist); tag; to-do with due date; completed to-do; long note; note in sub-notebook; both attachments served unchanged (SHA-256), the image inline with its type and the CSV as an `application/octet-stream` download; full-text search
5. **draw.io diagrams**: links in plugin format; every diagram served unchanged with the right type (SVG, PNG); the embedded diagram is kept (SVG `content` attribute, PNG text chunk); the embedded PNG picture and both pages of the complex diagram are there
6. **Changes in JoplinNC**: create note; edit title and body; complete a to-do; add a tag; create a notebook; move a note; move a note to the trash; delete a note permanently; upload an attachment (served unchanged right away, also with E2EE) and link it; edit a diagram like the draw.io editor (new attachment titled `drawio-{"sketch":false}`, link replaced); backlink shown, and gone once the link is removed; note list: limit with the `truncated` flag, the first notes of the title order, excerpts instead of bodies; save a version and rebuild it from the note history
7. **Changes arrive in Joplin** (terminal app syncs and reads them): created note; edited title and body; completed to-do; moved note; tag; trashed note; permanently deleted note gone; new notebook; attachment downloaded and readable; edited diagram linked and downloaded unchanged
8. **Changes in Joplin arrive in JoplinNC**: changed note; new note; deleted note gone
9. **Conflict**: editing an outdated note keeps the own text as a conflict copy; copy in the Conflicts view; the other version stays in the note; Joplin sees the copy as a conflict
10. **E2EE only**: database holds no plain text of the notes; lock; nothing readable after locking; writing refused while locked (423)
11. **Disconnect**: connection settings removed; no notes listed; database rows, stored credentials, sync state and attachment cache deleted; the sync target is unchanged (fingerprint of all items on Joplin Server, or of all files and ETags in the WebDAV folder, before and after)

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
- Browser tests with Puppeteer: unlock screen, editor, history, links and backlinks, phone layout
