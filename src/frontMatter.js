// SPDX-License-Identifier: AGPL-3.0-or-later
/**
 * The front matter of Markdown files: written by Joplin's "MD + front matter" export, Obsidian,
 * Hugo and others. Understands the simple part of YAML they use: texts, quoted texts, blocks and lists.
 */

const ESCAPES = { 0: '\0', a: '\x07', b: '\b', t: '\t', n: '\n', v: '\v', f: '\f', r: '\r', e: '\x1B', N: '\x85', _: '\xA0', L: '\u2028', P: '\u2029' }

/** A quoted or plain text; undefined for what is not one (an open quote, a nested structure). */
function scalar(text) {
	if (/^"/.test(text)) {
		const m = /^"((?:[^"\\]|\\.)*)"\s*(?:#.*)?$/.exec(text)
		return m?.[1].replace(/\\(?:x([0-9a-fA-F]{2})|u([0-9a-fA-F]{4})|U([0-9a-fA-F]{8})|(.))/g, (all, x, u, U, char) => char
			? ESCAPES[char] ?? char
			: String.fromCodePoint(parseInt(x || u || U, 16)))
	}
	if (/^'/.test(text)) return /^'((?:[^']|'')*)'\s*(?:#.*)?$/.exec(text)?.[1].replaceAll('\'\'', '\'')
	if (/^[{&*!%@`]/.test(text)) return undefined
	return text.replace(/(^|\s)#.*$/, '').trim()
}

/** The texts in "[a, 'b, c']"; undefined if it is not closed. */
function flowList(text) {
	const inner = /^\[(.*)\]\s*(?:#.*)?$/.exec(text)?.[1]
	const items = inner?.match(/\s*(?:"(?:[^"\\]|\\.)*"|'(?:[^']|'')*'|[^,]+)/g) ?? []
	const values = items.map((item) => item.trim()).filter(Boolean).map(scalar)
	return inner === undefined || values.includes(undefined) ? undefined : values
}

/** Text after "|" or ">": lines as they are, or lines joined to paragraphs. */
function block(style, lines) {
	const indent = Math.min(...lines.filter((line) => line.trim()).map((line) => line.search(/\S/)))
	const text = lines.map((line) => line.slice(indent)).join('\n').replace(/\n+$/, '')
	return style.startsWith('|') ? text : text.replace(/\n(\n*)/g, (all, more) => more || ' ')
}

/**
 * @param {string} text of a file
 * @return {{values: Object<string, string|string[]>, body: string}|null} values by lower-case name;
 *         null without front matter, or if there is something in it that is not understood
 */
export function parseFrontMatter(text) {
	const parts = /^---[ \t]*\r?\n([^]*?\r?\n)?---[ \t]*(?:\r?\n|$)/.exec(text)
	if (!parts) return null
	const lines = (parts[1] || '').split(/\r?\n/)
	const values = {}
	for (let i = 0; i < lines.length; i++) {
		if (/^\s*(#.*)?$/.test(lines[i])) continue
		const [, name, first] = /^([^\s#:"'[{-][^:]*?)\s*:(?:\s+(.*))?$/.exec(lines[i]) ?? []
		if (!name) return null
		// Lines that belong to it: indented ones, empty ones between them, and list items.
		const more = []
		while (i + 1 < lines.length && (/^(\s+\S|-\s)/.test(lines[i + 1]) || (!lines[i + 1].trim() && /^\s+\S/.test(lines[i + 2] ?? '')))) more.push(lines[++i])
		const start = (first ?? '').trim()
		let value
		if (/^[|>][+-]?\d?[+-]?$/.test(start)) {
			value = more.length ? block(start, more) : ''
		} else if (start.startsWith('[')) {
			value = flowList([start, ...more.map((line) => line.trim())].join(' '))
		} else if (!start && more.some((line) => line.trim())) {
			const items = more.filter((line) => line.trim()).map((line) => /^\s*-\s+(.*)$/.exec(line)?.[1])
			value = items.includes(undefined) || items.some((item) => /^[^\s"'][^"']*:(\s|$)/.test(item)) ? undefined : items.map(scalar)
			if (value?.includes(undefined)) value = undefined
		} else {
			value = scalar([start, ...more.map((line) => line.trim())].join(' '))
		}
		if (value === undefined) return null
		values[name.toLowerCase()] = value
	}
	// Joplin puts an empty line after it.
	return { values, body: text.slice(parts[0].length).replace(/^[ \t]*\r?\n/, '') }
}
