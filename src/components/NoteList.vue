<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<template>
	<div class="note-list">
		<div class="note-list__search">
			<NcTextField :model-value="query"
				:label="t('Search notes')"
				:show-trailing-button="query !== ''"
				trailing-button-icon="close"
				@update:model-value="$emit('update:query', $event)"
				@trailing-button-click="$emit('update:query', '')">
				<template #icon>
					<NcIconSvgWrapper :path="mdiMagnify" />
				</template>
			</NcTextField>
		</div>
		<NcLoadingIcon v-if="loading && !notes.length" class="note-list__loading" />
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
				:details="formatDate(note.updatedTime)"
				:bold="false"
				@click="$emit('select', note.id)">
				<template #icon>
					<NcIconSvgWrapper v-if="note.isTodo"
						:path="note.todoCompleted ? mdiCheckboxMarkedOutline : mdiCheckboxBlankOutline" />
					<NcIconSvgWrapper v-else :path="note.isConflict ? mdiAlertOutline : mdiNoteTextOutline" />
				</template>
				<template #subname>
					{{ note.excerpt }}
				</template>
			</NcListItem>
		</ul>
	</div>
</template>

<script>
import { mdiAlertOutline, mdiCheckboxBlankOutline, mdiCheckboxMarkedOutline, mdiMagnify, mdiNoteTextOutline } from '@mdi/js'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcListItem from '@nextcloud/vue/components/NcListItem'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { formatDate, t } from '../util.js'

export default {
	name: 'NoteList',
	components: { NcEmptyContent, NcIconSvgWrapper, NcListItem, NcLoadingIcon, NcTextField },
	props: {
		notes: { type: Array, required: true },
		selected: { type: String, default: '' },
		query: { type: String, default: '' },
		loading: { type: Boolean, default: false },
	},
	emits: ['select', 'update:query'],
	data() {
		return { mdiAlertOutline, mdiCheckboxBlankOutline, mdiCheckboxMarkedOutline, mdiMagnify, mdiNoteTextOutline }
	},
	methods: { t, formatDate },
}
</script>

<style scoped>
.note-list { display: flex; flex-direction: column; height: 100%; }
.note-list__search { padding: 8px 8px 4px 52px; }
.note-list__items { overflow-y: auto; flex: 1; padding: 0 4px 8px; }
.note-list__loading { margin-top: 40px; }
</style>
