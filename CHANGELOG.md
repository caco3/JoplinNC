# Changelog

All notable changes to JoplinNC. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), versions follow [Semantic Versioning](https://semver.org/).

## [Unreleased]

### Added
- Integration tests: Joplin Server with end-to-end encryption (second account); notes with simple and complex draw.io diagrams, a diagram saved as PNG and one containing a PNG picture; editing a diagram from JoplinNC.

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
