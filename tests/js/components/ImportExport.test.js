// SPDX-License-Identifier: AGPL-3.0-or-later
import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

const saveExport = vi.fn()
const readImport = vi.fn()
const runImport = vi.fn()
vi.mock('../../../src/export.js', () => ({ saveExport, PROBLEMS_FILE: 'not-exported.txt' }))
vi.mock('../../../src/importer.js', () => ({ readImport, runImport }))
vi.mock('../../../src/api.js', () => ({ api: {} }))

const { default: ExportDialog } = await import('../../../src/components/ExportDialog.vue')
const { default: ImportDialog } = await import('../../../src/components/ImportDialog.vue')

let wrapper
const show = async (component, props) => {
	wrapper = mount(component, { props, attachTo: document.body })
	await flushPromises()
}
const text = () => document.querySelector('[role="dialog"]').textContent
const button = (label) => [...document.querySelectorAll('[role="dialog"] button')].find((b) => b.textContent.trim() === label)
const click = async (label) => {
	button(label).click()
	await flushPromises()
}

beforeEach(() => [saveExport, readImport, runImport].forEach((f) => f.mockReset()))
afterEach(() => {
	wrapper.unmount()
	document.body.innerHTML = ''
})

describe('ExportDialog', () => {
	const subject = { text: 'The notebook "Work"', file: 'Work', what: { folder: 'f1' } }

	it('saves in the chosen format and shows the result', async () => {
		saveExport.mockResolvedValue({ complete: true })
		await show(ExportDialog, { subject })
		expect(text()).toContain('The notebook "Work"')
		document.querySelector('input[value="md"]').click()
		await flushPromises()
		await click('Export')
		expect(saveExport).toHaveBeenCalledWith('md', { folder: 'f1' }, 'Work')
		expect(text()).toContain('The file was saved.')
		expect(wrapper.emitted('close')).toBeUndefined()
		await click('Close')
		await vi.waitUntil(() => wrapper.emitted('close'))
	})

	it('warns when something is missing, and can be tried again after an error', async () => {
		saveExport.mockRejectedValueOnce(new Error('Unlock your notes')).mockResolvedValue({ complete: false })
		await show(ExportDialog, { subject })
		await click('Export')
		expect(text()).toContain('The export failed: Unlock your notes')
		await click('Export')
		expect(saveExport).toHaveBeenLastCalledWith('jex', { folder: 'f1' }, 'Work')
		expect(text()).not.toContain('failed')
		expect(text()).toContain('lists what is missing')
	})
})

describe('ImportDialog', () => {
	const notebooks = [{ id: 'f1', label: 'Work' }]
	const found = (extra = {}) => ({ title: 'Backup', folders: [{ key: 'a' }], notes: [{ folder: 'a' }, { folder: 'a' }], files: new Map([['x', {}]]), problems: [], ...extra })
	const choose = async (data) => {
		readImport.mockResolvedValue(data)
		const input = document.querySelector('input[type="file"]')
		Object.defineProperty(input, 'files', { value: [new File(['x'], 'Backup.jex')], configurable: true })
		input.dispatchEvent(new Event('change'))
		await flushPromises()
	}

	it('shows what was found, imports it, and shows the result', async () => {
		let finish
		runImport.mockImplementation((data, options) => {
			options.onProgress(1, 2)
			return new Promise((resolve) => (finish = resolve))
		})
		await show(ImportDialog, { notebooks })
		expect(button('Import').disabled).toBe(true)
		await choose(found())
		expect(readImport.mock.calls[0][0][0].name).toBe('Backup.jex')
		expect(text()).toContain('Found: 2 notes, 1 notebook, 1 attachment')
		expect(wrapper.vm.targets.map((target) => target.label)).toEqual(['The notebooks as they are in the file', 'A new notebook "Backup"', 'Work'])

		await click('Import')
		expect(runImport.mock.calls[0][1]).toMatchObject({ parentId: '', wrap: false })
		expect(text()).toContain('1 of 2 notes…')
		const leave = new Event('beforeunload', { cancelable: true })
		window.dispatchEvent(leave)
		expect(leave.defaultPrevented).toBe(true)

		finish({ notes: 2, folders: 1, files: 1, rootId: 'new1', problems: ['Note "x": no'], stopped: '' })
		await flushPromises()
		expect(text()).toContain('Imported: 2 notes, 1 notebook, 1 attachment')
		expect(text()).toContain('Note "x": no')
		expect(wrapper.emitted('done')).toEqual([['new1']])
		const later = new Event('beforeunload', { cancelable: true })
		window.dispatchEvent(later)
		expect(later.defaultPrevented).toBe(false)
	})

	it('needs a notebook for notes without one', async () => {
		await show(ImportDialog, { notebooks })
		await choose(found({ folders: [], notes: [{ folder: '' }] }))
		expect(wrapper.vm.targets.map((target) => target.label)).toEqual(['A new notebook "Backup"', 'Work'])
		runImport.mockResolvedValue({ notes: 1, folders: 0, files: 0, rootId: '', problems: [], stopped: '' })
		wrapper.vm.target = wrapper.vm.targets[1]
		await click('Import')
		expect(runImport.mock.calls[0][1]).toMatchObject({ parentId: 'f1', wrap: false })
		expect(wrapper.emitted('done')).toEqual([['f1']])
	})

	it('can be cancelled, and tells why it ended early', async () => {
		runImport.mockImplementation(async (data, { cancelled }) => {
			await vi.waitUntil(cancelled)
			return { notes: 0, folders: 0, files: 0, rootId: '', problems: [], stopped: 'The import was cancelled.' }
		})
		await show(ImportDialog, { notebooks })
		await choose(found())
		await click('Import')
		await click('Cancel')
		await vi.waitUntil(() => text().includes('ended early'))
		expect(text()).toContain('The import ended early: The import was cancelled.')
		expect(wrapper.emitted('done')).toBeUndefined()
	})

	it('can be used again after an unexpected error', async () => {
		await show(ImportDialog, { notebooks })
		readImport.mockRejectedValue(new Error('No access'))
		const input = document.querySelector('input[type="file"]')
		Object.defineProperty(input, 'files', { value: [new File(['x'], 'Backup.jex')], configurable: true })
		input.dispatchEvent(new Event('change'))
		await flushPromises()
		expect(text()).toContain('No access')
		await choose(found())
		expect(text()).toContain('Found: 2 notes')
		expect(text()).not.toContain('No access')
	})

	it('says when there is nothing to import', async () => {
		await show(ImportDialog, { notebooks })
		await choose(found({ folders: [], notes: [], problems: ['x.zip cannot be read'] }))
		expect(text()).toContain('No notes were found.')
		expect(text()).toContain('x.zip cannot be read')
		expect(button('Import').disabled).toBe(true)
	})
})
