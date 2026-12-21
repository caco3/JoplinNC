// SPDX-License-Identifier: AGPL-3.0-or-later
import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const api = { unlock: vi.fn(), decrypt: vi.fn() }
vi.mock('../../../src/api.js', () => ({ api }))

const { default: UnlockView } = await import('../../../src/components/UnlockView.vue')

describe('UnlockView', () => {
	beforeEach(() => {
		api.unlock.mockReset()
		api.decrypt.mockReset()
	})

	async function submit(wrapper, password = 'Geheim') {
		await wrapper.find('input').setValue(password)
		await wrapper.find('form').trigger('submit')
		await flushPromises()
	}

	it('renders', () => {
		const wrapper = mount(UnlockView)
		expect(wrapper.find('form').exists()).toBe(true)
		expect(wrapper.find('input').exists()).toBe(true)
	})

	it('emits the new status and forgets the password when nothing is pending', async () => {
		api.unlock.mockResolvedValue({ e2ee: { locked: false, pending: 0 } })
		const wrapper = mount(UnlockView)
		await submit(wrapper)
		expect(api.unlock).toHaveBeenCalledWith('Geheim')
		expect(wrapper.emitted('unlocked')).toEqual([[{ locked: false, pending: 0 }]])
		expect(wrapper.find('input').element.value).toBe('')
		expect(api.decrypt).not.toHaveBeenCalled()
	})

	it('decrypts what is pending until it is done', async () => {
		api.unlock.mockResolvedValue({ e2ee: { pending: 5 } })
		api.decrypt.mockResolvedValueOnce({ e2ee: { pending: 2 } }).mockResolvedValueOnce({ e2ee: { pending: 0 } })
		const wrapper = mount(UnlockView)
		await submit(wrapper)
		expect(api.decrypt).toHaveBeenCalledTimes(2)
		expect(wrapper.emitted('unlocked')[0][0]).toEqual({ pending: 0 })
	})

	it('stops decrypting when no progress is made', async () => {
		api.unlock.mockResolvedValue({ e2ee: { pending: 3 } })
		api.decrypt.mockResolvedValue({ e2ee: { pending: 3 } })
		const wrapper = mount(UnlockView)
		await submit(wrapper)
		expect(api.decrypt).toHaveBeenCalledTimes(1)
		expect(wrapper.emitted('unlocked')).toHaveLength(1)
	})

	it('shows the error of a wrong password and emits nothing', async () => {
		api.unlock.mockRejectedValue(new Error('Wrong master password'))
		const wrapper = mount(UnlockView)
		await submit(wrapper, 'wrong')
		expect(wrapper.text()).toContain('Wrong master password')
		expect(wrapper.emitted('unlocked')).toBeUndefined()
		expect(wrapper.find('button[type=submit]').attributes('disabled')).toBeUndefined()
	})

	it('does not submit an empty password', async () => {
		const wrapper = mount(UnlockView)
		expect(wrapper.find('button[type=submit]').attributes('disabled')).toBeDefined()
	})
})
