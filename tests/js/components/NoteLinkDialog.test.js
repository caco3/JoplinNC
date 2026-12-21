// SPDX-License-Identifier: AGPL-3.0-or-later
import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

const api = { notes: vi.fn() }
vi.mock('../../../src/api.js', () => ({ api }))

const { default: NoteLinkDialog } = await import('../../../src/components/NoteLinkDialog.vue')

const notes = [{ id: 'a', title: 'Alpha' }, { id: 'b', title: 'Beta' }, { id: 'c', title: '' }]

function mountDialog(props = {}) {
	// The dialog teleports itself into the body.
	return mount(NoteLinkDialog, { props, attachTo: document.body })
}
const items = () => [...document.body.querySelectorAll('.note-link__item')]

describe('NoteLinkDialog', () => {
	beforeEach(() => {
		vi.useFakeTimers()
		api.notes.mockReset()
		api.notes.mockResolvedValue({ notes })
	})
	afterEach(() => {
		vi.useRealTimers()
		document.body.innerHTML = ''
	})

	it('lists the most recently changed notes on opening', async () => {
		const wrapper = mountDialog()
		await flushPromises()
		expect(api.notes).toHaveBeenCalledWith({ sort: 'updated', limit: 51 })
		expect(items().map((i) => i.textContent.trim())).toEqual(['Alpha', 'Beta', 'Untitled'])
		wrapper.unmount()
	})

	it('leaves out the note being edited', async () => {
		const wrapper = mountDialog({ excludeId: 'b' })
		await flushPromises()
		expect(items().map((i) => i.textContent.trim())).toEqual(['Alpha', 'Untitled'])
		wrapper.unmount()
	})

	it('shows at most 50 notes', async () => {
		api.notes.mockResolvedValue({ notes: Array.from({ length: 51 }, (_, i) => ({ id: 'n' + i, title: 'N' + i })) })
		const wrapper = mountDialog()
		await flushPromises()
		expect(items()).toHaveLength(50)
		wrapper.unmount()
	})

	it('searches after a short pause in typing', async () => {
		const wrapper = mountDialog()
		await flushPromises()
		api.notes.mockClear()
		wrapper.vm.query = '  gamma '
		await wrapper.vm.$nextTick()
		expect(api.notes).not.toHaveBeenCalled()
		await vi.advanceTimersByTimeAsync(300)
		expect(api.notes).toHaveBeenCalledWith({ sort: 'updated', limit: 51, q: 'gamma' })
		wrapper.unmount()
	})

	it('says so when nothing is found, also after a failed search', async () => {
		api.notes.mockResolvedValue({ notes: [] })
		const wrapper = mountDialog()
		await flushPromises()
		expect(document.body.textContent).toContain('No notes found')
		api.notes.mockRejectedValue(new Error('offline'))
		await wrapper.vm.search()
		expect(wrapper.vm.results).toEqual([])
		wrapper.unmount()
	})

	it('moves the selection with wrap-around and picks with click', async () => {
		const wrapper = mountDialog()
		await flushPromises()
		wrapper.vm.move(-1)
		expect(wrapper.vm.active).toBe(2)
		wrapper.vm.move(1)
		expect(wrapper.vm.active).toBe(0)
		items()[1].click()
		expect(wrapper.emitted('pick')).toEqual([[{ id: 'b', title: 'Beta' }]])
		wrapper.unmount()
	})

	it('ignores the answer of an outdated search', async () => {
		let resolveFirst
		api.notes.mockReturnValueOnce(new Promise((resolve) => {
			resolveFirst = resolve
		}))
		const wrapper = mountDialog()
		api.notes.mockResolvedValue({ notes: [{ id: 'z', title: 'Newest' }] })
		await wrapper.vm.search()
		resolveFirst({ notes })
		await flushPromises()
		expect(wrapper.vm.results.map((n) => n.id)).toEqual(['z'])
		wrapper.unmount()
	})

	it('picks nothing without results', () => {
		api.notes.mockResolvedValue({ notes: [] })
		const wrapper = mountDialog()
		wrapper.vm.pick(undefined)
		expect(wrapper.emitted('pick')).toBeUndefined()
		wrapper.unmount()
	})
})
