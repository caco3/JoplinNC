// SPDX-License-Identifier: AGPL-3.0-or-later
import { flushPromises, mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import NoteList from '../../../src/components/NoteList.vue'

const DAY = 86400000
const notes = [
	{ id: 'a', title: 'Alpha', excerpt: 'first text', parentId: 'f1', updatedTime: Date.now() - 5 * DAY, createdTime: Date.now() - 9 * DAY },
	{ id: 'b', title: '', excerpt: 'no title', parentId: 'f2', updatedTime: Date.now() - 6 * DAY, createdTime: Date.now() - 8 * DAY },
	{ id: 'c', title: 'Task', excerpt: '', parentId: 'f1', isTodo: true, todoCompleted: 0, todoDue: Date.now() - DAY, updatedTime: 1, createdTime: 1 },
	{ id: 'd', title: 'Done', excerpt: '', parentId: 'f1', isTodo: true, todoCompleted: 1, todoDue: Date.now() - DAY, updatedTime: 1, createdTime: 1 },
]
const folders = [{ id: 'f1', title: 'Work' }, { id: 'f2', title: 'Home' }]
const settings = { sort: 'updated', order: '', todosOnTop: true, showCompleted: true }

// NcListItem finds out which slots are filled after mounting.
const mountList = async (props = {}) => {
	const wrapper = mount(NoteList, { props: { notes, settings, folders, ...props }, attachTo: document.body })
	await flushPromises()
	return wrapper
}
const rows = (wrapper) => wrapper.findAll('.list-item')

describe('NoteList', () => {
	it('lists the notes with the title, "Untitled" for none, and the count', async () => {
		const wrapper = await mountList({ heading: 'All notes' })
		expect(wrapper.find('.note-list__heading').text()).toBe('All notes')
		expect(wrapper.find('.note-list__count').text()).toBe('4')
		expect(wrapper.text()).toContain('Alpha')
		expect(wrapper.text()).toContain('Untitled')
		expect(wrapper.text()).toContain('first text')
		wrapper.unmount()
	})

	it('marks a truncated list', async () => {
		const wrapper = await mountList({ truncated: true })
		expect(wrapper.find('.note-list__count').text()).toBe('4+')
		expect(wrapper.find('.note-list__more').text()).toContain('4')
		await wrapper.find('.note-list__more button').trigger('click')
		expect(wrapper.emitted('more')).toHaveLength(1)
		wrapper.unmount()
	})

	it('offers templates for new notes', async () => {
		const wrapper = await mountList({ canCreate: true, templates: [{ id: 't1', title: 'Meeting' }] })
		await wrapper.find('button[aria-label="New"]').trigger('click')
		await flushPromises()
		const entry = [...document.querySelectorAll('button')].find((b) => b.textContent.includes('Meeting'))
		entry.click()
		expect(wrapper.emitted('create-from')).toEqual([['t1']])
		wrapper.unmount()
	})

	it('explains the search filters when nothing is found', async () => {
		const wrapper = await mountList({ notes: [], query: 'tag:none' })
		expect(wrapper.text()).toContain('notebook:Trips')
		await wrapper.setProps({ query: '' })
		expect(wrapper.text()).not.toContain('notebook:Trips')
		wrapper.unmount()
	})

	it('shows the notebook only where asked', async () => {
		const wrapper = await mountList({ showFolder: true })
		expect(wrapper.findAll('.note-list__folder').map((e) => e.text())).toEqual(['Work ·', 'Home ·', 'Work ·', 'Work ·'])
		wrapper.unmount()
		const plain = await mountList()
		expect(plain.find('.note-list__folder').exists()).toBe(false)
		plain.unmount()
	})

	it('shows the right empty state', async () => {
		const empty = await mountList({ notes: [] })
		expect(empty.text()).toContain('No notes')
		expect(empty.text()).not.toContain('No notes found')
		const search = await mountList({ notes: [], query: 'xyz' })
		expect(search.text()).toContain('No notes found')
		const failed = await mountList({ notes: [], error: 'Server said no' })
		expect(failed.text()).toContain('The notes could not be loaded')
		expect(failed.text()).toContain('Server said no')
		const loading = await mountList({ notes: [], loading: true })
		expect(loading.find('.note-list__loading').exists()).toBe(true)
		for (const w of [empty, search, failed, loading]) w.unmount()
	})

	it('keeps the notes while reloading or after a failed reload', async () => {
		const wrapper = await mountList({ loading: true, error: 'x' })
		expect(wrapper.find('.note-list__loading').exists()).toBe(false)
		expect(rows(wrapper)).toHaveLength(4)
		wrapper.unmount()
	})

	it('selects on click and leaves modified clicks to the browser', async () => {
		const wrapper = await mountList()
		const link = wrapper.findAll('a.list-item__wrapper, .list-item a')[0]
		await link.trigger('click')
		expect(wrapper.emitted('select')).toEqual([['a']])
		wrapper.vm.onItemClick({ ctrlKey: true, preventDefault: () => {
			throw new Error('must not prevent')
		} }, 'b')
		wrapper.vm.onItemClick({ metaKey: true }, 'b')
		wrapper.vm.onItemClick({ shiftKey: true }, 'b')
		wrapper.vm.onItemClick({ button: 1 }, 'b')
		expect(wrapper.emitted('select')).toHaveLength(1)
		wrapper.unmount()
	})

	it('builds the links with the given function', async () => {
		const wrapper = await mountList({ hrefFor: (id) => '#/note/' + id })
		expect(wrapper.findAll('a').map((a) => a.attributes('href'))).toContain('#/note/b')
		wrapper.unmount()
	})

	it('shows the due date of open to-dos, red when overdue, and strikes completed ones', async () => {
		const wrapper = await mountList()
		const due = wrapper.findAll('.note-list__due')
		expect(due).toHaveLength(1)
		expect(due[0].classes()).toContain('note-list__due--overdue')
		expect(wrapper.findAll('.note-list__item--done')).toHaveLength(1)
		wrapper.unmount()
	})

	it('shows the date it is sorted by', async () => {
		const byUpdated = await mountList({ notes: [notes[0]] })
		const byCreated = await mountList({ notes: [notes[0]], settings: { ...settings, sort: 'created' } })
		expect(byUpdated.vm.listTime(notes[0])).toBe(notes[0].updatedTime)
		expect(byCreated.vm.listTime(notes[0])).toBe(notes[0].createdTime)
		byUpdated.unmount()
		byCreated.unmount()
	})

	it('sorts descending unless sorting by title or an order is chosen', async () => {
		const sorted = async (s) => {
			const w = await mountList({ settings: { ...settings, ...s } })
			const d = w.vm.descending
			w.unmount()
			return d
		}
		expect(await sorted({})).toBe(true)
		expect(await sorted({ sort: 'title' })).toBe(false)
		expect(await sorted({ sort: 'title', order: 'desc' })).toBe(true)
		expect(await sorted({ order: 'asc' })).toBe(false)
	})

	it('emits the setting changes', async () => {
		const wrapper = await mountList()
		wrapper.vm.update({ sort: 'title', order: '' })
		expect(wrapper.emitted('update:settings')).toEqual([[{ sort: 'title', order: '' }]])
		wrapper.unmount()
	})

	it('searches through the field and clears the search', async () => {
		const wrapper = await mountList({ query: 'abc' })
		await wrapper.find('input').setValue('abcd')
		expect(wrapper.emitted('update:query')[0]).toEqual(['abcd'])
		await wrapper.find('.input-field button').trigger('click')
		expect(wrapper.emitted('update:query')[1]).toEqual([''])
		wrapper.unmount()
	})

	it('offers the creation of notes only where it makes sense', async () => {
		const withButton = await mountList({ canCreate: true })
		const without = await mountList()
		expect(withButton.findAll('.action-item').length).toBeGreaterThan(without.findAll('.action-item').length)
		withButton.unmount()
		without.unmount()
	})

	describe('the sync error', () => {
		it('is shown with retry and connection buttons', async () => {
			const wrapper = await mountList({ syncError: 'Login failed' })
			expect(wrapper.text()).toContain('Sync failed')
			expect(wrapper.text()).toContain('Login failed')
			const buttons = wrapper.findAll('.note-list__error-buttons button')
			await buttons[0].trigger('click')
			await buttons[1].trigger('click')
			expect(wrapper.emitted('retry')).toHaveLength(1)
			expect(wrapper.emitted('connection')).toHaveLength(1)
			wrapper.unmount()
		})

		it('is hidden while syncing and when there is none', async () => {
			const syncing = await mountList({ syncError: 'Login failed', syncing: true })
			const none = await mountList()
			expect(syncing.find('.note-list__error').exists()).toBe(false)
			expect(none.find('.note-list__error').exists()).toBe(false)
			syncing.unmount()
			none.unmount()
		})
	})

	it('lists notebooks in the trash and restores them', async () => {
		const wrapper = await mountList({ trashedFolders: [{ id: 'old', title: 'Old stuff' }] })
		expect(wrapper.find('.note-list__trashed-name').text()).toBe('Old stuff')
		await wrapper.find('.note-list__trashed-folders button').trigger('click')
		expect(wrapper.emitted('restore-folder')).toEqual([['old']])
		wrapper.unmount()
	})

	describe('selecting several notes', () => {
		const select = async (props = {}) => {
			const wrapper = await mountList(props)
			wrapper.vm.startSelecting()
			await flushPromises()
			return wrapper
		}
		const click = (wrapper, i, options = {}) => rows(wrapper)[i].find('a').trigger('click', options)

		it('selects with a click instead of opening the note', async () => {
			const wrapper = await select()
			await click(wrapper, 0)
			await click(wrapper, 2)
			expect(wrapper.vm.picked).toEqual(['a', 'c'])
			expect(wrapper.emitted('select')).toBeUndefined()
			expect(wrapper.findAll('.note-list__pick').map((box) => box.element.checked)).toEqual([true, false, true, false])
			await click(wrapper, 0)
			expect(wrapper.vm.picked).toEqual(['c'])
			expect(wrapper.find('.note-list__selection').text()).toContain('1 note selected')
			wrapper.unmount()
		})

		it('selects a range with Shift and all notes at once', async () => {
			const wrapper = await select()
			await click(wrapper, 3)
			await click(wrapper, 1, { shiftKey: true })
			expect([...wrapper.vm.picked].sort()).toEqual(['b', 'c', 'd'])
			wrapper.vm.pickAll(true)
			expect(wrapper.vm.picked).toEqual(['a', 'b', 'c', 'd'])
			wrapper.vm.pickAll(false)
			expect(wrapper.vm.picked).toEqual([])
			wrapper.unmount()
		})

		it('hands the notes to the action, only to-dos for completing', async () => {
			const wrapper = await select()
			wrapper.vm.pickAll(true)
			wrapper.vm.batch('trash')
			wrapper.vm.batch('complete')
			expect(wrapper.emitted('batch')).toEqual([['trash', ['a', 'b', 'c', 'd']], ['complete', ['c', 'd']]])
			wrapper.unmount()
		})

		it('forgets notes that are not listed any more, and ends with another list', async () => {
			const wrapper = await select({ heading: 'Work' })
			wrapper.vm.pickAll(true)
			await wrapper.setProps({ notes: notes.slice(1) })
			expect(wrapper.vm.picked).toEqual(['b', 'c', 'd'])
			await wrapper.setProps({ heading: 'Home' })
			expect(wrapper.vm.selecting).toBe(false)
			expect(wrapper.find('.note-list__pick').exists()).toBe(false)
			wrapper.unmount()
		})
	})

	it('shows the progress and the result of a change of several notes', async () => {
		const wrapper = await mountList({ progress: '20 of 40 notes…', message: { type: 'error', text: '3 of 4 notes were changed.' } })
		expect(wrapper.find('.note-list__progress').text()).toBe('20 of 40 notes…')
		expect(wrapper.text()).toContain('3 of 4 notes were changed.')
		wrapper.unmount()
	})

	it('offers to delete a notebook in the trash for good', async () => {
		const wrapper = await mountList({ view: 'trash', trashedFolders: [{ id: 'old', title: 'Old' }] })
		await wrapper.find('button[aria-label="Delete the notebook Old permanently"]').trigger('click')
		expect(wrapper.emitted('delete-folder')).toEqual([['old']])
		wrapper.unmount()
	})
})
