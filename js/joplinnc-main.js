// SPDX-License-Identifier: AGPL-3.0-or-later
// Phase 0 page: plain JavaScript, replaced by the Vue UI in phase 1.
(function () {
	'use strict'

	const url = (path) => OC.generateUrl('/apps/joplinnc' + path)
	const $ = (id) => document.getElementById(id)

	async function api(method, path, body) {
		const response = await fetch(url(path), {
			method,
			headers: {
				'Content-Type': 'application/json',
				requesttoken: OC.requestToken,
			},
			body: body ? JSON.stringify(body) : undefined,
		})
		const data = await response.json().catch(() => ({}))
		if (!response.ok && !data.steps) {
			throw new Error(data.error || data.message || ('HTTP ' + response.status))
		}
		return data
	}

	function el(tag, text, className) {
		const node = document.createElement(tag)
		if (text !== undefined) node.textContent = text
		if (className) node.className = className
		return node
	}

	function showResult(data) {
		const box = $('joplinnc-result')
		box.replaceChildren()
		box.append(el('h3', data.ok ? 'Connection works' : 'Connection failed', data.ok ? 'joplinnc-ok' : 'joplinnc-fail'))

		const steps = el('table')
		for (const s of data.steps || []) {
			const tr = el('tr')
			tr.append(el('td', s.ok ? '✓' : '✗', s.ok ? 'joplinnc-ok' : 'joplinnc-fail'))
			tr.append(el('td', s.step))
			tr.append(el('td', s.detail))
			tr.append(el('td', s.ms !== undefined ? s.ms + ' ms' : ''))
			steps.append(tr)
		}
		box.append(steps)

		if (data.info) {
			box.append(el('h3', 'Sync target'))
			const t = el('table')
			const rows = [
				['Sync format version', String(data.info.syncVersion)],
				['End-to-end encryption', data.info.e2ee ? 'ON (not supported yet)' : 'off'],
				['Minimum Joplin app version', String(data.info.appMinVersion || '–')],
				['Master keys', String(data.info.masterKeys)],
			]
			for (const [k, v] of rows) {
				const tr = el('tr'); tr.append(el('th', k), el('td', v)); t.append(tr)
			}
			box.append(t)
		}
		if (data.counts) {
			box.append(el('h3', 'Items on Joplin Server'))
			const t = el('table')
			const rows = [
				['Notes, notebooks, tags, … (.md)', data.counts.items],
				['Attachment files', data.counts.resources],
				['Deleted', data.counts.deleted],
				['Locks', data.counts.locks],
				['Other', data.counts.other],
			]
			for (const [k, v] of rows) {
				const tr = el('tr'); tr.append(el('th', k), el('td', String(v))); t.append(tr)
			}
			box.append(t)
		}
	}

	function showError(message) {
		const box = $('joplinnc-result')
		box.replaceChildren(el('p', message, 'joplinnc-fail'))
	}

	function setConfigured(configured) {
		$('joplinnc-test').hidden = !configured
		$('joplinnc-forget').hidden = !configured
		$('joplinnc-password-hint').hidden = !configured
	}

	async function run(promise) {
		$('joplinnc-result').replaceChildren(el('p', 'Working…'))
		try {
			showResult(await promise)
		} catch (e) {
			showError(e.message)
		}
	}

	document.addEventListener('DOMContentLoaded', async () => {
		try {
			const conn = await api('GET', '/api/connection')
			$('joplinnc-url').value = conn.serverUrl || ''
			$('joplinnc-email').value = conn.email || ''
			setConfigured(conn.configured)
		} catch (e) {
			showError(e.message)
		}

		$('joplinnc-form').addEventListener('submit', (ev) => {
			ev.preventDefault()
			const body = {
				serverUrl: $('joplinnc-url').value,
				email: $('joplinnc-email').value,
				password: $('joplinnc-password').value,
			}
			$('joplinnc-password').value = ''
			run(api('POST', '/api/connection', body).then((d) => { setConfigured(true); return d }))
		})
		$('joplinnc-test').addEventListener('click', () => run(api('POST', '/api/connection/test')))
		$('joplinnc-forget').addEventListener('click', async () => {
			await api('DELETE', '/api/connection')
			$('joplinnc-url').value = ''
			$('joplinnc-email').value = ''
			setConfigured(false)
			$('joplinnc-result').replaceChildren()
		})
	})
})()
