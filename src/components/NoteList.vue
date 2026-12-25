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
				<template v-if="templates.length">
					<NcActionSeparator />
					<NcActionCaption :name="t('From a template')" />
					<NcActionButton v-for="template in templates"
						:key="template.id"
						:close-after-click="true"
						@click="$emit('create-from', template.id)">
						<template #icon>
							<NcIconSvgWrapper :path="mdiFileDocumentPlusOutline" />
						</template>
						{{ template.title || t('Untitled') }}
					</NcActionButton>
				</template>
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
				<NcActionButton v-if="notes.length" :close-after-click="true" @click="startSelecting">
					<template #icon>
						<NcIconSvgWrapper :path="mdiCheckboxMultipleMarkedOutline" />
					</template>
					{{ t('Select notes') }}
				</NcActionButton>
				<NcActionButton v-if="view === 'trash' && (notes.length || trashedFolders.length)"
					:close-after-click="true"
					:disabled="!!progress"
					@click="$emit('empty-trash')">
					<template #icon>
						<NcIconSvgWrapper :path="mdiDeleteForeverOutline" />
					</template>
					{{ t('Empty trash') }}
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
		<div v-if="selecting"
			class="note-list__selection"
			role="group"
			:aria-label="t('Selected notes')">
			<NcCheckboxRadioSwitch :model-value="picked.length > 0 && picked.length === notes.length"
				:indeterminate="picked.length > 0 && picked.length < notes.length"
				@update:model-value="pickAll">
				{{ n('{n} note selected', '{n} notes selected', picked.length) }}
			</NcCheckboxRadioSwitch>
			<NcActions :aria-label="t('Actions for the selected notes')" :force-menu="true" :disabled="!picked.length || !!progress">
				<template v-if="view === 'trash'">
					<NcActionButton :close-after-click="true" @click="batch('restore')">
						<template #icon>
							<NcIconSvgWrapper :path="mdiDeleteRestore" />
						</template>
						{{ t('Restore') }}
					</NcActionButton>
					<NcActionButton :close-after-click="true" @click="batch('delete')">
						<template #icon>
							<NcIconSvgWrapper :path="mdiDeleteForeverOutline" />
						</template>
						{{ t('Delete permanently') }}
					</NcActionButton>
				</template>
				<template v-else>
					<NcActionButton :close-after-click="true" @click="batch('move')">
						<template #icon>
							<NcIconSvgWrapper :path="mdiFolderMoveOutline" />
						</template>
						{{ t('Move to notebook') }}
					</NcActionButton>
					<template v-if="view !== 'conflicts'">
						<NcActionButton :close-after-click="true" @click="batch('addTag')">
							<template #icon>
								<NcIconSvgWrapper :path="mdiTagPlusOutline" />
							</template>
							{{ t('Add tag') }}
						</NcActionButton>
						<NcActionButton v-if="tag" :close-after-click="true" @click="batch('removeTag')">
							<template #icon>
								<NcIconSvgWrapper :path="mdiTagOffOutline" />
							</template>
							{{ t('Remove tag {tag}', { tag }) }}
						</NcActionButton>
						<template v-if="pickedTodos.length">
							<NcActionButton v-if="pickedTodos.some((note) => !note.todoCompleted)" :close-after-click="true" @click="batch('complete')">
								<template #icon>
									<NcIconSvgWrapper :path="mdiCheckboxMarkedOutline" />
								</template>
								{{ t('Mark as completed') }}
							</NcActionButton>
							<NcActionButton v-if="pickedTodos.some((note) => note.todoCompleted)" :close-after-click="true" @click="batch('reopen')">
								<template #icon>
									<NcIconSvgWrapper :path="mdiCheckboxBlankOutline" />
								</template>
								{{ t('Mark as not completed') }}
							</NcActionButton>
						</template>
					</template>
					<NcActionButton v-if="view !== 'conflicts'" :close-after-click="true" @click="batch('export')">
						<template #icon>
							<NcIconSvgWrapper :path="mdiExportVariant" />
						</template>
						{{ t('Export') }}
					</NcActionButton>
					<NcActionButton :close-after-click="true" @click="batch('trash')">
						<template #icon>
							<NcIconSvgWrapper :path="mdiDeleteOutline" />
						</template>
						{{ t('Move to trash') }}
					</NcActionButton>
				</template>
			</NcActions>
			<NcButton variant="tertiary" @click="stopSelecting">
				{{ t('Done') }}
			</NcButton>
		</div>
		<div v-if="progress" class="note-list__progress" role="status">
			<NcLoadingIcon :size="16" />{{ progress }}
		</div>
		<NcNoteCard v-if="message"
			:type="message.type"
			class="note-list__error"
			:text="message.text" />
		<NcNoteCard v-if="syncError && !syncing" type="error" class="note-list__error">
			<p class="note-list__error-title">
				{{ t('Sync failed') }}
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
				<NcButton variant="tertiary"
					:disabled="!!progress"
					:title="t('Delete permanently')"
					:aria-label="t('Delete the notebook {title} permanently', { title: folder.title })"
					@click="$emit('delete-folder', folder.id)">
					<template #icon>
						<NcIconSvgWrapper :path="mdiDeleteForeverOutline" />
					</template>
				</NcButton>
			</li>
		</ul>
		<NcLoadingIcon v-if="loading && !notes.length" class="note-list__loading" />
		<NcEmptyContent v-else-if="error && !notes.length" :name="t('The notes could not be loaded')" :description="error">
			<template #icon>
				<NcIconSvgWrapper :path="mdiNoteTextOutline" />
			</template>
		</NcEmptyContent>
		<NcEmptyContent v-else-if="!notes.length"
			:name="query ? t('No notes found') : t('No notes')"
			:description="query ? t('Filters work like in Joplin, for example: {examples}', { examples: 'tag:work notebook:Trips type:todo created:month-1 -title:draft' }) : ''">
			<template #icon>
				<NcIconSvgWrapper :path="mdiNoteTextOutline" />
			</template>
		</NcEmptyContent>
		<ul v-else class="note-list__items">
			<NcListItem v-for="note in notes"
				:key="note.id"
				:name="note.title || t('Untitled')"
				:active="note.id === selected && !selecting"
				:bold="false"
				:href="hrefFor(note.id)"
				:class="{ 'note-list__item--done': note.isTodo && note.todoCompleted }"
				@click="onItemClick($event, note.id)">
				<template #icon>
					<!-- The click reaches the list item, which selects the note. -->
					<input v-if="selecting"
						type="checkbox"
						class="note-list__pick"
						:checked="picked.includes(note.id)"
						:aria-label="t('Select {title}', { title: note.title || t('Untitled') })">
					<NcIconSvgWrapper v-else-if="note.isTodo"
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
				{{ t('Only the first {count} notes are shown.', { count: notes.length }) }}
				<NcButton :disabled="loading" @click="$emit('more')">
					{{ t('Show more') }}
				</NcButton>
			</li>
		</ul>
	</div>
</template>

<script>
import {
	mdiAlarm, mdiAlertOutline, mdiCheckboxBlankOutline, mdiCheckboxMarkedOutline, mdiCheckboxMultipleMarkedOutline,
	mdiDeleteForeverOutline, mdiDeleteOutline, mdiDeleteRestore, mdiExportVariant, mdiFileDocumentPlusOutline,
	mdiFolderMoveOutline, mdiFolderOutline, mdiMagnify, mdiNoteTextOutline, mdiPlus, mdiSortAscending,
	mdiSortDescending, mdiSortVariant, mdiTagOffOutline, mdiTagPlusOutline,
} from '@mdi/js'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActionCaption from '@nextcloud/vue/components/NcActionCaption'
import NcActionCheckbox from '@nextcloud/vue/components/NcActionCheckbox'
import NcActionRadio from '@nextcloud/vue/components/NcActionRadio'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcActionSeparator from '@nextcloud/vue/components/NcActionSeparator'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcListItem from '@nextcloud/vue/components/NcListItem'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { formatDate, formatDateTime, isOverdue, n, t } from '../util.js'

export default {
	name: 'NoteList',
	components: {
		NcActionButton, NcActionCaption, NcActionCheckbox, NcActionRadio, NcActions, NcActionSeparator, NcButton,
		NcCheckboxRadioSwitch, NcEmptyContent, NcIconSvgWrapper, NcListItem, NcLoadingIcon, NcNoteCard, NcTextField,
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
		/** Notes with the tag "template", to make new notes from. */
		templates: { type: Array, default: () => [] },
		/** Notebooks in the trash (shown in the Trash view, with Restore). */
		trashedFolders: { type: Array, default: () => [] },
		/** What is listed: 'all', 'folder', 'tag', 'trash' or 'conflicts'. */
		view: { type: String, default: 'all' },
		/** Title of the listed tag. */
		tag: { type: String, default: '' },
		/** Shown while several notes are changed, e.g. "3 of 40". */
		progress: { type: String, default: '' },
		/** Result of the last change of several notes, a notebook or a tag: { type, text } */
		message: { type: Object, default: null },
	},
	emits: ['select', 'update:query', 'update:settings', 'more', 'retry', 'connection', 'create', 'create-from', 'restore-folder',
		'delete-folder', 'empty-trash', 'batch'],
	data() {
		return {
			mdiAlarm, mdiAlertOutline, mdiCheckboxBlankOutline, mdiCheckboxMarkedOutline, mdiMagnify, mdiNoteTextOutline,
			mdiCheckboxMultipleMarkedOutline, mdiFileDocumentPlusOutline, mdiDeleteForeverOutline, mdiDeleteOutline, mdiExportVariant, mdiFolderMoveOutline, mdiTagOffOutline, mdiTagPlusOutline,
			/** Choosing several notes: a click selects instead of opening. */
			selecting: false,
			/** Ids of the selected notes. */
			picked: [],
			lastPicked: '',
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
		pickedTodos() {
			return this.notes.filter((note) => note.isTodo && this.picked.includes(note.id))
		},
		folderTitles() {
			return new Map(this.folders.map((f) => [f.id, f.title]))
		},
	},
	watch: {
		notes(notes) {
			// Notes that were moved or deleted are not selected any more.
			const ids = new Set(notes.map((note) => note.id))
			this.picked = this.picked.filter((id) => ids.has(id))
		},
		heading: 'stopSelecting',
	},
	methods: {
		t,
		n,
		formatDate,
		formatDateTime,
		isOverdue,
		onItemClick(event, id) {
			if (this.selecting) {
				// Not for the checkbox: it would jump back to its old state until the next click.
				if (event?.target?.type !== 'checkbox') event?.preventDefault()
				this.pick(id, event?.shiftKey)
				return
			}
			// Let the browser handle Ctrl/Cmd/Shift-click (new tab or window).
			if (event?.ctrlKey || event?.metaKey || event?.shiftKey || event?.button === 1) return
			event?.preventDefault()
			this.$emit('select', id)
		},
		startSelecting() {
			this.selecting = true
			this.lastPicked = ''
		},
		stopSelecting() {
			this.selecting = false
			this.picked = []
		},
		/** Selects a note or drops it; with Shift all notes from the last clicked one on. */
		pick(id, range = false) {
			const ids = this.notes.map((note) => note.id)
			const from = range ? ids.indexOf(this.lastPicked) : -1
			this.lastPicked = id
			if (from >= 0) {
				const to = ids.indexOf(id)
				this.picked = [...new Set([...this.picked, ...ids.slice(Math.min(from, to), Math.max(from, to) + 1)])]
			} else if (this.picked.includes(id)) {
				this.picked = this.picked.filter((other) => other !== id)
			} else {
				this.picked = [...this.picked, id]
			}
		},
		pickAll(all) {
			this.picked = all ? this.notes.map((note) => note.id) : []
		},
		batch(action) {
			this.$emit('batch', action, action === 'complete' || action === 'reopen' ? this.pickedTodos.map((note) => note.id) : this.picked)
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
.note-list__selection { display: flex; align-items: center; gap: 4px; padding: 0 4px 4px 12px; border-bottom: 1px solid var(--color-border); }
.note-list__selection > :first-child { flex: 1; }
.note-list__pick { width: 18px; height: 18px; min-height: 0; margin: 0 1px; cursor: pointer; }
.note-list__progress { display: flex; align-items: center; gap: 6px; padding: 4px 16px; color: var(--color-text-maxcontrast); }
.note-list__error { margin: 0 8px 8px; }
.note-list__error-title { font-weight: bold; }
.note-list__error-text { word-break: break-word; }
.note-list__error-hint { color: var(--color-text-maxcontrast); }
.note-list__error-buttons { display: flex; flex-wrap: wrap; gap: 4px; margin-top: 6px; }
.note-list__items { overflow-y: auto; flex: 1; padding: 0 4px 8px; }
.note-list__more { padding: 12px; color: var(--color-text-maxcontrast); text-align: center; }
.note-list__more :deep(button) { margin: 8px auto 0; }
/* Notes outside the view are not laid out, so that lists of thousands stay fast. */
.note-list__items > li:not(.note-list__more) { content-visibility: auto; contain-intrinsic-size: auto 64px; }
.note-list__loading { margin-top: 40px; }
.note-list__trashed-folders { padding: 0 8px 8px 16px; border-bottom: 1px solid var(--color-border); margin-bottom: 4px; }
.note-list__trashed-folders li { display: flex; align-items: center; gap: 8px; }
.note-list__trashed-name { flex: 1; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.note-list__due { display: inline-flex; align-items: center; gap: 2px; }
.note-list__due--overdue { color: var(--color-error-text, var(--color-error)); font-weight: bold; }
.note-list__folder { color: var(--color-main-text); }
.note-list__item--done :deep(.list-item-content__name) { text-decoration: line-through; color: var(--color-text-maxcontrast); }
</style>
