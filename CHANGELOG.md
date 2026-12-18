# Changelog

All notable changes to JoplinNC. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), versions follow [Semantic Versioning](https://semver.org/).

## [Unreleased]

### Added
- Integration tests: Joplin Server with end-to-end encryption (second account); notes with simple and complex draw.io diagrams, a diagram saved as PNG and one containing a PNG picture; editing a diagram from JoplinNC.
- Deleting a Nextcloud user deletes the notes, attachments and sync state JoplinNC stored for them.

### Fixed
- Switching to another note while the editor was still saving could lose the change without a message, or turn your own text into a conflict copy. The editor now finishes saving first, and stays open with the error if saving failed.
- A note could switch to another one when a slow background refresh answered late.
- Disconnecting, or changing the sync target, while a background sync was running could bring notes back afterwards. Switching to another account on the same server now also starts from scratch.
- With end-to-end encryption, an attachment uploaded in JoplinNC could not be opened until the next sync, and was kept unencrypted in the attachment cache meanwhile.
- One user's sync error no longer stops the background sync of the other users.
- Attachments other than images, PDF, audio and video are downloaded with their file name again: they were shown in the browser without a name, because Nextcloud's response replaced the header.

### Security
- Requests to Joplin Server and WebDAV no longer follow redirects (the session id or password could be sent to the redirect target); the error names the address to enter instead.
- Server URLs with a user name, password, query or fragment are rejected.
- Attachments that are not images, audio, video or PDF are sent as `application/octet-stream`; only exact image, audio, video and PDF types are shown inline.
- A crafted encrypted item with a huge key derivation iteration count is rejected instead of keeping the server busy.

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
