// SPDX-License-Identifier: AGPL-3.0-or-later
import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

const api = { connection: vi.fn(), saveConnection: vi.fn(), deleteConnection: vi.fn() }
let user
vi.mock('../../../src/api.js', () => ({ api }))
vi.mock('@nextcloud/auth', () => ({ getCurrentUser: () => user }))
vi.mock('@nextcloud/router', () => ({
	generateUrl: (path) => '/index.php' + path,
	generateRemoteUrl: (service) => 'https://cloud.example/remote.php/' + service,
}))

const { default: SettingsDialog } = await import('../../../src/components/SettingsDialog.vue')

const none = { configured: false, target: '', serverUrl: '', email: '', targetLocked: false }
const stored = { configured: true, target: 'joplinserver', serverUrl: 'https://joplin.example', email: 'alice@example.com', targetLocked: true }

const mounted = []
async function open(connection = none) {
	api.connection.mockResolvedValue(connection)
	const wrapper = mount(SettingsDialog, { props: { open: true }, attachTo: document.body })
	mounted.push(wrapper)
	await flushPromises()
	return wrapper
}
const buttonTexts = () => [...document.body.querySelectorAll('.connection__buttons button')].map((b) => b.textContent.trim())

describe('SettingsDialog', () => {
	beforeEach(() => {
		Object.values(api).forEach((f) => f.mockReset())
		user = { uid: 'alice', isAdmin: false }
	})
	afterEach(() => {
		mounted.splice(0).forEach((w) => w.unmount())
		document.body.innerHTML = ''
		vi.restoreAllMocks()
	})

	it('offers the three kinds of sync target, Joplin Server first', async () => {
		const wrapper = await open()
		expect(wrapper.vm.targets.map((t) => t.value)).toEqual(['joplinserver', 'webdav', 'folder'])
		expect(wrapper.vm.target).toBe('joplinserver')
	})

	it('does not load anything while closed', async () => {
		mounted.push(mount(SettingsDialog, { props: { open: false }, attachTo: document.body }))
		await flushPromises()
		expect(api.connection).not.toHaveBeenCalled()
	})

	it('offers reminders once connected, off by default', async () => {
		await open()
		expect(document.body.textContent).not.toContain('Notify me when a to-do is due')
		const wrapper = await open(stored)
		const box = [...document.body.querySelectorAll('#settings-section_joplinnc-reminders input')].at(-1)
		expect(box.checked).toBe(false)
		box.click()
		await flushPromises()
		expect(wrapper.emitted('update:reminders')).toEqual([[true]])
	})

	it('leads to import and export', async () => {
		const wrapper = await open(stored);
		[...document.body.querySelectorAll('.connection__files button')].forEach((button) => button.click())
		expect(Object.keys(wrapper.emitted())).toEqual(expect.arrayContaining(['import', 'export']))
	})

	describe('without a connection', () => {
		it('offers Connect only', async () => {
			await open()
			expect(buttonTexts()).toEqual(['Connect'])
		})

		it('connects with the form values, forgets the password and tells the parent', async () => {
			api.saveConnection.mockResolvedValue({ ok: true, counts: { items: 12 }, info: null })
			const wrapper = await open()
			Object.assign(wrapper.vm, { serverUrl: 'https://joplin.example', email: 'alice@example.com', password: 'secret' })
			await wrapper.vm.save()
			expect(api.saveConnection).toHaveBeenCalledWith({ target: 'joplinserver', serverUrl: 'https://joplin.example', email: 'alice@example.com', password: 'secret' })
			expect(wrapper.vm.password).toBe('')
			expect(wrapper.vm.configured).toBe(true)
			expect(wrapper.emitted('changed')).toHaveLength(1)
			await flushPromises()
			expect(document.body.textContent).toContain('Connected. 12 items')
			expect(buttonTexts()).toEqual(['Disconnect'])
		})

		it('shows the reason of a failed test and stores nothing', async () => {
			api.saveConnection.mockResolvedValue({ ok: false, error: 'Login failed' })
			const wrapper = await open()
			wrapper.vm.password = 'wrong'
			await wrapper.vm.save()
			await flushPromises()
			expect(wrapper.vm.error).toBe('Login failed')
			expect(wrapper.vm.configured).toBe(false)
			expect(wrapper.vm.password).toBe('')
			expect(wrapper.emitted('changed')).toBeUndefined()
			expect(document.body.textContent).toContain('Login failed')
		})

		it('shows a request error', async () => {
			api.saveConnection.mockRejectedValue(new Error('Too many requests'))
			const wrapper = await open()
			await wrapper.vm.save()
			expect(wrapper.vm.error).toBe('Too many requests')
			expect(wrapper.vm.busy).toBe(false)
		})

		it('mentions end-to-end encryption when the target uses it', async () => {
			api.saveConnection.mockResolvedValue({ ok: true, counts: { items: 1 }, info: { e2ee: true } })
			const wrapper = await open()
			await wrapper.vm.save()
			await flushPromises()
			expect(document.body.textContent).toContain('End-to-end encryption is enabled')
		})
	})

	describe('with a stored connection', () => {
		it('shows it locked, with Disconnect and no save button', async () => {
			const wrapper = await open(stored)
			expect(wrapper.vm.targetLocked).toBe(true)
			expect(wrapper.vm.changed).toBe(false)
			expect(buttonTexts()).toEqual(['Disconnect'])
			const inputs = [...document.body.querySelectorAll('input[type=url], input[type=email]')]
			expect(inputs.length).toBeGreaterThan(0)
			expect(inputs.every((i) => i.disabled)).toBe(true)
			expect([...document.body.querySelectorAll('input[type=radio]')].every((r) => r.disabled)).toBe(true)
		})

		it('offers "Test and save" once a new password is typed', async () => {
			const wrapper = await open(stored)
			wrapper.vm.password = 'new'
			await flushPromises()
			expect(wrapper.vm.changed).toBe(true)
			expect(buttonTexts()).toEqual(['Test and save', 'Disconnect'])
		})

		it('has no save button again after saving', async () => {
			api.saveConnection.mockResolvedValue({ ok: true, counts: { items: 3 } })
			const wrapper = await open(stored)
			wrapper.vm.password = 'new'
			await wrapper.vm.save()
			await flushPromises()
			expect(wrapper.vm.changed).toBe(false)
		})

		it('hints that an empty password keeps the stored one', async () => {
			const wrapper = await open(stored)
			expect(wrapper.vm.passwordHint).toContain('Leave empty')
		})
	})

	describe('disconnecting', () => {
		it('asks first, and does nothing when declined', async () => {
			vi.spyOn(window, 'confirm').mockReturnValue(false)
			const wrapper = await open(stored)
			await wrapper.vm.forget()
			expect(api.deleteConnection).not.toHaveBeenCalled()
			expect(wrapper.vm.configured).toBe(true)
		})

		it('clears the form, unlocks the target and tells the parent', async () => {
			vi.spyOn(window, 'confirm').mockReturnValue(true)
			api.deleteConnection.mockResolvedValue({})
			const wrapper = await open(stored)
			await wrapper.vm.forget()
			expect(api.deleteConnection).toHaveBeenCalledTimes(1)
			expect(wrapper.vm).toMatchObject({ configured: false, targetLocked: false, serverUrl: '', email: '' })
			expect(wrapper.emitted('changed')).toHaveLength(1)
			await flushPromises()
			expect(buttonTexts()).toEqual(['Connect'])
		})

		it('says in the question that the sync target is not touched', async () => {
			const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false)
			const wrapper = await open(stored)
			await wrapper.vm.forget()
			expect(confirm.mock.calls[0][0]).toContain('not touched')
		})
	})

	describe('the kinds of target', () => {
		it('suggests /Joplin for a folder and clears it for another kind', async () => {
			const wrapper = await open()
			wrapper.vm.serverUrl = 'https://joplin.example'
			wrapper.vm.target = 'folder'
			await flushPromises()
			expect(wrapper.vm.serverUrl).toBe('/Joplin')
			wrapper.vm.target = 'webdav'
			await flushPromises()
			expect(wrapper.vm.serverUrl).toBe('')
		})

		it('keeps the loaded address of a folder target', async () => {
			const wrapper = await open({ ...stored, target: 'folder', serverUrl: '/Notes/Joplin' })
			expect(wrapper.vm.serverUrl).toBe('/Notes/Joplin')
		})

		it('needs no password for a folder', async () => {
			await open({ ...none, target: 'folder', serverUrl: '/Joplin' })
			expect(document.body.querySelector('input[type=password]')).toBeNull()
		})

		it('fills in this Nextcloud for WebDAV', async () => {
			user = { uid: 'al ice', isAdmin: false }
			const wrapper = await open({ ...none, target: 'webdav' })
			wrapper.vm.useThisNextcloud()
			expect(wrapper.vm.serverUrl).toBe('https://cloud.example/remote.php/dav/files/al%20ice/Joplin')
			expect(wrapper.vm.email).toBe('al ice')
		})

		it('recommends an app password for WebDAV', async () => {
			const wrapper = await open({ ...none, target: 'webdav' })
			expect(wrapper.vm.passwordHint).toContain('app password')
		})
	})

	describe('the http:// warning', () => {
		it('appears for http addresses only, not for folders', async () => {
			const wrapper = await open()
			wrapper.vm.serverUrl = 'http://joplin.local'
			expect(wrapper.vm.insecure).toBe(true)
			wrapper.vm.serverUrl = ' HTTP://joplin.local'
			expect(wrapper.vm.insecure).toBe(true)
			wrapper.vm.serverUrl = 'https://joplin.example'
			expect(wrapper.vm.insecure).toBe(false)
			wrapper.vm.target = 'folder'
			wrapper.vm.serverUrl = 'http://odd'
			expect(wrapper.vm.insecure).toBe(false)
		})
	})

	describe('the administration link', () => {
		it('is shown to admins only', async () => {
			user = { uid: 'root', isAdmin: true }
			const admin = await open()
			expect(admin.vm.isAdmin).toBe(true)
			expect(admin.vm.adminSettingsUrl).toBe('/index.php/settings/admin/additional')
			expect(document.body.textContent).toContain('Open the administration settings')
			admin.unmount()
			mounted.pop()
			document.body.innerHTML = ''
			user = { uid: 'alice', isAdmin: false }
			await open()
			expect(document.body.textContent).not.toContain('Open the administration settings')
		})

		it('copes with no user', async () => {
			user = null
			const wrapper = await open()
			expect(wrapper.vm.isAdmin).toBe(false)
		})
	})
})
