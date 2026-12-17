// SPDX-License-Identifier: AGPL-3.0-or-later
/**
 * Note history: Joplin revisions, rebuilt the same way as packages/lib/models/Revision.ts
 * (mergeDiffs, applyTextPatch, createTextPatch) with the same diff library and version.
 */
import DiffMatchPatch from 'diff-match-patch'

const dmp = new DiffMatchPatch()

/** Saves the old version when a note is changed and was last changed this long ago (Joplin's default). */
export const REVISION_INTERVAL_MS = 10 * 60 * 1000

/** Revision.createTextPatch() */
export function createTextPatch(oldText, newText) {
	return JSON.stringify(dmp.patch_make(oldText, newText))
}

/** Revision.applyTextPatch(), including the older text patch format ("@@ …"). */
export function applyTextPatch(text, patch) {
	const parsed = patch && patch.indexOf('@@') === 0 ? dmp.patch_fromText(patch) : (patch ? JSON.parse(patch) : [])
	const result = dmp.patch_apply(parsed, text)
	if (!result || !result.length) throw new Error('Could not apply patch')
	return result[0]
}

/**
 * Title and body of every revision, as Revision.mergeDiffs() rebuilds them: each one is its
 * chain of parent revisions applied from empty. $revisions must be sorted oldest first, as
 * the server returns them. Encrypted revisions (and their descendants) get `encrypted: true`.
 *
 * @param {Array<{id: string, parentId: string, itemUpdatedTime: number, titleDiff: string, bodyDiff: string, encrypted: boolean}>} revisions
 * @return {Array<{id: string, time: number, title: string, body: string, encrypted: boolean, error: boolean}>}
 */
export function buildVersions(revisions) {
	const done = new Map()
	return revisions.map((rev, index) => {
		// Only an earlier revision can be the parent (mergeDiffs looks backwards from the target).
		let parent = null
		if (rev.parentId) {
			for (let i = index - 1; i >= 0; i--) {
				if (revisions[i].id === rev.parentId) {
					parent = done.get(revisions[i].id)
					break
				}
			}
		}
		const version = { id: rev.id, time: rev.itemUpdatedTime, title: '', body: '', encrypted: false, error: false }
		if (rev.encrypted || parent?.encrypted) {
			version.encrypted = true
		} else if (parent?.error) {
			version.error = true
		} else {
			try {
				version.title = applyTextPatch(parent?.title ?? '', rev.titleDiff)
				version.body = applyTextPatch(parent?.body ?? '', rev.bodyDiff)
			} catch (e) {
				version.error = true
			}
		}
		done.set(rev.id, version)
		return version
	})
}

/**
 * What to send to save the note's current text as a new revision, or null when the newest
 * revision already has this text (or the history cannot be read).
 *
 * @param {{title: string, body: string, baseUpdatedTime: number}} note the note as last read
 * @param {Array} revisions as the server returns them
 */
export function revisionFor(note, revisions) {
	const versions = buildVersions(revisions)
	const latest = versions[versions.length - 1]
	if (latest && (latest.encrypted || latest.error)) return null
	const title = latest?.title ?? ''
	const body = latest?.body ?? ''
	if (latest && title === (note.title || '') && body === (note.body || '')) return null
	return {
		parentId: latest?.id ?? '',
		titleDiff: createTextPatch(title, note.title || ''),
		bodyDiff: createTextPatch(body, note.body || ''),
		baseUpdatedTime: note.baseUpdatedTime,
	}
}
