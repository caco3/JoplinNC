// SPDX-License-Identifier: AGPL-3.0-or-later
import { describe, expect, it } from 'vitest'
import { parseFrontMatter } from '../../src/frontMatter.js'

const values = (header) => parseFrontMatter(`---\n${header}\n---\n\nText`)?.values

describe('parseFrontMatter', () => {
	it('reads what Joplin writes', () => {
		expect(parseFrontMatter('---\ntitle: Milk and bread\nupdated: 2023-11-14 22:13:20Z\nlatitude: -7.5\ncompleted?: no\ntags:\n  - one\n  - "two: three"\n---\n\nText\n\n---\nmore')).toEqual({
			values: { title: 'Milk and bread', updated: '2023-11-14 22:13:20Z', latitude: '-7.5', 'completed?': 'no', tags: ['one', 'two: three'] },
			body: 'Text\n\n---\nmore',
		})
	})

	it.each([
		['title: "a \\"b\\" \\u00e4 \\x41 \\U0001F44B \\\\"', 'a "b" ä A 👋 \\'],
		['title: \'it\'\'s: fine\' # comment', 'it\'s: fine'],
		['title: plain # comment', 'plain'],
		['title: C# and a:b', 'C# and a:b'],
		['title: https://example.com/#a', 'https://example.com/#a'],
		['title: >-\n  a long title\n  in two lines\n\n  and a paragraph', 'a long title in two lines\nand a paragraph'],
		['title: |\n  one\n    two\n', 'one\n  two'],
		['title: a long\n  title', 'a long title'],
		['Title:', ''],
		['title: ""', ''],
	])('text: %s', (header, title) => {
		expect(values(header)).toEqual({ title })
	})

	it.each([
		['tags: [a, "b, c", \'d\']', ['a', 'b, c', 'd']],
		['tags: [a,\n  b]', ['a', 'b']],
		['tags: []', []],
		['tags:\n- a\n- b # x', ['a', 'b']],
		['tags:\n    - a\n\n    - https://b.example', ['a', 'https://b.example']],
	])('list: %s', (header, tags) => {
		expect(values(header)).toEqual({ tags })
	})

	it('has a body right after the header, too, and Windows line ends', () => {
		expect(parseFrontMatter('---\ntitle: a\n---\nText').body).toBe('Text')
		expect(parseFrontMatter('---\r\ntitle: a\r\n---\r\n\r\nText\r\n')).toEqual({ values: { title: 'a' }, body: 'Text\r\n' })
		expect(parseFrontMatter('---\n---\nText')).toEqual({ values: {}, body: 'Text' })
	})

	it.each([
		['no front matter', 'Text\n---\na: b\n---'],
		['never closed', '---\ntitle: a\n\nText'],
		['a rule, then text', '---\nJust some words\n---\nText'],
		['nested', '---\nauthor:\n  name: Eve\n---\n'],
		['list of objects', '---\nauthor:\n  - name: Eve\n---\n'],
		['open quote', '---\ntitle: "a\n---\n'],
		['object', '---\na: {b: c}\n---\n'],
	])('is null: %s', (name, text) => {
		expect(parseFrontMatter(text)).toBeNull()
	})
})
