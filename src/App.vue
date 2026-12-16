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
					@select="select({ kind: 'folder', id: $event })" />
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
				<template v-if="state.counts.conflicts || state.counts.trash">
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
					<NcAppNavigationItem v-if="state.counts.trash"
						:name="t('Trash')"
						:active="selection.kind === 'trash'"
						@click.prevent="select({ kind: 'trash', id: '' })">
						<template #icon>
							<NcIconSvgWrapper :path="mdiDeleteOutline" />
						</template>
						<template #counter>
							<NcCounterBubble :count="state.counts.trash" />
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
						<NcButton variant="tertiary" @click="showConnection = true">
							<template #icon>
								<NcIconSvgWrapper :path="mdiCogOutline" />
							</template>
							{{ t('Connection') }}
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
					:selected="selectedNoteId"
					:loading="loadingNotes"
					:heading="listHeading"
					:settings="settings"
					:sync-error="syncError"
					:syncing="syncing"
					:folders="folders"
					:show-folder="!!query || selection.kind !== 'folder'"
					:href-for="noteHref"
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
			<NoteView v-else
				:note="note"
				:error="noteError"
				:folder-title="noteFolderTitle"
				:loading="loadingNote"
				:highlight="query"
				@open-note="openNote"
				@select-tag="select({ kind: 'tag', id: $event })"
				@select-folder="select({ kind: 'folder', id: $event })" />
		</NcAppContent>

		<ConnectionDialog v-model:open="showConnection" @changed="onConnectionChanged" />
	</NcContent>
</template>

<script>
import {
	mdiAlertCircleOutline, mdiAlertOutline, mdiCloudCheckOutline, mdiCogOutline, mdiDeleteOutline,
	mdiNoteMultipleOutline, mdiNoteTextOutline, mdiSync, mdiTagOutline,
} from '@mdi/js'
import NcAppContent from '@nextcloud/vue/components/NcAppContent'
import NcAppNavigation from '@nextcloud/vue/components/NcAppNavigation'
import NcAppNavigationCaption from '@nextcloud/vue/components/NcAppNavigationCaption'
import NcAppNavigationItem from '@nextcloud/vue/components/NcAppNavigationItem'
import NcAppNavigationSpacer from '@nextcloud/vue/components/NcAppNavigationSpacer'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcContent from '@nextcloud/vue/components/NcContent'
import NcCounterBubble from '@nextcloud/vue/components/NcCounterBubble'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import { api } from './api.js'
import ConnectionDialog from './components/ConnectionDialog.vue'
import FolderItem from './components/FolderItem.vue'
import NoteList from './components/NoteList.vue'
import NoteView from './components/NoteView.vue'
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
		ConnectionDialog, FolderItem, NcAppContent, NcAppNavigation, NcAppNavigationCaption, NcAppNavigationItem,
		NcAppNavigationSpacer, NcButton, NcContent, NcCounterBubble, NcEmptyContent, NcIconSvgWrapper, NcLoadingIcon,
		NoteList, NoteView,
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
			mdiAlertCircleOutline, mdiAlertOutline, mdiCloudCheckOutline, mdiCogOutline, mdiDeleteOutline,
			mdiNoteMultipleOutline, mdiNoteTextOutline, mdiSync, mdiTagOutline,
		}
	},
	computed: {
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
		await this.loadAll()
		this.loaded = true
		if (route.noteId) this.openNote(route.noteId, { history: false })
		this.writeHash(true)
		if (this.state.configured) this.sync()
		window.addEventListener('focus', this.onFocus)
		window.addEventListener('popstate', this.onPopState)
	},
	beforeUnmount() {
		window.removeEventListener('focus', this.onFocus)
		window.removeEventListener('popstate', this.onPopState)
	},
	methods: {
		t,
		noteHref(id) {
			return buildHash(this.selection, id)
		},
		async loadAll() {
			this.applyState(await api.state())
			if (!this.state.configured) {
				this.folders = []
				this.tags = []
				this.notes = []
				this.note = null
				return
			}
			await Promise.all([this.loadFolders(), this.loadNotes()])
		},
		applyState(state) {
			this.state = state
			if (state.settings) this.settings = { ...this.settings, ...state.settings }
		},
		async loadFolders() {
			const data = await api.folders()
			this.folders = data.folders
			this.tags = data.tags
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
				const notes = (await api.notes(params)).notes
				if (request === this.notesRequest) this.notes = notes
			} catch (e) {
				if (request === this.notesRequest) this.notes = []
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
		async openNote(id, { history = true } = {}) {
			this.selectedNoteId = id
			this.showDetails = true
			this.noteError = ''
			if (history) this.writeHash()
			this.loadingNote = true
			try {
				const note = (await api.note(id)).note
				if (this.selectedNoteId === id) this.note = note
			} catch (e) {
				if (this.selectedNoteId === id) {
					this.note = null
					this.noteError = e.message
				}
			} finally {
				this.loadingNote = false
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
		onPopState() {
			const route = parseHash(window.location.hash)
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
			let changed = 0
			try {
				// The server syncs for at most ~20 s per request; continue until done.
				for (let i = 0; i < 30; i++) {
					const data = await api.sync()
					this.applyState(data)
					changed += data.result.changed
					if (data.result.done || data.result.error || data.result.busy) break
					if (changed) await this.refresh()
				}
			} catch (e) {
				this.clientSyncError = e.message || t('Nextcloud could not be reached.')
			} finally {
				this.syncing = false
			}
			if (changed) await this.refresh()
		},
		async refresh() {
			await Promise.all([this.loadFolders(), this.loadNotes()])
			if (this.selectedNoteId) {
				try {
					this.note = (await api.note(this.selectedNoteId)).note
				} catch (e) {
					this.note = null
					this.noteError = e.message
				}
			}
		},
		onFocus() {
			if (this.state.configured && Date.now() - this.lastSyncStarted > FOCUS_SYNC_AFTER_MS) {
				this.sync()
			}
		},
		async onConnectionChanged() {
			this.selectedNoteId = ''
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
