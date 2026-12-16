<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<template>
	<div class="note-view">
		<NcLoadingIcon v-if="loading && !note" class="note-view__loading" />
		<NcEmptyContent v-else-if="!note" :name="t('No note selected')">
			<template #icon>
				<NcIconSvgWrapper :path="mdiNoteTextOutline" />
			</template>
		</NcEmptyContent>
		<template v-else>
			<header class="note-view__header">
				<h2 class="note-view__title">
					<NcIconSvgWrapper v-if="note.isTodo"
						inline
						:path="note.todoCompleted ? mdiCheckboxMarkedOutline : mdiCheckboxBlankOutline" />
					{{ note.title || t('Untitled') }}
				</h2>
				<div class="note-view__meta">
					<span v-if="folderTitle">{{ folderTitle }} · </span>
					<span>{{ t('Updated {date}', { date: formatDateTime(note.updatedTime) }) }}</span>
					<span v-for="tag in note.tags" :key="tag.id" class="note-view__tag">{{ tag.title }}</span>
				</div>
				<NcNoteCard v-if="note.isConflict" type="warning" :text="t('This is a conflict copy created by Joplin.')" />
			</header>
			<iframe ref="frame"
				class="note-view__frame"
				sandbox="allow-same-origin allow-popups allow-popups-to-escape-sandbox"
				:srcdoc="html"
				:title="note.title"
				@load="onFrameLoad" />
		</template>
	</div>
</template>

<script>
import { mdiCheckboxBlankOutline, mdiCheckboxMarkedOutline, mdiNoteTextOutline } from '@mdi/js'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { resourceUrl } from '../api.js'
import { nextcloudTheme, renderNote } from '../renderer.js'
import { formatDateTime, t } from '../util.js'

export default {
	name: 'NoteView',
	components: { NcEmptyContent, NcIconSvgWrapper, NcLoadingIcon, NcNoteCard },
	props: {
		note: { type: Object, default: null },
		folderTitle: { type: String, default: '' },
		loading: { type: Boolean, default: false },
	},
	emits: ['open-note'],
	data() {
		return { html: '', mdiCheckboxBlankOutline, mdiCheckboxMarkedOutline, mdiNoteTextOutline }
	},
	watch: {
		note: {
			immediate: true,
			async handler(note) {
				if (!note) {
					this.html = ''
					return
				}
				try {
					this.html = await renderNote(note, nextcloudTheme())
				} catch (e) {
					console.error('JoplinNC: rendering failed', e)
					const pre = document.createElement('pre')
					pre.textContent = note.body
					this.html = '<!DOCTYPE html><html><body style="font-family:sans-serif;padding:0 20px">'
						+ pre.outerHTML + '</body></html>'
				}
			},
		},
	},
	methods: {
		t,
		formatDateTime,
		onFrameLoad() {
			const doc = this.$refs.frame?.contentDocument
			if (!doc) return
			doc.addEventListener('click', (event) => this.onClick(event))
		},
		onClick(event) {
			const target = event.target.closest('[data-resource-id], a[href]')
			if (!target) return
			const id = target.getAttribute('data-resource-id')
			if (id) {
				event.preventDefault()
				if (this.note.resources[id]) {
					window.open(resourceUrl(id), '_blank', 'noopener')
				} else {
					this.$emit('open-note', id)
				}
				return
			}
			const href = target.getAttribute('href') || ''
			if (href.startsWith('#')) {
				event.preventDefault()
				const anchor = target.ownerDocument.getElementById(decodeURIComponent(href.slice(1)))
				anchor?.scrollIntoView()
				return
			}
			if (/^(https?|mailto):/i.test(href)) {
				event.preventDefault()
				window.open(href, '_blank', 'noopener,noreferrer')
				return
			}
			event.preventDefault()
		},
	},
}
</script>

<style scoped>
.note-view { display: flex; flex-direction: column; height: 100%; min-height: 0; }
.note-view__loading { margin-top: 40px; }
.note-view__header { padding: 12px 20px 8px 20px; border-bottom: 1px solid var(--color-border); }
.note-view__title { margin: 0 0 4px; font-size: 22px; display: flex; align-items: center; gap: 6px; }
.note-view__meta { color: var(--color-text-maxcontrast); display: flex; flex-wrap: wrap; gap: 6px; align-items: center; }
.note-view__tag { background: var(--color-background-dark); border-radius: var(--border-radius-pill); padding: 0 8px; color: var(--color-main-text); }
.note-view__frame { flex: 1; width: 100%; border: 0; min-height: 0; background: var(--color-main-background); }
</style>
