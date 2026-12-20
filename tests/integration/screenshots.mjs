// SPDX-License-Identifier: AGPL-3.0-or-later
// Takes the README screenshots (docs/screenshots/) in the integration test environment, with the
// invented notes of seed/Demo/ in an end-to-end encrypted WebDAV folder. Needs Chrome or Chromium:
//   tests/integration/screenshots.sh            (starts and stops the containers)
//   CHROME=/usr/bin/chromium node tests/integration/screenshots.mjs   (containers already running)
import { execFileSync } from 'node:child_process'
import { mkdirSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'
import puppeteer from 'puppeteer-core'
import { revisionFor } from '../../src/revisions.js'

const HERE = dirname(fileURLToPath(import.meta.url))
const OUT = join(HERE, '../../docs/screenshots')
const NC = `http://localhost:${process.env.JOPLINNC_IT_PORT || 8090}`
const APP = NC + '/index.php/apps/joplinnc/'
const NC_PASS = 'Test-Admin-2026'
const MASTER_PASSWORD = 'Demo-Master-1'
const DESKTOP = { width: 1440, height: 860 }
const PHONE = { width: 390, height: 780, deviceScaleFactor: 2, isMobile: true, hasTouch: true }
const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms))
const compose = (...args) => execFileSync('docker', ['compose', '-f', join(HERE, 'docker-compose.yml'), ...args], { encoding: 'utf8' })

mkdirSync(OUT, { recursive: true })
compose('exec', '-T', '-u', 'www-data', 'nextcloud', 'php', 'occ', 'app:disable', 'firstrunwizard')
if (!compose('exec', '-T', 'cli', 'sh', '-c', 'test -d /data/demo && echo yes || true').includes('yes')) {
	console.log(compose('exec', '-T', 'cli', 'bash', '/seed/seed.sh', 'demo').trim().split('\n').at(-1))
}

const browser = await puppeteer.launch({
	executablePath: process.env.CHROME || '/usr/bin/google-chrome',
	headless: true,
	args: ['--no-first-run', '--lang=en-GB'],
	defaultViewport: DESKTOP,
})
const page = await browser.newPage()
page.on('pageerror', (e) => console.log('page error:', e.message))
page.on('dialog', (d) => d.accept())

async function shoot(name) {
	await sleep(1500)
	await page.mouse.move(0, DESKTOP.height - 1)
	await page.screenshot({ path: join(OUT, name) })
	console.log('saved', name)
}
async function clickText(selector, text) {
	for (const el of await page.$$(selector)) {
		if ((await el.evaluate((n) => n.textContent.trim())).includes(text)) {
			await el.click()
			return
		}
	}
	throw new Error(`no ${selector} with "${text}"`)
}
const api = (method, path, body) => page.evaluate(async (method, path, body) => {
	const res = await fetch(OC.generateUrl('/apps/joplinnc' + path), {
		method,
		headers: { requesttoken: OC.requestToken, 'Content-Type': 'application/json' },
		body: body ? JSON.stringify(body) : undefined,
	})
	return res.json()
}, method, path, body)
async function go(hash) {
	// A full page load each time (a change of the hash alone would keep the open dialogs).
	await page.goto('about:blank')
	await page.goto(APP + hash, { waitUntil: 'networkidle2' })
	await sleep(2500)
}

// Log in, English UI, connect to the demo folder
await page.goto(NC + '/login', { waitUntil: 'networkidle2' })
await page.type('#user', 'admin')
await page.type('#password', NC_PASS)
await Promise.all([page.waitForNavigation({ waitUntil: 'networkidle2' }), page.keyboard.press('Enter')])
compose('exec', '-T', '-u', 'www-data', 'nextcloud', 'php', 'occ', 'user:setting', 'admin', 'core', 'lang', 'en_GB')
compose('exec', '-T', '-u', 'www-data', 'nextcloud', 'php', 'occ', 'user:setting', 'admin', 'core', 'locale', 'en_GB')
await go('')
await api('DELETE', '/api/connection')
const conn = await api('POST', '/api/connection', {
	target: 'webdav', serverUrl: 'http://localhost/remote.php/dav/files/admin/Joplin-demo', email: 'admin', password: NC_PASS,
})
if (!conn.ok) throw new Error('connect: ' + JSON.stringify(conn))
for (let i = 0; i < 20 && !(await api('POST', '/api/sync')).result?.done; i++);

// End-to-end encryption: unlock screen
await go('')
await shoot('unlock.png')
await page.type('.unlock__form input[type="password"]', MASTER_PASSWORD)
await page.click('.unlock__form button[type="submit"]')
await page.waitForFunction(() => !document.querySelector('.unlock__form'), { timeout: 60000 })

const folders = (await api('GET', '/api/folders')).folders
const notes = (await api('GET', '/api/notes')).notes
const folder = (title) => folders.find((f) => f.title === title).id
const note = (title) => notes.find((n) => n.title === title).id

// Some history for the pizza dough
const pizza = note('Pizza dough')
for (const change of [['500 g flour', '520 g flour'], ['24 hours', '48 hours']]) {
	const current = (await api('GET', '/api/notes/' + pizza)).note
	const revision = revisionFor(current, (await api('GET', `/api/notes/${pizza}/revisions`)).revisions)
	if (revision) await api('POST', `/api/notes/${pizza}/revisions`, revision)
	await api('PUT', '/api/notes/' + pizza, { baseUpdatedTime: current.baseUpdatedTime, body: current.body.replace(...change) })
}

// The terminal app's attach command puts the picture at an odd place; move it below the first paragraph.
const hike = (await api('GET', '/api/notes/' + note('Hiking weekend in the Alps'))).note
const picture = hike.body.match(/!\[[^\]]*\]\(:\/[0-9a-f]{32}\)/)
if (picture && !hike.body.includes('night.\n\n' + picture[0])) {
	const body = hike.body.replace(picture[0], '').trim().replace('Hut booked for Saturday night.\n', (m) => m + '\n' + picture[0] + '\n')
	await api('PUT', '/api/notes/' + hike.id, { baseUpdatedTime: hike.baseUpdatedTime, body })
}

await go(`#/folder/${folder('Projects')}/note/${note('Website relaunch')}`)
await clickText('.note-view__titlebar button', 'Edit')
await sleep(2500)
await shoot('editor.png')
await clickText('.note-editor button', 'Done')

await go(`#/all/note/${note('Hiking weekend in the Alps')}`)
await page.type('.note-list__search input', 'hut')
await sleep(2000)
await clickText('.note-list__items li', 'Hiking weekend')
await shoot('search.png')

await go(`#/folder/${folder('Travel')}/note/${hike.id}`)
await shoot('overview.png')

// Settings dialog (Nextcloud's settings dialog with the sidebar)
await clickText('.app-navigation button, #app-navigation-vue button', 'Settings')
await sleep(1500)
await shoot('settings.png')

await go(`#/folder/${folder('Personal')}/note/${note('Renew passport')}`)
await shoot('todos.png')

await go(`#/folder/${folder('Recipes')}/note/${pizza}`)
await page.click('.note-view__titlebar button[aria-label="Note actions"]')
await sleep(800)
await clickText('[role="menu"] button, .action-button', 'Note history')
await sleep(2500)
await shoot('history.png')

// Phone
await page.setViewport(PHONE)
await go(`#/folder/${folder('Recipes')}`)
await page.screenshot({ path: join(OUT, 'phone-list.png') })
console.log('saved phone-list.png')
await go(`#/folder/${folder('Recipes')}/note/${pizza}`)
await page.screenshot({ path: join(OUT, 'phone-note.png') })
console.log('saved phone-note.png')

await browser.close()
