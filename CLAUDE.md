# JoplinNC – notes for AI assistants

Nextcloud app (`joplinnc`, namespace `OCA\JoplinNC`) that is a **server-side Joplin Server client**:
it syncs items from Joplin Server via its HTTP API into the Nextcloud database and serves a
desktop-like UI from there. Licence AGPL-3.0-or-later; every file carries an SPDX header.

## Joplin Server API (verified against Joplin v3.7.24 sources)
- Reference: `packages/lib/JoplinServerApi.ts`, `packages/lib/file-api-driver-joplinServer.ts`
- Login: `POST api/sessions` `{email, password, platform, type, version}` → `{id, user_id}`;
  send `X-API-AUTH: <id>` and `X-API-MIN-VERSION: 2.6.0` on every request
- Items live at the root: `api/items/root:/<name>:` (`/content` for the raw item, `/delta` on `root::`)
- Delta: `GET api/items/root::/delta?cursor=…` → `{items, cursor, has_more}`; item `type` 3 = deleted;
  ignore `locks/`, `temp/`; `.resource/<id>` blobs are fetched via their `<id>.md` metadata item
- Error `code: "resyncRequired"` → restart delta without cursor
- Joplin Server rejects requests whose Host does not match its APP_BASE_URL ("Invalid origin")

## Rules
- All writes go through `WriteService`: Joplin sync lock on Joplin Server (type 1, client type 1, per-user client id;
  note: Joplin 3.x's own LockHandler is hard-disabled, so locks are only a courtesy, not a safety net),
  require an unlocked master key when info.json says E2EE is on, re-read the remote item before uploading, and on a
  title/body conflict upload the user's version as a conflict copy (`is_conflict`,
  `conflict_original_id`) and keep the remote one — like Joplin's Synchronizer/handleConflictAction.
- `ItemSerializer` must stay the exact inverse of `ItemParser`: run the unit tests, and
  `php tests/roundtrip.php <dir>` on a folder of real sync items (a backup), after changing either.
- Lint: `npm run lint` (ESLint, Nextcloud's config with the house-style exceptions in `eslint.config.mjs`).
- The renderer loads highlight.js and KaTeX on demand: `vite.lazy.js` hands Joplin's renderer the
  stand-ins in `src/lazy/`, `renderer.js` loads the real modules when a note has code or `$`.
- Tests: `npm test` (Vitest, `tests/js`) and `vendor/bin/phpunit` (`tests/Unit`; OCP interfaces come from the
  `nextcloud/ocp` dev package, so services can be tested with mocks; fixtures in
  `tests/fixtures/items` are invented, never commit real notes). Local PHP lacks mbstring: run
  composer/phpunit in Docker (`composer:2`, `php:8.2-cli`). Add tests with every feature.
  Integration tests (`tests/integration/run.sh`, Docker: Nextcloud + Joplin Server + Joplin CLI) cover
  every feature end to end; add a check there too and list it in `tests/README.md`.
- Disconnect and uninstall delete all local data (items, appdata cache, state, credentials, E2EE keys)
  and never touch the sync target.
- App Store: keep `appinfo/info.xml` valid against the schema (CI checks it), add a `## <version>`
  entry to `CHANGELOG.md` for every release (docs/APPSTORE.md). README screenshots come from
  `tests/integration/screenshots.sh` (invented notes in `tests/integration/seed/Demo`).
- Never send credentials or session ids to the browser; store them via `CredentialStore` (ICrypto); mark password
  parameters `#[\SensitiveParameter]`.
- Everything read from a sync target is untrusted (any user picks the server; share partners write to it):
  downloads are capped by `DownloadLimit`, ids/extensions/mime types are validated before they reach paths or headers.
- With E2EE, items stored by WriteService go through `storeLocal()` (sealed), never plain `upsert()`.
- No browser-side storage of notes (public-PC use case); API responses with notes: `Cache-Control: no-store`.
- Target Nextcloud 33–35, PHP 8.2 (dev server runs PHP 8.3 on FreeBSD with NFS home and
  512 MB memory limit for `occ`: always `php -d memory_limit=512M occ …`).
- Versions come from git only (`tools/version.sh`): tag `v<x.y.z>` gives x.y.z, later commits x.y.z-<commits>
  (newer for PHP's version_compare, so every commit upgrades and gets a new script cache-buster). Never set a version
  in `appinfo/info.xml` (it stays 0.0.0); `tools/package.sh` writes it into build/joplinnc. A release is a CHANGELOG
  section plus an annotated tag, pushed only when the user asks (the tag publishes the release).
- Deploy with `tools/deploy.sh` (uploads build/joplinnc; refuses uncommitted changes).

## Note history (revisions, type 13)

- Stored like other items (note_id = the revision's item_id). `title_diff`/`body_diff` are JSON string
  literals in the sync file (BaseItem.serialize_format: escapeNL(JSON.stringify(patch)); read back as
  unescapeNL(JSON.parse(value))); ItemParser/ItemSerializer handle this via `JSON_FIELDS`.
- Versions are rebuilt in the browser (src/revisions.js, diff-match-patch 1.0.5 = Joplin's version);
  metadata diffs are made in PHP (RevisionMetadata). Checked against 61 real Joplin revisions: all rebuild,
  all round-trip byte-identical.
- JoplinNC saves the old text as a revision before the first edit of a note unchanged for 10 min, and
  before restoring a version (Joplin's own RevisionService ignores changes that arrive by sync).
- SyncService::SCAN_VERSION: raise it to re-read all items once after an update (used for revisions in 0.7.0).
  A full re-read also sweeps: local items not seen on the target (and older than the re-read) are removed.

## End-to-end encryption

- JoplinCrypto: port of Joplin's EncryptionService (KeyV1/StringKeyV1/StringV1/FileV1 = AES-256-GCM + PBKDF2-SHA512;
  SJCL1a/1b/3/4 = AES-CCM; OCB2 methods SJCL/SJCL2 unsupported). Writes StringV1/FileV1 only.
- Rows: e2ee 0 plain, 1 pending (outer encrypted item in meta, decrypted when unlocked), 2 sealed
  (title/body/meta/mime sealed with HKDF(master key, user) via E2eeSession, format v2 with "<item id>/<column>"
  as associated data: read sealed columns only via ItemRepository::field($row, $column), never dec() alone).
- Master keys live only in the Nextcloud session (E2eeSession, unlock/lock need #[UseSession]).
- Search/backlinks with sealed rows are done in PHP (no SQL LIKE on ciphertext).
- Test vectors: tests/fixtures/e2ee (Joplin CLI, password Geheim-Test-1). End-to-end checks with the
  Joplin CLI: tests/integration (scenario webdav-e2ee).

## Sync backends
Keep Joplin-specific sync logic behind an interface so more backends can be added:
1. **Joplin Server** (`JoplinServerClient`): delta API, `api/locks`
2. **WebDAV** (`WebDavClient`, done): Joplin's WebDAV/Nextcloud sync target; delta = PROPFIND listing, ETags
   compared with the last listing (`TargetState`, app data); session cookies avoid Nextcloud's per-request password hash;
   no locks needed (Joplin 3.x does not use them). Reference: `packages/lib/file-api-driver-webdav.js`
   (Joplin sources v3.7.24)
3. **Folder in the same Nextcloud** (`NextcloudFolderClient`, done, kind `folder`): Joplin sync folder read via
   IRootFolder->getUserFolder(), no HTTP, no password; same `FolderTarget` interface and sync path as WebDAV

## Translations
- Source: `l10n/<lang>.json` (Nextcloud format); `node tools/l10n.mjs` regenerates `l10n/<lang>.js` and lists
  missing UI strings; `tests/js/l10n.test.js` fails on missing strings, changed placeholders or a stale `.js`.
- Server error messages (`"error"` keys in JSON) are translated by `TranslateErrorsMiddleware`: write them as
  fixed English sentences. `de` = du, `de_DE` = Sie; Swiss spelling, never "ß".
