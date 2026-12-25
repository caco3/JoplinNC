// SPDX-License-Identifier: AGPL-3.0-or-later
/**
 * A note changed here and in another Joplin app at the same time: both changes are merged when they
 * are in different lines, like the Joplin apps do (packages/lib/services/conflict). When in doubt
 * nothing is merged, and the user's version becomes a conflict copy.
 */
import DiffMatchPatch from 'diff-match-patch'
import { api } from './api.js'

const dmp = new DiffMatchPatch()

/** Give up merging when the note changes elsewhere faster than it can be saved. */
const MAX_MERGES = 3

/** The diff library can tell apart about 40,000 different lines. */
const MAX_LINES = 10000

const splitLines = (text) => text.split(/\r\n|\n|\r/)

/**
 * The changes from one list of lines to another: lines[from, to) of the old list become `lines`.
 *
 * @param {string[]} before
 * @param {string[]} after
 * @return {Array<{from: number, to: number, lines: string[]}>}
 */
function changedLines(before, after) {
	// Every distinct line becomes one character, so that the text diff compares whole lines.
	const { chars1, chars2, lineArray } = dmp.diff_linesToChars_(before.map((l) => l + '\n').join(''), after.map((l) => l + '\n').join(''))
	const out = []
	let at = 0
	let open = null
	for (const [type, chars] of dmp.diff_main(chars1, chars2, false)) {
		if (type === 0) {
			at += chars.length
			open = null
			continue
		}
		if (!open) out.push(open = { from: at, to: at, lines: [] })
		if (type < 0) {
			at += chars.length
			open.to = at
		} else {
			open.lines.push(...[...chars].map((c) => lineArray[c.charCodeAt(0)].slice(0, -1)))
		}
	}
	return out
}

/** Next to equal lines a diff cannot tell which one was changed. */
const isAmbiguous = (base, { from, to }) => {
	const last = Math.min(Math.max(from, to - 1), base.length - 2)
	for (let i = Math.max(0, Math.min(from, base.length - 1) - 1); i <= last; i++) {
		if (base[i] === base[i + 1]) return true
	}
	return false
}

/**
 * Merges two versions of a text that both come from `base`.
 *
 * @param {string} base
 * @param {string} mine
 * @param {string} theirs
 * @return {string|null} null when both changed the same or neighbouring lines
 */
export function mergeText(base, mine, theirs) {
	if (mine === theirs || theirs === base) return mine
	if (mine === base) return theirs
	const lines = splitLines(base)
	const myLines = splitLines(mine)
	const theirLines = splitLines(theirs)
	if (Math.max(lines.length, myLines.length, theirLines.length) > MAX_LINES) return null
	const myChanges = changedLines(lines, myLines)
	const theirChanges = changedLines(lines, theirLines)
	if (myChanges.length && theirChanges.length && [...myChanges, ...theirChanges].some((c) => isAmbiguous(lines, c))) return null

	const all = [...myChanges]
	for (const their of theirChanges) {
		const near = myChanges.filter((my) => my.from <= their.to && their.from <= my.to)
		const same = near.length === 1 && near[0].from === their.from && near[0].to === their.to
			&& near[0].lines.join('\n') === their.lines.join('\n') && near[0].lines.length === their.lines.length
		if (near.length && !same) return null
		if (!same) all.push(their)
	}
	// From the end, so that the earlier line numbers stay valid.
	for (const { from, to, lines: changed } of all.sort((a, b) => b.from - a.from)) lines.splice(from, to - from, ...changed)
	return lines.join('\n')
}

/**
 * The differences between two texts as changes of a CodeMirror document.
 *
 * @param {string} before
 * @param {string} after
 * @return {Array<{from: number, to?: number, insert?: string}>}
 */
export function textChanges(before, after) {
	const changes = []
	let at = 0
	for (const [type, text] of dmp.diff_main(before, after)) {
		if (type > 0) changes.push({ from: at, insert: text })
		if (type < 0) changes.push({ from: at, to: at + text.length })
		if (type <= 0) at += text.length
	}
	return changes
}

/**
 * Merges title and body; a title or body missing in `mine` was not changed.
 *
 * @param {{title: string, body: string}} base
 * @param {{title?: string, body?: string}} mine
 * @param {{title: string, body: string}} theirs
 * @return {{title: string, body: string}|null}
 */
export function mergeNote(base, mine, theirs) {
	const { title = base.title, body = base.body } = mine
	const mergedTitle = title === base.title || title === theirs.title ? theirs.title : (theirs.title === base.title ? title : null)
	const mergedBody = mergeText(base.body, body, theirs.body)
	return mergedTitle === null || mergedBody === null ? null : { title: mergedTitle, body: mergedBody }
}

/**
 * Saves the text of a note, merged with changes made elsewhere since `base`. If they cannot be
 * merged, the server keeps the user's version as a conflict copy (conflictId in the result).
 *
 * @param {string} id
 * @param {{title: string, body: string, baseUpdatedTime: number}} base the version the text comes from
 * @param {() => {title?: string, body?: string}} current gives the text to save, at the time it is sent
 * @param {(merged: {title: string, body: string}, base: object) => void} onMerged takes over the
 *   merged text, which current() must return from then on, and the version it is based on now
 */
export async function saveMerging(id, base, current, onMerged) {
	for (let merges = 0; ; merges++) {
		const result = await api.updateNote(id, { ...current(), baseUpdatedTime: base.baseUpdatedTime, merge: merges < MAX_MERGES })
		if (!result.changedElsewhere) return result
		const merged = mergeNote(base, current(), result.note)
		if (!merged) return api.updateNote(id, { ...current(), baseUpdatedTime: base.baseUpdatedTime })
		base = result.note
		onMerged(merged, base)
	}
}
