// SPDX-License-Identifier: AGPL-3.0-or-later
import DiffMatchPatch from 'diff-match-patch'
import { describe, expect, it } from 'vitest'
import { applyTextPatch, buildVersions, createTextPatch, revisionFor } from '../../src/revisions.js'

const rev = (id, parentId, from, to, time, extra = {}) => ({
	id, parentId, itemUpdatedTime: time, updatedTime: time,
	titleDiff: createTextPatch(from.title, to.title), bodyDiff: createTextPatch(from.body, to.body),
	metadataDiff: '{"new":{},"deleted":[]}', encrypted: false, ...extra,
})
const empty = { title: '', body: '' }
const v1 = { title: 'Shopping list', body: '# Groceries\n\n- [ ] Brot' }
const v2 = { title: 'Shopping list', body: '# Groceries\n\n- [x] Brot\n- [ ] Käse 🧀' }
const v3 = { title: 'Einkaufsliste', body: '# Groceries\n\n- [x] Brot\n- [ ] Käse 🧀\n- [ ] Milch' }

describe('text patches', () => {
	it('uses the same JSON format as Joplin', () => {
		// Same text as in tests/fixtures/items/revision.md
		expect(createTextPatch('', 'Shopping list')).toBe('[{"diffs":[[1,"Shopping list"]],"start1":0,"start2":0,"length1":0,"length2":13}]')
	})
	it('applies empty and legacy patches', () => {
		expect(applyTextPatch('abc', '')).toBe('abc')
		expect(applyTextPatch('abc', '[]')).toBe('abc')
		const dmp = new DiffMatchPatch()
		const legacy = dmp.patch_toText(dmp.patch_make('hello world', 'hello there world'))
		expect(legacy.startsWith('@@')).toBe(true)
		expect(applyTextPatch('hello world', legacy)).toBe('hello there world')
	})
})

describe('buildVersions', () => {
	it('rebuilds each version from its parent chain', () => {
		const versions = buildVersions([rev('r1', '', empty, v1, 1), rev('r2', 'r1', v1, v2, 2), rev('r3', 'r2', v2, v3, 3)])
		expect(versions.map((v) => [v.title, v.body])).toEqual([[v1.title, v1.body], [v2.title, v2.body], [v3.title, v3.body]])
	})
	it('starts from empty when the parent is missing (removed by the history limit)', () => {
		const versions = buildVersions([rev('r2', 'gone', empty, v2, 2)])
		expect(versions[0].body).toBe(v2.body)
	})
	it('marks encrypted revisions and their descendants', () => {
		const versions = buildVersions([rev('r1', '', empty, v1, 1, { encrypted: true }), rev('r2', 'r1', v1, v2, 2)])
		expect(versions.map((v) => v.encrypted)).toEqual([true, true])
	})
})

describe('revisionFor', () => {
	const revisions = [rev('r1', '', empty, v1, 1), rev('r2', 'r1', v1, v2, 2)]
	it('diffs the current note against the newest revision', () => {
		const data = revisionFor({ ...v3, baseUpdatedTime: 99 }, revisions)
		expect(data.parentId).toBe('r2')
		expect(data.baseUpdatedTime).toBe(99)
		const all = buildVersions([...revisions, { id: 'r3', parentId: data.parentId, itemUpdatedTime: 3, titleDiff: data.titleDiff, bodyDiff: data.bodyDiff, encrypted: false }])
		expect(all[2].title).toBe(v3.title)
		expect(all[2].body).toBe(v3.body)
	})
	it('is null when the newest revision already has this text', () => {
		expect(revisionFor({ ...v2, baseUpdatedTime: 2 }, revisions)).toBeNull()
	})
	it('starts a history for a note without revisions', () => {
		const data = revisionFor({ ...v1, baseUpdatedTime: 1 }, [])
		expect(data.parentId).toBe('')
		expect(applyTextPatch('', data.bodyDiff)).toBe(v1.body)
	})
})
