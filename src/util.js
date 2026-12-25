// SPDX-License-Identifier: AGPL-3.0-or-later
import { getCanonicalLocale, translate, translatePlural } from '@nextcloud/l10n'

/** Dates follow the Nextcloud user's language, not the browser's. */
const LOCALE = getCanonicalLocale()

/**
 * Translated text. Placeholder values are neither HTML-escaped nor cleaned of HTML: the result only ever
 * goes into text (Vue's {{ }}, alert, confirm, the title of a note), where "A & B" would become "A &amp; B",
 * and "List<String>" would become "List".
 */
export const t = (text, vars) => translate('joplinnc', text, vars, undefined, { escape: false, sanitize: false })

/** Like t() for texts that depend on a number, which the text gets as {n}. */
export const n = (singular, plural, count) => translatePlural('joplinnc', singular, plural, count, { n: count })

/** Joplin item ids: 32 hex characters. */
export const ITEM_ID_RE = /^[0-9a-f]{32}$/

export function formatDate(ms) {
	if (!ms) return ''
	const d = new Date(ms)
	const now = new Date()
	if (d.toDateString() === now.toDateString()) {
		return d.toLocaleTimeString(LOCALE, { hour: '2-digit', minute: '2-digit' })
	}
	return d.toLocaleDateString(LOCALE, { year: d.getFullYear() === now.getFullYear() ? undefined : 'numeric', month: 'short', day: 'numeric' })
}

export function formatDateTime(ms) {
	return ms ? new Date(ms).toLocaleString(LOCALE, { dateStyle: 'medium', timeStyle: 'short' }) : ''
}

export function formatRelative(seconds) {
	if (!seconds) return t('never')
	const diff = Math.max(0, Math.round(Date.now() / 1000 - seconds))
	if (diff < 60) return t('just now')
	if (diff < 3600) return t('{n} min ago', { n: Math.round(diff / 60) })
	return formatDateTime(seconds * 1000)
}

export function formatSize(bytes) {
	if (!bytes) return ''
	const units = ['B', 'KB', 'MB', 'GB']
	let i = 0
	let n = bytes
	while (n >= 1024 && i < units.length - 1) {
		n /= 1024
		i++
	}
	return (i ? n.toFixed(n < 10 ? 1 : 0) : n) + ' ' + units[i]
}

/** True for an uncompleted to-do whose due date has passed. */
export function isOverdue(note) {
	return note.isTodo && !note.todoCompleted && note.todoDue > 0 && note.todoDue < Date.now()
}

const TASK_RE = /^(\s*(?:[-*+]|\d+[.)])\s+\[)([ xX])(\])/
const FENCE_RE = /^\s*(```|~~~)/

/**
 * Toggles the n-th Markdown checklist item ("- [ ]" / "- [x]") outside code blocks,
 * in the same order as the checkboxes appear in the rendered note.
 *
 * @return {string|null} the new body, or null if there is no such item
 */
export function toggleTask(body, index) {
	const lines = body.split('\n')
	let fence = null
	let n = 0
	for (let i = 0; i < lines.length; i++) {
		const f = lines[i].match(FENCE_RE)
		if (f) {
			if (fence === null) fence = f[1]
			else if (f[1] === fence) fence = null
			continue
		}
		if (fence !== null) continue
		const m = lines[i].match(TASK_RE)
		if (!m) continue
		if (n++ === index) {
			lines[i] = lines[i].replace(TASK_RE, (all, a, mark, b) => a + (mark === ' ' ? 'x' : ' ') + b)
			return lines.join('\n')
		}
	}
	return null
}

/**
 * Markdown link to another note, as Joplin writes it: [Title](:/id).
 * Brackets and backslashes in the text are escaped so the link stays intact.
 *
 * @param {string} text link text
 * @param {string} id note id (32 hex characters)
 * @return {string}
 */
export function noteLink(text, id) {
	const label = (text || '').replace(/\s+/g, ' ').trim().replace(/([\\[\]])/g, '\\$1')
	return `[${label || id}](:/${id})`
}
