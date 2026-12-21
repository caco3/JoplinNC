// SPDX-License-Identifier: AGPL-3.0-or-later
import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

vi.mock('../../../src/drawio.js', () => ({ drawioUrl: () => 'https://draw.example:8443/editor/?offline=1' }))

const { default: DiagramDialog } = await import('../../../src/components/DiagramDialog.vue')

const ORIGIN = 'https://draw.example:8443'

const mounted = []
// The dialog teleports itself into the body, so its parts are looked up there.
const busy = () => document.body.querySelector('.diagram-dialog__busy')

function mountDialog(props = {}) {
	const save = vi.fn().mockResolvedValue(undefined)
	const wrapper = mount(DiagramDialog, { props: { save, ...props }, attachTo: document.body })
	mounted.push(wrapper)
	const frame = [...document.body.querySelectorAll('iframe')].at(-1)
	const post = vi.fn()
	// The iframe's window of jsdom is real; only what is posted to it is recorded.
	Object.defineProperty(frame, 'contentWindow', { value: { postMessage: post }, configurable: true })
	const send = async (message, { origin = ORIGIN, source = frame.contentWindow, raw = false } = {}) => {
		await wrapper.vm.onMessage({ origin, source, data: raw ? message : JSON.stringify(message) })
		await flushPromises()
	}
	return { wrapper, frame, post, save, send }
}
const posted = (post) => post.mock.calls.map(([m]) => JSON.parse(m))

describe('DiagramDialog', () => {
	beforeEach(() => {
		document.body.className = ''
	})
	afterEach(() => {
		mounted.splice(0).forEach((w) => w.unmount())
		document.body.innerHTML = ''
	})

	it('opens the editor in embed mode with the JSON protocol in a sandboxed frame', () => {
		const { frame } = mountDialog()
		const url = new URL(frame.getAttribute('src'))
		expect(url.origin).toBe(ORIGIN)
		expect(url.searchParams.get('offline')).toBe('1')
		expect(url.searchParams.get('embed')).toBe('1')
		expect(url.searchParams.get('proto')).toBe('json')
		expect(frame.getAttribute('sandbox')).not.toContain('allow-top-navigation')
	})

	it('asks for a dark editor with a dark theme', () => {
		document.body.setAttribute('data-themes', 'dark')
		const { frame } = mountDialog()
		expect(new URL(frame.getAttribute('src')).searchParams.get('dark')).toBe('1')
	})

	it('loads the diagram when the editor is ready, and hides the spinner', async () => {
		const { post, send } = mountDialog({ data: 'data:image/svg+xml;base64,AAA' })
		expect(busy() !== null).toBe(true)
		await send({ event: 'init' })
		expect(posted(post)).toEqual([{ action: 'load', xml: 'data:image/svg+xml;base64,AAA', autosave: 0, modified: 'unsavedChanges', title: '' }])
		expect(busy()).toBeNull()
	})

	it('exports as SVG, or as PNG for a PNG diagram', async () => {
		const svg = mountDialog({ data: 'data:image/svg+xml;base64,AAA' })
		await svg.send({ event: 'save', xml: '<x/>' })
		expect(posted(svg.post)[0]).toMatchObject({ action: 'export', format: 'xmlsvg', xml: '<x/>' })
		const png = mountDialog({ data: 'data:image/png;base64,AAA' })
		await png.send({ event: 'save', xml: '<x/>' })
		expect(posted(png.post)[0].format).toBe('xmlpng')
	})

	it('saves the export and stays open on a plain save', async () => {
		const { wrapper, post, save, send } = mountDialog()
		await send({ event: 'save', xml: '<x/>' })
		await send({ event: 'export', data: 'data:image/svg+xml;base64,BBB' })
		expect(save).toHaveBeenCalledWith('data:image/svg+xml;base64,BBB')
		expect(posted(post).at(-1)).toMatchObject({ action: 'status', modified: false })
		expect(wrapper.emitted('close')).toBeUndefined()
		expect(busy()).toBeNull()
	})

	it('closes after saving with "save and exit"', async () => {
		const { wrapper, send } = mountDialog()
		await send({ event: 'save', xml: '<x/>', exit: true })
		await send({ event: 'export', data: 'data:image/svg+xml;base64,BBB' })
		expect(wrapper.emitted('close')).toHaveLength(1)
	})

	it('tells the user when saving fails and stays open', async () => {
		const { wrapper, post, save, send } = mountDialog()
		save.mockRejectedValue(new Error('Upload too large'))
		await send({ event: 'save', xml: '<x/>', exit: true })
		await send({ event: 'export', data: 'data:image/svg+xml;base64,BBB' })
		expect(posted(post).at(-1)).toMatchObject({ action: 'dialog', message: 'Upload too large' })
		expect(wrapper.emitted('close')).toBeUndefined()
		expect(busy()).toBeNull()
	})

	it('closes on exit', async () => {
		const { wrapper, send } = mountDialog()
		await send({ event: 'exit' })
		expect(wrapper.emitted('close')).toHaveLength(1)
	})

	it('ignores messages from another origin or another window, and garbage', async () => {
		const { wrapper, post, save, send } = mountDialog()
		await send({ event: 'exit' }, { origin: 'https://evil.example' })
		await send({ event: 'exit' }, { source: window })
		await send('not json', { raw: true })
		await send(null, { raw: true })
		await send({ event: 'unknown' })
		expect(wrapper.emitted('close')).toBeUndefined()
		expect(post).not.toHaveBeenCalled()
		expect(save).not.toHaveBeenCalled()
	})

	it('keeps Escape from reaching Nextcloud while open and stops listening when closed', () => {
		const { wrapper } = mountDialog()
		const event = new KeyboardEvent('keydown', { key: 'Escape', cancelable: true })
		const stop = vi.spyOn(event, 'stopPropagation')
		window.dispatchEvent(event)
		expect(stop).toHaveBeenCalled()
		wrapper.unmount()
		const later = new KeyboardEvent('keydown', { key: 'Escape' })
		const stopLater = vi.spyOn(later, 'stopPropagation')
		window.dispatchEvent(later)
		expect(stopLater).not.toHaveBeenCalled()
	})
})
