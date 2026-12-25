<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<template>
	<NcAppNavigationItem :name="folder.title"
		:active="selected === folder.id"
		:allow-collapse="children.length > 0"
		:open="open"
		:editable="true"
		:edit-label="t('Rename notebook')"
		@update:name="$emit('rename', folder.id, $event)"
		@update:open="open = $event"
		@click.prevent="$emit('select', folder.id)">
		<template #icon>
			<span v-if="folder.icon" class="folder-emoji">{{ folder.icon }}</span>
			<NcIconSvgWrapper v-else :path="mdiFolderOutline" />
		</template>
		<template #actions>
			<NcActionButton :close-after-click="true" @click="$emit('create', folder.id)">
				<template #icon>
					<NcIconSvgWrapper :path="mdiFolderPlusOutline" />
				</template>
				{{ t('New sub-notebook') }}
			</NcActionButton>
			<NcActionButton :close-after-click="true" @click="$emit('move', folder.id)">
				<template #icon>
					<NcIconSvgWrapper :path="mdiFolderMoveOutline" />
				</template>
				{{ t('Move notebook') }}
			</NcActionButton>
			<NcActionButton :close-after-click="true" @click="$emit('export', folder.id)">
				<template #icon>
					<NcIconSvgWrapper :path="mdiExportVariant" />
				</template>
				{{ t('Export') }}
			</NcActionButton>
			<NcActionButton :close-after-click="true" @click="$emit('trash', folder.id)">
				<template #icon>
					<NcIconSvgWrapper :path="mdiDeleteOutline" />
				</template>
				{{ t('Move to trash') }}
			</NcActionButton>
		</template>
		<template #counter>
			<NcCounterBubble v-if="folder.noteCount" :count="folder.noteCount" />
		</template>
		<template v-if="children.length">
			<FolderItem v-for="child in children"
				:key="child.id"
				:folder="child"
				:all="all"
				:selected="selected"
				:expand="expand"
				@select="$emit('select', $event)"
				@rename="(id, name) => $emit('rename', id, name)"
				@create="$emit('create', $event)"
				@move="$emit('move', $event)"
				@export="$emit('export', $event)"
				@trash="$emit('trash', $event)" />
		</template>
	</NcAppNavigationItem>
</template>

<script>
import { mdiDeleteOutline, mdiExportVariant, mdiFolderMoveOutline, mdiFolderOutline, mdiFolderPlusOutline } from '@mdi/js'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcAppNavigationItem from '@nextcloud/vue/components/NcAppNavigationItem'
import NcCounterBubble from '@nextcloud/vue/components/NcCounterBubble'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import { t } from '../util.js'

export default {
	name: 'FolderItem',
	components: { NcActionButton, NcAppNavigationItem, NcCounterBubble, NcIconSvgWrapper },
	props: {
		folder: { type: Object, required: true },
		all: { type: Array, required: true },
		selected: { type: String, default: '' },
		/** Ids of notebooks that must be expanded (ancestors of the selection). */
		expand: { type: Set, default: () => new Set() },
	},
	emits: ['select', 'rename', 'create', 'move', 'export', 'trash'],
	data() {
		return { open: this.expand.has(this.folder.id), mdiDeleteOutline, mdiExportVariant, mdiFolderMoveOutline, mdiFolderOutline, mdiFolderPlusOutline }
	},
	computed: {
		children() {
			return this.all.filter((f) => f.parentId === this.folder.id)
		},
	},
	watch: {
		expand(ids) {
			if (ids.has(this.folder.id)) this.open = true
		},
	},
	methods: { t },
}
</script>

<style scoped>
.folder-emoji { font-size: 16px; width: 20px; text-align: center; }
</style>
