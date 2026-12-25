// SPDX-License-Identifier: AGPL-3.0-or-later
import { EditorSelection, EditorState } from '@codemirror/state'
import { EditorView } from '@codemirror/view'
import { describe, expect, it } from 'vitest'
import { COMMANDS } from '../../src/format.js'

/** Runs a command; "[" and "]" in the texts mark the selection, "|" the cursor. */
function run(command, marked) {
	const cursor = marked.indexOf('|')
	const selection = cursor >= 0 ? EditorSelection.single(cursor) : EditorSelection.single(marked.indexOf('«'), marked.indexOf('»') - 1)
	const view = new EditorView({ state: EditorState.create({ doc: marked.replace(/[«»|]/g, ''), selection }) })
	expect(COMMANDS[command](view)).toBe(true)
	const text = view.state.doc.toString()
	const { from, to } = view.state.selection.main
	view.destroy()
	return from === to ? text.slice(0, from) + '|' + text.slice(from) : text.slice(0, from) + '«' + text.slice(from, to) + '»' + text.slice(to)
}

describe('formatting', () => {
	it.each([
		['bold', 'a «word» here', 'a **«word»** here'],
		['bold', 'a **«word»** here', 'a «word» here'],
		['bold', 'a «**word**» here', 'a «word» here'],
		['bold', 'a wo|rd here', 'a **wo|rd** here'],
		['bold', 'a **wo|rd** here', 'a wo|rd here'],
		['bold', 'a | b', 'a **|** b'],
		['bold', 'a **|** b', 'a | b'],
		['italic', 'a «word» here', 'a *«word»* here'],
		['italic', 'a **«word»** here', 'a ***«word»*** here'],
		['italic', 'a ***«word»*** here', 'a **«word»** here'],
		['bold', 'a ***«word»*** here', 'a *«word»* here'],
		['strikethrough', '«x»', '~~«x»~~'],
		['code', '«x»', '`«x»`'],
	])('%s: %s → %s', (command, before, after) => expect(run(command, before)).toBe(after))

	it.each([
		['bullet', 'wo|rd', '- wo|rd'],
		['bullet', '|', '- |'],
		['bullet', '- wo|rd', 'wo|rd'],
		['bullet', '«a\n\n  b»', '- «a\n\n  - b»'],
		['number', '«a\nb\nc»', '1. «a\n2. b\n3. c»'],
		['number', '«- a\n- [x] b»', '«1. a\n2. b»'],
		['number', '«1. a\n2. b»', '«a\nb»'],
		['check', '- it|em', '- [ ] it|em'],
		['check', '- [x] it|em', 'it|em'],
		['bullet', '- [ ] it|em', '- it|em'],
		['quote', '«- a\nb»', '> «- a\n> b»'],
		['quote', '> - a|', '- a|'],
		['heading', 'Ti|tle', '# Ti|tle'],
		['heading', '# Ti|tle', '## Ti|tle'],
		['heading', '### Ti|tle', 'Ti|tle'],
	])('%s: %j → %j', (command, before, after) => expect(run(command, before)).toBe(after))

	it.each([
		['link', 'see «this» page', 'see [this](|) page'],
		['link', 'see «https://example.com/a» page', 'see [|](https://example.com/a) page'],
		['link', 'see |', 'see [|]()'],
		['codeBlock', '«let a»', '```\n«let a»\n```\n'],
		['codeBlock', 'text|', 'text\n\n```\n|\n```\n'],
		['rule', 'text\n|', 'text\n\n---\n\n|'],
	])('%s: %j → %j', (command, before, after) => expect(run(command, before)).toBe(after))

	it('inserts a table with the cursor in its first cell', () => {
		const view = new EditorView({ state: EditorState.create({ doc: '' }) })
		COMMANDS.table(view)
		expect(view.state.doc.toString()).toBe('|  |  |\n| --- | --- |\n|  |  |\n')
		expect(view.state.selection.main.head).toBe(2)
		view.destroy()
	})
})
