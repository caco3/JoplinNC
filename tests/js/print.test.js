// SPDX-License-Identifier: AGPL-3.0-or-later
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

const renderNote = vi.fn()
vi.mock('../../src/renderer.js', () => ({ renderNote: (...args) => renderNote(...args), printTheme: () => ({ appearance: 'light' }) }))
const { forgetPrinted, printNote } = await import('../../src/print.js')

describe('printNote', () => {
	const print = vi.fn()
	let titleWhilePrinting

	beforeEach(() => {
		document.title = 'JoplinNC'
		print.mockReset().mockImplementation(() => {
			titleWhilePrinting = document.title
		})
		renderNote.mockResolvedValue('<!DOCTYPE html><html><head></head><body><div id="rendered-md"><p>Text</p></div></body></html>')
		// jsdom does not load srcdoc: write it, and stand in for the print dialog.
		const append = document.body.append.bind(document.body)
		vi.spyOn(document.body, 'append').mockImplementation((frame) => {
			append(frame)
			frame.contentDocument.open()
			frame.contentDocument.write(frame.srcdoc)
			frame.contentDocument.close()
			frame.contentWindow.print = print
			frame.dispatchEvent(new Event('load'))
		})
	})
	afterEach(() => {
		vi.restoreAllMocks()
		document.body.innerHTML = ''
	})

	it('prints the note with its title, from a frame that runs no scripts', async () => {
		await printNote({ title: 'A <b>note</b>', body: 'Text' })
		const frame = document.querySelector('iframe')
		expect(frame.getAttribute('sandbox')).toBe('allow-same-origin allow-modals')
		expect(frame.contentDocument.querySelector('h1').textContent).toBe('A <b>note</b>')
		expect(frame.contentDocument.body.textContent).toContain('Text')
		expect(renderNote).toHaveBeenCalledWith(expect.anything(), { appearance: 'light' })
		expect(print).toHaveBeenCalledTimes(1)
	})

	it('suggests the title as the name of the PDF, only while printing', async () => {
		await printNote({ title: 'Plan', body: '' })
		expect(titleWhilePrinting).toBe('Plan')
		expect(document.title).toBe('JoplinNC')
	})

	it('uses one frame, however often it is called', async () => {
		await printNote({ title: 'One', body: '' })
		await printNote({ title: 'Two', body: '' })
		expect(document.querySelectorAll('iframe')).toHaveLength(1)
		expect(document.querySelector('iframe').contentDocument.querySelector('h1').textContent).toBe('Two')
		forgetPrinted()
		expect(document.querySelector('iframe'), 'nothing readable stays when the notes are locked').toBeNull()
	})
})
