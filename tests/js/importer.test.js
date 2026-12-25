// SPDX-License-Identifier: AGPL-3.0-or-later
import { beforeEach, describe, expect, it, vi } from 'vitest'

const archives = new Map()
vi.mock('../../src/archive.js', () => ({
	readArchive: async (file) => {
		if (file.name.startsWith('secret')) throw Object.assign(new Error('Password-protected ZIP file'), { password: true })
		if (!archives.has(file.name)) throw new Error('damaged')
		return Object.entries(archives.get(file.name)).map(([name, content]) => ({
			name,
			read: async () => {
				if (content === null) throw new Error('damaged')
				return new Blob([content])
			},
		}))
	},
}))
vi.mock('../../src/api.js', () => ({ api: {} }))

const { noteFromFile, parseItem, readImport, runImport } = await import('../../src/importer.js')

const id = (c) => c.repeat(32)
const item = (type, itemId, { title, body, ...props } = {}) => [
	...title === undefined ? [] : [title, ''],
	...body ? [body, ''] : [],
	`id: ${itemId}`,
	...Object.entries(props).map(([key, value]) => `${key}: ${value}`),
	`type_: ${type}`,
].join('\n')

const read = async (files) => {
	archives.clear()
	for (const [name, content] of Object.entries(files)) if (typeof content === 'object') archives.set(name, content)
	return readImport(Object.entries(files).map(([name, content]) => new File([typeof content === 'object' ? '' : content], name, { lastModified: 5000 })))
}
const byTitle = (data, title) => data.notes.find((note) => note.title === title)

/** A server that remembers what it is asked to create. */
function server(overrides = {}) {
	let next = 0
	const created = { folders: [], files: [], notes: [], requests: 0 }
	return {
		created,
		createFolder: vi.fn(async (title, parent, icon) => {
			created.folders.push({ id: `folder${++next}`, title, parent, icon })
			return { id: `folder${next}` }
		}),
		uploadResource: vi.fn(async (file, title) => {
			created.files.push({ name: file.name, type: file.type, title, text: await file.text() })
			return { resource: { id: String(++next).padStart(32, 'f') } }
		}),
		importNotes: vi.fn(async (notes) => {
			created.requests++
			created.notes.push(...notes)
			return { done: notes.map((note) => note.id), failed: [] }
		}),
		...overrides,
	}
}
const failure = (status, message = 'Failed') => Object.assign(new Error(message), { status })

describe('parseItem', () => {
	it('reads what Joplin writes', () => {
		expect(parseItem(`Title\n\nText: a\n\nmore\n\nid: ${id('A')}\nauthor: a\\nb \\\\n\nsource_url: https://example.com\nempty: \ntype_: 1`)).toEqual({
			id: id('a'), title: 'Title', body: 'Text: a\n\nmore', author: 'a\nb \\n', source_url: 'https://example.com', empty: '', type_: '1',
		})
		expect(parseItem(item(1, id('a'), { title: 'Only a title' }))).toMatchObject({ title: 'Only a title', body: '' })
		expect(parseItem(item(6, id('a'), { note_id: id('b') }))).toMatchObject({ note_id: id('b'), title: '' })
	})

	it('is null for anything else', () => {
		expect(parseItem('# Some text')).toBeNull()
		expect(parseItem(`id: ${id('a')}`)).toBeNull()
		expect(parseItem('id: 1\ntype_: 1')).toBeNull()
		expect(parseItem('')).toBeNull()
	})
})

describe('readImport: JEX', () => {
	it('reads notebooks, notes, tags and attachments', async () => {
		const data = await read({
			'Backup.jex': {
				[id('1') + '.md']: item(2, id('1'), { title: 'Work', parent_id: '', icon: '{"emoji":"📁"}' }),
				[id('2') + '.md']: item(2, id('2'), { title: 'Projects', parent_id: id('1') }),
				[id('a') + '.md']: item(1, id('a'), {
					title: 'Plan', body: `![](:/${id('e')})`, parent_id: id('2'), user_created_time: '2020-01-01T00:00:00.000Z', user_updated_time: '2021-01-01T00:00:00.500Z',
					is_todo: 1, todo_due: 1700000000000, todo_completed: 1600000000000, source_url: 'https://example.com', author: 'Eve', latitude: '46.50000000', longitude: '0.00000000', altitude: '0.0000', markup_language: 2,
				}),
				[id('b') + '.md']: item(1, id('b'), { title: 'Orphan', body: 'x', parent_id: id('9') }),
				[id('c') + '.md']: item(5, id('c'), { title: 'red' }),
				[id('d') + '.md']: item(6, id('d'), { note_id: id('a'), tag_id: id('c') }),
				[id('e') + '.md']: item(4, id('e'), { title: 'photo', mime: 'image/png', file_extension: 'png' }),
				[`resources/${id('e')}.png`]: 'PNG',
			},
		})
		expect(data.title).toBe('Backup')
		expect(data.folders).toEqual([{ key: id('1'), parent: '', title: 'Work', icon: '{"emoji":"📁"}' }, { key: id('2'), parent: id('1'), title: 'Projects', icon: '' }])
		expect(byTitle(data, 'Plan')).toEqual({
			id: id('a'), folder: id('2'), title: 'Plan', body: `![](:/${id('e')})`, isTodo: true, todoDue: 1700000000000, tags: ['red'],
			properties: {
				createdTime: Date.UTC(2020, 0), updatedTime: Date.UTC(2021, 0) + 500, todoCompleted: 1600000000000, sourceUrl: 'https://example.com', author: 'Eve',
				latitude: 46.5, longitude: 0, altitude: 0, markupLanguage: 2,
			},
		})
		expect(byTitle(data, 'Orphan').folder).toBe('')
		expect(data.files.get(id('e'))).toMatchObject({ name: 'photo.png', title: 'photo', mime: 'image/png' })
		expect(data.problems).toEqual([])
	})

	it('keeps files apart that have the same items', async () => {
		const file = (text) => ({
			[id('1') + '.md']: item(2, id('1'), { title: 'Top' }),
			[id('2') + '.md']: item(2, id('2'), { title: 'Sub', parent_id: id('1') }),
			[id('a') + '.md']: item(1, id('a'), { title: text, body: `![](:/${id('E')}) [b](:/${id('b')}) [c](:/${id('c')})`, parent_id: id('2') }),
			[id('b') + '.md']: item(1, id('b'), { title: 'b', parent_id: id('1') }),
			[id('d') + '.md']: item(5, id('d'), { title: `tag ${text}` }),
			[id('f') + '.md']: item(6, id('f'), { note_id: id('a'), tag_id: id('d') }),
			[id('e') + '.md']: item(4, id('e'), { title: text, file_extension: 'png' }),
			[`resources/${id('e')}.png`]: text,
		})
		const data = await read({ 'old.jex': file('old'), 'new.jex': file('new') })
		expect(data.folders.map((folder) => folder.title)).toEqual(['Top', 'Sub', 'Top', 'Sub'])
		expect(new Set(data.folders.map((folder) => folder.key)).size).toBe(4)
		for (const [text, top, sub] of [['old', ...data.folders], ['new', ...data.folders.slice(2)]]) {
			const note = byTitle(data, text)
			expect([sub.parent, note.folder, note.tags]).toEqual([top.key, sub.key, [`tag ${text}`]])
			const [picture, other, elsewhere] = [...note.body.matchAll(/:\/([0-9a-f]{32})/gi)].map(([, linked]) => linked.toLowerCase())
			expect(await (await data.files.get(picture).read()).text()).toBe(text)
			expect(data.notes.find((one) => one.id === other)).toMatchObject({ title: 'b', folder: top.key })
			expect(elsewhere).toBe(id('c'))
		}
		expect(new Set(data.notes.map((note) => note.id)).size).toBe(4)
	})

	it('says when the content of an attachment is missing', async () => {
		const data = await read({ 'a.jex': { [id('a') + '.md']: item(1, id('a'), { title: 'a', body: `![](:/${id('e')})` }), [id('e') + '.md']: item(4, id('e'), { title: 'photo.png' }) } })
		expect(data.problems).toEqual(['The content of the attachment photo.png is missing.'])
	})

	it('leaves out the trash and conflicts, and says what it cannot read', async () => {
		const data = await read({
			'a.jex': {
				[id('a') + '.md']: item(1, id('a'), { title: 'Trashed', deleted_time: 5 }),
				[id('b') + '.md']: item(1, id('b'), { title: 'Conflict', is_conflict: 1 }),
				[id('c') + '.md']: item(1, id('c'), { title: 'Locked', body: 'cipher', is_locked: 1 }),
				[id('d') + '.md']: 'broken',
				[id('e') + '.md']: item(13, id('e')),
				'not-exported.txt': 'Attachment …',
			},
		})
		expect(data.notes).toEqual([])
		expect(data.problems).toEqual([
			`${id('d')}.md cannot be read: it is damaged or in another format.`,
			'The file is incomplete: something was missing when it was exported.',
			'Not imported because it is locked or encrypted: Locked',
		])
	})
})

describe('readImport: Markdown', () => {
	it('reads a ZIP archive with notebooks, links and attachments', async () => {
		const data = await read({
			'Vault.zip': {
				'Work/Plan (1).md': '---\ntitle: The plan\ntags:\n  - red\n---\n\n![p](../_resources/a%20b.png "t") ![q](<../_resources/a b.png>) [n](Sub/Next.md#part) [w](https://example.com/Next.md) <img src="../_resources/a b.png"> [x](missing.md) [y](#here)',
				'Work/Sub/Next.md': '[back](../Plan%20%281%29.md) [back](../Plan (1).md) [root](/Top.md)',
				'Work/_folder.yml': 'icon:\n  type: emoji\n  emoji: 📁\n',
				'Top.md': 'x',
				'_resources/a b.png': 'PNG',
				'_resources/page.html': '<p>',
				'.obsidian/app.json': '{}',
				'Work/.DS_Store': 'x',
				'__MACOSX/Work/x.md': 'x',
				'Empty/picture.jpg': 'JPG',
			},
		})
		expect(data.title).toBe('Vault')
		expect(data.folders).toEqual([{ key: 'Work', parent: '', title: 'Work', icon: '{"type":1,"emoji":"📁","name":"","dataUrl":""}' }, { key: 'Work/Sub', parent: 'Work', title: 'Sub', icon: '' }])
		expect(data.notes.map((note) => [note.folder, note.title])).toEqual([['Work', 'The plan'], ['Work/Sub', 'Next'], ['', 'Top']])
		const [picture] = [...data.files].find(([, file]) => file.name === 'a b.png')
		expect([...data.files.values()].map((file) => [file.name, file.mime])).toEqual([['a b.png', 'image/png']])
		expect(data.problems).toEqual(['Not imported because no note links to it: page.html, picture.jpg'])
		const [plan, next, top] = data.notes
		expect(plan.body).toBe(`![p](:/${picture} "t") ![q](:/${picture}) [n](:/${next.id}#part) [w](https://example.com/Next.md) <img src=":/${picture}"> [x](missing.md) [y](#here)`)
		expect(plan.tags).toEqual(['red'])
		expect(next.body).toBe(`[back](:/${plan.id}) [back](../Plan (1).md) [root](:/${top.id})`)
	})

	it('finds files whose names have accents in another form (macOS)', async () => {
		const data = await read({ 'a.zip': { ['Übung.md'.normalize('NFD')]: 'x', 'b.md': `[a](${encodeURIComponent('Übung.md'.normalize('NFC'))})` } })
		expect(data.notes[1].body).toBe(`[a](:/${data.notes[0].id})`)
	})

	it('reads single files', async () => {
		const data = await read({ 'One.md': '\uFEFF# One', 'Two.html': '<a href="One.md">1</a>', 'three.txt': 'x' })
		expect(data.title).toBe('Imported')
		expect(data.notes.map((note) => [note.title, note.folder, note.properties.markupLanguage])).toEqual([['One', '', 1], ['Two', '', 2], ['three', '', 1]])
		expect(data.notes[0].body).toBe('# One')
		expect(data.notes[0].properties.updatedTime).toBe(5000)
		expect(data.notes[1].body).toBe(`<a href=":/${data.notes[0].id}">1</a>`)
	})

	it('keeps several archives apart and goes on after a damaged one', async () => {
		const data = await read({ 'a.zip': { 'x.md': '1' }, 'b.zip': { 'x.md': '2' }, 'c.zip': 'damaged' })
		expect(data.folders.map((folder) => folder.key)).toEqual(['a', 'b'])
		expect(data.notes.map((note) => [note.folder, note.body])).toEqual([['a', '1'], ['b', '2']])
		expect(data.problems).toEqual(['c.zip cannot be read: it is damaged or in another format.'])
	})

	it('says why it cannot read an archive with a password', async () => {
		expect((await read({ 'secret.zip': 'x' })).problems).toEqual(['secret.zip is protected with a password. Make an archive without one.'])
	})

	it('goes on when a file in an archive is damaged', async () => {
		const damaged = (name) => `${name} cannot be read: it is damaged or in another format.`
		const markdown = await read({ 'a.zip': { 'A/_folder.yml': null, 'A/x.md': null, 'A/y.md': 'y' } })
		expect(markdown.notes.map((note) => note.title)).toEqual(['y'])
		expect(markdown.problems).toEqual([damaged('A/_folder.yml'), damaged('A/x.md')])
		const jex = await read({ 'a.jex': { [id('a') + '.md']: null, [id('b') + '.md']: item(1, id('b'), { title: 'y' }) } })
		expect(jex.notes.map((note) => note.title)).toEqual(['y'])
		expect(jex.problems).toEqual([damaged(id('a') + '.md')])
	})

	it('keeps notes whose name begins with a dot', async () => {
		expect((await read({ 'a.zip': { '.NET.md': 'x', '.config/y.md': 'y', '._z.md': 'z', '.trash/old.md': 'old' } })).notes.map((note) => note.title)).toEqual(['.NET', 'y'])
	})

	it('reads other encodings than UTF-8', async () => {
		const utf16 = (text, little) => new Uint8Array([...'\uFEFF' + text].flatMap((char) => {
			const bytes = [char.charCodeAt(0) & 0xFF, char.charCodeAt(0) >> 8]
			return little ? bytes : bytes.reverse()
		}))
		const data = await read({ 'a.zip': { 'little.md': utf16('Grüße €', true), 'big.md': utf16('Grüße €', false), 'windows.txt': new Uint8Array([0x47, 0x72, 0xFC, 0xDF, 0x65, 0x20, 0x80]), 'utf-8.md': '\uFEFFGrüße €' } })
		expect(data.notes.map((note) => note.body)).toEqual(['Grüße €', 'Grüße €', 'Grüße €', 'Grüße €'])
	})

	it('turns links by name into links (Obsidian)', async () => {
		const convert = async (text) => {
			const data = await read({
				'Vault.zip': { 'Work/Index.md': text, 'Work/Plan.md': 'x', 'Plan.md': 'y', 'Deep/er/Plan.md': 'z', 'Deep/er/Übung [1].md': 'x', 'files/Bild 1.PNG': 'PNG', 'files/doc.pdf': 'PDF' },
			})
			const names = new Map([...data.notes.map((note) => [note.id, `${note.folder}/${note.title}`]), ...[...data.files].map(([fileId, file]) => [fileId, file.name])])
			return data.notes[0].body.replace(/:\/([0-9a-f]{32})/g, (all, linked) => `<${names.get(linked)}>`)
		}
		for (const [text, expected] of [
			['[[Plan]] and [[plan|the plan]]', '[Plan](<Work/Plan>) and [the plan](<Work/Plan>)'],
			['[[Deep/er/Plan]] [[er/Plan.md]]', '[Deep/er/Plan](<Deep/er/Plan>) [er/Plan.md](<Deep/er/Plan>)'],
			['[[Übung [1]]] [[doc.pdf]]', '[[Übung [1]]] [doc.pdf](<doc.pdf>)'],
			['[[Plan#First#The Größe: 3|x [y]', '[[Plan#First#The Größe: 3|x [y]'],
			['[[Plan#First#The Größe: 3]] [[Plan#^block|b]]', '[Plan > The Größe: 3](<Work/Plan>#the-größe-3) [b](<Work/Plan>)'],
			['[[#Below]] [[#^block]]', '[Below](#below) [[#^block]]'],
			['![[Bild 1.PNG]] ![[bild 1.png|Title]] ![[Bild 1.PNG|300]] ![[Bild 1.PNG|Title|300x200]]',
				'![Bild 1.PNG](<Bild 1.PNG>) ![Title](<Bild 1.PNG>) <img src="<Bild 1.PNG>" width="300"/> <img src="<Bild 1.PNG>" width="300" height="200"/>'],
			['![[doc.pdf]] ![[Plan]]', '[doc.pdf](<doc.pdf>) [Plan](<Work/Plan>)'],
			['| [[Plan\\|p]] |', '| [p](<Work/Plan>) |'],
			['[[Nowhere]] ![[nowhere.png]] [[1]](https://example.com) [[]]', '[[Nowhere]] ![[nowhere.png]] [[1]](https://example.com) [[]]'],
			['![](Bild%201.PNG) [x](nowhere.md)', '![](<Bild 1.PNG>) [x](nowhere.md)'],
			['`[[Plan]]` [`code`](Plan.md)\n```\n[[Plan]]\n~~~\n````\n[[Plan]]\n\n> ~~~ js\n> [[Plan]]', '`[[Plan]]` [`code`](<Work/Plan>)\n```\n[[Plan]]\n~~~\n````\n[Plan](<Work/Plan>)\n\n> ~~~ js\n> [[Plan]]'],
			['```\n[[Plan]]\n```', '```\n[[Plan]]\n```'],
			['', ''],
		]) expect(await convert(text)).toBe(expected)
	})

	it('reads notes with large pictures in the text', async () => {
		const text = `![](data:image/png;base64,${'A'.repeat(9_000_000)}) ![](x${'B'.repeat(9_000_000)}) <img src="data:image/png;base64,${'A'.repeat(9_000_000)}">`
		const data = await read({ 'a.md': text })
		expect(data.notes[0].body === text).toBe(true)
	})
})

describe('noteFromFile', () => {
	it('uses the properties of Joplin\'s export', () => {
		expect(noteFromFile('a/b.md', '---\ntitle: T\nupdated: 2023-11-14 22:13:20Z\ncreated: 2020-01-01\nsource: https://e.example\nauthor: Eve\nlatitude: 1.5\nlongitude: 2\naltitude: 3\ncompleted?: yes\ndue: 2024-01-01 00:00:00Z\n---\n\nText')).toEqual({
			title: 'T', body: 'Text', isTodo: true, todoDue: Date.UTC(2024, 0), tags: [],
			properties: {
				createdTime: Date.UTC(2020, 0), updatedTime: 1700000000000, todoCompleted: 1700000000000, sourceUrl: 'https://e.example', author: 'Eve',
				latitude: 1.5, longitude: 2, altitude: 3, markupLanguage: 1,
			},
		})
	})

	it('knows other programs, and keeps what Joplin has no place for', () => {
		const text = '---\ndate: 2024-01-01\ntags: a, b\nlayout: post\n---\nText'
		const note = noteFromFile('x.md', text)
		expect(note).toMatchObject({ title: 'x', tags: ['a', 'b'], body: text })
		expect(note.properties.createdTime).toBe(Date.UTC(2024, 0))
		expect(noteFromFile('x.md', '---\nauthor: [Eve, Bob]\nkeywords: [c]\n---\nText')).toMatchObject({ tags: ['c'], properties: { author: 'Eve' } })
	})

	it.each([
		['author: [Eve, Bob]', true],
		['author: [Eve]\nkeywords: [c]\ntags: d', false],
		['due: 2024-01-01', true],
		['due: 2024-01-01\ncompleted?: no', false],
		['completed?: maybe', true],
		['date: 2024-01-01\ncreated: 2023-01-01', false],
		['date: 2024-01-01\ncreated: 2023-01-01\nupdated: 2025-01-01', true],
		['date: 2025-01-01\ncreated: 2023-01-01\nupdated: 2025-01-01', false],
		['created: some day', true],
		['created: 12', true],
		['latitude: north', true],
		['layout:\naliases: []', false],
		['id: 202401011200', true],
		[`id: ${id('A')}`, false],
	])('keeps the header when something in it has no place: %s', (header, kept) => {
		const text = `---\n${header}\n---\nText`
		expect(noteFromFile('x.md', text).body).toBe(kept ? text : 'Text')
	})

	it('has the tags of both lists once', () => {
		expect(noteFromFile('x.md', '---\ntags: a, b\nkeywords: [b, c]\n---\nText').tags).toEqual(['a', 'b', 'c'])
	})

	it('leaves a file without readable properties as it is', () => {
		const text = '---\na:\n  b: c\n---\nText'
		expect(noteFromFile('x.md', text, 7)).toEqual({ title: 'x', body: text, isTodo: false, todoDue: 0, tags: [], properties: { createdTime: 7, updatedTime: 7, markupLanguage: 1 } })
	})
})

describe('runImport', () => {
	let data
	beforeEach(async () => {
		data = await read({
			'V.zip': {
				'A/one.md': '![](../r/x.png) [two](B/two.md)', 'A/B/two.md': '![](../../r/x.png) ![](../../r/y.png)', 'r/x.png': 'X', 'r/y.png': 'Y',
			},
		})
	})

	it('creates notebooks, attachments once, and notes that link to each other', async () => {
		const api = server()
		const progress = []
		const result = await runImport(data, { parentId: 'top', wrap: false, api, onProgress: (...args) => progress.push(args) })
		expect(result).toEqual({ notes: 2, folders: 2, files: 2, rootId: 'folder1', problems: [], stopped: '' })
		expect(api.created.folders).toEqual([{ id: 'folder1', title: 'A', parent: 'top', icon: '' }, { id: 'folder2', title: 'B', parent: 'folder1', icon: '' }])
		expect(api.created.files).toEqual([{ name: 'x.png', type: 'image/png', title: '', text: 'X' }, { name: 'y.png', type: 'image/png', title: '', text: 'Y' }])
		const [one, two] = api.created.notes
		expect([one.parentId, two.parentId]).toEqual(['folder1', 'folder2'])
		expect(one.body).toBe(`![](:/${'3'.padStart(32, 'f')}) [two](:/${two.id})`)
		expect(two.id).toMatch(/^[0-9a-f]{32}$/)
		expect(data.notes.map((note) => note.id)).not.toContain(two.id)
		expect(progress).toEqual([[0, 2], [2, 2]])
	})

	it('puts everything into a new notebook', async () => {
		const api = server()
		const result = await runImport(data, { parentId: '', wrap: true, api })
		expect(api.created.folders.map((folder) => [folder.title, folder.parent])).toEqual([['V', ''], ['A', 'folder1'], ['B', 'folder2']])
		expect(result.rootId).toBe('folder1')
	})

	it('sends notes in portions, by number and size', async () => {
		data.notes = Array.from({ length: 45 }, (_, i) => ({ id: String(i).padStart(32, '0'), folder: '', title: `${i}`, body: i === 44 ? 'x'.repeat(600_000) : 'x' }))
		data.folders = []
		const api = server()
		await runImport(data, { parentId: 'p', wrap: false, api })
		expect(api.importNotes.mock.calls.map(([notes]) => notes.length)).toEqual([20, 20, 4, 1])
	})

	it('goes on when a note or an attachment cannot be created', async () => {
		const api = server({
			uploadResource: vi.fn(async (file) => {
				if (file.name === 'x.png') throw failure(400, 'too large')
				return { resource: { id: id('e') } }
			}),
		})
		api.importNotes.mockImplementation(async (notes) => ({ done: [notes[0].id], failed: [{ id: notes[1].id, error: 'no' }] }))
		const result = await runImport(data, { parentId: '', wrap: false, api })
		expect(result).toMatchObject({ notes: 1, files: 1, stopped: '', problems: ['Attachment x.png of the note "one": too large', 'Note "two": no'] })
		expect(api.uploadResource).toHaveBeenCalledTimes(2)
	})

	it('tries again after a connection error, then gives up and tells how far it got', async () => {
		vi.useFakeTimers()
		try {
			const api = server()
			api.importNotes.mockRejectedValueOnce(failure(0)).mockRejectedValueOnce(failure(503))
			const running = runImport(data, { parentId: '', wrap: false, api })
			await vi.runAllTimersAsync()
			expect(await running).toMatchObject({ notes: 2, stopped: '' })
			const [first, second] = api.importNotes.mock.calls
			expect(second).toEqual(first)

			const broken = server({ importNotes: vi.fn().mockRejectedValue(failure(502, 'The server does not answer')) })
			const stopping = runImport(data, { parentId: '', wrap: false, api: broken })
			await vi.runAllTimersAsync()
			expect(await stopping).toMatchObject({ notes: 0, folders: 2, stopped: 'The server does not answer' })
			expect(broken.importNotes).toHaveBeenCalledTimes(3)
		} finally {
			vi.useRealTimers()
		}
	})

	it('stops at once when locked, when the target fails in the middle, and when cancelled', async () => {
		const locked = server({ createFolder: vi.fn().mockRejectedValue(failure(423, 'Unlock first')) })
		expect(await runImport(data, { parentId: '', wrap: false, api: locked })).toMatchObject({ notes: 0, folders: 0, stopped: 'Unlock first' })
		expect(locked.createFolder).toHaveBeenCalledTimes(1)

		const failing = server({ importNotes: vi.fn(async (notes) => ({ done: [], failed: [{ id: notes[0].id, error: 'disk full' }] })) })
		expect(await runImport(data, { parentId: '', wrap: false, api: failing })).toMatchObject({ notes: 0, stopped: 'disk full', problems: ['Note "one": disk full'] })

		const api = server()
		expect(await runImport(data, { parentId: '', wrap: false, api, cancelled: () => api.createFolder.mock.calls.length > 0 })).toMatchObject({ folders: 1, notes: 0, stopped: 'The import was cancelled.' })
	})

	it('creates notebooks that contain each other', async () => {
		data.folders = [{ key: 'a', parent: 'b', title: 'A', icon: '' }, { key: 'b', parent: 'a', title: 'B', icon: '' }]
		data.notes = []
		const api = server()
		await runImport(data, { parentId: '', wrap: false, api })
		expect(api.created.folders.map((folder) => [folder.title, folder.parent])).toEqual([['A', ''], ['B', 'folder1']])
	})
})
