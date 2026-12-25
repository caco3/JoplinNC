// SPDX-License-Identifier: AGPL-3.0-or-later
import { beforeEach, describe, expect, it, vi } from 'vitest'

const api = { updateNote: vi.fn() }
vi.mock('../../src/api.js', () => ({ api }))
const { mergeNote, mergeText, saveMerging, textChanges } = await import('../../src/merge.js')

const text = (...lines) => lines.join('\n')

describe('mergeText', () => {
	it.each([
		['different lines', 'one\ntwo\nthree', 'ONE\ntwo\nthree', 'one\ntwo\nTHREE', 'ONE\ntwo\nTHREE'],
		['only here', 'a\nb', 'a\nB', 'a\nb', 'a\nB'],
		['only there', 'a\nb', 'a\nb', 'a\nB', 'a\nB'],
		['the same change', 'a\nb\nc', 'a\nB\nc', 'a\nB\nc', 'a\nB\nc'],
		['the same change and another one', 'a\nb\nc\nd', 'a\nB\nc\nd', 'a\nB\nc\nD', 'a\nB\nc\nD'],
		['added at both ends', 'middle', 'middle\nend', 'start\nmiddle', 'start\nmiddle\nend'],
		['added at both ends of two lines', 'one\ntwo', 'one\ntwo\nend', 'start\none\ntwo', 'start\none\ntwo\nend'],
		['deleted here, changed there', 'a\nb\nc\nd', 'a\nc\nd', 'a\nb\nc\nD', 'a\nc\nD'],
		['whitespace is kept', 'Alpha  \nBeta\n\nGamma', 'Alpha  \nBeta X\n\nGamma', 'Alpha  \nBeta\n\nGamma Y', 'Alpha  \nBeta X\n\nGamma Y'],
		['Windows line endings', 'A \r\nB\r\n\r\nC', 'A \nB x\n\nC', 'A \r\nB\r\n\r\nC y', 'A \nB x\n\nC y'],
		['equal lines apart', 'x\nhello\nx', 'x local\nhello\nx', 'x\nhello\nx remote', 'x local\nhello\nx remote'],
		['equal lines far from the changes', '0\n1\n2\ns\ns\n3\n4\n5', '0 X\n1\n2\ns\ns\n3\n4\n5', '0\n1\n2\ns\ns\n3\n4\n5 Y', '0 X\n1\n2\ns\ns\n3\n4\n5 Y'],
		['the last line break', 'a\nb\n', 'a\nb\nc\n', 'A\nb\n', 'A\nb\nc\n'],
	])('merges %s', (_name, base, mine, theirs, expected) => {
		expect(mergeText(base, mine, theirs)).toBe(expected)
		expect(mergeText(base, theirs, mine), 'the other way round').toBe(expected)
	})

	it.each([
		['the same line', 'one\ntwo\nthree', 'one\nMINE\nthree', 'one\nTHEIRS\nthree'],
		['different words of a line', 'the quick fox', 'the slow fox', 'the quick dog'],
		['neighbouring lines', 'a\nb\nc', 'A\nb\nc', 'a\nB\nc'],
		['both added at the same place', 'x', 'A\nx', 'B\nx'],
		['deleted here, changed there', 'a\nb\nc', 'a\nc', 'a\nB\nc'],
		['equal lines, both ends', 'x\nx\nx', 'A\nx\nx\nx', 'x\nx\nx\nA'],
		['equal lines, before and between', 'x\nx', 'A\nx\nx', 'x\nA\nx'],
		['equal lines, changed', '- todo\n- todo\n- done', '- TODO1\n- todo\n- done', '- todo\n- todo\n- DONE'],
		['equal lines at the end', 'a\nb\nc\nx\nx', 'a local\nb\nc\nx\nx', 'a\nb\nc\nx\nx\nnew'],
	])('does not merge %s', (_name, base, mine, theirs) => {
		expect(mergeText(base, mine, theirs)).toBeNull()
		expect(mergeText(base, theirs, mine)).toBeNull()
	})

	it('does not try with huge texts', () => {
		const base = Array.from({ length: 12000 }, (_, i) => 'line ' + i).join('\n')
		expect(mergeText(base, 'x\n' + base, base + '\nx')).toBeNull()
	})

	it('never loses a line that one side added, nor keeps one that a side deleted', () => {
		let seed = 1
		const random = (n) => (seed = (seed * 48271) % 2147483647) % n
		let mergedCount = 0
		for (let round = 0; round < 500; round++) {
			const base = Array.from({ length: 3 + random(12) }, (_, i) => `line ${i}`)
			const edit = (name) => {
				const lines = [...base]
				const added = []
				const deleted = []
				for (let i = 0; i <= random(2); i++) {
					const at = random(lines.length)
					const old = random(2) ? lines.splice(at, 1) : []
					if (old[0]?.startsWith('line')) deleted.push(old[0])
					if (random(3)) {
						added.push(`${name} ${round} ${i}`)
						lines.splice(at, 0, added.at(-1))
					}
				}
				return { lines, added: added.filter((l) => lines.includes(l)), deleted }
			}
			const mine = edit('mine')
			const theirs = edit('theirs')
			const merged = mergeText(text(...base), text(...mine.lines), text(...theirs.lines))?.split('\n')
			if (!merged) continue
			mergedCount++
			const expected = new Set([...base.filter((l) => !mine.deleted.includes(l) && !theirs.deleted.includes(l)), ...mine.added, ...theirs.added])
			expect(new Set(merged.filter(Boolean)), JSON.stringify({ base, mine: mine.lines, theirs: theirs.lines })).toEqual(expected)
			expect(merged.filter(Boolean)).toHaveLength(expected.size)
		}
		expect(mergedCount).toBeGreaterThan(100)
	})
})

describe('mergeNote', () => {
	const base = { title: 'T', body: 'a\nb\nc' }

	it('merges title and body on their own', () => {
		expect(mergeNote(base, { title: 'Mine', body: 'a\nb\nc' }, { title: 'T', body: 'a\nb\nC' })).toEqual({ title: 'Mine', body: 'a\nb\nC' })
		expect(mergeNote(base, { title: 'T', body: 'A\nb\nc' }, { title: 'Theirs', body: 'a\nb\nc' })).toEqual({ title: 'Theirs', body: 'A\nb\nc' })
		expect(mergeNote(base, { body: 'A\nb\nc' }, { title: 'Theirs', body: 'a\nb\nc' })).toEqual({ title: 'Theirs', body: 'A\nb\nc' })
	})

	it('does not merge two new titles', () => {
		expect(mergeNote(base, { title: 'Mine' }, { title: 'Theirs', body: base.body })).toBeNull()
		expect(mergeNote(base, { title: 'Same' }, { title: 'Same', body: base.body })).toEqual({ title: 'Same', body: base.body })
	})
})

describe('textChanges', () => {
	it.each([['', 'abc'], ['abc', ''], ['one two', 'one 2 two!'], ['a\nb', 'a\nX\nb'], ['😀 a', '😁 b']])('leads from %j to %j', (before, after) => {
		let result = before
		for (const { from, to = from, insert = '' } of textChanges(before, after).reverse()) result = result.slice(0, from) + insert + result.slice(to)
		expect(result).toBe(after)
	})
})

describe('saveMerging', () => {
	const base = { title: 'T', body: 'a\nb\nc', baseUpdatedTime: 1 }
	const theirs = (body, baseUpdatedTime) => ({ changedElsewhere: true, note: { title: 'T', body, baseUpdatedTime } })
	let current
	const save = () => saveMerging('n1', base, () => current, (merged) => {
		current = merged
	})

	beforeEach(() => {
		api.updateNote.mockReset()
		current = { title: 'T', body: 'A\nb\nc' }
	})

	it('saves once when nothing was changed elsewhere', async () => {
		api.updateNote.mockResolvedValue({ note: { id: 'n1' } })
		expect(await save()).toEqual({ note: { id: 'n1' } })
		expect(api.updateNote.mock.calls).toEqual([['n1', { title: 'T', body: 'A\nb\nc', baseUpdatedTime: 1, merge: true }]])
	})

	it('merges and saves the merged text on top of the other version', async () => {
		api.updateNote.mockResolvedValueOnce(theirs('a\nb\nC', 5)).mockResolvedValueOnce({ note: { id: 'n1' } })
		await save()
		expect(api.updateNote.mock.calls[1]).toEqual(['n1', { title: 'T', body: 'A\nb\nC', baseUpdatedTime: 5, merge: true }])
	})

	it('has the server make a conflict copy when the texts cannot be merged', async () => {
		api.updateNote.mockResolvedValueOnce(theirs('X\nb\nc', 5)).mockResolvedValueOnce({ conflictId: 'c' })
		expect(await save()).toEqual({ conflictId: 'c' })
		expect(api.updateNote.mock.calls[1]).toEqual(['n1', { title: 'T', body: 'A\nb\nc', baseUpdatedTime: 1 }])
	})

	it('gives up when the note keeps changing', async () => {
		let time = 5
		api.updateNote.mockImplementation(async (id, { merge }) => merge ? theirs('a\nb\nC' + time, time++) : { conflictId: 'c' })
		api.updateNote.mockImplementationOnce(async () => theirs('a\nb\nC', time++))
		await expect(save()).resolves.toEqual({ conflictId: 'c' })
		expect(api.updateNote.mock.calls.length).toBeLessThanOrEqual(5)
	})
})
