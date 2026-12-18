<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<template>
	<div class="note-list">
		<div class="note-list__search">
			<NcTextField :model-value="query"
				:label="t('Search all notes')"
				:show-trailing-button="query !== ''"
				trailing-button-icon="close"
				@update:model-value="$emit('update:query', $event)"
				@trailing-button-click="$emit('update:query', '')">
				<template #icon>
					<NcIconSvgWrapper :path="mdiMagnify" />
				</template>
			</NcTextField>
		</div>
		<div class="note-list__header">
			<span class="note-list__heading" :title="heading">{{ heading }}</span>
			<span class="note-list__count">{{ notes.length }}{{ truncated ? '+' : '' }}</span>
			<NcActions v-if="canCreate" :aria-label="t('New')" :force-menu="true">
				<template #icon>
					<NcIconSvgWrapper :path="mdiPlus" />
				</template>
				<NcActionButton :close-after-click="true" @click="$emit('create', false)">
					<template #icon>
						<NcIconSvgWrapper :path="mdiNoteTextOutline" />
					</template>
					{{ t('New note') }}
				</NcActionButton>
				<NcActionButton :close-after-click="true" @click="$emit('create', true)">
					<template #icon>
						<NcIconSvgWrapper :path="mdiCheckboxMarkedOutline" />
					</template>
					{{ t('New to-do') }}
				</NcActionButton>
			</NcActions>
			<NcActions :aria-label="t('List options')" :force-menu="true">
				<template #icon>
					<NcIconSvgWrapper :path="mdiSortVariant" />
				</template>
				<NcActionCaption :name="t('Sort by')" />
				<NcActionRadio v-for="option in sortOptions"
					:key="option.value"
					name="joplinnc-sort"
					:value="option.value"
					:model-value="settings.sort"
					@update:model-value="update({ sort: $event, order: '' })">
					{{ option.label }}
				</NcActionRadio>
				<NcActionButton :close-after-click="true" @click="update({ order: descending ? 'asc' : 'desc' })">
					<template #icon>
						<NcIconSvgWrapper :path="descending ? mdiSortDescending : mdiSortAscending" />
					</template>
					{{ descending ? t('Descending') : t('Ascending') }}
				</NcActionButton>
				<NcActionSeparator />
				<NcActionCheckbox :model-value="settings.todosOnTop"
					@update:model-value="update({ todosOnTop: $event })">
					{{ t('Open to-dos on top') }}
				</NcActionCheckbox>
				<NcActionCheckbox :model-value="settings.showCompleted"
					@update:model-value="update({ showCompleted: $event })">
					{{ t('Show completed to-dos') }}
				</NcActionCheckbox>
			</NcActions>
		</div>
		<NcNoteCard v-if="syncError && !syncing" type="error" class="note-list__error">
			<p class="note-list__error-title">
				{{ t('Sync with Joplin Server failed') }}
			</p>
			<p class="note-list__error-text">
				{{ syncError }}
			</p>
			<p class="note-list__error-hint">
				{{ t('The notes shown here may be out of date.') }}
			</p>
			<div class="note-list__error-buttons">
				<NcButton variant="secondary" @click="$emit('retry')">
					{{ t('Retry') }}
				</NcButton>
				<NcButton variant="tertiary" @click="$emit('connection')">
					{{ t('Check connection') }}
				</NcButton>
			</div>
		</NcNoteCard>
		<ul v-if="trashedFolders.length" class="note-list__trashed-folders" :aria-label="t('Notebooks in the trash')">
			<li v-for="folder in trashedFolders" :key="folder.id">
				<NcIconSvgWrapper :path="mdiFolderOutline" :size="18" />
				<span class="note-list__trashed-name">{{ folder.title }}</span>
				<NcButton variant="tertiary" @click="$emit('restore-folder', folder.id)">
					<template #icon>
						<NcIconSvgWrapper :path="mdiDeleteRestore" />
					</template>
					{{ t('Restore') }}
				</NcButton>
			</li>
		</ul>
		<NcLoadingIcon v-if="loading && !notes.length" class="note-list__loading" />
		<NcEmptyContent v-else-if="error && !notes.length" :name="t('The notes could not be loaded')" :description="error">
			<template #icon>
				<NcIconSvgWrapper :path="mdiNoteTextOutline" />
			</template>
		</NcEmptyContent>
		<NcEmptyContent v-else-if="!notes.length" :name="query ? t('No notes found') : t('No notes')">
			<template #icon>
				<NcIconSvgWrapper :path="mdiNoteTextOutline" />
			</template>
		</NcEmptyContent>
		<ul v-else class="note-list__items">
			<NcListItem v-for="note in notes"
				:key="note.id"
				:name="note.title || t('Untitled')"
				:active="note.id === selected"
				:bold="false"
				:href="hrefFor(note.id)"
				:class="{ 'note-list__item--done': note.isTodo && note.todoCompleted }"
				@click="onItemClick($event, note.id)">
				<template #icon>
					<NcIconSvgWrapper v-if="note.isTodo"
						:path="note.todoCompleted ? mdiCheckboxMarkedOutline : mdiCheckboxBlankOutline" />
					<NcIconSvgWrapper v-else :path="note.isConflict ? mdiAlertOutline : mdiNoteTextOutline" />
				</template>
				<template #details>
					<span v-if="note.isTodo && note.todoDue && !note.todoCompleted"
						class="note-list__due"
						:class="{ 'note-list__due--overdue': isOverdue(note) }"
						:title="t('Due {date}', { date: formatDateTime(note.todoDue) })">
						<NcIconSvgWrapper :path="mdiAlarm" :size="14" inline />
						{{ formatDate(note.todoDue) }}
					</span>
					<span v-else :title="formatDateTime(listTime(note))">{{ formatDate(listTime(note)) }}</span>
				</template>
				<template #subname>
					<span v-if="showFolder && folderTitle(note.parentId)" class="note-list__folder">{{ folderTitle(note.parentId) }} · </span>{{ note.excerpt }}
				</template>
			</NcListItem>
			<li v-if="truncated" class="note-list__more">
				{{ t('Only the first {count} notes are shown. Search or pick a notebook to find the others.', { count: notes.length }) }}
			</li>
		</ul>
	</div>
</template>

<script>
import {
	mdiAlarm, mdiAlertOutline, mdiCheckboxBlankOutline, mdiCheckboxMarkedOutline, mdiMagnify, mdiNoteTextOutline,
	mdiDeleteRestore, mdiFolderOutline, mdiPlus, mdiSortAscending, mdiSortDescending, mdiSortVariant,
} from '@mdi/js'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActionCaption from '@nextcloud/vue/components/NcActionCaption'
import NcActionCheckbox from '@nextcloud/vue/components/NcActionCheckbox'
import NcActionRadio from '@nextcloud/vue/components/NcActionRadio'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcActionSeparator from '@nextcloud/vue/components/NcActionSeparator'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcListItem from '@nextcloud/vue/components/NcListItem'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { formatDate, formatDateTime, isOverdue, t } from '../util.js'

export default {
	name: 'NoteList',
	components: {
		NcActionButton, NcActionCaption, NcActionCheckbox, NcActionRadio, NcActions, NcActionSeparator, NcButton,
		NcEmptyContent, NcIconSvgWrapper, NcListItem, NcLoadingIcon, NcNoteCard, NcTextField,
	},
	props: {
		notes: { type: Array, required: true },
		/** Only the first notes of a longer list were returned. */
		truncated: { type: Boolean, default: false },
		error: { type: String, default: '' },
		selected: { type: String, default: '' },
		query: { type: String, default: '' },
		loading: { type: Boolean, default: false },
		heading: { type: String, default: '' },
		settings: { type: Object, required: true },
		syncError: { type: String, default: '' },
		syncing: { type: Boolean, default: false },
		folders: { type: Array, default: () => [] },
		/** Show the notebook name in front of the excerpt (search results, tags, all notes). */
		showFolder: { type: Boolean, default: false },
		/** Link of a note, so it can be opened in a new tab. */
		hrefFor: { type: Function, default: () => '#' },
		/** Show "New note" / "New to-do" (not in trash, conflicts or search results). */
		canCreate: { type: Boolean, default: false },
		/** Notebooks in the trash (shown in the Trash view, with Restore). */
		trashedFolders: { type: Array, default: () => [] },
	},
	emits: ['select', 'update:query', 'update:settings', 'retry', 'connection', 'create', 'restore-folder'],
	data() {
		return {
			mdiAlarm, mdiAlertOutline, mdiCheckboxBlankOutline, mdiCheckboxMarkedOutline, mdiMagnify, mdiNoteTextOutline,
			mdiDeleteRestore, mdiFolderOutline, mdiPlus, mdiSortAscending, mdiSortDescending, mdiSortVariant,
		}
	},
	computed: {
		sortOptions() {
			return [
				{ value: 'updated', label: t('Updated date') },
				{ value: 'created', label: t('Created date') },
				{ value: 'title', label: t('Title') },
			]
		},
		descending() {
			if (this.settings.order) return this.settings.order === 'desc'
			return this.settings.sort !== 'title'
		},
		folderTitles() {
			return new Map(this.folders.map((f) => [f.id, f.title]))
		},
	},
	methods: {
		t,
		formatDate,
		formatDateTime,
		isOverdue,
		onItemClick(event, id) {
			// Let the browser handle Ctrl/Cmd/Shift-click (new tab or window).
			if (event?.ctrlKey || event?.metaKey || event?.shiftKey || event?.button === 1) return
			event?.preventDefault()
			this.$emit('select', id)
		},
		update(change) {
			this.$emit('update:settings', change)
		},
		listTime(note) {
			return this.settings.sort === 'created' ? note.createdTime : note.updatedTime
		},
		folderTitle(id) {
			return this.folderTitles.get(id) || ''
		},
	},
}
</script>

<style scoped>
.note-list { display: flex; flex-direction: column; height: 100%; }
.note-list__search { padding: 8px 8px 4px 52px; }
.note-list__header { display: flex; align-items: center; gap: 6px; padding: 0 4px 0 16px; min-height: 44px; }
.note-list__heading { font-weight: bold; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.note-list__count { color: var(--color-text-maxcontrast); flex: 1; }
.note-list__error { margin: 0 8px 8px; }
.note-list__error-title { font-weight: bold; }
.note-list__error-text { word-break: break-word; }
.note-list__error-hint { color: var(--color-text-maxcontrast); }
.note-list__error-buttons { display: flex; flex-wrap: wrap; gap: 4px; margin-top: 6px; }
.note-list__items { overflow-y: auto; flex: 1; padding: 0 4px 8px; }
.note-list__more { padding: 12px; color: var(--color-text-maxcontrast); text-align: center; }
.note-list__loading { margin-top: 40px; }
.note-list__trashed-folders { padding: 0 8px 8px 16px; border-bottom: 1px solid var(--color-border); margin-bottom: 4px; }
.note-list__trashed-folders li { display: flex; align-items: center; gap: 8px; }
.note-list__trashed-name { flex: 1; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.note-list__due { display: inline-flex; align-items: center; gap: 2px; }
.note-list__due--overdue { color: var(--color-error-text, var(--color-error)); font-weight: bold; }
.note-list__folder { color: var(--color-main-text); }
.note-list__item--done :deep(.list-item-content__name) { text-decoration: line-through; color: var(--color-text-maxcontrast); }
</style>
