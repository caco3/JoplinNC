<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<template>
	<NcDialog :name="t('Link to note')"
		size="normal"
		:open="true"
		@update:open="$event || $emit('close')">
		<div class="note-link">
			<NcTextField ref="search"
				v-model="query"
				:label="t('Search notes')"
				:show-trailing-button="query !== ''"
				@trailing-button-click="query = ''"
				@keydown.down.prevent="move(1)"
				@keydown.up.prevent="move(-1)"
				@keydown.enter.prevent="pick(results[active])" />
			<NcLoadingIcon v-if="loading && !results.length" class="note-link__loading" />
			<p v-else-if="!results.length" class="note-link__empty">
				{{ t('No notes found') }}
			</p>
			<ul ref="list"
				class="note-link__list"
				role="listbox"
				:aria-label="t('Notes')">
				<li v-for="(note, i) in results"
					:key="note.id"
					role="option"
					:aria-selected="i === active ? 'true' : 'false'"
					:class="{ 'note-link__item--active': i === active }"
					class="note-link__item"
					@mouseenter="active = i"
					@click="pick(note)">
					<NcIconSvgWrapper :path="mdiNoteTextOutline" :size="16" inline />
					<span class="note-link__title">{{ note.title || t('Untitled') }}</span>
				</li>
			</ul>
		</div>
	</NcDialog>
</template>

<script>
import { mdiNoteTextOutline } from '@mdi/js'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { api } from '../api.js'
import { t } from '../util.js'

const MAX_RESULTS = 50

/** Lets the user pick a note to link to; emits 'pick' with { id, title }. */
export default {
	name: 'NoteLinkDialog',
	components: { NcDialog, NcIconSvgWrapper, NcLoadingIcon, NcTextField },
	props: {
		/** The note being edited, left out of the results. */
		excludeId: { type: String, default: '' },
	},
	emits: ['pick', 'close'],
	data() {
		return { query: '', results: [], active: 0, loading: false, timer: null, seq: 0, mdiNoteTextOutline }
	},
	watch: {
		query() {
			clearTimeout(this.timer)
			this.timer = setTimeout(this.search, 250)
		},
	},
	mounted() {
		this.search()
		this.$nextTick(() => this.$refs.search?.focus?.())
	},
	beforeUnmount() {
		clearTimeout(this.timer)
	},
	methods: {
		t,
		async search() {
			const seq = ++this.seq
			this.loading = true
			try {
				// One more than shown: the note being edited may be among them.
				const params = { sort: 'updated', limit: MAX_RESULTS + 1 }
				if (this.query.trim()) params.q = this.query.trim()
				const notes = (await api.notes(params)).notes || []
				if (seq !== this.seq) return
				this.results = notes.filter((n) => n.id !== this.excludeId).slice(0, MAX_RESULTS)
				this.active = 0
			} catch {
				if (seq === this.seq) this.results = []
			} finally {
				if (seq === this.seq) this.loading = false
			}
		},
		move(step) {
			if (!this.results.length) return
			this.active = (this.active + step + this.results.length) % this.results.length
			this.$nextTick(() => this.$refs.list?.querySelector('.note-link__item--active')?.scrollIntoView?.({ block: 'nearest' }))
		},
		pick(note) {
			if (note) this.$emit('pick', { id: note.id, title: note.title })
		},
	},
}
</script>

<style scoped>
.note-link { display: flex; flex-direction: column; gap: 8px; padding-bottom: 12px; min-height: 40vh; }
.note-link__loading { margin: 24px auto; }
.note-link__empty { color: var(--color-text-maxcontrast); margin: 16px 4px; }
.note-link__list { max-height: 50vh; overflow-y: auto; margin: 0; padding: 0; }
.note-link__item {
	display: flex; align-items: center; gap: 8px; padding: 0 8px; line-height: 36px;
	border-radius: var(--border-radius-element, 8px); cursor: pointer;
}
.note-link__item--active { background: var(--color-background-hover); }
.note-link__title { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
</style>
