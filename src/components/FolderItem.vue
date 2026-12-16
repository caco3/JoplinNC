<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<template>
	<NcAppNavigationItem :name="folder.title"
		:active="selected === folder.id"
		:allow-collapse="children.length > 0"
		:open="open"
		@update:open="open = $event"
		@click.prevent="$emit('select', folder.id)">
		<template #icon>
			<span v-if="folder.icon" class="folder-emoji">{{ folder.icon }}</span>
			<NcIconSvgWrapper v-else :path="mdiFolderOutline" />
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
				@select="$emit('select', $event)" />
		</template>
	</NcAppNavigationItem>
</template>

<script>
import { mdiFolderOutline } from '@mdi/js'
import NcAppNavigationItem from '@nextcloud/vue/components/NcAppNavigationItem'
import NcCounterBubble from '@nextcloud/vue/components/NcCounterBubble'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'

export default {
	name: 'FolderItem',
	components: { NcAppNavigationItem, NcCounterBubble, NcIconSvgWrapper },
	props: {
		folder: { type: Object, required: true },
		all: { type: Array, required: true },
		selected: { type: String, default: '' },
		/** Ids of notebooks that must be expanded (ancestors of the selection). */
		expand: { type: Set, default: () => new Set() },
	},
	emits: ['select'],
	data() {
		return { open: this.expand.has(this.folder.id), mdiFolderOutline }
	},
	watch: {
		expand(ids) {
			if (ids.has(this.folder.id)) this.open = true
		},
	},
	computed: {
		children() {
			return this.all.filter((f) => f.parentId === this.folder.id)
		},
	},
}
</script>

<style scoped>
.folder-emoji { font-size: 16px; width: 20px; text-align: center; }
</style>
