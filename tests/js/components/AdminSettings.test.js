// SPDX-License-Identifier: AGPL-3.0-or-later
import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const post = vi.fn()
let state
vi.mock('@nextcloud/axios', () => ({ default: { post: (...args) => post(...args) } }))
vi.mock('@nextcloud/router', () => ({ generateUrl: (path) => '/index.php' + path }))
vi.mock('@nextcloud/initial-state', () => ({ loadState: () => state }))

const { default: AdminSettings } = await import('../../../src/components/AdminSettings.vue')

describe('AdminSettings', () => {
	beforeEach(() => {
		post.mockReset()
		state = { drawioUrl: 'https://drawio.example/', drawioDefault: 'https://embed.diagrams.net/', syncInterval: 15 }
	})

	it('starts with the saved settings', () => {
		const wrapper = mount(AdminSettings)
		expect(wrapper.find('#joplinnc-drawio-on').element.checked).toBe(true)
		expect(wrapper.find('#joplinnc-drawio-url').element.value).toBe('https://drawio.example/')
		expect(wrapper.find('#joplinnc-sync-interval').element.value).toBe('15')
	})

	it('hides the address while draw.io is off and shows the default in it when enabled', async () => {
		state.drawioUrl = ''
		const wrapper = mount(AdminSettings)
		expect(wrapper.find('#joplinnc-drawio-on').element.checked).toBe(false)
		expect(wrapper.find('#joplinnc-drawio-url').exists()).toBe(false)
		await wrapper.find('#joplinnc-drawio-on').setValue(true)
		expect(wrapper.find('#joplinnc-drawio-url').element.value).toBe('https://embed.diagrams.net/')
	})

	it('saves the trimmed address and the interval as a number', async () => {
		post.mockResolvedValue({ data: { settings: { ...state, syncInterval: 30 } } })
		const wrapper = mount(AdminSettings)
		await wrapper.find('#joplinnc-drawio-url').setValue('  https://own.example/  ')
		await wrapper.find('#joplinnc-sync-interval').setValue('30')
		await wrapper.find('form').trigger('submit')
		await flushPromises()
		expect(post).toHaveBeenCalledWith('/index.php/apps/joplinnc/api/admin/settings', { drawioUrl: 'https://own.example/', syncInterval: 30 })
		expect(wrapper.find('[role=status]').text()).toBe('Saved')
		expect(wrapper.find('.joplinnc-admin__message--error').exists()).toBe(false)
	})

	it('sends an empty address when draw.io is switched off', async () => {
		post.mockResolvedValue({ data: { settings: state } })
		const wrapper = mount(AdminSettings)
		await wrapper.find('#joplinnc-drawio-on').setValue(false)
		await wrapper.find('form').trigger('submit')
		await flushPromises()
		expect(post.mock.calls[0][1].drawioUrl).toBe('')
	})

	it('shows the error of the server', async () => {
		post.mockRejectedValue(Object.assign(new Error('Request failed'), { response: { data: { error: 'The address must start with https://' } } }))
		const wrapper = mount(AdminSettings)
		await wrapper.find('form').trigger('submit')
		await flushPromises()
		expect(wrapper.find('[role=status]').text()).toBe('The address must start with https://')
		expect(wrapper.find('.joplinnc-admin__message--error').exists()).toBe(true)
		expect(wrapper.find('button[type=submit]').attributes('disabled')).toBeUndefined()
	})

	it('falls back to the error message without a server answer', async () => {
		post.mockRejectedValue(new Error('Network Error'))
		const wrapper = mount(AdminSettings)
		await wrapper.find('form').trigger('submit')
		await flushPromises()
		expect(wrapper.find('[role=status]').text()).toBe('Network Error')
	})
})
