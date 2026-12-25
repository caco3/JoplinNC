// SPDX-License-Identifier: AGPL-3.0-or-later
/**
 * Integration tests: JoplinNC in a real Nextcloud against a real Joplin Server and WebDAV
 * folders, with the Joplin terminal app on the other side. Started by run.sh, which brings
 * up docker-compose.yml first. Usage: node run.mjs [joplinserver] [joplinserver-e2ee] [webdav] [webdav-e2ee] [folder]
 *
 * Every check is printed as PASS/FAIL and written to results/results.md.
 */
import { execFileSync } from 'node:child_process'
import { createHash } from 'node:crypto'
import { mkdirSync, readdirSync, readFileSync, writeFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'
import { readArchive } from '../../src/archive.js'
import { buildVersions, revisionFor } from '../../src/revisions.js'
import { browserChecks } from './browser.mjs'

const HERE = dirname(fileURLToPath(import.meta.url))
const NC = `http://localhost:${process.env.JOPLINNC_IT_PORT || 8090}`
const NC_USER = 'admin'
const NC_PASS = 'Test-Admin-2026'
const MASTER_PASSWORD = 'Test-Master-1'
const ATTACHMENTS = join(HERE, 'seed', 'attachments')
const DRAWIO = join(HERE, 'seed', 'drawio')
const DRAWIO_TITLE = 'drawio-{"sketch":false}'

const TARGETS = {
	joplinserver: { target: 'joplinserver', serverUrl: 'http://joplin:22300', email: 'admin@localhost', password: 'admin' },
	'joplinserver-e2ee': { target: 'joplinserver', serverUrl: 'http://joplin:22300', email: 'e2ee@localhost', password: 'E2ee-Pass-1', e2ee: true },
	webdav: { target: 'webdav', serverUrl: 'http://localhost/remote.php/dav/files/admin/Joplin-webdav', email: NC_USER, password: NC_PASS },
	'webdav-e2ee': { target: 'webdav', serverUrl: 'http://localhost/remote.php/dav/files/admin/Joplin-webdav-e2ee', email: NC_USER, password: NC_PASS, e2ee: true },
	// The Joplin terminal app syncs to this folder over WebDAV; JoplinNC reads it directly from the files.
	folder: { target: 'folder', serverUrl: '/Joplin-folder', email: '', password: '' },
}
const SEEDED_NOTES = ['Buy milk', 'Diagram complex', 'Diagram simple', 'Diagram with picture', 'Done task', 'Long note', 'Markdown basics', 'Math and code', 'Meeting notes', 'With image']

// ---------------------------------------------------------------- reporting

const results = []
let scenario = 'setup'
function check(name, ok, detail = '') {
	results.push({ scenario, name, ok: !!ok, detail: ok ? '' : String(detail).slice(0, 300) })
	console.log(`${ok ? 'PASS' : 'FAIL'} [${scenario}] ${name}${ok || !detail ? '' : ' — ' + String(detail).slice(0, 300)}`)
	return !!ok
}
function writeReport() {
	mkdirSync(join(HERE, 'results'), { recursive: true })
	const failed = results.filter((r) => !r.ok).length
	const lines = ['# Integration test results', '', `${results.length - failed} passed, ${failed} failed (${new Date().toISOString()})`, '',
		'| Scenario | Check | Result |', '| --- | --- | --- |',
		...results.map((r) => `| ${r.scenario} | ${r.name} | ${r.ok ? '✅' : '❌ ' + r.detail.replace(/\|/g, '\\|').replace(/\n/g, ' ')} |`)]
	writeFileSync(join(HERE, 'results', 'results.md'), lines.join('\n') + '\n')
	return failed
}

// ---------------------------------------------------------------- helpers

const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms))
const sha256 = (buf) => createHash('sha256').update(buf).digest('hex')

function compose(...args) {
	return execFileSync('docker', ['compose', '-f', join(HERE, 'docker-compose.yml'), ...args], { encoding: 'utf8', maxBuffer: 64 << 20 })
}
const occ = (...args) => compose('exec', '-T', '-u', 'www-data', 'nextcloud', 'php', 'occ', ...args)
/** Writes a file where the Joplin terminal app can read it. */
function toCli(path, content) {
	execFileSync('docker', ['compose', '-f', join(HERE, 'docker-compose.yml'), 'exec', '-T', 'cli', 'sh', '-c', `base64 -d > ${path}`], { input: content.toString('base64') })
}
/** Joplin terminal app with the profile of a target; returns its output. */
function joplin(target, ...args) {
	try {
		return compose('exec', '-T', 'cli', 'joplin', '--profile', '/data/' + target, ...args)
	} catch (e) {
		return (e.stdout || '') + (e.stderr || '') + ` (exit ${e.status ?? e.signal})`
	}
}

/**
 * fetch() that sends the request again when Apache closed an idle keep-alive connection just as
 * it was reused (the request did not reach Nextcloud then).
 */
async function fetchRetry(url, options) {
	for (let attempt = 1; ; attempt++) {
		try {
			return await fetch(url, options)
		} catch (e) {
			if (attempt < 3 && e.cause?.code === 'UND_ERR_SOCKET') continue
			throw new Error(`${options.method} ${url}: ${e.message} (${e.cause?.code || e.cause?.message || e.cause})`, { cause: e })
		}
	}
}

/** Nextcloud HTTP client: basic auth, OCS-APIRequest (passes the CSRF check), cookie jar (session). */
class Nextcloud {
	cookies = new Map()
	async request(method, path, body, { raw = false } = {}) {
		const headers = {
			Authorization: 'Basic ' + Buffer.from(`${NC_USER}:${NC_PASS}`).toString('base64'),
			'OCS-APIRequest': 'true',
			Cookie: [...this.cookies].map(([k, v]) => `${k}=${v}`).join('; '),
		}
		let payload
		if (body instanceof FormData) {
			payload = body
		} else if (body !== undefined) {
			headers['Content-Type'] = 'application/json'
			payload = JSON.stringify(body)
		}
		const res = await fetchRetry(NC + (path.startsWith('/ocs/') ? '' : '/index.php/apps/joplinnc') + path, { method, headers, body: payload, redirect: 'manual' })
		for (const c of res.headers.getSetCookie()) {
			const [pair] = c.split(';')
			const i = pair.indexOf('=')
			const value = pair.slice(i + 1)
			if (value === 'deleted') this.cookies.delete(pair.slice(0, i))
			else this.cookies.set(pair.slice(0, i), value)
		}
		if (raw) return res
		const text = await res.text()
		let data
		try {
			data = JSON.parse(text)
		} catch {
			data = { error: text.slice(0, 200) }
		}
		data.httpStatus = res.status
		return data
	}

	/** JoplinNC's notifications as the browser and the Nextcloud apps get them, in this session. */
	async notifications() {
		const list = await this.get('/ocs/v2.php/apps/notifications/api/v2/notifications?format=json')
		return (list.ocs?.data ?? []).filter((entry) => entry.app === 'joplinnc')
	}

	get = (path) => this.request('GET', path)
	post = (path, body) => this.request('POST', path, body)
	put = (path, body) => this.request('PUT', path, body)
	del = (path) => this.request('DELETE', path)

	async syncAll() {
		let last
		for (let i = 0; i < 30; i++) {
			last = await this.post('/api/sync')
			if (!last.result || last.result.done || last.result.error) break
		}
		return last
	}

	async notes(params = '') {
		return (await this.get('/api/notes' + params)).notes || []
	}

	async noteByTitle(title, params = '') {
		const n = (await this.notes(params)).find((x) => x.title === title)
		return n ? (await this.get('/api/notes/' + n.id)).note : null
	}
}

// ---------------------------------------------------------------- setup

async function waitFor(url, label) {
	for (let i = 0; i < 120; i++) {
		try {
			const r = await fetch(url)
			if (r.ok) return true
		} catch {
			// not up yet
		}
		await sleep(2000)
	}
	throw new Error(label + ' did not start')
}

async function setup(targets) {
	await waitFor(NC + '/status.php', 'Nextcloud')
	occ('config:system:set', 'allow_local_remote_servers', '--value', 'true', '--type', 'boolean')
	// The scenarios connect many times as the same user: Nextcloud's rate limits (20 per 10 minutes) would stop them.
	occ('config:system:set', 'ratelimit.protection.enabled', '--value', 'false', '--type', 'boolean')
	const enabled = occ('app:enable', 'joplinnc')
	check('JoplinNC app enabled', /enabled/.test(enabled), enabled)
	const version = readFileSync(join(HERE, '../../build/joplinnc/appinfo/info.xml'), 'utf8').match(/<version>(.*)<\/version>/)[1]
	check('installed version matches info.xml (from git)', version !== '0.0.0' && occ('app:list', '--enabled').includes(`joplinnc: ${version}`), version)
	for (const t of targets) {
		const out = compose('exec', '-T', 'cli', 'bash', '/seed/seed.sh', t)
		check(`seeded ${t} with the Joplin terminal app`, out.includes('seeded ' + t), out.slice(-300))
	}
}

// ---------------------------------------------------------------- scenario

async function run(target) {
	scenario = target
	const cfg = TARGETS[target]
	const nc = new Nextcloud()

	// Connect and sync
	if (cfg.target === 'folder') {
		const outside = await nc.post('/api/connection', { ...cfg, serverUrl: '/Joplin-folder/../..' })
		const missing = await nc.post('/api/connection', { ...cfg, serverUrl: '/No-such-folder' })
		check('folder paths leaving the own files are rejected', outside.httpStatus === 400, JSON.stringify(outside))
		check('a missing folder fails the connection test', missing.ok === false && /not found/.test(missing.error || ''), JSON.stringify(missing).slice(0, 200))
	} else {
		const withUserinfo = await nc.post('/api/connection', { ...cfg, serverUrl: cfg.serverUrl.replace('://', '://someone:secret@') })
		const withQuery = await nc.post('/api/connection', { ...cfg, serverUrl: cfg.serverUrl + '?x=1' })
		check('URLs with credentials or a query are rejected', withUserinfo.httpStatus === 400 && withQuery.httpStatus === 400, `${withUserinfo.httpStatus} ${withQuery.httpStatus}`)
	}
	const conn = await nc.post('/api/connection', cfg)
	check('connect (connection test passes)', conn.ok, JSON.stringify(conn))
	let sync = await nc.syncAll()
	check('first sync completes without error', sync.result?.done && !sync.result.error, JSON.stringify(sync.result))
	// After the first sync the kind of target is fixed: another one needs a disconnect first.
	const other = cfg.target === 'folder'
		? { target: 'joplinserver', serverUrl: 'http://joplin:22300', email: 'admin@localhost', password: 'x' }
		: { target: 'folder', serverUrl: '/Joplin', email: '', password: '' }
	const switched = await nc.post('/api/connection', other)
	const after = await nc.get('/api/connection')
	check('another kind of sync target is refused until disconnecting', switched.httpStatus === 409 && after.targetLocked === true && after.target === cfg.target, `${switched.httpStatus} ${JSON.stringify(after)}`)
	// After the first sync only the password can change: another address or account is another sync target.
	const moved = await nc.post('/api/connection', { ...cfg, serverUrl: cfg.target === 'folder' ? '/No-such-folder' : cfg.serverUrl.replace(/\/$/, '') + '/other' })
	const otherAccount = cfg.target === 'folder' ? { httpStatus: 409 } : await nc.post('/api/connection', { ...cfg, email: 'someone-else' })
	check('another address or account is refused until disconnecting', moved.httpStatus === 409 && otherAccount.httpStatus === 409, `${moved.httpStatus} ${otherAccount.httpStatus}`)
	if (cfg.target !== 'folder') {
		// Settings are tested before they are stored: a wrong password keeps the working connection and the notes.
		const notesBefore = (await nc.notes()).length
		const broken = await nc.post('/api/connection', { ...cfg, password: 'wrong-password' })
		const kept = await nc.get('/api/connection')
		const resync = await nc.syncAll()
		check('a wrong password is not stored (connection and notes kept)', broken.ok === false && kept.configured && (await nc.notes()).length === notesBefore && resync.result?.done && !resync.result.error, `${JSON.stringify(broken).slice(0, 200)} ${JSON.stringify(kept)} ${JSON.stringify(resync.result)}`)
	}

	if (cfg.e2ee) {
		check('encrypted target detected, notes locked', sync.e2ee?.enabled && !sync.e2ee.unlocked && sync.e2ee.pending > 0, JSON.stringify(sync.e2ee))
		check('no notes listed while locked', (await nc.notes()).length === 0)
		const wrong = await nc.post('/api/e2ee/unlock', { password: 'wrong' })
		check('wrong master password is rejected', wrong.httpStatus === 403, JSON.stringify(wrong))
		const unlock = await nc.post('/api/e2ee/unlock', { password: MASTER_PASSWORD })
		check('unlock with the master password', unlock.e2ee?.unlocked && unlock.e2ee.pending === 0, JSON.stringify(unlock))
	}

	// What the Joplin app created
	const folders = (await nc.get('/api/folders')).folders || []
	const top = folders.find((f) => f.title === 'Test Notebook')
	const sub = folders.find((f) => f.title === 'Sub Notebook')
	check('notebooks synced, with hierarchy', top && sub && sub.parentId === top.id, folders.map((f) => f.title).join(', '))
	const titles = (await nc.notes()).map((n) => n.title).sort()
	check('all seeded notes synced', JSON.stringify(titles) === JSON.stringify(SEEDED_NOTES), titles.join(', '))
	check('trashed note is in the trash view', (await nc.notes('?view=trash')).some((n) => n.title === 'To be trashed'))
	const md = await nc.noteByTitle('Markdown basics')
	check('Markdown note: umlauts, emoji, table, checklist', md?.body.includes('äöü') && md.body.includes('🧀') && md.body.includes('| Apple | 1.20 |') && md.body.includes('- [x] Cheese'))
	check('tag synced', md?.tags.some((t) => t.title === 'important'), JSON.stringify(md?.tags))
	const milk = await nc.noteByTitle('Buy milk')
	check('to-do with due date', milk?.isTodo && milk.todoDue === 1893456000000, JSON.stringify(milk && { isTodo: milk.isTodo, due: milk.todoDue }))
	const done = await nc.noteByTitle('Done task')
	check('completed to-do', done?.isTodo && done.todoCompleted > 0)
	const long = await nc.noteByTitle('Long note')
	check('long note (more than one encryption block)', long?.body.length > 65536 && long.body.includes('x😀Line with ü'), long?.body.length)
	const meeting = await nc.noteByTitle('Meeting notes')
	check('note in sub-notebook', meeting?.parentId === sub?.id)
	const img = await nc.noteByTitle('With image')
	const res = Object.values(img?.resources || {})
	check('attachments listed', res.length === 2, res.map((r) => r.title).join(', '))
	for (const r of res) {
		const file = r.title === 'mountains.png' ? 'mountains.png' : 'notes.csv'
		const response = await nc.request('GET', '/api/resources/' + r.id, undefined, { raw: true })
		const body = Buffer.from(await response.arrayBuffer())
		check(`attachment ${file} served unchanged`, sha256(body) === sha256(readFileSync(join(ATTACHMENTS, file))), `${body.length} bytes`)
		// Images inline with their type; a CSV as a download that no page can load as script.
		const type = response.headers.get('content-type') || ''
		const disposition = response.headers.get('content-disposition') || ''
		check(`attachment ${file} served with a safe type`, file === 'mountains.png'
			? type.startsWith('image/png') && disposition.startsWith('inline')
			: type.startsWith('application/octet-stream') && disposition.startsWith('attachment'), `${type}; ${disposition}`)
	}
	// draw.io diagrams (Joplin draw.io plugin format)
	const diagramIds = (body) => [...(body || '').matchAll(/!\[drawio\]\(:\/([0-9a-f]{32})\)/g)].map((m) => m[1])
	const resource = async (id) => {
		const r = await nc.request('GET', '/api/resources/' + id, undefined, { raw: true })
		return { type: r.headers.get('content-type') || '', body: Buffer.from(await r.arrayBuffer()) }
	}
	const diagramNotes = { 'Diagram simple': ['simple.drawio.svg'], 'Diagram complex': ['complex.drawio.svg', 'flow.drawio.png'], 'Diagram with picture': ['with-picture.drawio.svg'] }
	const diagrams = {}
	for (const [title, files] of Object.entries(diagramNotes)) {
		const n = await nc.noteByTitle(title)
		const ids = diagramIds(n?.body)
		check(`${title}: diagram links`, ids.length === files.length, n?.body)
		for (const [i, file] of files.entries()) {
			const r = ids[i] ? await resource(ids[i]) : { type: '', body: Buffer.alloc(0) }
			const svg = file.endsWith('.svg')
			check(`${title}: ${file} served unchanged`, sha256(r.body) === sha256(readFileSync(join(DRAWIO, file))) && r.type.startsWith(svg ? 'image/svg+xml' : 'image/png'), `${r.type}, ${r.body.length} bytes`)
			check(`${title}: ${file} keeps the embedded diagram`, svg ? r.body.toString().includes('content="&lt;mxfile') : r.body.includes('tEXtmxfile'))
			diagrams[file] = { note: n, id: ids[i], body: r.body }
		}
	}
	check('diagram with picture: embedded PNG served', diagrams['with-picture.drawio.svg']?.body.toString().includes('xlink:href="data:image/png;base64,iVBORw0KGgo'))
	check('complex diagram: both pages and umlauts', /name=&quot;Übersicht&quot;.*name=&quot;Seite 2 – Details&quot;/s.test(diagrams['complex.drawio.svg']?.body.toString() || ''))

	const search = await nc.notes('?q=' + encodeURIComponent('Green tea'))
	check('full-text search', search.length === 1 && search[0].title === 'Markdown basics', search.map((n) => n.title).join(','))

	// Changes made in JoplinNC
	const created = await nc.post('/api/notes', { parentId: top.id, title: 'Created by JoplinNC', body: 'Hello from JoplinNC äöü 👋' })
	check('create note', created.note?.id, JSON.stringify(created))
	const newId = created.note?.id
	const math = await nc.noteByTitle('Math and code')
	const edit = await nc.put('/api/notes/' + math.id, { baseUpdatedTime: math.baseUpdatedTime, title: 'Math and code (edited)', body: math.body + '\nEdited by JoplinNC' })
	check('edit title and body', edit.note && !edit.conflictId, JSON.stringify(edit).slice(0, 200))
	check('complete a to-do', (await nc.put('/api/notes/' + milk.id, { todoCompleted: true })).note?.todoCompleted > 0)
	check('add a tag', (await nc.post(`/api/notes/${meeting.id}/tags`, { title: 'fromnc' })).httpStatus === 200)
	const nb = await nc.post('/api/folders', { title: 'NC Notebook' })
	check('create notebook', nb.folder?.id || nb.id, JSON.stringify(nb))
	const nbId = nb.folder?.id || nb.id
	check('move note to another notebook', (await nc.put('/api/notes/' + meeting.id, { parentId: nbId })).note?.parentId === nbId)
	check('move note to the trash', (await nc.post(`/api/notes/${done.id}/trash`)).httpStatus === 200)
	const trashed = (await nc.notes('?view=trash')).find((n) => n.title === 'To be trashed')
	check('delete a note permanently', (await nc.del('/api/notes/' + trashed.id)).httpStatus === 200)
	const form = new FormData()
	const attText = 'Attachment from JoplinNC äöü\n' + 'y'.repeat(150000)
	form.append('file', new Blob([attText], { type: 'text/plain' }), 'fromnc.txt')
	const att = await nc.post('/api/resources', form)
	const attId = att.resource?.id || att.id
	check('upload attachment', attId, JSON.stringify(att).slice(0, 200))
	// Right after the upload, before any sync (with E2EE this used to fail: the cache held plain text).
	const attBack = await nc.request('GET', '/api/resources/' + attId, undefined, { raw: true })
	const attBody = Buffer.from(await attBack.arrayBuffer())
	check('uploaded attachment served unchanged at once', attBack.status === 200 && sha256(attBody) === sha256(Buffer.from(attText)), `${attBack.status}, ${attBody.length} bytes`)
	const createdNote = (await nc.get('/api/notes/' + newId)).note
	const linked = await nc.put('/api/notes/' + newId, { baseUpdatedTime: createdNote.baseUpdatedTime, body: createdNote.body + `\n\n[fromnc.txt](:/${attId})` })
	check('link attachment in note', linked.note?.body.includes(attId))
	// Edit a diagram like the draw.io editor does: save a new attachment, replace the link
	const simple = diagrams['simple.drawio.svg']
	const editedSvg = Buffer.from(readFileSync(join(DRAWIO, 'simple.drawio.svg'), 'utf8').replaceAll('End', 'Ende (JoplinNC)'))
	const diagramForm = new FormData()
	diagramForm.append('file', new Blob([editedSvg], { type: 'image/svg+xml' }), 'diagram.svg')
	diagramForm.append('title', DRAWIO_TITLE)
	const saved = await nc.post('/api/resources', diagramForm)
	const newDiagramId = saved.resource?.id
	check('edit diagram: new attachment saved', newDiagramId && saved.resource.title === DRAWIO_TITLE, JSON.stringify(saved).slice(0, 200))
	const simpleNote = (await nc.get('/api/notes/' + simple.note.id)).note
	const relinked = await nc.put('/api/notes/' + simple.note.id, { baseUpdatedTime: simpleNote.baseUpdatedTime, body: simpleNote.body.replace(simple.id, newDiagramId) })
	check('edit diagram: link replaced', diagramIds(relinked.note?.body).join() === newDiagramId)

	const linker = await nc.post('/api/notes', { parentId: top.id, title: 'Links to created', body: `See [the note](:/${newId})` })
	const backlinks = (await nc.get('/api/notes/' + newId)).note?.backlinks || []
	check('backlink shown', backlinks.some((b) => b.id === linker.note?.id), JSON.stringify(backlinks))
	const unlinked = await nc.put('/api/notes/' + linker.note?.id, { baseUpdatedTime: linker.note?.baseUpdatedTime, body: 'No link any more' })
	const backlinksAfter = (await nc.get('/api/notes/' + newId)).note?.backlinks || []
	check('backlink gone when the link is removed', unlinked.note && !backlinksAfter.some((b) => b.id === linker.note?.id), JSON.stringify(backlinksAfter))

	// A note with tags and the properties of an older note, in one request (duplicates, templates, imports)
	const older1 = await nc.post('/api/notes', { parentId: top.id, title: 'With properties', body: 'x', isTodo: true, tags: ['from one', 'from two'],
		properties: { createdTime: 1e12, updatedTime: 1.1e12, todoCompleted: 1.2e12, author: 'Eve', sourceUrl: 'https://example.com/a', latitude: 46.5 } })
	check('note created with tags and properties', older1.note?.tags?.length === 2 && older1.note.createdTime === 1e12 && older1.note.updatedTime === 1.1e12 && older1.note.author === 'Eve', JSON.stringify(older1).slice(0, 200))

	// Search filters of the Joplin apps, on the real database
	const found = async (q) => (await nc.get('/api/notes?sort=title&q=' + encodeURIComponent(q))).notes?.map((note) => note.title) ?? []
	const everything = await found('')
	const todos = await found('type:todo')
	check('search: to-dos and other notes', todos.length > 0 && todos.length + (await found('type:note')).length === everything.length, todos.join(', '))
	const tagged = await found('tag:fromnc')
	const untagged = await found('-tag:fromn*')
	check('search: tag, and without the tag', tagged.length > 0 && tagged.length + untagged.length === everything.length && !untagged.includes(tagged[0]), JSON.stringify([tagged, untagged]).slice(0, 200))
	check('search: title and phrase', JSON.stringify(await found('title:"markdown basics"')) === '["Markdown basics"]' && (await found('title:"basics markdown"')).length === 0)
	check('search: dates', (await found('updated:day-1')).length > 0 && (await found('created:year+1')).length === 0)
	check('search: words to mark', JSON.stringify((await nc.get('/api/notes?q=' + encodeURIComponent('title:markdown "a b" -no'))).words) === '["markdown","a b"]')

	// Note list: limit with "truncated", excerpts instead of bodies, title order
	const limited = await nc.get('/api/notes?limit=2&sort=title')
	const allByTitle = (await nc.get('/api/notes?sort=title')).notes || []
	check('note list: limit and truncated flag', limited.notes?.length === 2 && limited.truncated === true && allByTitle.length > 2, JSON.stringify(limited).slice(0, 200))
	check('note list: first notes of the title order', limited.notes?.map((n) => n.id).join() === allByTitle.slice(0, 2).map((n) => n.id).join())
	check('note list: excerpts, no bodies', allByTitle.every((n) => n.body === undefined) && allByTitle.some((n) => (n.excerpt || '') !== ''))
	check('note list: not truncated without limit', (await nc.get('/api/notes')).truncated === false)

	// History: save the current version, then read it back
	const before = (await nc.get('/api/notes/' + newId)).note
	const revData = revisionFor(before, (await nc.get(`/api/notes/${newId}/revisions`)).revisions)
	const rev = await nc.post(`/api/notes/${newId}/revisions`, revData)
	check('save a version to the note history', rev.id, JSON.stringify(rev))
	const versions = buildVersions((await nc.get(`/api/notes/${newId}/revisions`)).revisions)
	check('note history rebuilds the saved version', versions.at(-1)?.body === before.body)

	// The Joplin app sees JoplinNC's changes
	await cliSync(target)
	if (cfg.e2ee) joplin(target, 'e2ee', 'decrypt')
	const catNew = joplin(target, 'cat', newId)
	check('Joplin: created note readable', catNew.includes('Created by JoplinNC') && catNew.includes('Hello from JoplinNC äöü 👋'), catNew)
	const catMath = joplin(target, 'cat', math.id)
	check('Joplin: edited title and body', catMath.startsWith('Math and code (edited)') && catMath.includes('Edited by JoplinNC'), catMath.slice(0, 200))
	check('Joplin: to-do completed', /todo_completed: [1-9]/.test(joplin(target, 'cat', '-v', milk.id)))
	check('Joplin: note moved', joplin(target, 'cat', '-v', meeting.id).includes('parent_id: ' + nbId))
	const withProperties = joplin(target, 'cat', '-v', older1.note?.id)
	check('Joplin: properties of the created note', ['user_created_time: 2001-09-09T01:46:40.000Z', 'todo_completed: 1200000000000', 'source_url: https://example.com/a', 'latitude: 46.5'].every((line) => withProperties.includes(line)), withProperties)
	check('Joplin: tag added', joplin(target, 'tag', 'list', 'fromnc').includes('Meeting notes'))
	check('Joplin: note in trash', /deleted_time: [1-9]/.test(joplin(target, 'cat', '-v', done.id)))
	check('Joplin: permanently deleted note is gone', !joplin(target, 'cat', trashed.id).includes('To be trashed'))
	check('Joplin: new notebook', joplin(target, 'ls', '/').includes('NC Notebook'))
	const attFile = (await cliResource(target, cfg, attId, 'txt')).subarray(0, 40).toString()
	check('Joplin: attachment downloaded and readable', attFile.startsWith('Attachment from JoplinNC äöü'), attFile)
	check('Joplin: edited diagram linked', joplin(target, 'cat', simple.note.id).includes('resources/' + newDiagramId))
	const cliDiagram = await cliResource(target, cfg, newDiagramId, 'svg')
	check('Joplin: edited diagram downloaded unchanged', sha256(cliDiagram) === sha256(editedSvg), `${cliDiagram.length} bytes`)

	// Changes made in the Joplin app reach JoplinNC
	joplin(target, 'set', newId, 'body', 'Changed in Joplin')
	joplin(target, 'use', 'Test Notebook')
	joplin(target, 'mknote', 'Created in Joplin')
	joplin(target, 'rmnote', '-f', '-p', math.id)
	await cliSync(target)
	sync = await nc.syncAll()
	check('sync after changes in Joplin', sync.result?.done && !sync.result.error, JSON.stringify(sync.result))
	check('JoplinNC: note changed in Joplin', (await nc.get('/api/notes/' + newId)).note?.body === 'Changed in Joplin')
	check('JoplinNC: note created in Joplin', (await nc.notes()).some((n) => n.title === 'Created in Joplin'))
	check('JoplinNC: note deleted in Joplin is gone', (await nc.get('/api/notes/' + math.id)).httpStatus === 404)

	// Conflict: changed in Joplin while edited in JoplinNC
	const base = (await nc.get('/api/notes/' + long.id)).note
	joplin(target, 'set', long.id, 'body', 'Joplin version')
	await cliSync(target)
	const conflict = await nc.put('/api/notes/' + long.id, { baseUpdatedTime: base.baseUpdatedTime, body: 'JoplinNC version' })
	check('conflict detected, own text kept as conflict copy', conflict.conflictId, JSON.stringify(conflict).slice(0, 200))
	await nc.syncAll()
	const conflicts = await nc.notes('?view=conflicts')
	check('conflict copy in the Conflicts view', conflicts.some((n) => n.id === conflict.conflictId))
	check('other version kept in the note', (await nc.get('/api/notes/' + long.id)).note?.body === 'Joplin version')
	await cliSync(target)
	if (cfg.e2ee) joplin(target, 'e2ee', 'decrypt')
	check('Joplin: conflict copy arrives as conflict', /is_conflict: 1/.test(joplin(target, 'cat', '-v', conflict.conflictId)))

	// Changed in Joplin while edited in JoplinNC, by a browser that can merge: nothing is written, it gets the other version
	const merging = (await nc.post('/api/notes', { parentId: top.id, title: 'Merged note', body: 'one\ntwo\nthree' })).note
	await cliSync(target)
	if (cfg.e2ee) joplin(target, 'e2ee', 'decrypt')
	joplin(target, 'set', merging.id, 'body', 'one\ntwo\nTHREE')
	await cliSync(target)
	const elsewhere = await nc.put('/api/notes/' + merging.id, { baseUpdatedTime: merging.baseUpdatedTime, body: 'ONE\ntwo\nthree', merge: true })
	check('merging: the other version is returned, nothing saved', elsewhere.changedElsewhere === true && !elsewhere.conflictId && elsewhere.note?.body === 'one\ntwo\nTHREE', JSON.stringify(elsewhere).slice(0, 200))
	const mergedNote = await nc.put('/api/notes/' + merging.id, { baseUpdatedTime: elsewhere.note?.baseUpdatedTime, body: 'ONE\ntwo\nTHREE', merge: true })
	await cliSync(target)
	if (cfg.e2ee) joplin(target, 'e2ee', 'decrypt')
	check('merging: Joplin gets both changes', !mergedNote.changedElsewhere && joplin(target, 'cat', merging.id).includes('ONE\ntwo\nTHREE'), joplin(target, 'cat', merging.id))

	// A sync that sees an older version of a note just saved in JoplinNC: the sync target wins
	const olderNote = (await nc.get('/api/notes/' + newId)).note
	const older = await rawItem(cfg, newId)
	const newer = await nc.put('/api/notes/' + newId, { baseUpdatedTime: olderNote.baseUpdatedTime, body: 'Newer, saved in JoplinNC' })
	check('older version test: note saved', newer.note?.body === 'Newer, saved in JoplinNC', JSON.stringify(newer).slice(0, 200))
	await putRawItem(cfg, newId, older)
	sync = await nc.syncAll()
	check('sync that sees an older version of a just saved note completes', sync.result?.done && !sync.result.error, JSON.stringify(sync.result))
	check('older version: what the sync target holds is shown (read again, not skipped)', (await nc.get('/api/notes/' + newId)).note?.body === olderNote.body)

	// Trashing a large notebook renews the sync lock (here before every note)
	occ('config:app:set', 'joplinnc', 'lock_refresh_seconds', '--value', '0', '--type', 'integer')
	const big = await nc.post('/api/folders', { title: 'Large notebook' })
	const bigId = big.folder?.id || big.id
	const bulk = []
	for (let i = 1; i <= 25; i++) bulk.push((await nc.post('/api/notes', { parentId: bigId, title: 'Bulk note ' + i, body: 'Bulk ' + i })).note?.id)
	const trashedBig = await nc.post(`/api/folders/${bigId}/trash`)
	occ('config:app:delete', 'joplinnc', 'lock_refresh_seconds')
	check('trash a large notebook, renewing the sync lock for every note', trashedBig.httpStatus === 200 && bulk.every(Boolean), JSON.stringify(trashedBig).slice(0, 200))
	await cliSync(target)
	if (cfg.e2ee) joplin(target, 'e2ee', 'decrypt')
	check('Joplin: notes of the large notebook in the trash', [bulk[0], bulk.at(-1)].every((id) => /deleted_time: [1-9]/.test(joplin(target, 'cat', '-v', id))))

	// Organising: sub-notebooks, moving notebooks, tags, several notes at once, emptying the trash
	const upper = await nc.post('/api/folders', { title: 'Upper notebook' })
	const lower = await nc.post('/api/folders', { title: 'Lower notebook', parentId: upper.id })
	const several = []
	for (let i = 1; i <= 3; i++) several.push((await nc.post('/api/notes', { parentId: upper.id, title: 'Several ' + i, body: 'Several' })).note?.id)
	const movedNotes = await nc.post('/api/notes/batch', { ids: several, action: 'move', value: lower.id })
	const taggedNotes = await nc.post('/api/notes/batch', { ids: several, action: 'addTag', value: 'several' })
	check('several notes moved and tagged at once', movedNotes.done?.length === 3 && taggedNotes.done?.length === 3, JSON.stringify([movedNotes, taggedNotes]).slice(0, 200))
	const intoItself = await nc.post(`/api/folders/${upper.id}/move`, { parentId: lower.id })
	const toTheTop = await nc.post(`/api/folders/${lower.id}/move`, { parentId: '' })
	check('notebook moved to the top level, not into itself', intoItself.httpStatus === 400 && toTheTop.httpStatus === 200, `${intoItself.httpStatus} ${toTheTop.httpStatus}`)
	const tagIdOf = async (title) => (await nc.get('/api/folders')).allTags?.find((tag) => tag.title === title)?.id
	const renamedTag = await nc.put('/api/tags/' + await tagIdOf('several'), { title: 'many' })
	const deletedTag = await nc.del('/api/tags/' + await tagIdOf('fromnc'))
	check('tag renamed, another one deleted', renamedTag.httpStatus === 200 && deletedTag.httpStatus === 200 && !(await tagIdOf('fromnc')), `${renamedTag.httpStatus} ${deletedTag.httpStatus}`)
	const emptied = await nc.post('/api/trash/empty')
	check('trash emptied', emptied.deleted >= 26 && emptied.remaining === 0 && (await nc.notes('?view=trash')).length === 0, JSON.stringify(emptied))
	await cliSync(target)
	if (cfg.e2ee) joplin(target, 'e2ee', 'decrypt')
	const manyNotes = joplin(target, 'tag', 'list', 'many')
	check('Joplin: several notes moved and tagged', [1, 2, 3].every((i) => manyNotes.includes('Several ' + i)) && joplin(target, 'cat', '-v', several[0]).includes('parent_id: ' + lower.id), manyNotes)
	check('Joplin: notebook at the top level', joplin(target, 'ls', '/').includes('Lower notebook'))
	check('Joplin: deleted tag is gone, its note stays', !joplin(target, 'tag', 'list').includes('fromnc') && joplin(target, 'cat', meeting.id).includes('Meeting notes'))
	check('Joplin: trash emptied', !joplin(target, 'cat', bulk[0]).includes('Bulk note'))

	// Reminders: a notification for a to-do that becomes due, gone once the to-do is completed
	const reminderJob = JSON.parse(occ('background-job:list', '--class', 'OCA\\JoplinNC\\BackgroundJob\\ReminderJob', '--output', 'json'))[0]?.id
	const remind = () => occ('background-job:execute', '--force-execute', String(reminderJob))
	const turnedOn = await nc.post('/api/settings', { settings: { reminders: true } })
	remind()
	const dueNote = (await nc.post('/api/notes', { parentId: top.id, title: 'Water the plants', isTodo: true, todoDue: Date.now() + 1000 })).note
	await sleep(1500)
	remind()
	remind()
	const reminders = await nc.notifications()
	check('reminder: one notification with title and link', turnedOn.settings?.reminders && reminders.length === 1 && reminders[0].subject === 'Due: Water the plants' && reminders[0].link.endsWith('/apps/joplinnc/#/all/note/' + dueNote?.id), JSON.stringify([reminderJob, turnedOn, reminders]))
	if (cfg.e2ee) check('reminder: a session that is not unlocked sees no title', (await new Nextcloud().notifications())[0]?.subject === 'A to-do is due')
	await nc.put('/api/notes/' + dueNote?.id, { baseUpdatedTime: dueNote?.baseUpdatedTime, todoCompleted: true })
	check('reminder: gone when the to-do is completed', (await nc.notifications()).length === 0)

	// Export: a new profile of the Joplin app reads the JEX file; the Markdown files are compared with the notes
	await nc.syncAll()
	const exported = async (format) => (await nc.request('POST', '/api/export', { format }, { raw: true })).blob()
	const basics = await nc.noteByTitle('Markdown basics')
	const jex = await exported('jex')
	const jexPath = `/data/export-${target}.jex`
	toCli(jexPath, Buffer.from(await jex.arrayBuffer()))
	const newProfile = `import-${target}`
	const importOut = joplin(newProfile, 'import', jexPath, '--format', 'jex')
	joplin(newProfile, 'use', top.title)
	const inJoplin = joplin(newProfile, 'cat', 'Markdown basics')
	const important = joplin(newProfile, 'tag', 'list', 'important')
	check('export: Joplin imports the JEX file, with tags', basics && inJoplin.trim() === `Markdown basics\n\n${basics.body}`.trim() && important.includes('Markdown basics'), `${importOut} ${important} ${inJoplin}`)
	const entries = await readArchive(await exported('md'))
	const file = async (name) => (await entries.find((entry) => entry.name === name)?.read()) ?? new Blob([])
	const basicsFile = await (await file(`${top.title}/Markdown basics.md`)).text()
	check('export: Markdown files with front matter', basicsFile.startsWith('---\ntitle: Markdown basics\n') && basicsFile.includes('\n  - important\n') && basicsFile.endsWith(`---\n\n${basics?.body}`), `${entries.map((entry) => entry.name)} ${basicsFile}`)
	const imageFile = await (await file(`${top.title}/With image.md`)).text()
	const picturePath = /\]\(\.\.\/(_resources\/[^)]+\.png)\)/.exec(imageFile)?.[1]
	const picture = Buffer.from(await (await file(decodeURIComponent(picturePath ?? ''))).arrayBuffer())
	check('export: attachments, linked by their path', readdirSync(ATTACHMENTS).some((name) => sha256(readFileSync(join(ATTACHMENTS, name))) === sha256(picture)), `${picturePath} ${imageFile}`)
	check('export: nothing missing', !entries.some((entry) => entry.name === 'not-exported.txt') && !(await jex.text()).includes('not-exported.txt'))

	// Import: several notes with ids of the browser's choice; sending them again changes nothing
	const chosen = ['a', 'b'].map((c) => c.repeat(31) + '1')
	const toImport = chosen.map((id, i) => ({ id, parentId: top.id, title: 'Imported ' + i, body: `See :/${chosen[1 - i]}`, tags: ['imported'], properties: { createdTime: 1e12 } }))
	const importedNotes = await nc.post('/api/notes/import', { notes: toImport })
	const again = await nc.post('/api/notes/import', { notes: toImport.map((note) => ({ ...note, title: 'Changed' })) })
	const importedNote = (await nc.get('/api/notes/' + chosen[0])).note
	check('import: notes created with their ids, once', importedNotes.done?.length === 2 && again.done?.length === 2 && importedNote?.title === 'Imported 0' && importedNote.tags.length === 1 && importedNote.createdTime === 1e12, JSON.stringify([importedNotes, again, importedNote]))
	await cliSync(target)
	if (cfg.e2ee) joplin(target, 'e2ee', 'decrypt')
	check('Joplin: imported notes', joplin(target, 'cat', chosen[1]).includes('See :/' + chosen[0]) && joplin(target, 'tag', 'list', 'imported').includes('Imported 1'))

	// Full re-read (mark and sweep): a local item that is not on the sync target is removed
	const ghostSource = await nc.noteByTitle('Markdown basics')
	const ghost = 'deadbeef'.repeat(4)
	copyRow(ghostSource.id, ghost)
	const ghostBefore = await nc.get('/api/notes/' + ghost)
	check('sweep test: stray local note visible', ghostBefore.httpStatus === 200, JSON.stringify(ghostBefore).slice(0, 200))
	if (cfg.e2ee) {
		check('sealed values copied into another row cannot be read', ghostBefore.note?.title === '' && ghostBefore.note?.body === '' && ghostSource.title !== '', JSON.stringify(ghostBefore.note).slice(0, 200))
	}
	const listedBefore = (await nc.notes()).length
	occ('user:setting', NC_USER, 'joplinnc', 'scan_version', '--delete')
	sync = await nc.syncAll()
	check('full re-read completes', sync.result?.done && !sync.result.error, JSON.stringify(sync.result))
	check('full re-read removes the local note that is not on the sync target', (await nc.get('/api/notes/' + ghost)).httpStatus === 404)
	check('full re-read keeps all other notes', (await nc.notes()).length === listedBefore - 1)

	if (target === 'webdav' && process.env.BROWSER !== '0') {
		const diagramId = diagramIds((await nc.noteByTitle('Diagram simple'))?.body)[0]
		await browserChecks({ check, nc: NC, user: NC_USER, password: NC_PASS, occ, folderId: top.id, diagramId })
	}

	if (cfg.e2ee) {
		const leaked = plainTextInDatabase()
		check('database holds no plain text of encrypted notes', leaked === '0', leaked)
		const lock = await nc.post('/api/e2ee/lock')
		check('lock', lock.e2ee && !lock.e2ee.unlocked, JSON.stringify(lock))
		const afterLock = (await nc.get('/api/notes/' + newId)).note
		check('nothing readable after locking', afterLock?.title === '' && afterLock?.body === '', JSON.stringify(afterLock).slice(0, 120))
		const write = await nc.post('/api/notes', { parentId: top.id, title: 'x' })
		check('writing refused while locked', write.httpStatus === 423, JSON.stringify(write))
	}

	// Encryption turned on later in a Joplin app: the plain copies are removed
	if (!cfg.e2ee) {
		// First the changes made in the browser: Joplin only encrypts the notes it knows, and those it did not have yet stay plain.
		await cliSync(target)
		const enableOut = joplin(target, 'e2ee', 'enable', '--password', 'Later-Master-1')
		// The CLI may stop its first sync after enabling (it re-uploads every item): sync again until it is done.
		let cliOut = ''
		for (let attempt = 0; attempt < 3; attempt++) {
			cliOut = await cliSync(target)
			sync = await nc.syncAll()
			if (sync.e2ee?.enabled) break
		}
		check('encryption turned on in Joplin is detected', sync.e2ee?.enabled && !sync.e2ee.unlocked, `${JSON.stringify(sync.e2ee)} enable: ${enableOut.slice(-300)} sync: ${cliOut.slice(-300)}`)
		check('encryption turned on: no notes listed until unlocked', (await nc.notes()).length === 0)
		const leaked = plainTextInDatabase()
		check('encryption turned on: plain copies removed from the database', leaked === '0', leaked)
		const unlocked = await nc.post('/api/e2ee/unlock', { password: 'Later-Master-1' })
		check('encryption turned on: unlock', unlocked.e2ee?.unlocked && unlocked.e2ee.pending === 0, JSON.stringify(unlocked.e2ee))
		check('encryption turned on: notes readable after unlocking', (await nc.noteByTitle('Markdown basics'))?.body.includes('äöü'))
	}

	// Disconnect: everything local is deleted, the sync target stays untouched
	const remoteBefore = await remoteSnapshot(cfg)
	check('sync target listed before disconnecting', remoteBefore.split('\n').length > 10, remoteBefore.slice(0, 200))
	const gone = await nc.del('/api/connection')
	check('disconnect', gone.httpStatus === 200 && gone.configured === false, JSON.stringify(gone))
	check('connection settings removed', (await nc.get('/api/connection')).configured === false)
	check('no notes listed after disconnecting', (await nc.notes()).length === 0 && (await nc.notes('?view=trash')).length === 0)
	check('database rows deleted', sql('select count(*) from oc_joplinnc_items') === '0')
	check('stored credentials and sync state deleted', !/joplinnc/.test(occ('user:setting', NC_USER)), occ('user:setting', NC_USER))
	const cached = compose('exec', '-T', '-u', 'www-data', 'nextcloud', 'sh', '-c', 'find data/appdata_*/joplinnc -type f 2>/dev/null | wc -l').trim()
	check('attachment cache and sync state files deleted', cached === '0', cached)
	check('nothing changed on the sync target', (await remoteSnapshot(cfg)) === remoteBefore)
}

/**
 * Syncs the Joplin terminal app. The test server has its login rate limit turned off
 * (JOPLIN_IS_TESTING); should a server still answer "Too many login attempts", wait and retry.
 */
async function cliSync(target) {
	let out = ''
	for (let attempt = 1; attempt <= 6; attempt++) {
		out = joplin(target, 'sync')
		const wait = /Too many login attempts\. Please try again in (\d+) seconds/.exec(out)
		if (!wait && !/Too many/i.test(out)) return out
		await sleep(((wait ? Number(wait[1]) : 10) + 2) * 1000)
	}
	return out
}

/** An attachment as the Joplin terminal app has it, which downloads (and decrypts) them in the background after a sync. */
async function cliResource(target, cfg, id, ext) {
	for (let i = 0; i < 10; i++) {
		if (i) {
			await sleep(2000)
			await cliSync(target)
			if (cfg.e2ee) joplin(target, 'e2ee', 'decrypt')
		}
		const b64 = compose('exec', '-T', 'cli', 'sh', '-c', `base64 -w0 /data/${target}/resources/${id}.${ext} 2>/dev/null || true`).trim()
		if (b64) return Buffer.from(b64, 'base64')
	}
	return Buffer.alloc(0)
}

/** Fingerprint of everything on the sync target (names and change dates), read without JoplinNC. */
async function remoteSnapshot(cfg) {
	if (cfg.target === 'joplinserver') return compose('exec', '-T', 'cli', 'node', '/seed/server-snapshot.mjs', cfg.email, cfg.password).trim()
	const folder = NC + davPath(cfg)
	const lines = []
	for (const sub of ['/', '/.resource/']) {
		const res = await fetchRetry(folder + sub, {
			method: 'PROPFIND',
			headers: { Authorization: 'Basic ' + Buffer.from(`${NC_USER}:${NC_PASS}`).toString('base64'), Depth: '1' },
		})
		const xml = await res.text()
		for (const r of xml.split('<d:response>').slice(1)) {
			lines.push((r.match(/<d:href>([^<]*)/)?.[1] || '') + ' ' + (r.match(/<d:getetag>([^<]*)/)?.[1] || ''))
		}
	}
	return lines.sort().join('\n')
}

/** Occurrences of words of the test notes in the stored items (title, body, meta); '0' when encrypted. */
function plainTextInDatabase() {
	return compose('exec', '-T', '-u', 'www-data', 'nextcloud', 'php', '-r',
		'$db = new PDO("sqlite:/var/www/html/data/nextcloud.db"); $n = 0;'
		+ 'foreach ($db->query("select title||coalesce(body,\'\')||coalesce(meta,\'\') from oc_joplinnc_items") as $r) foreach (["Green tea","Hello from JoplinNC","Changed in Joplin","Test Notebook","mountains.png","Joplin version","JoplinNC version"] as $w) $n += substr_count($r[0], $w);'
		+ 'echo $n;').trim()
}

/** Copies a stored item to another item id (a local item that does not exist on the sync target). */
function copyRow(fromId, toId) {
	compose('exec', '-T', '-u', 'www-data', 'nextcloud', 'php', '-r',
		'$db = new PDO("sqlite:/var/www/html/data/nextcloud.db");'
		+ `$r = $db->query("select * from oc_joplinnc_items where item_id = '${fromId}'")->fetch(PDO::FETCH_ASSOC);`
		+ `unset($r["id"]); $r["item_id"] = "${toId}"; $r["updated_time"] = 1; $cols = array_keys($r);`
		+ '$db->prepare("insert into oc_joplinnc_items (" . implode(",", $cols) . ") values (" . implode(",", array_fill(0, count($cols), "?")) . ")")->execute(array_values($r));')
}

/** WebDAV path of a WebDAV or own-files sync folder. */
function davPath(cfg) {
	return cfg.target === 'folder' ? `/remote.php/dav/files/${NC_USER}${cfg.serverUrl}` : new URL(cfg.serverUrl).pathname
}

/** Raw sync item <id>.md as stored on the sync target, read without JoplinNC. */
async function rawItem(cfg, id) {
	if (cfg.target === 'joplinserver') {
		return Buffer.from(compose('exec', '-T', 'cli', 'node', '/seed/server-item.mjs', cfg.email, cfg.password, 'get', id + '.md').trim(), 'base64')
	}
	const res = await fetchRetry(`${NC}${davPath(cfg)}/${id}.md`, { method: 'GET', headers: { Authorization: 'Basic ' + Buffer.from(`${NC_USER}:${NC_PASS}`).toString('base64') } })
	return Buffer.from(await res.arrayBuffer())
}

/** Writes a raw sync item <id>.md to the sync target, as another Joplin app would. */
async function putRawItem(cfg, id, content) {
	if (cfg.target === 'joplinserver') {
		execFileSync('docker', ['compose', '-f', join(HERE, 'docker-compose.yml'), 'exec', '-T', 'cli', 'node', '/seed/server-item.mjs', cfg.email, cfg.password, 'put', id + '.md'], { input: content.toString('base64') })
		return
	}
	await fetchRetry(`${NC}${davPath(cfg)}/${id}.md`, { method: 'PUT', headers: { Authorization: 'Basic ' + Buffer.from(`${NC_USER}:${NC_PASS}`).toString('base64') }, body: content })
}

/** Runs one SQL query against the Nextcloud SQLite database and returns the first column of the first row. */
function sql(query) {
	return compose('exec', '-T', '-u', 'www-data', 'nextcloud', 'php', '-r',
		`$db = new PDO("sqlite:/var/www/html/data/nextcloud.db"); echo $db->query(${JSON.stringify(query)})->fetchColumn();`).trim()
}

// ---------------------------------------------------------------- main

const wanted = process.argv.slice(2).filter((a) => TARGETS[a])
const targets = wanted.length ? wanted : Object.keys(TARGETS)
try {
	await setup(targets)
	for (const t of targets) {
		try {
			await run(t)
		} catch (e) {
			check('scenario ran to the end', false, e.stack || e.message)
		}
	}
} catch (e) {
	check('setup', false, e.stack || e.message)
}
const failed = writeReport()
console.log(`\n${results.length - failed} passed, ${failed} failed. Report: tests/integration/results/results.md`)
process.exit(failed ? 1 : 0)
