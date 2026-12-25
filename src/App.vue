<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<template>
	<NcContent app-name="joplinnc">
		<NcAppNavigation :aria-label="t('Notebooks')">
			<template #list>
				<NcAppNavigationItem :name="t('All notes')"
					:active="selection.kind === 'all'"
					@click.prevent="select({ kind: 'all', id: '' })">
					<template #icon>
						<NcIconSvgWrapper :path="mdiNoteMultipleOutline" />
					</template>
					<template #counter>
						<NcCounterBubble v-if="state.counts.notes" :count="state.counts.notes" />
					</template>
				</NcAppNavigationItem>
				<NcAppNavigationCaption :name="t('Notebooks')" />
				<FolderItem v-for="folder in rootFolders"
					:key="folder.id"
					:folder="folder"
					:all="folders"
					:selected="selection.kind === 'folder' ? selection.id : ''"
					:expand="expandedFolders"
					@select="select({ kind: 'folder', id: $event })"
					@rename="renameFolder"
					@trash="trashFolder" />
				<NcAppNavigationNewItem v-if="state.configured"
					:name="t('New notebook')"
					:edit-placeholder="t('Notebook name')"
					:loading="creatingFolder"
					@new-item="createFolder">
					<template #icon>
						<NcIconSvgWrapper :path="mdiFolderPlusOutline" />
					</template>
				</NcAppNavigationNewItem>
				<template v-if="tags.length">
					<NcAppNavigationCaption :name="t('Tags')" />
					<NcAppNavigationItem v-for="tag in tags"
						:key="tag.id"
						:name="tag.title"
						:active="selection.kind === 'tag' && selection.id === tag.id"
						@click.prevent="select({ kind: 'tag', id: tag.id })">
						<template #icon>
							<NcIconSvgWrapper :path="mdiTagOutline" />
						</template>
						<template #counter>
							<NcCounterBubble :count="tag.noteCount" />
						</template>
					</NcAppNavigationItem>
				</template>
				<template v-if="state.counts.conflicts || state.counts.trash || trashedFolders.length">
					<NcAppNavigationSpacer />
					<NcAppNavigationItem v-if="state.counts.conflicts"
						:name="t('Conflicts')"
						:active="selection.kind === 'conflicts'"
						@click.prevent="select({ kind: 'conflicts', id: '' })">
						<template #icon>
							<NcIconSvgWrapper :path="mdiAlertOutline" />
						</template>
						<template #counter>
							<NcCounterBubble :count="state.counts.conflicts" />
						</template>
					</NcAppNavigationItem>
					<NcAppNavigationItem v-if="state.counts.trash || trashedFolders.length"
						:name="t('Trash')"
						:active="selection.kind === 'trash'"
						@click.prevent="select({ kind: 'trash', id: '' })">
						<template #icon>
							<NcIconSvgWrapper :path="mdiDeleteOutline" />
						</template>
						<template #counter>
							<NcCounterBubble v-if="state.counts.trash" :count="state.counts.trash" />
						</template>
					</NcAppNavigationItem>
				</template>
			</template>
			<template #footer>
				<div class="sync-footer">
					<div class="sync-footer__status" :class="{ 'sync-footer__status--error': syncError }">
						<NcLoadingIcon v-if="syncing" :size="16" />
						<NcIconSvgWrapper v-else-if="syncError" :path="mdiAlertCircleOutline" :size="16" />
						<NcIconSvgWrapper v-else :path="mdiCloudCheckOutline" :size="16" />
						<span :title="syncError">{{ syncStatusText }}</span>
					</div>
					<div class="sync-footer__buttons">
						<NcButton variant="tertiary" :disabled="syncing || !state.configured" @click="sync">
							<template #icon>
								<NcIconSvgWrapper :path="mdiSync" />
							</template>
							{{ t('Sync') }}
						</NcButton>
						<NcButton v-if="state.e2ee && state.e2ee.enabled && state.e2ee.unlocked" variant="tertiary" @click="lock">
							<template #icon>
								<NcIconSvgWrapper :path="mdiLockOutline" />
							</template>
							{{ t('Lock') }}
						</NcButton>
						<NcButton variant="tertiary" @click="showConnection = true">
							<template #icon>
								<NcIconSvgWrapper :path="mdiCogOutline" />
							</template>
							{{ t('Settings') }}
						</NcButton>
					</div>
				</div>
			</template>
		</NcAppNavigation>

		<NcAppContent v-model:show-details="showDetails"
			:list-size="30"
			:list-min-width="20"
			:page-heading="t('Joplin notes')">
			<template #list>
				<NoteList v-model:query="query"
					:notes="notes"
					:truncated="notesTruncated"
					:error="notesError"
					:selected="selectedNoteId"
					:loading="loadingNotes"
					:heading="listHeading"
					:settings="settings"
					:sync-error="syncError"
					:syncing="syncing"
					:folders="folders"
					:show-folder="!!query || selection.kind !== 'folder'"
					:href-for="noteHref"
					:can-create="!!createTarget"
					:trashed-folders="selection.kind === 'trash' ? trashedFolders : []"
					@create="createNote"
					@restore-folder="restoreFolder"
					@select="openNote"
					@update:settings="saveSettings"
					@retry="sync"
					@connection="showConnection = true" />
			</template>
			<NcEmptyContent v-if="!state.configured && loaded"
				:name="t('Connect to Joplin Server')"
				:description="t('Enter your Joplin Server address and login to see your notes here.')">
				<template #icon>
					<NcIconSvgWrapper :path="mdiNoteTextOutline" />
				</template>
				<template #action>
					<NcButton variant="primary" @click="showConnection = true">
						{{ t('Connect') }}
					</NcButton>
				</template>
			</NcEmptyContent>
			<UnlockView v-if="state.configured && locked" @unlocked="onUnlocked" />
			<!-- Locked while typing (session expired): the editor stays, hidden, until its text is saved. -->
			<NoteView v-if="(state.configured || !loaded) && (!locked || editing)"
				v-show="!locked"
				ref="noteView"
				:note="note"
				:save-changes="saveNoteChanges"
				:error="noteError"
				:folder-title="noteFolderTitle"
				:loading="loadingNote"
				:highlight="query"
				:editing="editing"
				:encrypted="!!state.e2ee?.enabled"
				:busy="busy"
				:message="message"
				:note-link="note ? absoluteNoteLink(note.id) : '#'"
				:all-tags="allTags"
				@edit="message = null; editing = true"
				@done-editing="editing = false"
				@saved="onSaved"
				@conflict="onConflict"
				@deleted="onDeletedElsewhere"
				@update="updateNote"
				@move="openMoveDialog"
				@trash="trashNote"
				@restore="restoreNote"
				@delete="deleteNote"
				@add-tag="addTag"
				@remove-tag="removeTag"
				@open-note="openNote"
				@select-tag="select({ kind: 'tag', id: $event })"
				@select-folder="select({ kind: 'folder', id: $event })" />
		</NcAppContent>

		<SettingsDialog v-model:open="showConnection" :save-open-note="saveEditor" @changed="onConnectionChanged" />

		<NcDialog v-if="showMove"
			:name="t('Move to notebook')"
			:open="showMove"
			:buttons="moveButtons"
			@update:open="showMove = $event">
			<NcSelect v-model="moveTarget"
				:options="folderOptions"
				:input-label="t('Notebook')"
				:clearable="false"
				label="label" />
		</NcDialog>
	</NcContent>
</template>

<script>
import {
	mdiAlertCircleOutline, mdiAlertOutline, mdiCloudCheckOutline, mdiCogOutline, mdiDeleteOutline,
	mdiFolderPlusOutline, mdiLockOutline, mdiNoteMultipleOutline, mdiNoteTextOutline, mdiSync, mdiTagOutline,
} from '@mdi/js'
import NcAppContent from '@nextcloud/vue/components/NcAppContent'
import NcAppNavigation from '@nextcloud/vue/components/NcAppNavigation'
import NcAppNavigationCaption from '@nextcloud/vue/components/NcAppNavigationCaption'
import NcAppNavigationItem from '@nextcloud/vue/components/NcAppNavigationItem'
import NcAppNavigationNewItem from '@nextcloud/vue/components/NcAppNavigationNewItem'
import NcAppNavigationSpacer from '@nextcloud/vue/components/NcAppNavigationSpacer'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcContent from '@nextcloud/vue/components/NcContent'
import NcCounterBubble from '@nextcloud/vue/components/NcCounterBubble'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import FolderItem from './components/FolderItem.vue'
import NoteList from './components/NoteList.vue'
import NoteView from './components/NoteView.vue'
import SettingsDialog from './components/SettingsDialog.vue'
import UnlockView from './components/UnlockView.vue'
import { api } from './api.js'
import { formatRelative, t } from './util.js'

/** Sync again when the tab regains focus and the last sync is older than this. */
const FOCUS_SYNC_AFTER_MS = 60 * 1000
const KINDS = ['all', 'folder', 'tag', 'trash', 'conflicts']
const ID_RE = /^[a-f0-9]{32}$/

/**
 * The location hash holds what is shown, so reload, bookmarks and the back
 * button work: #/<kind>[/<id>][/note/<noteId>]
 */
function parseHash(hash) {
	const parts = hash.replace(/^#\/?/, '').split('/').filter(Boolean)
	const out = { selection: { kind: 'all', id: '' }, noteId: '' }
	if (KINDS.includes(parts[0])) {
		const needsId = parts[0] === 'folder' || parts[0] === 'tag'
		if (!needsId || ID_RE.test(parts[1] || '')) {
			out.selection = { kind: parts[0], id: needsId ? parts[1] : '' }
		}
		parts.splice(0, needsId ? 2 : 1)
	}
	if (parts[0] === 'note' && ID_RE.test(parts[1] || '')) out.noteId = parts[1]
	return out
}

function buildHash(selection, noteId) {
	let hash = '#/' + selection.kind + (selection.id ? '/' + selection.id : '')
	if (noteId) hash += '/note/' + noteId
	return hash
}

export default {
	name: 'App',
	components: {
		FolderItem, NcAppContent, NcAppNavigation, NcAppNavigationCaption, NcAppNavigationItem,
		NcAppNavigationNewItem, NcAppNavigationSpacer, NcButton, NcContent, NcCounterBubble, NcDialog, NcEmptyContent,
		NcIconSvgWrapper, NcLoadingIcon, NcSelect, NoteList, NoteView, SettingsDialog, UnlockView,
	},
	data() {
		return {
			loaded: false,
			state: {
				configured: false,
				sync: { lastSync: 0, lastSuccess: 0, error: '' },
				counts: { notes: 0, trash: 0, conflicts: 0 },
				settings: {},
			},
			settings: { sort: 'updated', order: '', showCompleted: true, todosOnTop: true },
			folders: [],
			tags: [],
			allTags: [],
			trashedFolders: [],
			selection: { kind: 'all', id: '' },
			query: '',
			notes: [],
			loadingNotes: false,
			notesRequest: 0,
			selectedNoteId: '',
			note: null,
			noteError: '',
			loadingNote: false,
			showDetails: false,
			syncing: false,
			clientSyncError: '',
			lastSyncStarted: 0,
			showConnection: false,
			queryTimer: null,
			editing: false,
			busy: false,
			message: null,
			/** The server returned only the first 1000 notes of the list. */
			notesTruncated: false,
			notesError: '',
			creatingFolder: false,
			showMove: false,
			moveTarget: null,
			listTimer: null,
			mdiFolderPlusOutline,
			mdiAlertCircleOutline, mdiAlertOutline, mdiCloudCheckOutline, mdiCogOutline, mdiDeleteOutline, mdiLockOutline,
			mdiNoteMultipleOutline, mdiNoteTextOutline, mdiSync, mdiTagOutline,
		}
	},
	computed: {
		/** End-to-end encrypted notes that are not unlocked in this session. */
		locked() {
			return !!(this.state.e2ee && this.state.e2ee.enabled && !this.state.e2ee.unlocked)
		},
		rootFolders() {
			const ids = new Set(this.folders.map((f) => f.id))
			return this.folders.filter((f) => !f.parentId || !ids.has(f.parentId))
		},
		/** Notebooks to expand so the selected one (or the open note's notebook) is visible. */
		expandedFolders() {
			const byId = new Map(this.folders.map((f) => [f.id, f]))
			const out = new Set()
			const start = this.selection.kind === 'folder' ? this.selection.id : this.note?.parentId
			let f = byId.get(byId.get(start)?.parentId)
			while (f && !out.has(f.id)) {
				out.add(f.id)
				f = byId.get(f.parentId)
			}
			return out
		},
		/** Notebook that gets new notes: the selected one, else the open note's one. */
		createTarget() {
			if (this.query || !this.state.configured) return ''
			if (this.selection.kind === 'folder') return this.selection.id
			if (this.selection.kind !== 'all') return ''
			return this.note?.parentId || this.rootFolders[0]?.id || ''
		},
		/** Notebooks as a flat, indented list for the move dialog. */
		folderOptions() {
			const out = []
			const walk = (parentId, depth, seen) => {
				for (const f of this.folders.filter((x) => x.parentId === parentId && !seen.has(x.id))) {
					seen.add(f.id)
					out.push({ id: f.id, label: '\u2003'.repeat(depth) + (f.icon ? f.icon + ' ' : '') + f.title })
					walk(f.id, depth + 1, seen)
				}
			}
			const seen = new Set()
			for (const root of this.rootFolders) {
				seen.add(root.id)
				out.push({ id: root.id, label: (root.icon ? root.icon + ' ' : '') + root.title })
				walk(root.id, 1, seen)
			}
			return out
		},
		moveButtons() {
			return [
				{ label: t('Cancel'), callback: () => {} },
				{ label: t('Move'), variant: 'primary', callback: () => this.moveNote() },
			]
		},
		noteFolderTitle() {
			return this.folders.find((f) => f.id === this.note?.parentId)?.title || ''
		},
		listHeading() {
			if (this.query) {
				return this.selection.kind === 'trash' ? t('Search results in trash') : t('Search results')
			}
			switch (this.selection.kind) {
				case 'folder': return this.folders.find((f) => f.id === this.selection.id)?.title || ''
				case 'tag': return this.tags.find((tag) => tag.id === this.selection.id)?.title || ''
				case 'trash': return t('Trash')
				case 'conflicts': return t('Conflicts')
				default: return t('All notes')
			}
		},
		syncError() {
			// Without a sync target there is nothing to report (e.g. a sync still running while disconnecting).
			if (!this.state.configured) return ''
			return this.clientSyncError || this.state.sync.error || ''
		},
		syncStatusText() {
			if (this.syncing) return t('Syncing…')
			if (!this.state.configured) return t('Not connected')
			if (this.syncError) return t('Sync failed')
			return t('Synced {time}', { time: formatRelative(this.state.sync.lastSuccess) })
		},
	},
	watch: {
		query() {
			clearTimeout(this.queryTimer)
			this.queryTimer = setTimeout(() => this.loadNotes(), 250)
		},
	},
	async mounted() {
		const route = parseHash(window.location.hash)
		this.selection = route.selection
		try {
			await this.loadAll()
		} catch (e) {
			// Shown in the note list instead of an empty "No notes".
			this.notesError = e.message || t('Nextcloud could not be reached.')
		}
		this.loaded = true
		// openNote sets the selected note only after an await: writing the hash before would drop the note from it.
		const opening = route.noteId ? this.openNote(route.noteId, { history: false }) : null
		if (this.state.configured) this.sync()
		await opening
		this.writeHash(true)
		window.addEventListener('focus', this.onFocus)
		// popstate also fires for a hash typed into the address bar; hashchange as well would run it twice.
		window.addEventListener('popstate', this.onPopState)
	},
	beforeUnmount() {
		window.removeEventListener('focus', this.onFocus)
		window.removeEventListener('popstate', this.onPopState)
		clearTimeout(this.queryTimer)
		clearTimeout(this.listTimer)
	},
	methods: {
		t,
		noteHref(id) {
			return buildHash(this.selection, id)
		},
		async loadAll() {
			this.applyState(await api.state())
			if (!this.state.configured || this.locked) {
				this.folders = []
				this.tags = []
				this.notes = []
				if (!this.editing) this.note = null
				return
			}
			await Promise.all([this.loadFolders(), this.loadNotes()])
		},
		applyState(state) {
			this.state = state
			// Once locked, a note stays in the page only while the editor has text that is not saved yet.
			if (this.locked && this.editing && !this.$refs.noteView?.$refs.editor?.hasUnsavedText()) this.editing = false
			if (state.settings) this.settings = { ...this.settings, ...state.settings }
		},
		async loadFolders() {
			const data = await api.folders()
			this.folders = data.folders
			this.tags = data.tags
			this.allTags = data.allTags || []
			this.trashedFolders = data.trashedFolders || []
		},
		async loadNotes() {
			const request = ++this.notesRequest
			this.loadingNotes = true
			try {
				const params = {
					q: this.query,
					sort: this.settings.sort,
					order: this.settings.order,
					completed: this.settings.showCompleted ? 1 : 0,
					todosOnTop: this.settings.todosOnTop ? 1 : 0,
				}
				const kind = this.selection.kind
				if (kind === 'trash' || kind === 'conflicts') {
					params.view = kind
				} else if (!this.query && kind === 'folder') {
					// A search covers all notebooks, like in the Joplin apps.
					params.folder = this.selection.id
					params.sub = 1
				} else if (!this.query && kind === 'tag') {
					params.tag = this.selection.id
				}
				const data = await api.notes(params)
				if (request === this.notesRequest) {
					this.notes = data.notes
					this.notesTruncated = !!data.truncated
					this.notesError = ''
				}
			} catch (e) {
				if (request === this.notesRequest) {
					this.notes = []
					this.notesTruncated = false
					this.notesError = e.message || t('Nextcloud could not be reached.')
				}
			} finally {
				if (request === this.notesRequest) this.loadingNotes = false
			}
		},
		select(selection) {
			this.selection = selection
			this.query = ''
			this.showDetails = false
			this.writeHash()
			this.loadNotes()
		},
		/** Saves the open editor before it closes; false (editor stays open, error shown) if that failed. */
		async closeEditor() {
			if (!this.editing) return true
			const saved = await this.saveEditor()
			if (saved) this.editing = false
			return saved
		},
		/** Saves what is typed so far; false if that failed. */
		async saveEditor() {
			return await (this.$refs.noteView?.$refs.editor?.flush() ?? true)
		},
		async openNote(id, { history = true } = {}) {
			if (id !== this.selectedNoteId) {
				// Waiting for the save also keeps the note list and the reopened note up to date.
				if (!(await this.closeEditor())) return
				this.message = null
			}
			this.selectedNoteId = id
			this.showDetails = true
			this.noteError = ''
			if (history) this.writeHash()
			this.loadingNote = true
			try {
				const note = (await api.note(id)).note
				if (this.selectedNoteId === id) this.note = note
			} catch (e) {
				// The same note again: without it the editor would close, and with it the text not saved yet.
				if (this.selectedNoteId === id && !this.editing) {
					this.note = null
					this.noteError = e.message
				}
			} finally {
				if (this.selectedNoteId === id) this.loadingNote = false
			}
		},
		writeHash(replace = false) {
			const hash = buildHash(this.selection, this.selectedNoteId)
			if (hash === window.location.hash) return
			if (replace) {
				window.history.replaceState(null, '', hash)
			} else {
				window.history.pushState(null, '', hash)
			}
		},
		async onPopState() {
			const route = parseHash(window.location.hash)
			if (route.noteId !== this.selectedNoteId && !(await this.closeEditor())) {
				// The editor stays open with the error: show its address again.
				this.writeHash()
				return
			}
			if (route.selection.kind !== this.selection.kind || route.selection.id !== this.selection.id) {
				this.selection = route.selection
				this.query = ''
				this.loadNotes()
			}
			if (route.noteId && route.noteId !== this.selectedNoteId) {
				this.openNote(route.noteId, { history: false })
			} else if (!route.noteId) {
				this.selectedNoteId = ''
				this.note = null
				this.showDetails = false
			}
		},
		async saveSettings(settings) {
			this.settings = { ...this.settings, ...settings }
			this.loadNotes()
			try {
				this.settings = (await api.saveSettings(this.settings)).settings
			} catch (e) {
				console.error('JoplinNC: saving settings failed', e)
			}
		},
		async sync() {
			if (this.syncing) return
			this.syncing = true
			this.clientSyncError = ''
			this.lastSyncStarted = Date.now()
			// Changes not shown yet: refreshed between rounds only when a round changed something.
			let changed = 0
			try {
				// The server syncs for at most ~20 s per request; continue until done.
				for (let i = 0; i < 30; i++) {
					const data = await api.sync()
					this.applyState(data)
					changed += data.result.changed
					if (data.result.done || data.result.error || data.result.busy) break
					if (data.result.changed) {
						await this.refresh()
						changed = 0
					}
				}
			} catch (e) {
				this.clientSyncError = e.message || t('Nextcloud could not be reached.')
			} finally {
				this.syncing = false
			}
			if (changed) await this.refresh()
		},
		async onUnlocked() {
			await this.loadAll()
			// Text typed before the notes were locked.
			await this.saveEditor()
			if (this.selectedNoteId) this.openNote(this.selectedNoteId, { history: false })
			this.sync()
		},
		async lock() {
			if (!(await this.closeEditor())) return
			try {
				await api.lock()
				await this.loadAll()
			} catch (e) {
				this.message = { type: 'error', text: t('Could not lock: {error}', { error: e.message }) }
			}
		},
		async refresh() {
			if (this.locked) return
			try {
				await Promise.all([this.loadFolders(), this.loadNotes()])
			} catch (e) {
				// loadNotes() shows its own errors; a failed folder reload waits for the next refresh.
				console.warn('JoplinNC: refresh failed', e)
			}
			const id = this.selectedNoteId
			if (id) {
				try {
					const note = (await api.note(id)).note
					// The user may have opened another note meanwhile.
					if (this.selectedNoteId === id) this.note = note
				} catch (e) {
					// Without the note the editor would close, and with it the text not saved yet.
					if (this.selectedNoteId === id && !this.editing) {
						this.note = null
						this.noteError = e.message
					}
				}
			}
		},
		absoluteNoteLink(id) {
			return window.location.href.split('#')[0] + buildHash(this.selection, id)
		},
		/** Runs a change against Joplin Server, shows errors, then reloads lists and counts. */
		async write(fn, success = '') {
			if (this.busy) return null
			this.busy = true
			this.message = null
			try {
				const result = await fn()
				if (success) this.message = { type: 'success', text: success }
				return result
			} catch (e) {
				this.message = { type: 'error', text: t('Could not save: {error}', { error: e.message }) }
				return null
			} finally {
				this.busy = false
				this.reloadAfterWrite()
			}
		},
		async reloadAfterWrite() {
			try {
				const [state] = await Promise.all([api.state(), this.loadFolders(), this.loadNotes()])
				this.applyState(state)
			} catch (e) {
				// The change itself was saved; the lists catch up with the next refresh.
				console.warn('JoplinNC: reloading after a change failed', e)
			}
		},
		async createNote(isTodo) {
			const parentId = this.createTarget
			if (!parentId || !(await this.closeEditor())) return
			const result = await this.write(() => api.createNote({ parentId, isTodo }))
			if (result?.note) {
				this.note = result.note
				await this.openNote(result.note.id)
				this.editing = true
			}
		},
		async updateNote(changes) {
			const id = this.note?.id
			if (!id) return
			const result = await this.write(() => api.updateNote(id, changes))
			if (!result) return
			if (result.conflictId) {
				this.onConflict({ conflictId: result.conflictId, note: result.note })
			} else if (this.selectedNoteId === id) {
				this.note = result.note
			}
		},
		/**
		 * Like updateNote(), for callers that must know the outcome (the draw.io dialog):
		 * resolves with the saved note, rejects with the error (also for a conflict).
		 */
		async saveNoteChanges(changes) {
			const id = this.note?.id
			if (!id) throw new Error(t('No note selected'))
			const result = await api.updateNote(id, changes)
			if (result.conflictId) {
				this.onConflict({ conflictId: result.conflictId, note: result.note })
				throw new Error(t('This note was changed in another Joplin app. Your version was saved as a conflict copy (see "Conflicts").'))
			}
			if (this.selectedNoteId === id) this.note = result.note
			this.reloadAfterWrite()
			return result.note
		},
		openMoveDialog() {
			this.moveTarget = this.folderOptions.find((o) => o.id === this.note?.parentId) || null
			this.showMove = true
		},
		async moveNote() {
			const target = this.moveTarget?.id
			if (target && target !== this.note?.parentId) {
				const title = this.folders.find((f) => f.id === target)?.title || ''
				await this.updateNote({ parentId: target })
				if (this.message?.type !== 'error') this.message = { type: 'success', text: t('Moved to {notebook}', { notebook: title }) }
			}
		},
		async trashNote() {
			const id = this.note?.id
			const result = await this.write(() => api.trashNote(id), t('The note was moved to the trash.'))
			if (result?.note && this.selectedNoteId === id) this.note = result.note
		},
		async restoreNote() {
			const id = this.note?.id
			const result = await this.write(() => api.restoreNote(id), t('The note was restored.'))
			if (result?.note && this.selectedNoteId === id) this.note = result.note
		},
		onSaved(note) {
			if (this.selectedNoteId === note.id) this.note = note
			// The list shows titles and excerpts; refresh it after typing pauses.
			clearTimeout(this.listTimer)
			this.listTimer = setTimeout(() => this.loadNotes(), 2000)
		},
		onConflict({ note }) {
			this.editing = false
			if (note) this.note = note
			this.message = {
				type: 'warning',
				text: t('This note was changed in another Joplin app while you were editing it. The other version is shown here; your version was saved as a conflict copy (see "Conflicts").'),
			}
			this.reloadAfterWrite()
		},
		/** The editor stays open: its text could not be saved and is nowhere else. */
		onDeletedElsewhere() {
			this.message = { type: 'error', text: t('This note was deleted in another Joplin app.') }
			this.reloadAfterWrite()
		},
		async deleteNote() {
			const note = this.note
			if (!note || !window.confirm(t('Delete "{title}" permanently? This cannot be undone.', { title: note.title || t('Untitled') }))) return
			const result = await this.write(() => api.deleteNote(note.id), t('The note was deleted permanently.'))
			if (result && this.selectedNoteId === note.id) {
				this.selectedNoteId = ''
				this.note = null
				this.writeHash(true)
			}
		},
		async addTag(title) {
			const id = this.note?.id
			const result = await this.write(() => api.addTag(id, title))
			if (result?.note && this.selectedNoteId === id) this.note = result.note
		},
		async removeTag(tagId) {
			const id = this.note?.id
			const result = await this.write(() => api.removeTag(id, tagId))
			if (result?.note && this.selectedNoteId === id) this.note = result.note
		},
		async trashFolder(id) {
			const folder = this.folders.find((f) => f.id === id)
			if (!folder || !window.confirm(t('Move the notebook "{title}" with all its notes to the trash?', { title: folder.title }))) return
			const result = await this.write(() => api.trashFolder(id), t('The notebook was moved to the trash.'))
			if (result && this.selection.kind === 'folder' && this.selection.id === id) this.select({ kind: 'trash', id: '' })
		},
		async restoreFolder(id) {
			await this.write(() => api.restoreFolder(id), t('The notebook was restored.'))
		},
		async createFolder(title) {
			this.creatingFolder = true
			try {
				const result = await this.write(() => api.createFolder(title.trim()))
				if (result?.id) {
					await this.loadFolders()
					this.select({ kind: 'folder', id: result.id })
				}
			} finally {
				this.creatingFolder = false
			}
		},
		async renameFolder(id, title) {
			if (!title.trim()) return
			await this.write(() => api.renameFolder(id, title.trim()))
		},
		onFocus() {
			if (this.state.configured && Date.now() - this.lastSyncStarted > FOCUS_SYNC_AFTER_MS) {
				this.sync()
			}
		},
		async onConnectionChanged() {
			this.clientSyncError = ''
			if (!(await this.closeEditor())) {
				this.applyState(await api.state())
				// Still connected (a new password): the editor stays open with its text.
				if (this.state.configured) return
			}
			this.selectedNoteId = ''
			this.editing = false
			this.note = null
			this.selection = { kind: 'all', id: '' }
			this.writeHash(true)
			await this.loadAll()
			if (this.state.configured) this.sync()
		},
	},
}
</script>

<style scoped>
.sync-footer { padding: 8px; border-top: 1px solid var(--color-border); }
.sync-footer__status { display: flex; align-items: center; gap: 6px; color: var(--color-text-maxcontrast); padding: 0 8px 4px; font-size: 13px; }
.sync-footer__status--error { color: var(--color-error-text, var(--color-error)); }
.sync-footer__buttons { display: flex; flex-wrap: wrap; }
</style>
