// SPDX-License-Identifier: AGPL-3.0-or-later
import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, describe, expect, it } from 'vitest'
import PromptDialog from '../../../src/components/PromptDialog.vue'

let wrapper
const open = async (props = {}) => {
	wrapper = mount(PromptDialog, { props: { name: 'New sub-notebook', label: 'Notebook name', action: 'Create', ...props }, attachTo: document.body })
	await flushPromises()
	return document.querySelector('[role="dialog"]')
}

describe('PromptDialog', () => {
	afterEach(() => {
		wrapper.unmount()
		document.body.innerHTML = ''
	})

	it('hands over the trimmed text and closes', async () => {
		const dialog = await open()
		const input = dialog.querySelector('input')
		input.value = '  Plans '
		input.dispatchEvent(new Event('input'))
		dialog.querySelector('form').dispatchEvent(new Event('submit', { cancelable: true }))
		await flushPromises()
		expect(wrapper.emitted('submit')).toEqual([['Plans']])
		expect(wrapper.emitted('close')).toHaveLength(1)
	})

	it('only closes without a text or with Cancel', async () => {
		const dialog = await open()
		dialog.querySelector('form').dispatchEvent(new Event('submit', { cancelable: true }))
		await flushPromises();
		[...dialog.querySelectorAll('button')].find((b) => b.textContent.includes('Cancel')).click()
		await flushPromises()
		expect(wrapper.emitted('submit')).toBeUndefined()
		expect(wrapper.emitted('close').length).toBeGreaterThan(0)
	})
})
