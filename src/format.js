// SPDX-License-Identifier: AGPL-3.0-or-later
// Formatting commands of the Markdown editor, for the toolbar and the keyboard (loaded with the editor).
import { EditorSelection } from '@codemirror/state'

/** Puts a mark around the selection or the word at the cursor, or takes it away again. */
const wrap = (mark) => (view) => {
	const { state } = view
	const size = mark.length
	// "*" next to another "*" belongs to bold text ("**"), not to italic text; in "***" there are both.
	const isMark = (from, to) => {
		if (state.sliceDoc(from, to) !== mark) return false
		if (mark !== '*') return true
		let run = 1
		for (let i = from - 1; i >= 0 && state.sliceDoc(i, i + 1) === '*'; i--) run++
		for (let i = to; state.sliceDoc(i, i + 1) === '*'; i++) run++
		return run % 2 === 1
	}
	view.dispatch(state.update(state.changeByRange((range) => {
		let { from, to } = range.empty ? (state.wordAt(range.head) || range) : range
		// The marks can be part of the selection.
		if (to - from >= 2 * size && isMark(from, from + size) && isMark(to - size, to)) {
			from += size
			to -= size
		}
		if (from >= size && isMark(from - size, from) && isMark(to, to + size)) {
			const moved = (pos) => Math.min(Math.max(pos, from), to) - size
			return {
				changes: [{ from: from - size, to: from }, { from: to, to: to + size }],
				range: EditorSelection.range(moved(range.anchor), moved(range.head)),
			}
		}
		return {
			changes: [{ from, insert: mark }, { from: to, insert: mark }],
			range: range.empty
				? EditorSelection.cursor(range.head + size)
				: EditorSelection.range(range.anchor + size, range.head + size),
		}
	}), { scrollIntoView: true, userEvent: 'input' }))
	return true
}

const PREFIXES = {
	bullet: { is: /^[-*+] (?!\[[ xX]\] )/, make: () => '- ' },
	number: { is: /^\d+[.)] /, make: (i) => `${i + 1}. ` },
	check: { is: /^[-*+] \[[ xX]\] /, make: () => '- [ ] ' },
	quote: { is: /^> /, make: () => '> ' },
}
const LIST_MARK = /^(?:[-*+] \[[ xX]\] |[-*+] |\d+[.)] )/

/** Changes the beginning of every selected line. $change gets the line without indentation and its number. */
const changeLines = (view, change) => {
	const { state } = view
	const { from, to } = state.selection.main
	const first = state.doc.lineAt(from).number
	const last = state.doc.lineAt(to).number
	const lines = []
	for (let n = first; n <= last; n++) {
		const line = state.doc.line(n)
		// Empty lines between others stay empty; a single one gets the mark.
		if (line.text.trim() !== '' || first === last) lines.push(line)
	}
	const changes = change(lines.map((line) => {
		const indent = /^\s*/.exec(line.text)[0].length
		return { at: line.from + indent, text: line.text.slice(indent) }
	}))
	view.dispatch(state.update({
		changes,
		// A mark inserted at the cursor goes in front of it.
		selection: from === to ? EditorSelection.cursor(state.changes(changes).mapPos(to, 1)) : undefined,
		scrollIntoView: true,
		userEvent: 'input',
	}))
	return true
}

/** Makes the selected lines a list or a quote, or plain lines again if all of them are one already. */
const prefix = (kind) => (view) => changeLines(view, (lines) => {
	const { is, make } = PREFIXES[kind]
	const remove = lines.every(({ text }) => is.test(text))
	return lines.map(({ at, text }, i) => {
		const old = (kind === 'quote' ? (remove ? is : /^/) : LIST_MARK).exec(text)?.[0].length ?? 0
		return { from: at, to: at + old, insert: remove ? '' : make(i) }
	})
})

/** Heading levels in turn: none, #, ##, ###, none. */
const heading = (view) => changeLines(view, (lines) => {
	const level = /^(#{1,6}) /.exec(lines[0]?.text)?.[1].length ?? 0
	const next = level >= 3 ? 0 : level + 1
	return lines.map(({ at, text }) => ({
		from: at,
		to: at + (/^#{1,6} /.exec(text)?.[0].length ?? 0),
		insert: next ? '#'.repeat(next) + ' ' : '',
	}))
})

/** Makes the selection a link, with the address to be typed next; or a selected address, with its text. */
const link = (view) => {
	const { state } = view
	view.dispatch(state.update(state.changeByRange(({ from, to }) => {
		const text = state.sliceDoc(from, to)
		const isUrl = /^(https?:\/\/|mailto:)\S+$/i.test(text)
		return {
			changes: { from, to, insert: isUrl ? `[](${text})` : `[${text}]()` },
			range: EditorSelection.cursor(isUrl || !text ? from + 1 : to + 3),
		}
	}), { scrollIntoView: true, userEvent: 'input' }))
	return true
}

/** Inserts something that begins on a line of its own, around the selection. */
const block = (start, end = '') => (view) => {
	const { state } = view
	const { from, to } = state.selection.main
	const line = state.doc.lineAt(from)
	const afterText = state.sliceDoc(line.from, from).trim() !== ''
	const belowText = line.number > 1 && state.doc.line(line.number - 1).text.trim() !== ''
	const before = (afterText ? '\n\n' : (belowText ? '\n' : '')) + start
	view.dispatch({
		changes: [{ from, insert: before }, { from: to, insert: end }],
		selection: EditorSelection.range(from + before.length, to + before.length),
		scrollIntoView: true,
		userEvent: 'input',
	})
	return true
}

export const COMMANDS = {
	bold: wrap('**'),
	italic: wrap('*'),
	strikethrough: wrap('~~'),
	code: wrap('`'),
	heading,
	bullet: prefix('bullet'),
	number: prefix('number'),
	check: prefix('check'),
	quote: prefix('quote'),
	link,
	codeBlock: block('```\n', '\n```\n'),
	table: block('| ', ' |  |\n| --- | --- |\n|  |  |\n'),
	rule: block('---\n\n'),
}
