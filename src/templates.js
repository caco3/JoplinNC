// SPDX-License-Identifier: AGPL-3.0-or-later
/**
 * Note templates, compatible with the Joplin plugin "Note Templates": notes with the tag "template",
 * optionally with a front matter that sets the title and tags of the new note.
 */
import { getCanonicalLocale } from '@nextcloud/l10n'

export const TEMPLATE_TAG = 'template'

const pad = (number) => String(number).padStart(2, '0')

/** Number of the ISO week. */
function week(date) {
	const thursday = new Date(date.getFullYear(), date.getMonth(), date.getDate() + 3 - (date.getDay() + 6) % 7)
	const first = new Date(thursday.getFullYear(), 0, 4)
	return 1 + Math.round(((thursday - first) / 86400000 - 3 + (first.getDay() + 6) % 7) / 7)
}

/** The parts of moment's date formats that make sense in a note, e.g. "dddd, D. MMMM YYYY [um] HH:mm". */
export function formatPattern(date, pattern, locale = getCanonicalLocale()) {
	const name = (options) => date.toLocaleDateString(locale, options)
	const hour12 = date.getHours() % 12 || 12
	const parts = {
		YYYY: () => String(date.getFullYear()),
		YY: () => pad(date.getFullYear() % 100),
		MMMM: () => name({ month: 'long' }),
		MMM: () => name({ month: 'short' }),
		MM: () => pad(date.getMonth() + 1),
		M: () => String(date.getMonth() + 1),
		DD: () => pad(date.getDate()),
		D: () => String(date.getDate()),
		dddd: () => name({ weekday: 'long' }),
		ddd: () => name({ weekday: 'short' }),
		WW: () => pad(week(date)),
		W: () => String(week(date)),
		HH: () => pad(date.getHours()),
		H: () => String(date.getHours()),
		hh: () => pad(hour12),
		h: () => String(hour12),
		mm: () => pad(date.getMinutes()),
		m: () => String(date.getMinutes()),
		ss: () => pad(date.getSeconds()),
		s: () => String(date.getSeconds()),
		A: () => (date.getHours() < 12 ? 'AM' : 'PM'),
		a: () => (date.getHours() < 12 ? 'am' : 'pm'),
	}
	return pattern.replace(/\[([^\]]*)\]|YYYY|YY|MMMM|MMM|MM|M|DD|D|dddd|ddd|WW|W|HH|H|hh|h|mm|m|ss|s|A|a/g,
		(part, literal) => literal ?? parts[part]())
}

/** Replaces the variables of the plugin that need no input; others stay as they are. */
export function fillVariables(text, now = new Date(), locale = getCanonicalLocale()) {
	const day = (date) => date.toLocaleDateString(locale, { year: 'numeric', month: '2-digit', day: '2-digit' })
	const time = now.toLocaleTimeString(locale, { hour: '2-digit', minute: '2-digit' })
	const daysAgo = (days) => new Date(now.getFullYear(), now.getMonth(), now.getDate() - days)
	const values = {
		date: day(now),
		time,
		datetime: `${day(now)} ${time}`,
		bowm: day(daysAgo((now.getDay() + 6) % 7)),
		bows: day(daysAgo(now.getDay())),
	}
	return text
		.replace(/\{\{#custom_datetime\}\}(.*?)\{\{\/custom_datetime\}\}/g, (_, pattern) => formatPattern(now, pattern, locale))
		.replace(/\{\{\s*(date|time|datetime|bowm|bows)\s*\}\}/g, (_, name) => values[name])
}

/**
 * The new note a template makes.
 *
 * @param {{title: string, body: string}} template
 * @param {Date} [now]
 * @param {string} [locale]
 * @return {{title: string, body: string, tags: string[]}}
 */
export function fromTemplate(template, now, locale) {
	let body = template.body.replace(/\r\n/g, '\n')
	let title = template.title
	let tags = []
	const header = /^---\n([\s\S]*?)\n---[ \t]*(?:\n|$)/.exec(body)
	// A front matter without the settings of the plugin belongs to the note.
	if (header && /^template_\w+:/m.test(header[1])) {
		const setting = (name) => (new RegExp(`^${name}:[ \\t]*(.*)$`, 'm').exec(header[1])?.[1] ?? '').trim().replace(/^(["'])(.*)\1$/, '$2')
		title = setting('template_title') || title
		tags = setting('template_tags').split(',').map((tag) => fillVariables(tag.trim(), now, locale)).filter(Boolean)
		body = body.slice(header[0].length).replace(/^\n/, '')
	}
	return { title: fillVariables(title, now, locale), body: fillVariables(body, now, locale), tags: [...new Set(tags)] }
}
