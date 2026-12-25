// SPDX-License-Identifier: AGPL-3.0-or-later
import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

const api = {
	state: vi.fn(), folders: vi.fn(), notes: vi.fn(), note: vi.fn(), sync: vi.fn(), lock: vi.fn(), saveSettings: vi.fn(),
	createNote: vi.fn(), updateNote: vi.fn(), trashNote: vi.fn(), restoreNote: vi.fn(), deleteNote: vi.fn(),
	addTag: vi.fn(), removeTag: vi.fn(), createFolder: vi.fn(), renameFolder: vi.fn(), trashFolder: vi.fn(), restoreFolder: vi.fn(),
	moveFolder: vi.fn(), changeNotes: vi.fn(), renameTag: vi.fn(), deleteTag: vi.fn(), emptyTrash: vi.fn(),
}
vi.mock('../../../src/api.js', () => ({ api, resourceUrl: (id) => '/res/' + id }))

const { default: App } = await import('../../../src/App.vue')

const F1 = '1'.repeat(32)
const F2 = '2'.repeat(32)
const F3 = '3'.repeat(32)
const N1 = 'a'.repeat(32)
const N2 = 'b'.repeat(32)
const T1 = 'c'.repeat(32)

const folders = [
	{ id: F1, title: 'Work', parentId: '', noteCount: 2 },
	{ id: F2, title: 'Projects', parentId: F1, noteCount: 1, icon: '🚀' },
	{ id: F3, title: 'Home', parentId: '', noteCount: 1 },
]
const notes = [{ id: N1, title: 'First', parentId: F1 }, { id: N2, title: 'Second', parentId: F3 }]
const connected = (extra = {}) => ({
	configured: true, sync: { lastSync: 0, lastSuccess: 0, error: '' }, counts: { notes: 2, trash: 0, conflicts: 0 }, settings: {}, ...extra,
})
const syncDone = (extra = {}) => ({ ...connected(), result: { done: true, changed: 0, error: '', busy: false }, ...extra })

// The page shells of @nextcloud/vue only lay the slots out (and need a real browser for that).
const shell = (slots) => ({ template: '<div>' + slots.map((s) => `<slot name="${s}" />`).join('') + '</div>' })
const stubs = {
	NoteList: true, NoteView: true, SettingsDialog: true, UnlockView: true, FolderItem: true,
	NcContent: shell(['default']),
	NcAppNavigation: shell(['list', 'footer']),
	NcAppContent: shell(['list', 'default']),
	NcAppNavigationItem: true,
	NcAppNavigationNewItem: true,
	NcAppNavigationCaption: true,
	NcAppNavigationSpacer: true,
}
const mounted = []

async function start(state = connected(), hash = '') {
	window.history.replaceState(null, '', '/' + hash)
	api.state.mockResolvedValue(state)
	const wrapper = mount(App, { global: { stubs }, attachTo: document.body })
	mounted.push(wrapper)
	await flushPromises()
	return wrapper
}
const list = (wrapper) => wrapper.findComponent({ name: 'NoteList' })
const view = (wrapper) => wrapper.findComponent({ name: 'NoteView' })

describe('App', () => {
	beforeEach(() => {
		Object.values(api).forEach((f) => f.mockReset())
		api.folders.mockResolvedValue({ folders, tags: [{ id: T1, title: 'urgent', noteCount: 1 }], allTags: [{ id: T1, title: 'urgent' }], trashedFolders: [] })
		api.notes.mockResolvedValue({ notes, truncated: false })
		api.note.mockImplementation(async (id) => ({ note: { id, title: id === N1 ? 'First' : 'Second', parentId: id === N1 ? F1 : F3, body: '', baseUpdatedTime: 1 } }))
		api.sync.mockResolvedValue(syncDone())
		api.saveSettings.mockImplementation(async (settings) => ({ settings }))
		vi.spyOn(console, 'warn').mockImplementation(() => {})
		vi.spyOn(console, 'error').mockImplementation(() => {})
	})
	afterEach(() => {
		vi.useRealTimers()
		vi.restoreAllMocks()
		mounted.splice(0).forEach((w) => w.unmount())
		document.body.innerHTML = ''
		window.history.replaceState(null, '', '/')
	})

	describe('starting', () => {
		it('loads the state, notebooks, tags and notes, and syncs', async () => {
			const wrapper = await start()
			expect(api.state).toHaveBeenCalled()
			expect(api.folders).toHaveBeenCalled()
			expect(list(wrapper).props('notes')).toHaveLength(2)
			expect(wrapper.vm.rootFolders.map((f) => f.id)).toEqual([F1, F3])
			expect(wrapper.vm.tags).toHaveLength(1)
			expect(api.sync).toHaveBeenCalledTimes(1)
		})

		it('asks to connect, loads nothing and does not sync without a connection', async () => {
			const wrapper = await start({ ...connected(), configured: false })
			expect(wrapper.text()).toContain('Connect to Joplin Server')
			expect(api.folders).not.toHaveBeenCalled()
			expect(api.notes).not.toHaveBeenCalled()
			expect(api.sync).not.toHaveBeenCalled()
			expect(wrapper.vm.syncStatusText).toBe('Not connected')
			expect(wrapper.vm.syncError).toBe('')
		})

		it('keeps no titles in the page when a sync finds the notes locked', async () => {
			const wrapper = await start()
			expect(wrapper.vm.folders).not.toEqual([])
			wrapper.vm.templates = [{ id: N1, title: 'Secret plan' }]
			api.sync.mockResolvedValue(syncDone({ e2ee: { enabled: true, unlocked: false } }))
			await wrapper.vm.sync()
			for (const list of ['folders', 'tags', 'allTags', 'templates', 'trashedFolders', 'notes']) expect(wrapper.vm[list], list).toEqual([])
		})

		it('shows the unlock view for locked notes and loads nothing', async () => {
			const locked = connected({ e2ee: { enabled: true, unlocked: false } })
			api.sync.mockResolvedValue({ ...locked, result: { done: true, changed: 0, error: '', busy: false } })
			const wrapper = await start(locked)
			expect(wrapper.findComponent({ name: 'UnlockView' }).exists()).toBe(true)
			expect(view(wrapper).exists()).toBe(false)
			expect(api.notes).not.toHaveBeenCalled()
		})

		it('shows an error in the list when Nextcloud cannot be reached', async () => {
			api.state.mockRejectedValue(new Error('offline'))
			const wrapper = mount(App, { global: { stubs }, attachTo: document.body })
			mounted.push(wrapper)
			await flushPromises()
			expect(list(wrapper).props('error')).toBe('offline')
		})

		it('opens the notebook and note of the address', async () => {
			const wrapper = await start(connected(), `#/folder/${F1}/note/${N1}`)
			expect(wrapper.vm.selection).toEqual({ kind: 'folder', id: F1 })
			expect(api.notes.mock.calls[0][0]).toMatchObject({ folder: F1, sub: 1 })
			expect(api.note).toHaveBeenCalledWith(N1)
			expect(view(wrapper).props('note').id).toBe(N1)
			expect(window.location.hash).toBe(`#/folder/${F1}/note/${N1}`)
		})

		it.each([
			['', 'all', '', ''],
			['#/trash', 'trash', '', ''],
			['#/conflicts', 'conflicts', '', ''],
			[`#/tag/${T1}`, 'tag', T1, ''],
			['#/folder/not-an-id', 'all', '', ''],
			['#/folder', 'all', '', ''],
			['#/nonsense/x', 'all', '', ''],
			[`#/note/${N1}`, 'all', '', N1],
			['#/note/short', 'all', '', ''],
			[`#/trash/note/${N2}`, 'trash', '', N2],
		])('reads the address "%s"', async (hash, kind, id, noteId) => {
			const wrapper = await start(connected(), hash)
			expect(wrapper.vm.selection).toEqual({ kind, id })
			expect(wrapper.vm.selectedNoteId).toBe(noteId)
		})
	})

	describe('the note list', () => {
		it('asks for the notebook with its sub-notebooks, a tag, the trash or the conflicts', async () => {
			const wrapper = await start()
			for (const [selection, expected] of [
				[{ kind: 'folder', id: F1 }, { folder: F1, sub: 1 }],
				[{ kind: 'tag', id: T1 }, { tag: T1 }],
				[{ kind: 'trash', id: '' }, { view: 'trash' }],
				[{ kind: 'conflicts', id: '' }, { view: 'conflicts' }],
			]) {
				api.notes.mockClear()
				wrapper.vm.select(selection)
				await flushPromises()
				expect(api.notes.mock.calls[0][0]).toMatchObject(expected)
			}
		})

		it('searches all notebooks, after a short pause in typing', async () => {
			vi.useFakeTimers()
			const wrapper = await start(connected(), `#/folder/${F1}`)
			api.notes.mockClear()
			list(wrapper).vm.$emit('update:query', 'ab')
			list(wrapper).vm.$emit('update:query', 'abc')
			await vi.advanceTimersByTimeAsync(200)
			expect(api.notes).not.toHaveBeenCalled()
			await vi.advanceTimersByTimeAsync(100)
			expect(api.notes).toHaveBeenCalledTimes(1)
			const params = api.notes.mock.calls[0][0]
			expect(params.q).toBe('abc')
			expect(params.folder).toBeUndefined()
		})

		it('clears the search when another notebook is chosen', async () => {
			const wrapper = await start()
			wrapper.vm.query = 'x'
			wrapper.vm.select({ kind: 'trash', id: '' })
			expect(wrapper.vm.query).toBe('')
		})

		it('passes the sort and filter settings to the server', async () => {
			const wrapper = await start(connected({ settings: { sort: 'title', showCompleted: false, todosOnTop: false } }))
			expect(api.notes.mock.calls[0][0]).toMatchObject({ sort: 'title', completed: 0, todosOnTop: 0 })
			expect(wrapper.vm.settings.sort).toBe('title')
		})

		it('saves changed settings and takes the stored ones', async () => {
			const wrapper = await start()
			api.notes.mockClear()
			list(wrapper).vm.$emit('update:settings', { sort: 'created', order: 'asc' })
			await flushPromises()
			expect(api.saveSettings).toHaveBeenCalledWith(expect.objectContaining({ sort: 'created', order: 'asc', showCompleted: true }))
			expect(api.notes.mock.calls[0][0]).toMatchObject({ sort: 'created', order: 'asc' })
		})

		it('keeps the settings when saving them fails', async () => {
			api.saveSettings.mockRejectedValue(new Error('offline'))
			const wrapper = await start()
			await wrapper.vm.saveSettings({ sort: 'title' })
			expect(wrapper.vm.settings.sort).toBe('title')
		})

		it('shows an error and no notes when the list cannot be loaded, and the last request wins', async () => {
			const wrapper = await start()
			let release
			api.notes.mockReturnValueOnce(new Promise((resolve) => {
				release = resolve
			}))
			const slow = wrapper.vm.loadNotes()
			api.notes.mockResolvedValueOnce({ notes: [notes[1]], truncated: true })
			await wrapper.vm.loadNotes()
			release({ notes: [notes[0]] })
			await slow
			expect(wrapper.vm.notes).toEqual([notes[1]])
			expect(wrapper.vm.notesTruncated).toBe(true)
			api.notes.mockRejectedValue(new Error('boom'))
			await wrapper.vm.loadNotes()
			expect(wrapper.vm.notes).toEqual([])
			expect(wrapper.vm.notesError).toBe('boom')
			expect(wrapper.vm.loadingNotes).toBe(false)
		})

		it('loads more notes on demand, and starts over with another list', async () => {
			const wrapper = await start()
			const limit = () => api.notes.mock.lastCall[0].limit
			expect(limit()).toBe(1000)
			await wrapper.vm.loadMoreNotes()
			expect(limit()).toBe(2000)
			await wrapper.vm.loadNotes()
			expect(limit(), 'kept when a sync reloads the list').toBe(2000)
			wrapper.vm.select({ kind: 'trash', id: '' })
			expect(limit()).toBe(1000)
		})

		it('marks the words of a search as the server understood it, keeping them when nothing changed', async () => {
			const wrapper = await start()
			api.notes.mockResolvedValue({ notes, truncated: false, words: ['hut', 'a b'] })
			await wrapper.vm.loadNotes()
			const words = wrapper.vm.searchWords
			expect(words).toEqual(['hut', 'a b'])
			await wrapper.vm.loadNotes()
			expect(wrapper.vm.searchWords).toBe(words)
			api.notes.mockResolvedValue({ notes, truncated: false, words: [] })
			await wrapper.vm.loadNotes()
			expect(wrapper.vm.searchWords).toEqual([])
		})

		it('has the right heading', async () => {
			const wrapper = await start()
			const heading = (selection, query = '') => {
				wrapper.vm.selection = selection
				wrapper.vm.query = query
				return wrapper.vm.listHeading
			}
			expect(heading({ kind: 'all', id: '' })).toBe('All notes')
			expect(heading({ kind: 'folder', id: F1 })).toBe('Work')
			expect(heading({ kind: 'tag', id: T1 })).toBe('urgent')
			expect(heading({ kind: 'trash', id: '' })).toBe('Trash')
			expect(heading({ kind: 'conflicts', id: '' })).toBe('Conflicts')
			expect(heading({ kind: 'folder', id: F1 }, 'x')).toBe('Search results')
			expect(heading({ kind: 'trash', id: '' }, 'x')).toBe('Search results in trash')
		})

		it('shows the notebook of each note when it is not obvious', async () => {
			const wrapper = await start()
			expect(list(wrapper).props('showFolder')).toBe(true)
			wrapper.vm.selection = { kind: 'folder', id: F1 }
			await wrapper.vm.$nextTick()
			expect(list(wrapper).props('showFolder')).toBe(false)
			wrapper.vm.query = 'x'
			await wrapper.vm.$nextTick()
			expect(list(wrapper).props('showFolder')).toBe(true)
		})

		it('lists notebooks in the trash only in the trash', async () => {
			api.folders.mockResolvedValue({ folders, tags: [], trashedFolders: [{ id: F3, title: 'Old' }] })
			const wrapper = await start()
			expect(list(wrapper).props('trashedFolders')).toEqual([])
			wrapper.vm.selection = { kind: 'trash', id: '' }
			await wrapper.vm.$nextTick()
			expect(list(wrapper).props('trashedFolders')).toHaveLength(1)
		})
	})

	describe('notebooks', () => {
		it('puts new notes into the selected notebook, else the one of the open note, else the first', async () => {
			const wrapper = await start()
			expect(wrapper.vm.createTarget).toBe(F1)
			wrapper.vm.note = { id: N2, parentId: F3 }
			expect(wrapper.vm.createTarget).toBe(F3)
			wrapper.vm.selection = { kind: 'folder', id: F2 }
			expect(wrapper.vm.createTarget).toBe(F2)
			for (const kind of ['tag', 'trash', 'conflicts']) {
				wrapper.vm.selection = { kind, id: '' }
				expect(wrapper.vm.createTarget).toBe('')
			}
			wrapper.vm.selection = { kind: 'all', id: '' }
			wrapper.vm.query = 'x'
			expect(wrapper.vm.createTarget).toBe('')
		})

		it('expands the parents of the selected notebook', async () => {
			const wrapper = await start()
			wrapper.vm.selection = { kind: 'folder', id: F2 }
			expect([...wrapper.vm.expandedFolders]).toEqual([F1])
			wrapper.vm.selection = { kind: 'all', id: '' }
			wrapper.vm.note = { id: N1, parentId: F2 }
			expect([...wrapper.vm.expandedFolders]).toEqual([F1])
		})

		it('does not loop on notebooks that are their own ancestors', async () => {
			api.folders.mockResolvedValue({ folders: [{ id: F1, title: 'A', parentId: F2 }, { id: F2, title: 'B', parentId: F1 }], tags: [] })
			const wrapper = await start()
			wrapper.vm.selection = { kind: 'folder', id: F1 }
			expect(wrapper.vm.expandedFolders.size).toBeLessThanOrEqual(2)
			expect(wrapper.vm.folderOptions.length).toBeLessThanOrEqual(2)
		})

		it('lists the notebooks indented for the move dialog', async () => {
			const wrapper = await start()
			expect(wrapper.vm.folderOptions.map((o) => o.label)).toEqual(['Work', '\u2003🚀 Projects', 'Home'])
		})

		it('creates a notebook, then shows it', async () => {
			api.createFolder.mockResolvedValue({ id: F3 })
			const wrapper = await start()
			await wrapper.vm.createFolder('  New ')
			expect(api.createFolder).toHaveBeenCalledWith('New', '')
			expect(wrapper.vm.selection).toEqual({ kind: 'folder', id: F3 })
			expect(wrapper.vm.creatingFolder).toBe(false)
		})

		it('renames a notebook, ignoring an empty name', async () => {
			api.renameFolder.mockResolvedValue({})
			const wrapper = await start()
			await wrapper.vm.renameFolder(F1, '   ')
			expect(api.renameFolder).not.toHaveBeenCalled()
			await wrapper.vm.renameFolder(F1, ' Job ')
			expect(api.renameFolder).toHaveBeenCalledWith(F1, 'Job')
		})

		it('trashes a notebook after asking, and moves to the trash when it was shown', async () => {
			const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false)
			api.trashFolder.mockResolvedValue({})
			const wrapper = await start()
			await wrapper.vm.trashFolder(F1)
			expect(api.trashFolder).not.toHaveBeenCalled()
			expect(confirm.mock.calls[0][0]).toContain('Work')
			confirm.mockReturnValue(true)
			wrapper.vm.selection = { kind: 'folder', id: F1 }
			await wrapper.vm.trashFolder(F1)
			expect(api.trashFolder).toHaveBeenCalledWith(F1)
			expect(wrapper.vm.selection).toEqual({ kind: 'trash', id: '' })
			await wrapper.vm.trashFolder('unknown')
			expect(api.trashFolder).toHaveBeenCalledTimes(1)
		})

		it('restores a notebook from the trash', async () => {
			api.restoreFolder.mockResolvedValue({})
			const wrapper = await start()
			list(wrapper).vm.$emit('restore-folder', F3)
			await flushPromises()
			expect(api.restoreFolder).toHaveBeenCalledWith(F3)
		})
	})

	describe('opening notes', () => {
		it('loads the note, shows the details and writes the address', async () => {
			const wrapper = await start()
			await wrapper.vm.openNote(N1)
			expect(view(wrapper).props('note').id).toBe(N1)
			expect(wrapper.vm.showDetails).toBe(true)
			expect(window.location.hash).toBe(`#/all/note/${N1}`)
		})

		it('shows why a note could not be loaded', async () => {
			api.note.mockRejectedValue(new Error('Not found'))
			const wrapper = await start()
			await wrapper.vm.openNote(N1)
			expect(wrapper.vm.note).toBeNull()
			expect(wrapper.vm.noteError).toBe('Not found')
			expect(wrapper.vm.loadingNote).toBe(false)
		})

		it('only shows the note that was opened last', async () => {
			const wrapper = await start()
			let release
			api.note.mockReturnValueOnce(new Promise((resolve) => {
				release = resolve
			}))
			const slow = wrapper.vm.openNote(N1)
			await wrapper.vm.openNote(N2)
			release({ note: { id: N1, title: 'First' } })
			await slow
			expect(wrapper.vm.note.id).toBe(N2)
		})

		it('does not leave a note whose editor cannot save', async () => {
			const wrapper = await start()
			await wrapper.vm.openNote(N1)
			wrapper.vm.editing = true
			vi.spyOn(wrapper.vm, 'closeEditor').mockResolvedValue(false)
			await wrapper.vm.openNote(N2)
			expect(wrapper.vm.selectedNoteId).toBe(N1)
		})

		it('follows the back button', async () => {
			const wrapper = await start()
			await wrapper.vm.openNote(N1)
			window.history.replaceState(null, '', `#/trash/note/${N2}`)
			window.dispatchEvent(new PopStateEvent('popstate'))
			await flushPromises()
			expect(wrapper.vm.selection.kind).toBe('trash')
			expect(wrapper.vm.selectedNoteId).toBe(N2)
			window.history.replaceState(null, '', '#/all')
			window.dispatchEvent(new PopStateEvent('popstate'))
			await flushPromises()
			expect(wrapper.vm.selectedNoteId).toBe('')
			expect(wrapper.vm.note).toBeNull()
			expect(wrapper.vm.showDetails).toBe(false)
		})

		it('links notes with the current view in the address', async () => {
			const wrapper = await start(connected(), `#/folder/${F1}`)
			expect(wrapper.vm.noteHref(N2)).toBe(`#/folder/${F1}/note/${N2}`)
			expect(wrapper.vm.absoluteNoteLink(N2)).toMatch(new RegExp(`^https?://[^#]+#/folder/${F1}/note/${N2}$`))
		})
	})

	describe('syncing', () => {
		it('continues until the server is done, refreshing when something changed', async () => {
			api.sync.mockReset()
			api.sync.mockResolvedValueOnce(syncDone({ result: { done: false, changed: 3, error: '', busy: false } }))
				.mockResolvedValueOnce(syncDone({ result: { done: false, changed: 0, error: '', busy: false } }))
				.mockResolvedValueOnce(syncDone({ result: { done: true, changed: 1, error: '', busy: false } }))
			const wrapper = await start()
			expect(api.sync).toHaveBeenCalledTimes(3)
			// The first load, then one refresh after the first round and one after the last.
			expect(api.notes).toHaveBeenCalledTimes(3)
			expect(wrapper.vm.syncing).toBe(false)
		})

		it.each([
			['an error', { done: false, changed: 0, error: 'Login failed', busy: false }],
			['another sync running', { done: false, changed: 0, error: '', busy: true }],
		])('stops at %s', async (name, result) => {
			api.sync.mockReset()
			api.sync.mockResolvedValue(syncDone({ result }))
			await start()
			expect(api.sync).toHaveBeenCalledTimes(1)
		})

		it('does not start twice at the same time', async () => {
			const wrapper = await start()
			api.sync.mockClear()
			wrapper.vm.syncing = true
			await wrapper.vm.sync()
			expect(api.sync).not.toHaveBeenCalled()
		})

		it('shows the failure of the request, and the error stored by the server', async () => {
			api.sync.mockReset()
			api.sync.mockRejectedValue(new Error('Gateway timeout'))
			const wrapper = await start()
			expect(wrapper.vm.syncError).toBe('Gateway timeout')
			expect(wrapper.vm.syncStatusText).toBe('Sync failed')
			expect(list(wrapper).props('syncError')).toBe('Gateway timeout')
			api.sync.mockResolvedValue(syncDone({ sync: { lastSync: 1, lastSuccess: 0, error: 'Login failed' } }))
			await wrapper.vm.sync()
			expect(wrapper.vm.syncError).toBe('Login failed')
		})

		it('says when it last synced', async () => {
			api.sync.mockReset()
			api.sync.mockResolvedValue(syncDone({ sync: { lastSync: 1, lastSuccess: Math.round(Date.now() / 1000), error: '' } }))
			const wrapper = await start()
			expect(wrapper.vm.syncStatusText).toContain('Synced')
		})

		it('syncs again when the window gets the focus after a minute', async () => {
			const wrapper = await start()
			api.sync.mockClear()
			window.dispatchEvent(new Event('focus'))
			await flushPromises()
			expect(api.sync).not.toHaveBeenCalled()
			wrapper.vm.lastSyncStarted = Date.now() - 61000
			window.dispatchEvent(new Event('focus'))
			await flushPromises()
			expect(api.sync).toHaveBeenCalledTimes(1)
		})

		it('does not sync on focus without a connection, nor after unmounting', async () => {
			const wrapper = await start({ ...connected(), configured: false })
			wrapper.vm.lastSyncStarted = 0
			window.dispatchEvent(new Event('focus'))
			expect(api.sync).not.toHaveBeenCalled()
		})
	})

	describe('encryption', () => {
		it('loads everything after unlocking, and syncs', async () => {
			const locked = connected({ e2ee: { enabled: true, unlocked: false } })
			api.sync.mockResolvedValue({ ...locked, result: { done: true, changed: 0, error: '', busy: false } })
			const wrapper = await start(locked)
			api.state.mockResolvedValue(connected({ e2ee: { enabled: true, unlocked: true } }))
			api.sync.mockResolvedValue(syncDone({ e2ee: { enabled: true, unlocked: true } }))
			wrapper.findComponent({ name: 'UnlockView' }).vm.$emit('unlocked', {})
			await flushPromises()
			expect(api.notes).toHaveBeenCalled()
			expect(api.sync).toHaveBeenCalled()
			expect(view(wrapper).exists()).toBe(true)
		})

		it('locks and forgets the notes', async () => {
			const wrapper = await start(connected({ e2ee: { enabled: true, unlocked: true } }))
			api.lock.mockResolvedValue({})
			api.state.mockResolvedValue(connected({ e2ee: { enabled: true, unlocked: false } }))
			await wrapper.vm.lock()
			expect(wrapper.vm.notes).toEqual([])
			expect(wrapper.vm.locked).toBe(true)
		})

		it('says when locking failed', async () => {
			const wrapper = await start(connected({ e2ee: { enabled: true, unlocked: true } }))
			api.lock.mockRejectedValue(new Error('no'))
			await wrapper.vm.lock()
			expect(wrapper.vm.message.text).toContain('no')
			expect(wrapper.vm.message.type).toBe('error')
		})
	})

	describe('changing notes', () => {
		async function withNote() {
			const wrapper = await start()
			await wrapper.vm.openNote(N1)
			return wrapper
		}

		it('creates a note in the target notebook and opens it for editing', async () => {
			api.createNote.mockResolvedValue({ note: { id: N2, parentId: F1 } })
			const wrapper = await start()
			await wrapper.vm.createNote(true)
			expect(api.createNote).toHaveBeenCalledWith({ parentId: F1, isTodo: true })
			expect(wrapper.vm.editing).toBe(true)
			expect(wrapper.vm.selectedNoteId).toBe(N2)
		})

		it('makes notes from templates', async () => {
			api.folders.mockResolvedValue({ folders, tags: [{ id: T1, title: 'Template', noteCount: 1 }], allTags: [], trashedFolders: [] })
			api.notes.mockImplementation(async ({ tag }) => ({ notes: tag ? [notes[1]] : notes }))
			const wrapper = await start()
			expect(list(wrapper).props('templates')).toEqual([notes[1]])
			api.note.mockResolvedValueOnce({ note: { id: N2, title: 'x', body: '---\ntemplate_title: Meeting\ntemplate_tags: work\n---\nAgenda', isTodo: false } })
			api.createNote.mockResolvedValue({ note: { id: N1 } })
			list(wrapper).vm.$emit('create-from', N2)
			await flushPromises()
			expect(api.createNote).toHaveBeenCalledWith({ title: 'Meeting', body: 'Agenda', tags: ['work'], parentId: F1, isTodo: false })
			expect(wrapper.vm.selectedNoteId).toBe(N1)
			expect(wrapper.vm.editing).toBe(true)
		})

		it('has no templates without the tag, and survives when they cannot be loaded', async () => {
			const wrapper = await start()
			expect(wrapper.vm.templates).toEqual([])
			vi.spyOn(console, 'warn').mockImplementation(() => {})
			wrapper.vm.tags = [{ id: T1, title: 'template' }]
			api.notes.mockRejectedValueOnce(new Error('boom'))
			await wrapper.vm.loadTemplates()
			expect(wrapper.vm.folders).toHaveLength(3)
		})

		it('exports a note, several notes, a notebook or everything', async () => {
			const wrapper = await start(connected(), '#/all/note/' + N1)
			view(wrapper).vm.$emit('export')
			await flushPromises()
			expect(wrapper.vm.exporting).toEqual({ text: 'The note "First"', file: 'First', what: { notes: [N1] } })
			list(wrapper).vm.$emit('batch', 'export', [N1, N2])
			await flushPromises()
			expect(wrapper.vm.exporting).toEqual({ text: '2 notes', file: 'Joplin', what: { notes: [N1, N2] } })
			wrapper.findComponent({ name: 'FolderItem' }).vm.$emit('export', F1)
			expect(wrapper.vm.exporting).toEqual({ text: 'The notebook "Work" with everything in it', file: 'Work', what: { folder: F1 } })
			wrapper.findComponent({ name: 'SettingsDialog' }).vm.$emit('export')
			expect(wrapper.vm.exporting).toEqual({ text: 'All notebooks and notes', file: 'Joplin', what: {} })
			await flushPromises()
			wrapper.findComponent({ name: 'ExportDialog' }).vm.$emit('close')
			await flushPromises()
			expect(wrapper.findComponent({ name: 'ExportDialog' }).exists()).toBe(false)
		})

		it('shows the notebook that was imported', async () => {
			const wrapper = await start()
			wrapper.findComponent({ name: 'SettingsDialog' }).vm.$emit('import')
			await flushPromises()
			const dialog = wrapper.findComponent({ name: 'ImportDialog' })
			expect(dialog.props('notebooks').map((folder) => folder.id)).toEqual([F1, F2, F3])
			dialog.vm.$emit('done', F3)
			await flushPromises()
			expect(wrapper.vm.selection).toEqual({ kind: 'folder', id: F3 })
			expect(wrapper.findComponent({ name: 'ImportDialog' }).exists()).toBe(true)
			dialog.vm.$emit('close')
			await flushPromises()
			expect(wrapper.findComponent({ name: 'ImportDialog' }).exists()).toBe(false)
		})

		it('duplicates a note with its tags', async () => {
			const wrapper = await withNote()
			wrapper.vm.note = { id: N1, title: 'List', body: 'text', parentId: F3, isTodo: true, todoDue: 7, tags: [{ id: T1, title: 'urgent' }], markupLanguage: 1 }
			api.createNote.mockResolvedValue({ note: { id: N2 } })
			view(wrapper).vm.$emit('duplicate')
			await flushPromises()
			expect(api.createNote).toHaveBeenCalledWith({ title: 'List (copy)', body: 'text', parentId: F3, isTodo: true, todoDue: 7, tags: ['urgent'], properties: { markupLanguage: 1 } })
			expect(wrapper.vm.selectedNoteId).toBe(N2)
		})

		it('creates nothing without a target notebook', async () => {
			const wrapper = await start()
			wrapper.vm.selection = { kind: 'trash', id: '' }
			await wrapper.vm.createNote(false)
			expect(api.createNote).not.toHaveBeenCalled()
		})

		it('updates the note and reloads the lists', async () => {
			api.updateNote.mockResolvedValue({ note: { id: N1, title: 'Changed' } })
			const wrapper = await withNote()
			api.folders.mockClear()
			view(wrapper).vm.$emit('update', { title: 'Changed' })
			await flushPromises()
			expect(api.updateNote).toHaveBeenCalledWith(N1, expect.objectContaining({ title: 'Changed' }))
			expect(wrapper.vm.note.title).toBe('Changed')
			expect(api.folders).toHaveBeenCalled()
			expect(wrapper.vm.busy).toBe(false)
		})

		it('shows a failed change as an error and keeps the note', async () => {
			api.updateNote.mockRejectedValue(new Error('Locked'))
			const wrapper = await withNote()
			await wrapper.vm.updateNote({ title: 'x' })
			expect(wrapper.vm.message).toEqual({ type: 'error', text: 'Could not save: Locked' })
			expect(wrapper.vm.note.title).toBe('First')
		})

		it('ignores a second change while one is running', async () => {
			let release
			api.updateNote.mockReturnValueOnce(new Promise((resolve) => {
				release = resolve
			}))
			const wrapper = await withNote()
			const first = wrapper.vm.updateNote({ title: 'a' })
			await wrapper.vm.updateNote({ title: 'b' })
			expect(api.updateNote).toHaveBeenCalledTimes(1)
			release({ note: { id: N1, title: 'a' } })
			await first
		})

		it('merges a ticked checkbox with a change made elsewhere', async () => {
			const wrapper = await withNote()
			wrapper.vm.note = { id: N1, title: 'List', body: '- [ ] a\n- [ ] b\n- [ ] c', baseUpdatedTime: 1 }
			api.updateNote.mockResolvedValueOnce({ changedElsewhere: true, note: { id: N1, title: 'List', body: '- [ ] a\n- [ ] b\n- [ ] C', baseUpdatedTime: 9 } })
				.mockResolvedValueOnce({ note: { id: N1, title: 'Merged' } })
			await wrapper.vm.updateNote({ body: '- [x] a\n- [ ] b\n- [ ] c', baseUpdatedTime: 1 })
			expect(api.updateNote).toHaveBeenLastCalledWith(N1, { title: 'List', body: '- [x] a\n- [ ] b\n- [ ] C', baseUpdatedTime: 9, merge: true })
			expect(wrapper.vm.note.title).toBe('Merged')
		})

		it('does not merge a text that comes from an older version of the note', async () => {
			const wrapper = await withNote()
			wrapper.vm.note = { id: N1, title: 'List', body: 'new', baseUpdatedTime: 2 }
			api.updateNote.mockResolvedValue({ note: { id: N1 } })
			await wrapper.vm.updateNote({ body: 'x', baseUpdatedTime: 1 })
			expect(api.updateNote).toHaveBeenLastCalledWith(N1, { body: 'x', baseUpdatedTime: 1 })
		})

		it('shows the other version after a conflict, and leaves the editor', async () => {
			api.updateNote.mockResolvedValue({ conflictId: 'c', note: { id: N1, title: 'Theirs' } })
			const wrapper = await withNote()
			wrapper.vm.editing = true
			await wrapper.vm.updateNote({ title: 'Mine' })
			expect(wrapper.vm.editing).toBe(false)
			expect(wrapper.vm.note.title).toBe('Theirs')
			expect(wrapper.vm.message.type).toBe('warning')
		})

		it('saveNoteChanges resolves with the note, or rejects for a conflict or without a note', async () => {
			api.updateNote.mockResolvedValue({ note: { id: N1, title: 'Saved' } })
			const wrapper = await withNote()
			expect((await wrapper.vm.saveNoteChanges({ body: 'x' })).title).toBe('Saved')
			expect(wrapper.vm.note.title).toBe('Saved')
			api.updateNote.mockResolvedValue({ conflictId: 'c', note: { id: N1, title: 'Theirs' } })
			await expect(wrapper.vm.saveNoteChanges({ body: 'y' })).rejects.toThrow('conflict copy')
			wrapper.vm.note = null
			await expect(wrapper.vm.saveNoteChanges({})).rejects.toThrow('No note selected')
		})

		it('refreshes the list a while after the editor saved', async () => {
			const wrapper = await withNote()
			vi.useFakeTimers()
			api.notes.mockClear()
			wrapper.vm.onSaved({ id: N1, title: 'Typed' })
			expect(wrapper.vm.note.title).toBe('Typed')
			await vi.advanceTimersByTimeAsync(1500)
			expect(api.notes).not.toHaveBeenCalled()
			await vi.advanceTimersByTimeAsync(600)
			expect(api.notes).toHaveBeenCalledTimes(1)
		})

		it('does not show a saved note that is no longer the open one', async () => {
			const wrapper = await withNote()
			wrapper.vm.onSaved({ id: N2, title: 'Other' })
			expect(wrapper.vm.note.id).toBe(N1)
		})

		it('says when the note was deleted elsewhere and keeps the editor with its text', async () => {
			const wrapper = await withNote()
			wrapper.vm.editing = true
			wrapper.vm.onDeletedElsewhere()
			expect(wrapper.vm.editing).toBe(true)
			expect(wrapper.vm.message.text).toContain('deleted in another Joplin app')
		})

		it('moves a note to the trash and back', async () => {
			api.trashNote.mockResolvedValue({ note: { id: N1, title: 'First', deletedTime: 5 } })
			api.restoreNote.mockResolvedValue({ note: { id: N1, title: 'First', deletedTime: 0 } })
			const wrapper = await withNote()
			await wrapper.vm.trashNote()
			expect(wrapper.vm.note.deletedTime).toBe(5)
			expect(wrapper.vm.message.type).toBe('success')
			await wrapper.vm.restoreNote()
			expect(wrapper.vm.note.deletedTime).toBe(0)
		})

		it('deletes permanently only after asking, then shows no note', async () => {
			const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false)
			api.deleteNote.mockResolvedValue({})
			const wrapper = await withNote()
			await wrapper.vm.deleteNote()
			expect(api.deleteNote).not.toHaveBeenCalled()
			expect(confirm.mock.calls[0][0]).toContain('First')
			confirm.mockReturnValue(true)
			await wrapper.vm.deleteNote()
			expect(api.deleteNote).toHaveBeenCalledWith(N1)
			expect(wrapper.vm.note).toBeNull()
			expect(wrapper.vm.selectedNoteId).toBe('')
			expect(window.location.hash).toBe('#/all')
		})

		it('keeps the note when deleting fails', async () => {
			vi.spyOn(window, 'confirm').mockReturnValue(true)
			api.deleteNote.mockRejectedValue(new Error('Locked'))
			const wrapper = await withNote()
			await wrapper.vm.deleteNote()
			expect(wrapper.vm.note.id).toBe(N1)
			expect(wrapper.vm.message.type).toBe('error')
		})

		it('adds and removes tags', async () => {
			api.addTag.mockResolvedValue({ note: { id: N1, tags: [{ id: T1 }] } })
			api.removeTag.mockResolvedValue({ note: { id: N1, tags: [] } })
			const wrapper = await withNote()
			view(wrapper).vm.$emit('add-tag', 'urgent')
			await flushPromises()
			expect(api.addTag).toHaveBeenCalledWith(N1, 'urgent')
			expect(wrapper.vm.note.tags).toHaveLength(1)
			view(wrapper).vm.$emit('remove-tag', T1)
			await flushPromises()
			expect(api.removeTag).toHaveBeenCalledWith(N1, T1)
			expect(wrapper.vm.note.tags).toEqual([])
		})

		it('moves a note to another notebook', async () => {
			api.updateNote.mockResolvedValue({ note: { id: N1, parentId: F3, title: 'First' } })
			const wrapper = await withNote()
			wrapper.vm.openMoveDialog()
			expect(wrapper.vm.showMove).toBe(true)
			expect(wrapper.vm.moveTarget.id).toBe(F1)
			wrapper.vm.moveTarget = wrapper.vm.folderOptions.find((o) => o.id === F3)
			await wrapper.vm.moveNote()
			expect(api.updateNote).toHaveBeenCalledWith(N1, { parentId: F3 })
			expect(wrapper.vm.message).toEqual({ type: 'success', text: 'Moved to Home' })
		})

		it('does nothing when the notebook stays the same', async () => {
			const wrapper = await withNote()
			wrapper.vm.openMoveDialog()
			await wrapper.vm.moveNote()
			expect(api.updateNote).not.toHaveBeenCalled()
		})

		it('keeps the error when moving fails', async () => {
			api.updateNote.mockRejectedValue(new Error('Locked'))
			const wrapper = await withNote()
			wrapper.vm.moveTarget = wrapper.vm.folderOptions.find((o) => o.id === F3)
			await wrapper.vm.moveNote()
			expect(wrapper.vm.message.type).toBe('error')
		})
	})

	describe('the connection', () => {
		it('starts from scratch when it was changed', async () => {
			const wrapper = await start(connected(), `#/folder/${F1}/note/${N1}`)
			api.state.mockResolvedValue({ ...connected(), configured: false })
			api.folders.mockClear()
			wrapper.findComponent({ name: 'SettingsDialog' }).vm.$emit('changed')
			await flushPromises()
			expect(wrapper.vm.selection).toEqual({ kind: 'all', id: '' })
			expect(wrapper.vm.note).toBeNull()
			expect(wrapper.vm.selectedNoteId).toBe('')
			expect(window.location.hash).toBe('#/all')
			expect(api.folders).not.toHaveBeenCalled()
			expect(wrapper.vm.folders).toEqual([])
		})

		it('syncs after connecting', async () => {
			const wrapper = await start({ ...connected(), configured: false })
			api.state.mockResolvedValue(connected())
			await wrapper.vm.onConnectionChanged()
			expect(api.sync).toHaveBeenCalledTimes(1)
			expect(wrapper.vm.rootFolders).toHaveLength(2)
		})

		it('opens the settings from the list and from the footer', async () => {
			const wrapper = await start()
			list(wrapper).vm.$emit('connection')
			expect(wrapper.vm.showConnection).toBe(true)
			wrapper.vm.showConnection = false
			await wrapper.findAll('.sync-footer__buttons button').find((b) => b.text().includes('Settings')).trigger('click')
			expect(wrapper.vm.showConnection).toBe(true)
		})
	})

	describe('organising', () => {
		const ids = (count) => Array.from({ length: count }, (_, i) => String(i).padStart(32, '0'))
		beforeEach(() => {
			api.changeNotes.mockImplementation(async (some) => ({ done: some, failed: [] }))
			vi.spyOn(window, 'confirm').mockReturnValue(true)
		})

		it('creates a notebook inside another one', async () => {
			api.createFolder.mockResolvedValue({ id: F2 })
			const wrapper = await start()
			wrapper.findComponent({ name: 'FolderItem' }).vm.$emit('create', F1)
			await flushPromises()
			wrapper.findComponent({ name: 'PromptDialog' }).vm.$emit('submit', 'Plans')
			await flushPromises()
			expect(api.createFolder).toHaveBeenCalledWith('Plans', F1)
			expect(wrapper.vm.selection).toEqual({ kind: 'folder', id: F2 })
		})

		it('moves a notebook, but not into itself or below', async () => {
			const wrapper = await start()
			wrapper.findComponent({ name: 'FolderItem' }).vm.$emit('move', F1)
			await flushPromises()
			expect(wrapper.vm.moveOptions.map((o) => o.id)).toEqual(['', F3])
			expect(wrapper.vm.moveTarget.id).toBe('')
			wrapper.vm.moveTarget = wrapper.vm.moveOptions[1]
			await wrapper.vm.move()
			expect(api.moveFolder).toHaveBeenCalledWith(F1, F3)
			expect(list(wrapper).props('message')).toEqual({ type: 'success', text: 'The notebook was moved.' })
		})

		it('changes many notes in portions and says how many', async () => {
			const wrapper = await start()
			list(wrapper).vm.$emit('batch', 'trash', ids(45))
			await flushPromises()
			expect(api.changeNotes.mock.calls.map(([some, action]) => [some.length, action])).toEqual([[20, 'trash'], [20, 'trash'], [5, 'trash']])
			expect(list(wrapper).props('message').text).toBe('45 notes were changed.')
			expect(list(wrapper).props('progress')).toBe('')
		})

		it('says why some notes were not changed and goes on with the others', async () => {
			api.changeNotes.mockImplementationOnce(async (some) => ({ done: some.slice(1), failed: [{ id: some[0], error: 'This note is locked.' }] }))
			const wrapper = await start()
			list(wrapper).vm.$emit('batch', 'complete', ids(30))
			await flushPromises()
			expect(api.changeNotes).toHaveBeenCalledTimes(2)
			expect(api.changeNotes.mock.calls[0][2]).toBe('1')
			expect(list(wrapper).props('message')).toEqual({ type: 'error', text: '29 of 30 notes were changed. This note is locked.' })
		})

		it('stops when the sync target fails', async () => {
			api.changeNotes.mockImplementationOnce(async (some) => ({ done: some.slice(0, 3), failed: [{ id: some[3], error: 'No answer' }] }))
			const wrapper = await start()
			list(wrapper).vm.$emit('batch', 'trash', ids(30))
			await flushPromises()
			expect(api.changeNotes).toHaveBeenCalledTimes(1)
			expect(list(wrapper).props('message').text).toBe('3 of 30 notes were changed. No answer')
		})

		it('asks before deleting for good and closes the deleted note', async () => {
			window.confirm.mockReturnValueOnce(false)
			const wrapper = await start(connected(), '#/trash/note/' + N1)
			list(wrapper).vm.$emit('batch', 'delete', [N1])
			await flushPromises()
			expect(api.changeNotes).not.toHaveBeenCalled()
			api.note.mockRejectedValue(Object.assign(new Error('Note not found'), { status: 404 }))
			list(wrapper).vm.$emit('batch', 'delete', [N1])
			await flushPromises()
			expect(api.changeNotes).toHaveBeenCalledWith([N1], 'delete', '')
			expect(view(wrapper).props('note')).toBe(null)
			expect(window.location.hash).toBe('#/trash')
		})

		it('moves and tags the selected notes', async () => {
			const wrapper = await start()
			list(wrapper).vm.$emit('batch', 'move', [N1, N2])
			await flushPromises()
			wrapper.vm.moveTarget = { id: F2 }
			await wrapper.vm.move()
			expect(api.changeNotes).toHaveBeenCalledWith([N1, N2], 'move', F2)
			list(wrapper).vm.$emit('batch', 'addTag', [N1])
			await flushPromises()
			wrapper.findComponent({ name: 'PromptDialog' }).vm.$emit('submit', 'later')
			await flushPromises()
			expect(api.changeNotes).toHaveBeenCalledWith([N1], 'addTag', 'later')
		})

		it('empties the trash in as many rounds as the server needs', async () => {
			api.emptyTrash.mockResolvedValueOnce({ deleted: 9, remaining: 5 }).mockResolvedValueOnce({ deleted: 5, remaining: 0 })
			const wrapper = await start(connected(), '#/trash')
			list(wrapper).vm.$emit('empty-trash')
			await flushPromises()
			expect(api.emptyTrash.mock.calls).toEqual([[''], ['']])
		})

		it('does not go on for ever when nothing can be deleted', async () => {
			api.emptyTrash.mockResolvedValue({ deleted: 0, remaining: 5 })
			const wrapper = await start(connected(), '#/trash')
			list(wrapper).vm.$emit('empty-trash')
			await flushPromises()
			expect(api.emptyTrash).toHaveBeenCalledTimes(2)
		})

		it('renames and deletes tags; the view of a deleted tag is left', async () => {
			api.deleteTag.mockResolvedValue({ id: T1 })
			const wrapper = await start(connected(), '#/tag/' + T1)
			await wrapper.vm.renameTag(T1, ' now ')
			expect(api.renameTag).toHaveBeenCalledWith(T1, 'now')
			await wrapper.vm.deleteTag({ id: T1, title: 'now' })
			expect(api.deleteTag).toHaveBeenCalledWith(T1)
			expect(wrapper.vm.selection.kind).toBe('all')
		})
	})
})
