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
					@create="askName = { kind: 'folder', parentId: $event }"
					@move="openMoveDialog({ kind: 'folder', id: $event })"
					@export="exportFolder"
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
						:editable="true"
						:edit-label="t('Rename tag')"
						@update:name="renameTag(tag.id, $event)"
						@click.prevent="select({ kind: 'tag', id: tag.id })">
						<template #icon>
							<NcIconSvgWrapper :path="mdiTagOutline" />
						</template>
						<template #actions>
							<NcActionButton :close-after-click="true" @click="deleteTag(tag)">
								<template #icon>
									<NcIconSvgWrapper :path="mdiDeleteOutline" />
								</template>
								{{ t('Delete tag') }}
							</NcActionButton>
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
					:view="selection.kind"
					:tag="selection.kind === 'tag' ? tags.find((tag) => tag.id === selection.id)?.title : ''"
					:progress="progress"
					:message="listMessage || (note ? null : message)"
					:templates="templates"
					@create="createNote"
					@create-from="createFromTemplate"
					@restore-folder="restoreFolder"
					@delete-folder="emptyTrash"
					@empty-trash="emptyTrash('')"
					@batch="onBatch"
					@select="openNote"
					@update:settings="saveSettings"
					@more="loadMoreNotes"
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
				:highlight="searchWords"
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
				@duplicate="duplicateNote"
				@export="exportNotes([note.id])"
				@move="openMoveDialog({ kind: 'note' })"
				@trash="trashNote"
				@restore="restoreNote"
				@delete="deleteNote"
				@add-tag="addTag"
				@remove-tag="removeTag"
				@open-note="openNote"
				@select-tag="select({ kind: 'tag', id: $event })"
				@select-folder="select({ kind: 'folder', id: $event })" />
		</NcAppContent>

		<SettingsDialog v-model:open="showConnection"
			:save-open-note="saveEditor"
			:reminders="settings.reminders"
			@update:reminders="saveSettings({ reminders: $event })"
			@import="showConnection = false; importing = true"
			@export="showConnection = false; exportAll()"
			@changed="onConnectionChanged" />

		<NcDialog v-if="showMove"
			:name="moveSubject.kind === 'folder' ? t('Move notebook') : t('Move to notebook')"
			:open="showMove"
			:buttons="moveButtons"
			@update:open="showMove = $event">
			<NcSelect v-model="moveTarget"
				:options="moveOptions"
				:input-label="t('Notebook')"
				:clearable="false"
				label="label" />
		</NcDialog>

		<ExportDialog v-if="exporting" :subject="exporting" @close="exporting = null" />
		<ImportDialog v-if="importing"
			:notebooks="folderOptions"
			@done="onImported"
			@close="importing = false" />

		<PromptDialog v-if="askName?.kind === 'folder'"
			:name="t('New sub-notebook')"
			:label="t('Notebook name')"
			:action="t('Create')"
			@submit="createFolder($event, askName.parentId)"
			@close="askName = null" />
		<PromptDialog v-if="askName?.kind === 'tag'"
			:name="t('Add tag')"
			:label="t('Tag name')"
			:action="t('Add tag')"
			:suggestions="allTags.map((tag) => tag.title)"
			@submit="changeNotes('addTag', askName.ids, $event)"
			@close="askName = null" />
	</NcContent>
</template>

<script>
import {
	mdiAlertCircleOutline, mdiAlertOutline, mdiCloudCheckOutline, mdiCogOutline, mdiDeleteOutline,
	mdiFolderPlusOutline, mdiLockOutline, mdiNoteMultipleOutline, mdiNoteTextOutline, mdiSync, mdiTagOutline,
} from '@mdi/js'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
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
import ExportDialog from './components/ExportDialog.vue'
import FolderItem from './components/FolderItem.vue'
import ImportDialog from './components/ImportDialog.vue'
import NoteList from './components/NoteList.vue'
import NoteView from './components/NoteView.vue'
import PromptDialog from './components/PromptDialog.vue'
import SettingsDialog from './components/SettingsDialog.vue'
import UnlockView from './components/UnlockView.vue'
import { api } from './api.js'
import { saveMerging } from './merge.js'
import { forgetPrinted } from './print.js'
import { fromTemplate, TEMPLATE_TAG } from './templates.js'
import { formatRelative, n, t } from './util.js'

/** Sync again when the tab regains focus and the last sync is older than this. */
const FOCUS_SYNC_AFTER_MS = 60 * 1000

/** Notes listed at first, and how many more "Show more" adds. */
const NOTE_LIMIT = 1000

/** Notes changed with one request: small enough to show progress and to stay far below time limits. */
const BATCH_SIZE = 20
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
		ExportDialog, FolderItem, ImportDialog, NcActionButton, NcAppContent, NcAppNavigation, NcAppNavigationCaption, NcAppNavigationItem,
		NcAppNavigationNewItem, NcAppNavigationSpacer, NcButton, NcContent, NcCounterBubble, NcDialog, NcEmptyContent,
		NcIconSvgWrapper, NcLoadingIcon, NcSelect, NoteList, NoteView, PromptDialog, SettingsDialog, UnlockView,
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
			settings: { sort: 'updated', order: '', showCompleted: true, todosOnTop: true, reminders: false },
			folders: [],
			tags: [],
			allTags: [],
			trashedFolders: [],
			/** Notes with the tag "template". */
			templates: [],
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
			/** The server returned only the first noteLimit notes of the list. */
			notesTruncated: false,
			noteLimit: NOTE_LIMIT,
			/** Words of the search, without its filters, to mark in the open note. */
			searchWords: [],
			notesError: '',
			creatingFolder: false,
			showMove: false,
			moveTarget: null,
			/** What the move dialog moves: { kind: 'note' }, { kind: 'notes', ids } or { kind: 'folder', id }. */
			moveSubject: { kind: 'note' },
			/** Open name dialog: { kind: 'folder', parentId } or { kind: 'tag', ids }. */
			askName: null,
			/** What the export dialog is open for, see ExportDialog. */
			exporting: null,
			importing: false,
			/** Shown in the note list while several notes are changed. */
			progress: '',
			/** Result of a change of several notes, shown in the note list. */
			listMessage: null,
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
		/** Where the subject of the move dialog can go: a notebook not into itself, but to the top level. */
		moveOptions() {
			if (this.moveSubject.kind !== 'folder') return this.folderOptions
			const below = new Set([this.moveSubject.id])
			for (let size = 0; size !== below.size;) {
				size = below.size
				this.folders.forEach((f) => below.has(f.parentId) && below.add(f.id))
			}
			return [{ id: '', label: t('Top level') }, ...this.folderOptions.filter((o) => !below.has(o.id))]
		},
		moveButtons() {
			return [
				{ label: t('Cancel'), callback: () => {} },
				{ label: t('Move'), variant: 'primary', callback: () => this.move() },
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
			this.queryTimer = setTimeout(() => {
				this.noteLimit = NOTE_LIMIT
				this.loadNotes()
			}, 250)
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
				this.clearLists()
				if (!this.editing) this.note = null
				return
			}
			await Promise.all([this.loadFolders(), this.loadNotes()])
		},
		applyState(state) {
			this.state = state
			if (this.locked) this.clearLists()
			// Once locked, a note stays in the page only while the editor has text that is not saved yet.
			if (this.locked && this.editing && !this.$refs.noteView?.$refs.editor?.hasUnsavedText()) this.editing = false
			if (state.settings) this.settings = { ...this.settings, ...state.settings }
		},
		/** Nothing readable stays in the page when the notes are locked. */
		clearLists() {
			for (const list of ['folders', 'tags', 'allTags', 'templates', 'trashedFolders', 'notes']) this[list] = []
			forgetPrinted()
		},
		async loadFolders() {
			const data = await api.folders()
			this.folders = data.folders
			this.tags = data.tags
			this.allTags = data.allTags || []
			this.trashedFolders = data.trashedFolders || []
			await this.loadTemplates()
		},
		async loadTemplates() {
			const tag = this.tags.find((x) => x.title.toLowerCase() === TEMPLATE_TAG)
			try {
				this.templates = tag ? (await api.notes({ tag: tag.id, sort: 'title', limit: 50 })).notes : []
			} catch (e) {
				console.warn('JoplinNC: the templates could not be loaded', e)
			}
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
					limit: this.noteLimit,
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
					// Unchanged after a sync: assigning it would scroll the open note to the first match again.
					if (String(data.words || []) !== String(this.searchWords)) this.searchWords = data.words || []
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
		loadMoreNotes() {
			this.noteLimit += NOTE_LIMIT
			return this.loadNotes()
		},
		select(selection) {
			this.selection = selection
			this.noteLimit = NOTE_LIMIT
			this.query = ''
			this.listMessage = null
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
				this.noteLimit = NOTE_LIMIT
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
			if (!('reminders' in settings)) this.loadNotes() // the others change the list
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
		/** Creates a note with tags and opens it in the editor. */
		async createFilledNote(values) {
			if (!(await this.closeEditor())) return
			const result = await this.write(() => api.createNote(values))
			if (!result?.note) return
			await this.openNote(result.note.id)
			this.editing = true
		},
		async createFromTemplate(id) {
			const parentId = this.createTarget
			if (!parentId) return
			try {
				const { note } = await api.note(id)
				await this.createFilledNote({ ...fromTemplate(note), parentId, isTodo: note.isTodo })
			} catch (e) {
				this.message = { type: 'error', text: t('Could not load the note: {error}', { error: e.message }) }
			}
		},
		duplicateNote() {
			const { title, body, parentId, isTodo, todoDue, tags, markupLanguage } = this.note
			return this.createFilledNote({ title: t('{title} (copy)', { title }).trim(), body, parentId, isTodo, todoDue, tags: tags.map((tag) => tag.title), properties: { markupLanguage } })
		},
		async updateNote(changes) {
			const id = this.note?.id
			if (!id) return
			const result = await this.write(() => this.sendChanges(changes))
			if (!result) return
			if (result.conflictId) {
				this.onConflict({ conflictId: result.conflictId, note: result.note })
			} else if (this.selectedNoteId === id) {
				this.note = result.note
			}
		},
		/** Changes the open note; a new title or body is merged with changes made elsewhere meanwhile. */
		sendChanges(changes) {
			const base = this.note
			// Merging needs the version the new text comes from.
			if (changes.baseUpdatedTime !== base.baseUpdatedTime) return api.updateNote(base.id, changes)
			return saveMerging(base.id, base, () => changes, (merged) => {
				changes = { ...changes, ...merged }
			})
		},
		/**
		 * Like updateNote(), for callers that must know the outcome (the draw.io dialog):
		 * resolves with the saved note, rejects with the error (also for a conflict).
		 */
		async saveNoteChanges(changes) {
			const id = this.note?.id
			if (!id) throw new Error(t('No note selected'))
			const result = await this.sendChanges(changes)
			if (result.conflictId) {
				this.onConflict({ conflictId: result.conflictId, note: result.note })
				throw new Error(t('This note was changed in another Joplin app. Your version was saved as a conflict copy (see "Conflicts").'))
			}
			if (this.selectedNoteId === id) this.note = result.note
			this.reloadAfterWrite()
			return result.note
		},
		openMoveDialog(subject = { kind: 'note' }) {
			this.moveSubject = subject
			const parentId = subject.kind === 'note'
				? this.note?.parentId
				: this.folders.find((f) => f.id === subject.id)?.parentId
			this.moveTarget = this.moveOptions.find((o) => o.id === parentId) || null
			this.showMove = true
		},
		move() {
			const { kind, id, ids } = this.moveSubject
			if (!this.moveTarget) return null
			if (kind === 'folder') return this.moveFolder(id, this.moveTarget.id)
			if (kind === 'notes') return this.changeNotes('move', ids, this.moveTarget.id)
			return this.moveNote()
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
		/** Actions of the note list for the selected notes. */
		onBatch(action, ids) {
			switch (action) {
				case 'move': return this.openMoveDialog({ kind: 'notes', ids })
				case 'addTag':
					this.askName = { kind: 'tag', ids }
					return null
				case 'removeTag': return this.changeNotes('removeTag', ids, this.selection.id)
				case 'export': return this.exportNotes(ids)
				case 'complete': return this.changeNotes('complete', ids, '1')
				case 'reopen': return this.changeNotes('complete', ids, '0')
				case 'delete':
					if (!window.confirm(n('Delete {n} note permanently? This cannot be undone.', 'Delete {n} notes permanently? This cannot be undone.', ids.length))) return null
					// falls through
				default: return this.changeNotes(action, ids)
			}
		},
		/** Changes several notes in portions; one that cannot be changed does not stop the others. */
		async changeNotes(action, ids, value = '') {
			if (this.progress || !(await this.closeEditor())) return
			let done = 0
			let error = ''
			this.listMessage = null
			try {
				for (let i = 0; i < ids.length; i += BATCH_SIZE) {
					this.progress = t('{done} of {total} notes…', { done: i, total: ids.length })
					const result = await api.changeNotes(ids.slice(i, i + BATCH_SIZE), action, value)
					done += result.done.length
					error ||= result.failed[0]?.error || ''
					// The sync target failed in the middle: the others would fail too.
					if (result.done.length + result.failed.length < ids.slice(i, i + BATCH_SIZE).length) break
				}
			} catch (e) {
				error = e.message
			}
			this.progress = ''
			this.listMessage = error
				? { type: 'error', text: t('{done} of {total} notes were changed. {error}', { done, total: ids.length, error }) }
				: { type: 'success', text: n('{n} note was changed.', '{n} notes were changed.', done) }
			await this.reloadAfterWrite()
			await this.reloadOpenNote(ids)
		},
		/** Shows the open note as it is after a change of these notes; closes it if it was deleted. */
		async reloadOpenNote(ids) {
			const id = this.selectedNoteId
			if (!id || !ids.includes(id)) return
			try {
				const note = (await api.note(id)).note
				if (this.selectedNoteId === id) this.note = note
			} catch (e) {
				// Any other error says nothing about the note, and an open editor may have text that is not saved yet.
				if (this.selectedNoteId !== id || this.editing || e.status !== 404) return
				this.selectedNoteId = ''
				this.note = null
				this.writeHash(true)
			}
		},
		/** Deletes everything in the trash for good, or one notebook in it. */
		async emptyTrash(folderId = '') {
			const folder = this.trashedFolders.find((f) => f.id === folderId)
			const question = folder
				? t('Delete the notebook "{title}" with everything in it permanently? This cannot be undone.', { title: folder.title })
				: t('Delete everything in the trash permanently? This cannot be undone.')
			if (this.progress || !window.confirm(question)) return
			this.listMessage = null
			this.progress = t('Emptying the trash…')
			try {
				// The server works for a limited time per request.
				for (let left = Infinity; left > 0;) {
					const { remaining } = await api.emptyTrash(folderId)
					if (remaining >= left) break
					left = remaining
					if (left) this.progress = t('Emptying the trash, {n} left…', { n: left })
				}
			} catch (e) {
				this.listMessage = { type: 'error', text: t('Could not delete: {error}', { error: e.message }) }
			}
			this.progress = ''
			await this.reloadAfterWrite()
			if (this.note?.deletedTime) await this.reloadOpenNote([this.selectedNoteId])
		},
		async moveFolder(id, parentId) {
			await this.write(() => api.moveFolder(id, parentId), t('The notebook was moved.'))
		},
		async renameTag(id, title) {
			if (!title.trim()) return
			await this.write(() => api.renameTag(id, title.trim()))
			await this.reloadOpenNote([this.selectedNoteId])
		},
		async deleteTag(tag) {
			if (!window.confirm(t('Delete the tag "{title}"? It is removed from all notes; the notes stay.', { title: tag.title }))) return
			const result = await this.write(() => api.deleteTag(tag.id), t('The tag was deleted.'))
			if (result && this.selection.kind === 'tag' && this.selection.id === tag.id) this.select({ kind: 'all', id: '' })
			await this.reloadOpenNote([this.selectedNoteId])
		},
		exportAll() {
			this.exporting = { text: t('All notebooks and notes'), file: 'Joplin', what: {} }
		},
		exportFolder(id) {
			const title = this.folders.find((folder) => folder.id === id)?.title ?? ''
			this.exporting = { text: t('The notebook "{title}" with everything in it', { title }), file: title, what: { folder: id } }
		},
		async exportNotes(ids) {
			// What is being typed belongs into the file.
			if (!(await this.closeEditor())) return
			const title = this.notes.find((note) => note.id === ids[0])?.title || this.note?.title || ''
			this.exporting = ids.length === 1
				? { text: t('The note "{title}"', { title }), file: title, what: { notes: ids } }
				: { text: n('{n} note', '{n} notes', ids.length), file: 'Joplin', what: { notes: ids } }
		},
		/** Shows what was imported; the dialog with the result stays open. */
		async onImported(folderId) {
			await this.loadFolders()
			if (folderId) this.select({ kind: 'folder', id: folderId })
			await this.reloadAfterWrite()
		},
		async createFolder(title, parentId = '') {
			this.creatingFolder = true
			try {
				const result = await this.write(() => api.createFolder(title.trim(), parentId))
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
