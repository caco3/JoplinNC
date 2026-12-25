// SPDX-License-Identifier: AGPL-3.0-or-later
// App, NoteView and NoteEditor together: text that is not saved yet must not disappear.
import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

const api = {
	state: vi.fn(), folders: vi.fn(), notes: vi.fn(), note: vi.fn(), sync: vi.fn(), lock: vi.fn(), saveSettings: vi.fn(),
	createNote: vi.fn(), updateNote: vi.fn(), revisions: vi.fn(), saveRevision: vi.fn(), backlinks: vi.fn(),
}
let onChange
vi.mock('../../../src/api.js', () => ({ api, resourceUrl: (id) => '/res/' + id }))
vi.mock('../../../src/renderer.js', () => ({ renderNote: async () => '<p>x</p>', nextcloudTheme: () => ({}) }))
vi.mock('../../../src/editor.js', () => ({
	createEditor: (parent, doc, change) => {
		onChange = change
		return { focus() {}, destroy() {}, insert() {}, currentLine: () => '', selectedText: () => '' }
	},
}))
const { default: App } = await import('../../../src/App.vue')
const F1 = '1'.repeat(32)
const N1 = 'a'.repeat(32)
const N2 = 'b'.repeat(32)
const TEXT = 'unsaved text'
const shell = (slots) => ({ template: '<div>' + slots.map((s) => `<slot name="${s}" />`).join('') + '</div>' })
const stubs = {
	NoteList: true, SettingsDialog: true, UnlockView: true, FolderItem: true, NoteLinkDialog: true, DiagramDialog: true, HistoryDialog: true,
	NcContent: shell(['default']), NcAppNavigation: shell(['list', 'footer']), NcAppContent: shell(['list', 'default']),
	NcAppNavigationItem: true, NcAppNavigationNewItem: true, NcAppNavigationCaption: true, NcAppNavigationSpacer: true,
}
const connected = (extra = {}) => ({ configured: true, sync: { lastSync: 0, lastSuccess: 0, error: '' }, counts: { notes: 2, trash: 0, conflicts: 0 }, settings: {}, ...extra })
const done = (extra = {}, r = {}) => ({ ...connected(), ...extra, result: { done: true, changed: 0, error: '', busy: false, ...r } })
const err = (message, status) => Object.assign(new Error(message), { status })
let w
const editor = () => w.findComponent({ name: 'NoteEditor' })

async function editing() {
	window.history.replaceState(null, '', `/#/folder/${F1}`)
	w = mount(App, { global: { stubs }, attachTo: document.body })
	await flushPromises()
	await w.vm.openNote(N1)
	await flushPromises()
	w.vm.editing = true
	await flushPromises()
	expect(editor().exists()).toBe(true)
	onChange(TEXT)
	await flushPromises()
}
/** The editor is still there and holds the text. */
const stillThere = () => (editor().exists() && editor().vm.body === TEXT)

describe('unsaved text in the editor', () => {
	beforeEach(() => {
		Object.values(api).forEach((f) => f.mockReset())
		api.state.mockResolvedValue(connected())
		api.folders.mockResolvedValue({ folders: [{ id: F1, title: 'Work', parentId: '', noteCount: 2 }], tags: [], allTags: [], trashedFolders: [] })
		api.notes.mockResolvedValue({ notes: [], truncated: false })
		api.note.mockImplementation(async (id) => ({ note: { id, title: 'T', parentId: F1, body: 'old', baseUpdatedTime: Date.now(), tags: [], resources: {} } }))
		api.sync.mockResolvedValue(done())
		api.revisions.mockResolvedValue({ revisions: [] })
		vi.spyOn(console, 'warn').mockImplementation(() => {})
		vi.spyOn(console, 'error').mockImplementation(() => {})
	})
	afterEach(() => {
		vi.restoreAllMocks()
		w?.unmount()
		document.body.innerHTML = ''
	})

	it('survives opening another note when saving fails', async () => {
		await editing()
		api.updateNote.mockRejectedValue(err('offline', 0))
		await w.vm.openNote(N2)
		await flushPromises()
		expect(stillThere()).toBe(true)
	})
	it('survives opening the same note again when saving fails', async () => {
		await editing()
		api.updateNote.mockRejectedValue(err('offline', 0))
		api.note.mockRejectedValue(err('offline', 0))
		await w.vm.openNote(N1)
		await flushPromises()
		expect(stillThere()).toBe(true)
	})
	it('survives changes of tags and several notes when the note cannot be loaded', async () => {
		await editing()
		api.updateNote.mockRejectedValue(err('offline', 0))
		for (const error of [err('offline', 0), err('Note not found', 404)]) {
			api.note.mockRejectedValue(error)
			await w.vm.reloadOpenNote([N1])
			await flushPromises()
			expect(stillThere()).toBe(true)
			expect(w.vm.selectedNoteId).toBe(N1)
		}
	})
	it('survives a new password, and is saved with it', async () => {
		await editing()
		api.updateNote.mockRejectedValue(err('wrong password', 502))
		await w.vm.onConnectionChanged()
		await flushPromises()
		expect(stillThere()).toBe(true)
		expect(w.vm.selectedNoteId).toBe(N1)

		api.updateNote.mockImplementation(async (id, data) => ({ note: { id, parentId: F1, ...data, baseUpdatedTime: 2, tags: [], resources: {} } }))
		await w.vm.onConnectionChanged()
		await flushPromises()
		expect(api.updateNote).toHaveBeenLastCalledWith(N1, expect.objectContaining({ body: TEXT }))
		expect(editor().exists()).toBe(false)
	})
	it('is not kept after disconnecting', async () => {
		await editing()
		api.updateNote.mockRejectedValue(err('not connected', 409))
		api.state.mockResolvedValue(connected({ configured: false }))
		await w.vm.onConnectionChanged()
		await flushPromises()
		expect(w.vm.note).toBeNull()
		expect(w.vm.editing).toBe(false)
	})
	it('survives the back button when saving fails', async () => {
		await editing()
		api.updateNote.mockRejectedValue(err('offline', 0))
		window.history.replaceState(null, '', `/#/folder/${F1}`)
		w.vm.onPopState()
		await flushPromises()
		expect(stillThere()).toBe(true)
		expect(window.location.hash).toBe(`#/folder/${F1}/note/${N1}`)
	})
	it('survives creating a note when saving fails', async () => {
		await editing()
		api.updateNote.mockRejectedValue(err('target not reachable', 502))
		api.createNote.mockResolvedValue({ note: { id: N2, title: '', body: '', parentId: F1, baseUpdatedTime: 1, tags: [], resources: {} } })
		w.vm.selection = { kind: 'folder', id: F1 }
		await w.vm.createNote(false)
		await flushPromises()
		expect(api.createNote).not.toHaveBeenCalled()
		expect(stillThere()).toBe(true)
	})
	it('survives a refresh that cannot load the note', async () => {
		await editing()
		api.updateNote.mockRejectedValue(err('offline', 0))
		api.note.mockRejectedValue(err('offline', 0))
		await w.vm.refresh()
		await flushPromises()
		expect(stillThere()).toBe(true)
	})
	it('survives the notes being locked, and is saved after unlocking', async () => {
		await editing()
		api.updateNote.mockRejectedValue(err('Your notes are locked.', 423))
		api.sync.mockResolvedValue(done({ e2ee: { enabled: true, unlocked: false } }))
		await w.vm.sync()
		await flushPromises()
		expect(stillThere()).toBe(true)
		expect(w.findComponent({ name: 'UnlockView' }).exists()).toBe(true)
		expect(w.findComponent({ name: 'NoteView' }).element.style.display).toBe('none')

		api.sync.mockResolvedValue(done())
		api.updateNote.mockImplementation(async (id, data) => ({ note: { id, parentId: F1, ...data, baseUpdatedTime: 2, tags: [], resources: {} } }))
		await w.vm.onUnlocked()
		await flushPromises()
		expect(api.updateNote).toHaveBeenLastCalledWith(N1, expect.objectContaining({ body: TEXT }))
		expect(stillThere()).toBe(true)
	})
	it('survives when saving and loading the note fail after unlocking', async () => {
		await editing()
		api.updateNote.mockRejectedValue(err('offline', 0))
		api.note.mockRejectedValue(err('offline', 0))
		await w.vm.onUnlocked()
		await flushPromises()
		expect(stillThere()).toBe(true)
	})
	it('does not keep a note in the page once locked when everything is saved', async () => {
		await editing()
		api.updateNote.mockImplementation(async (id, data) => ({ note: { id, parentId: F1, ...data, baseUpdatedTime: 2, tags: [], resources: {} } }))
		await editor().vm.save()
		await flushPromises()
		api.sync.mockResolvedValue(done({ e2ee: { enabled: true, unlocked: false } }))
		await w.vm.sync()
		await flushPromises()
		expect(w.findComponent({ name: 'NoteView' }).exists()).toBe(false)
	})
	it('survives the note being deleted elsewhere', async () => {
		await editing()
		api.updateNote.mockRejectedValue(err('This note was deleted in another Joplin app.', 404))
		await editor().vm.save()
		await flushPromises()
		expect(stillThere()).toBe(true)
	})
	it('survives a newer version arriving by sync, and keeps the version it is based on', async () => {
		await editing()
		const base = editor().vm.base
		api.note.mockResolvedValue({ note: { id: N1, title: 'T', parentId: F1, body: 'from another device', baseUpdatedTime: base + 99999, tags: [], resources: {} } })
		await w.vm.refresh()
		await flushPromises()
		expect(stillThere()).toBe(true)
		expect(editor().vm.base).toBe(base)
	})
})
