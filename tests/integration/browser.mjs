// SPDX-License-Identifier: AGPL-3.0-or-later
// Checks of the JoplinNC page in a real browser (Chrome or Chromium, via puppeteer-core), run by
// run.mjs inside a scenario while it is connected. The draw.io editor is replaced by a small
// fake that speaks the same postMessage protocol; failures of the server are simulated by
// answering single requests in the browser.
import { existsSync, mkdtempSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join } from 'node:path'
import puppeteer from 'puppeteer-core'

const FAKE_DRAWIO = 'https://drawio.test/'
const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms))

/** draw.io in embed mode, reduced to what JoplinNC uses: init, load, save (with exit), export, dialog, exit. */
const FAKE_DRAWIO_HTML = `<!DOCTYPE html><html><body><script>
window.received = []
const send = (m) => parent.postMessage(JSON.stringify(m), '*')
addEventListener('message', (e) => {
	const m = JSON.parse(e.data)
	received.push(m)
	if (m.action === 'load') send({ event: 'save', xml: '<mxfile>edited</mxfile>', exit: true })
	if (m.action === 'export') {
		const svg = '<svg xmlns="http://www.w3.org/2000/svg" content="&lt;mxfile&gt;edited in the browser test&lt;/mxfile&gt;" width="20" height="20"><rect width="20" height="20"/></svg>'
		send({ event: 'export', data: 'data:image/svg+xml;base64,' + btoa(svg), xml: m.xml })
	}
	if (m.action === 'dialog') setTimeout(() => send({ event: 'exit' }), 300)
})
send({ event: 'init' })
</script></body></html>`

export function findChrome() {
	return [process.env.CHROME, '/usr/bin/google-chrome', '/usr/bin/chromium', '/usr/bin/chromium-browser'].find((p) => p && existsSync(p))
}

/**
 * @param {object} o
 * @param {(name: string, ok: boolean, detail?: string) => void} o.check
 * @param {string} o.nc Nextcloud base URL
 * @param {string} o.user
 * @param {string} o.password
 * @param {(...args: string[]) => string} o.occ
 * @param {string} o.folderId notebook for the test note
 * @param {string} o.diagramId an existing draw.io attachment
 */
export async function browserChecks({ check, nc, user, password, occ, folderId, diagramId }) {
	const chrome = findChrome()
	if (!chrome) {
		check('browser: Chrome or Chromium found (set CHROME=…)', false)
		return
	}
	// Its welcome dialog would cover the page.
	occ('app:disable', 'firstrunwizard')
	// The checks look for English labels. British English also checks l10n/en_GB.json: without it,
	// Nextcloud would follow the browser's language (German on a German desktop).
	occ('user:setting', user, 'core', 'lang', 'en_GB')
	occ('config:app:set', 'joplinnc', 'drawio_url', '--value', FAKE_DRAWIO)
	const browser = await puppeteer.launch({ executablePath: chrome, headless: true, args: ['--no-first-run', '--lang=en-GB', '--disable-site-isolation-trials', '--disable-features=IsolateOrigins,site-per-process'], defaultViewport: { width: 1440, height: 900 } })
	const errors = []
	try {
		const page = await browser.newPage()
		page.on('pageerror', (e) => errors.push(e.message))
		page.on('dialog', (d) => d.accept())
		/** Answers for requests whose URL matches: [RegExp, method, {status, body, contentType}] */
		let fakes = []
		await page.setRequestInterception(true)
		page.on('request', (req) => {
			if (req.isInterceptResolutionHandled()) return
			if (req.url().startsWith(FAKE_DRAWIO)) {
				req.respond({ status: 200, contentType: 'text/html', body: FAKE_DRAWIO_HTML })
				return
			}
			const fake = fakes.find(([re, method]) => re.test(req.url()) && req.method() === method)
			if (fake) req.respond({ status: fake[2].status ?? 200, contentType: 'application/json', body: JSON.stringify(fake[2].body) })
			else req.continue()
		})
		const app = nc + '/index.php/apps/joplinnc/'
		const go = async (hash = '') => {
			await page.goto('about:blank')
			await page.goto(app + hash, { waitUntil: 'networkidle2' })
			await sleep(1500)
		}
		const api = (method, path, body) => page.evaluate(async (method, path, body) => {
			const res = await fetch(OC.generateUrl('/apps/joplinnc' + path), {
				method,
				headers: { requesttoken: OC.requestToken, 'Content-Type': 'application/json' },
				body: body ? JSON.stringify(body) : undefined,
			})
			return res.json()
		}, method, path, body)
		const text = () => page.evaluate(() => document.body.innerText)
		/** Waits until the note view shows the rendered note, its diagrams marked as editable. */
		const rendered = () => page.waitForFunction(() => document.querySelector('.note-view iframe')?.contentDocument?.querySelector('img[alt="drawio"][title]'), { timeout: 30000 })
		/** Clicks the first element with this text or label, waiting up to 10 s for it to appear. */
		const clickText = async (selector, label) => {
			for (let i = 0; i < 40; i++) {
				for (const el of await page.$$(selector)) {
					if ((await el.evaluate((n) => (n.textContent + ' ' + (n.getAttribute('aria-label') || '')).trim())).includes(label)) {
						await el.click()
						return true
					}
				}
				await sleep(250)
			}
			return false
		}
		/** Opens the editor of the shown note; clicks again if the first click came too early. */
		const openEditor = async () => {
			for (let i = 0; i < 4; i++) {
				await clickText('.note-view__titlebar button', 'Edit')
				if (await page.waitForSelector('.cm-content', { timeout: 5000 }).catch(() => null)) {
					return
				}
			}
			const shown = await page.evaluate(() => [location.hash, document.querySelector('.note-view')?.innerText.slice(0, 200)].join(' | '))
			throw new Error('the editor did not open: ' + shown)
		}

		await page.goto(nc + '/login', { waitUntil: 'networkidle2' })
		await page.type('#user', user)
		await page.type('#password', password)
		await Promise.all([page.waitForNavigation({ waitUntil: 'networkidle2' }), page.keyboard.press('Enter')])
		await go()

		// A note with code, maths, an in-note link, an external link, a diagram and enough text to scroll
		const filler = Array.from({ length: 120 }, (_, i) => `Line ${i + 1} of the browser test note.`).join('\n\n')
		const body = '[Jump down](#target-heading) and [external](https://example.com/page)\n\n'
			+ '```js\nconst answer = 42\n```\n\n$E = mc^2$\n\n'
			+ `![drawio](:/${diagramId})\n\n${filler}\n\n## Target heading\n\nEnd.`
		const created = await api('POST', '/api/notes', { parentId: folderId, title: 'Browser test note', body })
		const noteId = created.note?.id
		check('browser: test note created', !!noteId, JSON.stringify(created).slice(0, 200))

		// Rendering: highlight.js and KaTeX are loaded for the note that needs them
		await go(`#/all/note/${noteId}`)
		await rendered().catch(() => {})
		const shown = await page.$eval('.note-view iframe', (f) => ({
			keyword: f.contentDocument.querySelector('code .hljs-keyword')?.textContent,
			katex: !!f.contentDocument.querySelector('.katex'),
			diagram: !!f.contentDocument.querySelector('img[alt="drawio"]'),
		})).catch((e) => ({ error: e.message }))
		check('browser: code highlighted, maths and diagram shown', shown.keyword === 'const' && shown.katex && shown.diagram, JSON.stringify(shown))
		const hash = await page.evaluate(() => location.hash)
		check('browser: the opened note stays in the address after loading', hash === `#/all/note/${noteId}`, hash)

		// Search words are marked once typing pauses
		await page.type('.note-list__search input', 'browser tes', { delay: 30 })
		await sleep(1500)
		const marks = await page.$eval('.note-view iframe', (f) => [...f.contentDocument.querySelectorAll('mark.joplinnc-hit')].map((m) => m.textContent))
		check('browser: search words marked in the note', marks.length > 0 && marks.every((m) => /^(browser|tes)$/i.test(m)), marks.slice(0, 5).join(','))

		// Saving a diagram from the note view
		await go(`#/all/note/${noteId}`)
		await rendered()
		await page.$eval('.note-view iframe', (f) => f.contentDocument.querySelector('img[alt="drawio"]').click())
		await page.waitForSelector('.diagram-dialog', { timeout: 20000 }).catch(() => {})
		await page.waitForFunction(() => !document.querySelector('.diagram-dialog'), { timeout: 20000 }).catch(() => {})
		let afterSave = null
		let newId = null
		for (let i = 0; i < 20 && (!newId || newId === diagramId); i++) {
			if (i) await sleep(500)
			afterSave = (await api('GET', '/api/notes/' + noteId)).note
			newId = /!\[drawio\]\(:\/([0-9a-f]{32})\)/.exec(afterSave?.body || '')?.[1]
		}
		check('browser: diagram saved from the note view (new attachment linked)', newId && newId !== diagramId, newId)
		const resource = newId ? await page.evaluate(async (url) => (await fetch(url)).text(), `${app}api/resources/${newId}`) : ''
		check('browser: saved diagram keeps the draw.io data', resource.includes('edited in the browser test'), resource.slice(0, 120))

		// …and the error when the upload fails
		fakes = [[/\/api\/resources$/, 'POST', { status: 500, body: { error: 'Storage is full' } }]]
		await go(`#/all/note/${noteId}`)
		await rendered()
		await page.$eval('.note-view iframe', (f) => f.contentDocument.querySelector('img[alt="drawio"]').click())
		let dialog = null
		for (let i = 0; i < 40 && !dialog; i++) {
			await sleep(250)
			const frame = page.frames().find((f) => f.url().startsWith(FAKE_DRAWIO))
			dialog = frame ? await frame.evaluate(() => window.received.find((m) => m.action === 'dialog')).catch(() => null) : null
		}
		check('browser: failed diagram upload reported in the editor', dialog?.message === 'Storage is full', JSON.stringify(dialog))
		await page.waitForFunction(() => !document.querySelector('.diagram-dialog'), { timeout: 10000 }).catch(() => {})
		check('browser: note unchanged after the failed upload', (await api('GET', '/api/notes/' + noteId)).note?.body === afterSave.body)
		fakes = []

		// Editor preview: in-note links scroll, other links open outside, the place is kept while typing
		await go(`#/all/note/${noteId}`)
		await rendered()
		await openEditor()
		await clickText('.note-editor__layouts button', 'Editor and preview')
		await page.waitForFunction(() => document.querySelector('.note-editor__preview')?.contentDocument?.getElementById('target-heading'), { timeout: 20000 }).catch(() => {})
		await page.evaluate(() => {
			window.openedLinks = []
			window.open = (url) => window.openedLinks.push(url)
		})
		await page.$eval('.note-editor__preview', (f) => f.contentDocument.querySelector('a[href="#target-heading"]').click())
		await sleep(500)
		const jumped = await page.$eval('.note-editor__preview', (f) => ({ y: f.contentWindow.scrollY, url: f.contentWindow.location.href }))
		check('browser: preview link to a heading scrolls there', jumped.y > 500 && jumped.url === 'about:srcdoc', JSON.stringify(jumped))
		await page.$eval('.note-editor__preview', (f) => f.contentDocument.querySelector('a[href="https://example.com/page"]').click())
		await sleep(300)
		const opened = await page.evaluate(() => window.openedLinks)
		const stayed = await page.$eval('.note-editor__preview', (f) => f.contentWindow.location.href)
		check('browser: external preview link opens outside the preview', opened.join() === 'https://example.com/page' && stayed === 'about:srcdoc', `${opened} ${stayed}`)

		await page.$eval('.note-editor__preview', (f) => f.contentWindow.scrollTo(0, 800))
		await page.click('.cm-content')
		await page.keyboard.press('End')
		await page.keyboard.type(' typed')
		await page.waitForFunction(() => document.querySelector('.note-editor__preview')?.contentDocument?.body?.innerText.includes('typed'), { timeout: 10000 }).catch(() => {})
		await sleep(500)
		const kept = await page.$eval('.note-editor__preview', (f) => f.contentWindow.scrollY)
		check('browser: preview keeps its scroll position while typing', Math.abs(kept - 800) < 50, String(kept))
		await clickText('.note-editor button', 'Done')
		await sleep(1500)

		// Printing: only the note, from a frame of its own (headless browsers show no dialog)
		await go(`#/all/note/${noteId}`)
		await rendered()
		await clickText('.note-view__titlebar button', 'Note actions')
		await clickText('button', 'Print or save as PDF')
		const printed = await page.waitForFunction(() => {
			const doc = document.querySelector('iframe[sandbox="allow-same-origin allow-modals"]')?.contentDocument
			return doc?.querySelector('h1.joplinnc-title') && doc.images[0]?.complete ? { title: doc.title, image: doc.images[0].naturalWidth, end: doc.body.textContent.includes('Target heading') } : null
		}, { timeout: 15000 }).then((handle) => handle.jsonValue()).catch((e) => ({ error: e.message }))
		check('browser: the note is laid out for printing', printed.title === 'Browser test note' && printed.image > 0 && printed.end, JSON.stringify(printed))

		// Two versions of a note: changes in different lines are merged in the open editor
		const shared = (await api('POST', '/api/notes', { parentId: folderId, title: 'Edited twice', body: 'first\nsecond\nthird' })).note
		await go(`#/all/note/${shared.id}`)
		await openEditor()
		await page.click('.cm-content .cm-line')
		await page.keyboard.press('Home')
		await api('PUT', '/api/notes/' + shared.id, { baseUpdatedTime: shared.baseUpdatedTime, body: 'first\nsecond\nthird, changed elsewhere' })
		await page.keyboard.type('my ')
		await page.waitForFunction(() => document.querySelector('.note-editor__status')?.textContent.includes('changes from another'), { timeout: 15000 }).catch(() => {})
		await page.keyboard.type('own ')
		const twice = await page.$$eval('.cm-content .cm-line', (lines) => lines.map((l) => l.textContent).join('|'))
		check('browser: a change made elsewhere is merged into the open editor, the cursor stays', twice === 'my own first|second|third, changed elsewhere', twice)
		await clickText('.note-editor button', 'Done')
		// The editor closes once everything is saved.
		await page.waitForFunction(() => !document.querySelector('.note-editor'), { timeout: 20000 }).catch(() => {})
		const savedTwice = (await api('GET', '/api/notes/' + shared.id)).note?.body
		check('browser: both changes are saved', savedTwice === 'my own first\nsecond\nthird, changed elsewhere', savedTwice)

		// Import of a ZIP file: made by an export of JoplinNC, chosen in the dialog like a user does
		await go()
		const archive = join(mkdtempSync(join(tmpdir(), 'joplinnc-')), 'Holiday.zip')
		const zip = await page.evaluate(async (note) => {
			const response = await fetch(OC.generateUrl('/apps/joplinnc/api/export'), {
				method: 'POST',
				headers: { requesttoken: OC.requestToken, 'Content-Type': 'application/json' },
				body: JSON.stringify({ format: 'md', notes: [note] }),
			})
			return [...new Uint8Array(await response.arrayBuffer())]
		}, noteId)
		writeFileSync(archive, Buffer.from(zip))
		await clickText('#app-navigation-vue button, .app-navigation button', 'Settings')
		await sleep(1000)
		await clickText('#settings-section_joplinnc-files button', 'Import')
		await sleep(1000)
		await (await page.$('[role="dialog"] input[type="file"]')).uploadFile(archive)
		await page.waitForFunction(() => document.body.textContent.includes('Found: 1 note'), { timeout: 10000 }).catch(() => {})
		await clickText('[role="dialog"] button', 'Import')
		await page.waitForFunction(() => document.body.textContent.includes('Imported: 1 note'), { timeout: 30000 }).catch(() => {})
		const holiday = (await api('GET', '/api/folders')).folders.find((folder) => folder.title === 'Holiday')
		const copy = (await api('GET', '/api/notes?folder=' + holiday?.id)).notes?.[0]
		const [before, after] = [(await api('GET', '/api/notes/' + noteId)).note, copy && (await api('GET', '/api/notes/' + copy.id)).note]
		const attachment = /:\/([0-9a-f]{32})/.exec(after?.body)?.[1]
		check('browser: an exported note is imported again, with its attachment', after?.title === before.title && attachment && !before.body.includes(attachment)
		&& after.body.replaceAll(/:\/[0-9a-f]{32}/g, '') === before.body.replaceAll(/:\/[0-9a-f]{32}/g, ''), `${await text()}`.slice(-300) + JSON.stringify(after))

		// Only the first notes of a long list
		const fakeNote = (i) => ({ id: String(i).repeat(32).slice(0, 32), parentId: folderId, title: 'Listed ' + i, excerpt: '', createdTime: 1, updatedTime: 1, userUpdatedTime: 1, isTodo: false, todoCompleted: 0, todoDue: 0, isConflict: false, deletedTime: 0 })
		fakes = [[/\/api\/notes(\?|$)/, 'GET', { body: { notes: [fakeNote(1), fakeNote(2)], truncated: true } }]]
		await go()
		check('browser: hint when only the first notes are listed', (await text()).includes('Only the first 2 notes are shown'))

		// The first load fails
		fakes = [[/\/api\/(state|folders|notes)(\?|$)/, 'GET', { status: 500, body: { error: 'Database is down' } }]]
		await go()
		const failed = await text()
		check('browser: error shown when the first load fails', failed.includes('The notes could not be loaded') && failed.includes('Database is down'), failed.slice(0, 300))
		fakes = []

		// http:// warning in the connection dialog (the test connection uses http://)
		await go()
		await clickText('#app-navigation-vue button, .app-navigation button', 'Settings')
		await sleep(1000)
		check('browser: warning for an http:// sync target', (await text()).includes('instead of https://'))

		await api('POST', `/api/notes/${noteId}/trash`)
		await api('DELETE', '/api/notes/' + noteId)
		check('browser: no script errors on the page', errors.length === 0, errors.join(' | '))
	} finally {
		await browser.close()
		occ('config:app:delete', 'joplinnc', 'drawio_url')
	}
}
