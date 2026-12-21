// SPDX-License-Identifier: AGPL-3.0-or-later
import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createTextPatch } from '../../../src/revisions.js'

const api = { revisions: vi.fn(), saveRevision: vi.fn() }
const renderNote = vi.fn()
vi.mock('../../../src/api.js', () => ({ api }))
vi.mock('../../../src/renderer.js', () => ({ renderNote: (...args) => renderNote(...args), nextcloudTheme: () => ({}) }))

const { default: HistoryDialog } = await import('../../../src/components/HistoryDialog.vue')

const note = { id: 'n1', title: 'Now', body: 'current text', updatedTime: 3000, baseUpdatedTime: 3000 }

/** Two stored versions: "First" / "one", then "Second" / "one two". */
const revisions = [
	{ id: 'r1', parentId: '', itemUpdatedTime: 1000, titleDiff: createTextPatch('', 'First'), bodyDiff: createTextPatch('', 'one'), encrypted: false },
	{ id: 'r2', parentId: 'r1', itemUpdatedTime: 2000, titleDiff: createTextPatch('First', 'Second'), bodyDiff: createTextPatch('one', 'one two'), encrypted: false },
]

async function open(props = {}, list = revisions) {
	api.revisions.mockResolvedValue({ revisions: list })
	const wrapper = mount(HistoryDialog, { props: { note, ...props }, attachTo: document.body })
	await flushPromises()
	return wrapper
}
const labels = () => [...document.body.querySelectorAll('.history__label')].map((e) => e.textContent.trim())
const restoreButton = () => [...document.body.querySelectorAll('button')].find((b) => b.textContent.includes('Restore this version'))

describe('HistoryDialog', () => {
	beforeEach(() => {
		api.revisions.mockReset()
		api.saveRevision.mockReset()
		renderNote.mockReset()
		renderNote.mockResolvedValue('<p>rendered</p>')
	})
	afterEach(() => {
		document.body.innerHTML = ''
	})

	it('lists the current version first, then the stored ones newest first', async () => {
		const wrapper = await open()
		expect(labels()).toEqual(['Current version', 'Second', 'First'])
		wrapper.unmount()
	})

	it('shows the newest stored version first and renders it', async () => {
		const wrapper = await open()
		expect(wrapper.vm.selectedId).toBe('r2')
		expect(renderNote).toHaveBeenCalledWith({ ...note, body: 'one two' }, {})
		expect(document.body.querySelector('.history__frame').getAttribute('srcdoc')).toBe('<p>rendered</p>')
		expect(document.body.querySelector('.history__title').textContent.trim()).toBe('Second')
		wrapper.unmount()
	})

	it('explains that there are no older versions yet', async () => {
		const wrapper = await open({}, [])
		expect(labels()).toEqual(['Current version'])
		expect(document.body.querySelector('.history__hint')).not.toBeNull()
		expect(restoreButton().disabled).toBe(true)
		wrapper.unmount()
	})

	it('shows an error when the history cannot be loaded', async () => {
		api.revisions.mockRejectedValue(new Error('offline'))
		const wrapper = mount(HistoryDialog, { props: { note }, attachTo: document.body })
		await flushPromises()
		expect(document.body.textContent).toContain('Could not load the history')
		expect(document.body.textContent).toContain('offline')
		wrapper.unmount()
	})

	it('marks encrypted versions and does not render them', async () => {
		const wrapper = await open({}, [{ ...revisions[0], encrypted: true }])
		expect(labels()).toEqual(['Current version', 'Encrypted'])
		expect(wrapper.vm.canRestore).toBe(false)
		expect(renderNote).not.toHaveBeenCalled()
		expect(document.body.textContent).toContain('This version is encrypted')
		wrapper.unmount()
	})

	it('marks versions that cannot be rebuilt', async () => {
		const wrapper = await open({}, [{ ...revisions[0], titleDiff: '[not a patch' }])
		expect(labels()).toEqual(['Current version', 'Cannot be read'])
		expect(wrapper.vm.canRestore).toBe(false)
		wrapper.unmount()
	})

	it('cannot restore the current version, nor a version equal to it', async () => {
		const wrapper = await open()
		await wrapper.vm.select('current')
		expect(wrapper.vm.canRestore).toBe(false)
		await wrapper.setProps({ note: { ...note, title: 'Second', body: 'one two' } })
		await wrapper.vm.select('r2')
		expect(wrapper.vm.canRestore).toBe(false)
		wrapper.unmount()
	})

	it('saves the current text as a version, then emits the restored text', async () => {
		api.saveRevision.mockResolvedValue({})
		const wrapper = await open()
		restoreButton().click()
		await flushPromises()
		expect(api.saveRevision).toHaveBeenCalledTimes(1)
		const [id, data] = api.saveRevision.mock.calls[0]
		expect(id).toBe('n1')
		expect(data).toMatchObject({ parentId: 'r2', baseUpdatedTime: 3000 })
		expect(wrapper.emitted('restore')).toEqual([[{ title: 'Second', body: 'one two' }]])
		wrapper.unmount()
	})

	it('does not restore when saving the old text fails', async () => {
		api.saveRevision.mockRejectedValue(new Error('locked'))
		const wrapper = await open()
		restoreButton().click()
		await flushPromises()
		expect(wrapper.emitted('restore')).toBeUndefined()
		expect(wrapper.vm.restoreError).toContain('locked')
		expect(wrapper.vm.restoring).toBe(false)
		wrapper.unmount()
	})

	it('offers no restore button when read-only', async () => {
		const wrapper = await open({ readonly: true })
		expect(restoreButton()).toBeUndefined()
		wrapper.unmount()
	})

	it('shows no preview when rendering fails', async () => {
		renderNote.mockRejectedValue(new Error('boom'))
		const wrapper = await open()
		expect(wrapper.vm.html).toBe('')
		wrapper.unmount()
	})

	it('selects a version with the keyboard', async () => {
		const wrapper = await open()
		const items = [...document.body.querySelectorAll('.history__item')]
		items[2].dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }))
		await flushPromises()
		expect(wrapper.vm.selectedId).toBe('r1')
		wrapper.unmount()
	})
})
