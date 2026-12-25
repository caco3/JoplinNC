// SPDX-License-Identifier: AGPL-3.0-or-later
import { describe, expect, it } from 'vitest'
import { formatSize, isOverdue, noteLink, t, toggleTask } from '../../src/util.js'

describe('t', () => {
	it('leaves placeholder values as they are: the result is text, not HTML', () => {
		expect(t('{title} (copy)', { title: 'Map<K, V> & <b>more</b>' })).toBe('Map<K, V> & <b>more</b> (copy)')
	})
})

describe('toggleTask', () => {
	const body = [
		'- [ ] first',
		'* [x] second',
		'```',
		'- [ ] inside a code block',
		'```',
		'1. [ ] numbered',
		'  - [X] nested',
	].join('\n')

	it('ticks the n-th checklist item', () => {
		expect(toggleTask(body, 0).split('\n')[0]).toBe('- [x] first')
	})

	it('unticks a ticked item', () => {
		expect(toggleTask(body, 1).split('\n')[1]).toBe('* [ ] second')
		expect(toggleTask(body, 3).split('\n')[6]).toBe('  - [ ] nested')
	})

	it('skips items in code blocks, like the rendered note does', () => {
		const lines = toggleTask(body, 2).split('\n')
		expect(lines[3]).toBe('- [ ] inside a code block')
		expect(lines[5]).toBe('1. [x] numbered')
	})

	it('changes nothing else', () => {
		const result = toggleTask(body, 0).split('\n')
		expect(result.slice(1)).toEqual(body.split('\n').slice(1))
	})

	it('returns null when there is no such item', () => {
		expect(toggleTask(body, 4)).toBeNull()
		expect(toggleTask('no tasks here', 0)).toBeNull()
	})
})

describe('isOverdue', () => {
	const past = Date.now() - 60_000
	it('is true for an open to-do past its due date', () => {
		expect(isOverdue({ isTodo: true, todoCompleted: 0, todoDue: past })).toBe(true)
	})
	it('is false for completed to-dos, notes and to-dos without due date', () => {
		expect(isOverdue({ isTodo: true, todoCompleted: past, todoDue: past })).toBe(false)
		expect(isOverdue({ isTodo: false, todoCompleted: 0, todoDue: past })).toBe(false)
		expect(isOverdue({ isTodo: true, todoCompleted: 0, todoDue: 0 })).toBe(false)
		expect(isOverdue({ isTodo: true, todoCompleted: 0, todoDue: Date.now() + 60_000 })).toBe(false)
	})
})

describe('formatSize', () => {
	it('formats bytes', () => {
		expect(formatSize(0)).toBe('')
		expect(formatSize(500)).toBe('500 B')
		expect(formatSize(1536)).toBe('1.5 KB')
		expect(formatSize(20 * 1024 * 1024)).toBe('20 MB')
	})
})

describe('noteLink', () => {
	const id = '0123456789abcdef0123456789abcdef'
	it('writes a Joplin note link', () => {
		expect(noteLink('Shopping list', id)).toBe(`[Shopping list](:/${id})`)
	})
	it('escapes brackets and backslashes', () => {
		expect(noteLink('a [b] c\\d', id)).toBe(`[a \\[b\\] c\\\\d](:/${id})`)
	})
	it('falls back to the id and folds line breaks', () => {
		expect(noteLink('  ', id)).toBe(`[${id}](:/${id})`)
		expect(noteLink('one\ntwo', id)).toBe(`[one two](:/${id})`)
	})
})
