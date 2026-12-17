<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<template>
	<NcDialog :name="t('Note history')"
		size="large"
		:open="true"
		@update:open="$event || $emit('close')">
		<div class="history">
			<NcLoadingIcon v-if="loading" class="history__loading" />
			<NcNoteCard v-else-if="error" type="error" :text="error" />
			<template v-else>
				<ul class="history__list" role="listbox" :aria-label="t('Versions')">
					<li v-for="entry in entries"
						:key="entry.id"
						role="option"
						tabindex="0"
						:aria-selected="entry.id === selectedId ? 'true' : 'false'"
						:class="{ 'history__item--active': entry.id === selectedId }"
						class="history__item"
						@click="select(entry.id)"
						@keydown.enter.prevent="select(entry.id)"
						@keydown.space.prevent="select(entry.id)">
						<span class="history__date">{{ formatDateTime(entry.time) }}</span>
						<span class="history__label">
							<template v-if="entry.current">{{ t('Current version') }}</template>
							<template v-else-if="entry.encrypted">{{ t('Encrypted') }}</template>
							<template v-else-if="entry.error">{{ t('Cannot be read') }}</template>
							<template v-else>{{ entry.title || t('Untitled') }}</template>
						</span>
					</li>
				</ul>
				<div class="history__preview">
					<p v-if="entries.length === 1" class="history__hint">
						{{ t('There are no older versions of this note yet. Joplin saves a version every 10 minutes while a note is edited, and JoplinNC saves the previous version when you change a note that was last changed more than 10 minutes ago.') }}
					</p>
					<template v-else-if="selected && !selected.encrypted && !selected.error">
						<h3 class="history__title">
							{{ selected.title || t('Untitled') }}
						</h3>
						<iframe class="history__frame"
							sandbox="allow-same-origin"
							:srcdoc="html"
							:title="t('Version of {date}', { date: formatDateTime(selected.time) })" />
					</template>
					<NcNoteCard v-else-if="selected" type="warning" :text="selected.encrypted ? t('This version is encrypted and cannot be shown.') : t('This version cannot be rebuilt from the history.')" />
				</div>
			</template>
		</div>
		<template #actions>
			<NcNoteCard v-if="restoreError" type="error" :text="restoreError" />
			<NcButton v-if="!readonly"
				variant="primary"
				:disabled="!canRestore || restoring"
				@click="restore">
				<template #icon>
					<NcLoadingIcon v-if="restoring" :size="20" />
					<NcIconSvgWrapper v-else :path="mdiRestore" />
				</template>
				{{ t('Restore this version') }}
			</NcButton>
		</template>
	</NcDialog>
</template>

<script>
import { mdiRestore } from '@mdi/js'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { api } from '../api.js'
import { buildVersions, revisionFor } from '../revisions.js'
import { formatDateTime, t } from '../util.js'

/**
 * Lists the versions of a note (Joplin revisions) and shows them. Restoring first saves the
 * current text to the history, then emits 'restore' with { title, body }.
 */
export default {
	name: 'HistoryDialog',
	components: { NcButton, NcDialog, NcIconSvgWrapper, NcLoadingIcon, NcNoteCard },
	props: {
		note: { type: Object, required: true },
		readonly: { type: Boolean, default: false },
	},
	emits: ['restore', 'close'],
	data() {
		return {
			loading: true,
			error: '',
			revisions: [],
			versions: [],
			selectedId: 'current',
			html: '',
			restoring: false,
			restoreError: '',
			mdiRestore,
		}
	},
	computed: {
		entries() {
			const current = { id: 'current', current: true, time: this.note.updatedTime, title: this.note.title, body: this.note.body }
			return [current, ...[...this.versions].reverse()]
		},
		selected() {
			return this.entries.find((e) => e.id === this.selectedId) || null
		},
		canRestore() {
			const v = this.selected
			return !!v && !v.current && !v.encrypted && !v.error
				&& (v.title !== this.note.title || v.body !== this.note.body)
		},
	},
	async mounted() {
		try {
			this.revisions = (await api.revisions(this.note.id)).revisions || []
			this.versions = buildVersions(this.revisions)
			if (this.versions.length) this.select(this.versions[this.versions.length - 1].id)
			else this.select('current')
		} catch (e) {
			this.error = t('Could not load the history: {error}', { error: e.message })
		} finally {
			this.loading = false
		}
	},
	methods: {
		t,
		formatDateTime,
		async select(id) {
			this.selectedId = id
			this.restoreError = ''
			const entry = this.selected
			if (!entry || entry.encrypted || entry.error) return
			try {
				const { nextcloudTheme, renderNote } = await import('../renderer.js')
				const html = await renderNote({ ...this.note, body: entry.body }, nextcloudTheme())
				if (this.selectedId === id) this.html = html
			} catch (e) {
				if (this.selectedId === id) this.html = ''
			}
		},
		async restore() {
			const version = this.selected
			if (!this.canRestore) return
			this.restoring = true
			this.restoreError = ''
			try {
				// Keep the current text in the history, so restoring can be undone.
				const data = revisionFor(this.note, this.revisions)
				if (data) await api.saveRevision(this.note.id, data)
				this.$emit('restore', { title: version.title, body: version.body })
			} catch (e) {
				this.restoreError = t('Could not restore: {error}', { error: e.message })
			} finally {
				this.restoring = false
			}
		},
	},
}
</script>

<style scoped>
.history { display: flex; gap: 12px; height: 65vh; min-height: 300px; padding-bottom: 8px; }
.history__loading { margin: auto; }
.history__list {
	flex: 0 0 260px; overflow-y: auto; margin: 0; padding: 0 4px 0 0;
	border-right: 1px solid var(--color-border);
}
.history__item {
	display: flex; flex-direction: column; padding: 6px 8px; cursor: pointer;
	border-radius: var(--border-radius-element, 8px);
}
.history__item:hover, .history__item:focus-visible { background: var(--color-background-hover); }
.history__item--active, .history__item--active:hover { background: var(--color-primary-element-light); }
.history__date { font-weight: bold; }
.history__label { color: var(--color-text-maxcontrast); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.history__preview { flex: 1; display: flex; flex-direction: column; min-width: 0; }
.history__hint { color: var(--color-text-maxcontrast); margin: 16px; }
.history__title { margin: 0 0 8px; font-size: 18px; }
.history__frame { flex: 1; width: 100%; border: 0; background: var(--color-main-background); }
</style>
