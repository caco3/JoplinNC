// SPDX-License-Identifier: AGPL-3.0-or-later
import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import FolderItem from '../../../src/components/FolderItem.vue'

const all = [
	{ id: 'root', title: 'Work', parentId: '', noteCount: 3 },
	{ id: 'child', title: 'Projects', parentId: 'root', noteCount: 0 },
	{ id: 'grand', title: 'Alpha', parentId: 'child', noteCount: 1, icon: '🚀' },
	{ id: 'other', title: 'Private', parentId: '', noteCount: 2 },
	{ id: 'empty', title: 'Empty', parentId: '', noteCount: 0 },
]

const mountItem = (props = {}) => mount(FolderItem, { props: { folder: all[0], all, ...props }, attachTo: document.body })

describe('FolderItem', () => {
	it('shows the name, the note count and the sub-notebooks', () => {
		const wrapper = mountItem({ expand: new Set(['root', 'child']) })
		const text = wrapper.text()
		expect(text).toContain('Work')
		expect(text).toContain('Projects')
		expect(text).toContain('Alpha')
		expect(text).not.toContain('Private')
		expect(wrapper.find('.folder-emoji').text()).toBe('🚀')
		wrapper.unmount()
	})

	it('computes its children from the parent ids', () => {
		const wrapper = mountItem()
		expect(wrapper.vm.children.map((f) => f.id)).toEqual(['child'])
		wrapper.unmount()
	})

	it('is open when it is an ancestor of the selection and opens later when asked to', async () => {
		const wrapper = mountItem({ expand: new Set(['root']) })
		expect(wrapper.vm.open).toBe(true)
		const closed = mountItem()
		expect(closed.vm.open).toBe(false)
		await closed.setProps({ expand: new Set(['root']) })
		expect(closed.vm.open).toBe(true)
		wrapper.unmount()
		closed.unmount()
	})

	it('selects on click', async () => {
		const wrapper = mountItem()
		await wrapper.find('a').trigger('click')
		expect(wrapper.emitted('select')).toEqual([['root']])
		wrapper.unmount()
	})

	it('has no count bubble for an empty notebook', () => {
		const full = mountItem({ folder: all[3] })
		expect(full.find('.counter-bubble__counter').text()).toBe('2')
		const empty = mountItem({ folder: all[4] })
		expect(empty.find('.counter-bubble__counter').exists()).toBe(false)
		full.unmount()
		empty.unmount()
	})

	it('passes renames and trashing of a sub-notebook up', async () => {
		const wrapper = mountItem({ expand: new Set(['root']) })
		const child = wrapper.findAllComponents(FolderItem).find((c) => c.props('folder').id === 'child')
		child.vm.$emit('rename', 'child', 'New name')
		child.vm.$emit('trash', 'child')
		child.vm.$emit('select', 'child')
		expect(wrapper.emitted('rename')).toEqual([['child', 'New name']])
		expect(wrapper.emitted('trash')).toEqual([['child']])
		expect(wrapper.emitted('select')).toEqual([['child']])
		wrapper.unmount()
	})

	it('passes a new sub-notebook and moving up, also from a sub-notebook', () => {
		const wrapper = mountItem({ expand: new Set(['root']) })
		const child = wrapper.findAllComponents(FolderItem).find((c) => c.props('folder').id === 'child')
		child.vm.$emit('create', 'child')
		child.vm.$emit('move', 'child')
		expect(wrapper.emitted('create')).toEqual([['child']])
		expect(wrapper.emitted('move')).toEqual([['child']])
		wrapper.unmount()
	})
})
