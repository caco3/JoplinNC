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
			</template>
			<template #footer>
				<div class="sync-footer">
					<div class="sync-footer__status" :class="{ 'sync-footer__status--error': state.sync.error }">
						<NcLoadingIcon v-if="syncing" :size="16" />
						<NcIconSvgWrapper v-else-if="state.sync.error" :path="mdiAlertCircleOutline" :size="16" />
						<NcIconSvgWrapper v-else :path="mdiCloudCheckOutline" :size="16" />
						<span :title="state.sync.error">{{ syncStatusText }}</span>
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
					@select="openNote" />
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
				:folder-title="noteFolderTitle"
				:loading="loadingNote"
				@open-note="openNote" />
		</NcAppContent>

		<ConnectionDialog v-model:open="showConnection" @changed="onConnectionChanged" />
	</NcContent>
</template>

<script>
import {
	mdiAlertCircleOutline, mdiCloudCheckOutline, mdiCogOutline, mdiNoteMultipleOutline,
	mdiNoteTextOutline, mdiSync, mdiTagOutline,
} from '@mdi/js'
import NcAppContent from '@nextcloud/vue/components/NcAppContent'
import NcAppNavigation from '@nextcloud/vue/components/NcAppNavigation'
import NcAppNavigationCaption from '@nextcloud/vue/components/NcAppNavigationCaption'
import NcAppNavigationItem from '@nextcloud/vue/components/NcAppNavigationItem'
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

export default {
	name: 'App',
	components: {
		ConnectionDialog, FolderItem, NcAppContent, NcAppNavigation, NcAppNavigationCaption, NcAppNavigationItem,
		NcButton, NcContent, NcCounterBubble, NcEmptyContent, NcIconSvgWrapper, NcLoadingIcon, NoteList, NoteView,
	},
	data() {
		return {
			loaded: false,
			state: { configured: false, sync: { lastSync: 0, lastSuccess: 0, error: '' }, counts: { notes: 0 } },
			folders: [],
			tags: [],
			selection: { kind: 'all', id: '' },
			query: '',
			notes: [],
			loadingNotes: false,
			selectedNoteId: '',
			note: null,
			loadingNote: false,
			showDetails: false,
			syncing: false,
			lastSyncStarted: 0,
			showConnection: false,
			queryTimer: null,
			mdiAlertCircleOutline, mdiCloudCheckOutline, mdiCogOutline, mdiNoteMultipleOutline, mdiNoteTextOutline, mdiSync, mdiTagOutline,
		}
	},
	computed: {
		rootFolders() {
			const ids = new Set(this.folders.map((f) => f.id))
			return this.folders.filter((f) => !f.parentId || !ids.has(f.parentId))
		},
		noteFolderTitle() {
			return this.folders.find((f) => f.id === this.note?.parentId)?.title || ''
		},
		syncStatusText() {
			if (this.syncing) return t('Syncing…')
			if (!this.state.configured) return t('Not connected')
			if (this.state.sync.error) return t('Sync failed')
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
		await this.loadAll()
		this.loaded = true
		if (this.state.configured) this.sync()
		window.addEventListener('focus', this.onFocus)
	},
	beforeUnmount() {
		window.removeEventListener('focus', this.onFocus)
	},
	methods: {
		t,
		async loadAll() {
			this.state = await api.state()
			if (!this.state.configured) {
				this.folders = []
				this.tags = []
				this.notes = []
				this.note = null
				return
			}
			await Promise.all([this.loadFolders(), this.loadNotes()])
		},
		async loadFolders() {
			const data = await api.folders()
			this.folders = data.folders
			this.tags = data.tags
		},
		async loadNotes() {
			this.loadingNotes = true
			try {
				const params = { q: this.query }
				if (this.selection.kind === 'folder') {
					params.folder = this.selection.id
					params.sub = 1
				} else if (this.selection.kind === 'tag') {
					params.tag = this.selection.id
				}
				this.notes = (await api.notes(params)).notes
			} finally {
				this.loadingNotes = false
			}
		},
		select(selection) {
			this.selection = selection
			this.showDetails = false
			this.loadNotes()
		},
		async openNote(id) {
			this.selectedNoteId = id
			this.showDetails = true
			this.loadingNote = true
			try {
				this.note = (await api.note(id)).note
			} catch (e) {
				this.note = null
			} finally {
				this.loadingNote = false
			}
		},
		async sync() {
			if (this.syncing) return
			this.syncing = true
			this.lastSyncStarted = Date.now()
			let changed = 0
			try {
				// The server syncs for at most ~20 s per request; continue until done.
				for (let i = 0; i < 30; i++) {
					const data = await api.sync()
					this.state = data
					changed += data.result.changed
					if (data.result.done || data.result.error || data.result.busy) break
					if (changed) await this.refresh()
				}
			} catch (e) {
				this.state.sync.error = e.message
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
