// SPDX-License-Identifier: AGPL-3.0-or-later
/**
 * Import of notes: JEX files of the Joplin apps, and Markdown or HTML files, also in a ZIP archive
 * with folders and attachments (Joplin's "MD + front matter" export, Obsidian vaults, …).
 *
 * readImport() turns the files into notebooks, notes and attachments without sending anything;
 * runImport() creates them. Everything gets new ids, so nothing that exists is ever changed.
 *
 * @typedef {{ key: string, parent: string, title: string, icon: string }} ImportFolder
 * @typedef {{ id: string, folder: string, body: string }} ImportNote and the parameters of api.createNote()
 * @typedef {{ name: string, title: string, mime: string, read: () => Promise<Blob> }} ImportFile
 * @typedef {{ title: string, folders: ImportFolder[], notes: ImportNote[], files: Map<string, ImportFile>, problems: string[] }} ImportData
 *          In the notes, links to other notes and to files are ":/<id>" with the ids used here.
 */
import { readArchive } from './archive.js'
import { PROBLEMS_FILE } from './export.js'
import { parseFrontMatter } from './frontMatter.js'
import { t } from './util.js'

/** Notes sent with one request; they are created under one sync lock. */
const NOTES_PER_REQUEST = 20
const CHARACTERS_PER_REQUEST = 500_000
const RETRIES = 3
/** Answers that will be the same for everything else: no connection, logged out, locked, no space, … */
const GIVE_UP = [0, 401, 403, 423, 429, 502, 503, 504, 507]
const TRY_AGAIN = [0, 429, 502, 503, 504]

const NOTE_FILE = /\.(md|markdown|txt|html?)$/i
const LINKED_ID = /:\/([0-9a-f]{32})/gi
/** What programs and systems keep in a folder of notes for themselves. */
const NOT_NOTES = /(^|\/)((__MACOSX|\.(obsidian|trash|git|vscode|idea|stfolder|stversions))\/|(\.DS_Store|\._[^/]*|Thumbs\.db|desktop\.ini)$)/i
/** File names listed in one message */
const NAMES_LISTED = 20

/** Types of common attachments: files in an archive have none. */
const TYPES = {
	png: 'image/png', jpg: 'image/jpeg', jpeg: 'image/jpeg', gif: 'image/gif', webp: 'image/webp', svg: 'image/svg+xml', bmp: 'image/bmp', avif: 'image/avif',
	pdf: 'application/pdf', mp3: 'audio/mpeg', m4a: 'audio/mp4', ogg: 'audio/ogg', wav: 'audio/wav', mp4: 'video/mp4', webm: 'video/webm', mov: 'video/quicktime',
	txt: 'text/plain', md: 'text/markdown', csv: 'text/csv', html: 'text/html', json: 'application/json', zip: 'application/zip',
}
const extensionOf = (name) => /\.([a-z0-9]{1,10})$/i.exec(name)?.[1].toLowerCase() ?? ''

export const newId = () => [...crypto.getRandomValues(new Uint8Array(16))].map((byte) => byte.toString(16).padStart(2, '0')).join('')

const withoutExtension = (name) => name.replace(/^.*\//, '').replace(/\.[^.]+$/, '')

// ---------------------------------------------------------------- reading

const unreadable = (name) => t('{file} cannot be read: it is damaged or in another format.', { file: name })

/**
 * @param {File[]} files chosen by the user
 * @return {Promise<ImportData>}
 */
export async function readImport(files) {
	const data = { title: withoutExtension(files[0].name), folders: [], notes: [], files: new Map(), problems: [] }
	const loose = []
	for (const file of files) {
		if (NOTE_FILE.test(file.name)) {
			loose.push({ name: file.name, read: async () => file, time: file.lastModified })
			continue
		}
		let entries
		try {
			entries = await readArchive(file)
		} catch (e) {
			data.problems.push(e.password
				? t('{file} is protected with a password. Make an archive without one.', { file: file.name })
				: unreadable(file.name))
			continue
		}
		const single = files.length === 1
		if (entries.some((entry) => /^[0-9a-f]{32}\.md$/i.test(entry.name))) await readJex(entries, data)
		else await readMarkdown(entries, data, single ? '' : withoutExtension(file.name) + '/')
	}
	if (loose.length) await readMarkdown(loose, data, '')
	if (loose.length > 1) data.title = t('Imported')
	return data
}

/** A file of an archive; null if it cannot be read, so that the others are still imported. */
async function readEntry(entry, data) {
	try {
		return await entry.read()
	} catch {
		data.problems.push(unreadable(entry.name))
		return null
	}
}

/** The text of a file: UTF-8, UTF-16 with a byte order mark, or the code page of old Windows programs. */
async function textOf(file) {
	const bytes = await file.arrayBuffer()
	const [first, second] = new Uint8Array(bytes.slice(0, 2))
	if (first === 0xFF && second === 0xFE) return new TextDecoder('utf-16le').decode(bytes)
	if (first === 0xFE && second === 0xFF) return new TextDecoder('utf-16be').decode(bytes)
	try {
		return new TextDecoder('utf-8', { fatal: true }).decode(bytes)
	} catch {
		return new TextDecoder('windows-1252').decode(bytes)
	}
}

/** An item as Joplin serializes it; see lib/Service/ItemParser.php. */
export function parseItem(text) {
	const lines = text.split('\n')
	const item = {}
	let i = lines.length - 1
	for (; i >= 0 && lines[i].trim(); i--) {
		const [, key, value] = /^\s*([^:]+?)\s*:\s*(.*?)\s*$/.exec(lines[i]) ?? []
		if (!key) return null
		item[key] = value.replace(/(\\?)\\([nr])/g, (all, escaped, char) => (escaped ? '\\' + char : { n: '\n', r: '\r' }[char]))
	}
	if (!item.type_ || !/^[0-9a-f]{32}$/i.test(item.id ?? '')) return null
	const start = lines.slice(0, Math.max(0, i))
	return { ...item, id: item.id.toLowerCase(), title: start[0] ?? '', body: start.slice(2).join('\n') }
}

const milliseconds = (time) => (/^-?\d+$/.test(time ?? '') ? Number(time) : Date.parse(time) || 0)

async function readJex(entries, data) {
	const contents = new Map()
	const found = { 1: new Map(), 2: new Map(), 4: new Map(), 5: new Map(), 6: new Map() }
	for (const entry of entries) {
		const resource = /^resources\/([0-9a-f]{32})(\.\w+)?$/i.exec(entry.name)
		if (resource) contents.set(resource[1].toLowerCase(), entry)
		else if (entry.name === PROBLEMS_FILE) data.problems.push(t('The file is incomplete: something was missing when it was exported.'))
		else if (/^[0-9a-f]{32}\.md$/i.test(entry.name)) {
			const file = await readEntry(entry, data)
			if (!file) continue
			const item = parseItem(await file.text())
			if (item) found[item.type_]?.set(item.id, item)
			else data.problems.push(unreadable(entry.name))
		}
	}
	const items = Object.fromEntries(Object.entries(found).map(([type, byId]) => [type, [...byId.values()]]))

	// Another file may have the same items, maybe in another state: they get other ids then.
	const used = new Set([...data.folders.map((folder) => folder.key), ...data.notes.map((note) => note.id), ...data.files.keys()])
	const newIds = new Map([...items[1], ...items[2], ...items[4]].filter(({ id }) => used.has(id)).map(({ id }) => [id, newId()]))
	const idFor = (id) => newIds.get(id) ?? id

	const folderIn = (id) => (found[2].has(id) ? idFor(id) : '')
	for (const folder of items[2]) {
		data.folders.push({ key: idFor(folder.id), parent: folderIn(folder.parent_id), title: folder.title, icon: folder.icon ?? '' })
	}
	const tags = new Map(items[5].map((tag) => [tag.id, tag.title]))
	const tagsOf = new Map()
	for (const { note_id: noteId, tag_id: tagId } of items[6]) tagsOf.set(noteId, [...tagsOf.get(noteId) ?? [], tags.get(tagId)])
	for (const note of items[1]) {
		if (Number(note.deleted_time) || Number(note.is_conflict)) continue
		if (Number(note.is_locked) || Number(note.encryption_applied)) {
			data.problems.push(t('Not imported because it is locked or encrypted: {title}', { title: note.title || note.id }))
			continue
		}
		data.notes.push({
			id: idFor(note.id),
			folder: folderIn(note.parent_id),
			title: note.title,
			body: note.body.replace(LINKED_ID, (link, id) => (newIds.has(id.toLowerCase()) ? ':/' + idFor(id.toLowerCase()) : link)),
			isTodo: note.is_todo === '1',
			todoDue: milliseconds(note.todo_due),
			tags: (tagsOf.get(note.id) ?? []).filter(Boolean),
			properties: {
				createdTime: milliseconds(note.user_created_time || note.created_time),
				updatedTime: milliseconds(note.user_updated_time || note.updated_time),
				todoCompleted: milliseconds(note.todo_completed),
				sourceUrl: note.source_url ?? '',
				author: note.author ?? '',
				latitude: Number(note.latitude) || 0,
				longitude: Number(note.longitude) || 0,
				altitude: Number(note.altitude) || 0,
				markupLanguage: Number(note.markup_language) || 1,
			},
		})
	}
	for (const resource of items[4]) {
		const content = contents.get(resource.id)
		if (!content) {
			data.problems.push(t('The content of the attachment {file} is missing.', { file: resource.title || resource.id }))
			continue
		}
		const extension = resource.file_extension || extensionOf(content.name)
		const name = resource.filename || resource.title || resource.id
		data.files.set(idFor(resource.id), {
			name: extension && extensionOf(name) !== extension.toLowerCase() ? `${name}.${extension}` : name,
			title: resource.title,
			mime: resource.mime || TYPES[extension] || '',
			read: content.read,
		})
	}
}

/**
 * @param {import('./archive.js').Entry[]} entries files; time: when a file was changed
 * @param {ImportData} data gets what is in them
 * @param {string} root put in front of all paths: the archive as a notebook, when there are several
 */
async function readMarkdown(entries, data, root) {
	const ids = new Map() // path => id
	const byName = new Map() // name in lower case => files, for links without a path
	const noteFiles = []
	const icons = new Map()
	const key = (path) => path.normalize('NFC')
	for (const entry of entries) {
		const path = root + entry.name
		if (NOT_NOTES.test(entry.name)) continue
		if (entry.name === PROBLEMS_FILE) {
			data.problems.push(t('The file is incomplete: something was missing when it was exported.'))
		} else if (/(^|\/)_folder\.yml$/.test(entry.name)) {
			const file = await readEntry(entry, data)
			const emoji = /^\s+emoji:\s*["']?([^\s"']+)/m.exec(file ? await file.text() : '')?.[1]
			if (emoji) icons.set(path.replace(/\/[^/]*$/, ''), JSON.stringify({ type: 1, emoji, name: '', dataUrl: '' }))
		} else {
			const id = newId()
			ids.set(key(path), id)
			const known = { id, path: key(path), type: TYPES[extensionOf(path)] ?? '' }
			const name = known.path.replace(/^.*\//, '').toLowerCase()
			for (const as of new Set([name, name.replace(/\.md$/, '')])) byName.set(as, [...byName.get(as) ?? [], known])
			// In "_resources" a web page or text is an attachment, too.
			if (NOTE_FILE.test(path) && !/(^|\/)_resources\//.test(entry.name)) noteFiles.push({ ...entry, path, id })
			else data.files.set(id, { name: path.replace(/^.*\//, ''), title: '', mime: TYPES[extensionOf(path)] ?? '', read: entry.read })
		}
	}

	/** The file that a program with links by name means: in the same folder, or the one closest to the top. */
	const find = (link, folder) => {
		const wanted = key(link).toLowerCase().replace(/^(\.{0,2}\/)+/, '')
		const depth = (file) => (file.path.replace(/\/?[^/]*$/, '') === key(folder) ? 0 : file.path.split('/').length)
		return (byName.get(wanted.replace(/^.*\//, '')) ?? [])
			.filter(({ path }) => [wanted, wanted + '.md'].some((end) => ('/' + path.toLowerCase()).endsWith('/' + end)))
			.sort((a, b) => depth(a) - depth(b))[0]
	}

	const known = new Set(data.folders.map((folder) => folder.key))
	const folderFor = (path) => {
		if (path && !known.has(path)) {
			known.add(path)
			const parent = folderFor(path.includes('/') ? path.replace(/\/[^/]*$/, '') : '')
			data.folders.push({ key: path, parent, title: path.replace(/^.*\//, ''), icon: icons.get(path) ?? '' })
		}
		return path
	}
	const unlinked = new Set([...ids.values()].filter((id) => data.files.has(id)))
	for (const file of noteFiles) {
		const folder = file.path.includes('/') ? file.path.replace(/\/[^/]*$/, '') : ''
		const content = await readEntry(file, data)
		if (!content) continue
		const note = noteFromFile(file.path, await textOf(content), file.time)
		const idFor = (link) => {
			// Everything with a scheme, and links inside the note
			if (/^([a-z][a-z0-9+.-]*:|#|\/\/)/i.test(link)) return null
			const [, target, anchor] = /^([^#?]*)(?:\?[^#]*)?(#.*)?$/.exec(link) ?? []
			let decoded = target ?? ''
			try {
				decoded = decodeURIComponent(decoded)
			} catch {
				// a "%" that is part of the name
			}
			const parts = decoded.startsWith('/') ? [] : folder.split('/').filter(Boolean)
			for (const part of decoded.split('/')) {
				if (part === '..') parts.pop()
				else if (part && part !== '.') parts.push(part)
			}
			const id = ids.get(key(parts.join('/'))) ?? find(decoded, folder)?.id
			return id ? ':/' + id + (anchor ?? '') : null
		}
		const body = note.properties.markupLanguage === 2
			? replaceLinks(note.body, idFor)
			: outsideCode(note.body, (text) => replaceNameLinks(replaceLinks(text, idFor), (link) => find(link, folder)))
		for (const [, id] of body.matchAll(LINKED_ID)) unlinked.delete(id)
		data.notes.push({ ...note, id: file.id, folder: folderFor(folder), body })
	}

	if (unlinked.size) {
		const names = [...unlinked].map((id) => data.files.get(id).name)
		data.problems.push(t('Not imported because no note links to it: {files}', { files: names.slice(0, NAMES_LISTED).join(', ') + (names.length > NAMES_LISTED ? ', …' : '') }))
		for (const id of unlinked) data.files.delete(id)
	}
}

/** Changes a Markdown text, but not the code in it. */
function outsideCode(body, change) {
	const parts = [{ code: false, lines: [] }]
	let fence = ''
	for (const line of body.split('\n')) {
		const [, mark, info] = /^[\s>]*(`{3,}|~{3,})(.*)$/.exec(line) ?? []
		if (!fence && mark && !(mark[0] === '`' && info.includes('`'))) {
			fence = mark
			parts.push({ code: true, lines: [line] })
			continue
		}
		parts.at(-1).lines.push(line)
		if (fence && mark?.startsWith(fence) && !info.trim()) {
			fence = ''
			parts.push({ code: false, lines: [] })
		}
	}
	const changed = (text) => text.split(/(`[^`\n]+`)/).map((piece, i) => (i % 2 ? piece : change(piece))).join('')
	return parts.filter(({ lines }) => lines.length).map(({ code, lines }) => (code ? lines.join('\n') : changed(lines.join('\n')))).join('\n')
}

/** Replaces the targets of Markdown and HTML links; replace() returns null to keep one. */
function replaceLinks(body, replace) {
	// Pictures inside a note ("data:") can be too long for these patterns.
	return body
		.replace(/(\]\(\s*)<(?!data:)([^<>\n]+)>/g, (all, start, link) => start + (replace(link) ?? `<${link}>`))
		.replace(/(\]\(\s*)(?!data:)((?:[^\s()<>]+|\([^\s()<>]*\))+)/g, (all, start, link) => start + (replace(link) ?? link))
		.replace(/(\s(?:src|href)\s*=\s*)(["'])(?!data:)(.*?)\2/gi, (all, start, quote, link) => start + quote + (replace(link) ?? link) + quote)
}

/** The id of a heading, as Joplin makes it. */
const slug = (heading) => heading.normalize('NFKC').replace(/[^\p{L}\p{N}\p{M}\s~_-]/gu, '').trim().replace(/[\s-]+/g, '-').toLowerCase()

/**
 * Turns the links of Obsidian and wikis into Markdown: "[[Note#Heading|text]]", "![[picture.png|300]]".
 * find() returns the file for a name; without one, the text stays as it is.
 */
function replaceNameLinks(text, find) {
	return text.replace(/(!?)\[\[([^[\]\n|]+?)(?:\\?\|([^\]\n]*))?\]\](?!\()/g, (all, embedded, target, more = '') => {
		const [name, ...headings] = target.split('#').map((part) => part.trim())
		const heading = headings.at(-1) ?? ''
		const file = name ? find(name) : null
		const link = (file ? ':/' + file.id : '') + (heading && !heading.startsWith('^') ? '#' + slug(heading) : '')
		if (name ? !file : !link) return all
		const labels = more.split('|').map((label) => label.trim()).filter(Boolean)
		if (embedded && file?.type.startsWith('image/')) {
			const [, width, height] = labels.map((label) => /^(\d+)(?:x(\d+))?$/.exec(label)).find(Boolean) ?? []
			if (width) return `<img src="${link}" width="${width}"${height ? ` height="${height}"` : ''}/>`
		}
		const label = (labels[0] ?? [name, heading].filter(Boolean).join(' > ')).replace(/[[\]]/g, '\\$&')
		return `${embedded && file?.type.startsWith('image/') ? '!' : ''}[${label}](${link})`
	})
}

const DATES = ['created', 'created_at', 'updated', 'updated_at', 'lastmod', 'date', 'due']

/** A note from a file, with the properties in its front matter; see Joplin's utils/frontMatter.ts. */
export function noteFromFile(path, text, time = 0) {
	const note = {
		title: withoutExtension(path),
		body: text,
		isTodo: false,
		todoDue: 0,
		tags: [],
		properties: { createdTime: time, updatedTime: time, markupLanguage: /\.html?$/i.test(path) ? 2 : 1 },
	}
	const front = parseFrontMatter(text)
	if (!front) return note
	const { values } = front
	const isSet = (name) => [values[name] ?? ''].flat().some(Boolean)
	const lost = new Set(Object.keys(values).filter(isSet)) // values without a place in Joplin
	const string = (name) => {
		const [value = '', ...more] = [values[name] ?? ''].flat()
		if (!more.length) lost.delete(name)
		return value
	}
	const number = (name) => {
		const value = Number(string(name))
		if (Number.isNaN(value)) lost.add(name)
		return value || 0
	}
	const dates = Object.fromEntries(DATES.map((name) => {
		const value = String(values[name] ?? '')
		return [name, /\d{4}/.test(value) ? Date.parse(value.replace(/^(\d{4}-\d\d-\d\d) (\d\d:)/, '$1T$2')) || 0 : 0]
	}))
	const firstDate = (...names) => dates[names.find((name) => dates[name])] ?? 0
	const created = firstDate('created', 'created_at', 'date')
	const updated = firstDate('updated', 'lastmod', 'updated_at', 'date')
	const isTodo = 'completed?' in values
	for (const name of DATES) if (dates[name] && [created, updated, isTodo ? dates.due : 0].includes(dates[name])) lost.delete(name)
	const completed = string('completed?')
	if (!/^(yes|true|no|false|)$/i.test(completed)) lost.add('completed?')
	// The id is Joplin's own, and new here.
	if (/^[0-9a-f]{32}$/i.test(values.id ?? '')) lost.delete('id')

	const tags = ['tags', 'keywords'].flatMap((name) => {
		lost.delete(name)
		return Array.isArray(values[name]) ? values[name] : (values[name] ?? '').split(',')
	})
	Object.assign(note, {
		title: string('title') || note.title,
		isTodo,
		todoDue: isTodo ? dates.due : 0,
		tags: [...new Set(tags.map((tag) => tag.trim()).filter(Boolean))],
	})
	Object.assign(note.properties, {
		createdTime: created || time,
		updatedTime: updated || time,
		todoCompleted: /^(yes|true)$/i.test(completed) ? updated || Date.now() : 0,
		sourceUrl: string('source'),
		author: string('author'),
		latitude: number('latitude'),
		longitude: number('longitude'),
		altitude: number('altitude'),
	})
	if (!lost.size) note.body = front.body // otherwise all of it stays in the text
	return note
}

// ---------------------------------------------------------------- creating

/** Ends the whole import. */
class Stop extends Error {}

/**
 * @param {ImportData} data from readImport()
 * @param {object} options
 * @param {string} options.parentId notebook to import into; '' for the top level
 * @param {boolean} options.wrap put everything into a new notebook named like the file
 * @param {object} options.api see api.js
 * @param {(done: number, total: number) => void} options.onProgress number of notes
 * @param {() => boolean} options.cancelled asked before each request
 * @return {Promise<{notes: number, folders: number, files: number, rootId: string, problems: string[], stopped: string}>}
 *         stopped: why it ended early ('' if it did not)
 */
export async function runImport(data, { parentId, wrap, api, onProgress = () => {}, cancelled = () => false }) {
	const result = { notes: 0, folders: 0, files: 0, rootId: '', problems: [...data.problems], stopped: '' }
	const folderIds = new Map([['', parentId]])
	const linkIds = new Map(data.notes.map((note) => [note.id, newId()]))
	const failedFiles = new Set()

	/** Sends a request, again if the connection is bad; ends the import if there is no point in going on. */
	const send = async (request) => {
		for (let attempt = 1; ; attempt++) {
			if (cancelled()) throw new Stop(t('The import was cancelled.'))
			try {
				return await request()
			} catch (e) {
				if (attempt < RETRIES && TRY_AGAIN.includes(e.status)) {
					await new Promise((resolve) => setTimeout(resolve, 1000 * attempt))
				} else if (GIVE_UP.includes(e.status)) {
					throw new Stop(e.message)
				} else {
					throw e
				}
			}
		}
	}
	const createFolder = async (title, parent, icon) => {
		const { id } = await send(() => api.createFolder(title || t('Untitled'), parent, icon))
		result.folders++
		result.rootId ||= id
		return id
	}
	const upload = async (id, note) => {
		const file = data.files.get(id)
		if (!file || linkIds.has(id) || failedFiles.has(id)) return
		try {
			const content = await file.read()
			const { resource } = await send(() => api.uploadResource(new File([content], file.name, { type: file.mime }), file.title))
			linkIds.set(id, resource.id)
			result.files++
		} catch (e) {
			if (e instanceof Stop) throw e
			failedFiles.add(id)
			result.problems.push(t('Attachment {file} of the note "{title}": {error}', { file: file.name, title: note.title, error: e.message }))
		}
	}

	try {
		if (wrap) folderIds.set('', await createFolder(data.title, parentId, ''))
		// Parents first; a notebook in a circle goes to the top.
		let waiting = data.folders
		while (waiting.length) {
			let ready = waiting.filter((folder) => folderIds.has(folder.parent))
			if (!ready.length) ready = [{ ...waiting[0], parent: '' }]
			for (const folder of ready) folderIds.set(folder.key, await createFolder(folder.title, folderIds.get(folder.parent), folder.icon))
			waiting = waiting.filter((folder) => !folderIds.has(folder.key))
		}

		for (let at = 0; at < data.notes.length;) {
			const notes = []
			for (let size = 0; at < data.notes.length && notes.length < NOTES_PER_REQUEST && (!size || size + data.notes[at].body.length < CHARACTERS_PER_REQUEST); at++) {
				size += data.notes[at].body.length
				notes.push(data.notes[at])
			}
			onProgress(at - notes.length, data.notes.length)
			for (const note of notes) {
				for (const [, id] of note.body.matchAll(LINKED_ID)) await upload(id.toLowerCase(), note)
			}
			const request = notes.map(({ folder, ...note }) => ({
				...note,
				id: linkIds.get(note.id),
				parentId: folderIds.get(folder),
				body: note.body.replace(LINKED_ID, (link, id) => (linkIds.has(id.toLowerCase()) ? ':/' + linkIds.get(id.toLowerCase()) : link)),
			}))
			const { done, failed } = await send(() => api.importNotes(request))
			result.notes += done.length
			for (const { id, error } of failed) {
				result.problems.push(t('Note "{title}": {error}', { title: request.find((note) => note.id === id)?.title ?? '', error }))
			}
			if (done.length + failed.length < notes.length) throw new Stop(failed.at(-1)?.error ?? '')
		}
		onProgress(data.notes.length, data.notes.length)
	} catch (e) {
		result.stopped = e.message || t('Unknown error')
	}
	return result
}
