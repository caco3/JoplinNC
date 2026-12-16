<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<template>
	<div class="note-view">
		<NcLoadingIcon v-if="loading && !note" class="note-view__loading" />
		<NcEmptyContent v-else-if="error && !note" :name="t('The note could not be loaded')" :description="error">
			<template #icon>
				<NcIconSvgWrapper :path="mdiAlertCircleOutline" />
			</template>
		</NcEmptyContent>
		<NcEmptyContent v-else-if="!note" :name="t('No note selected')">
			<template #icon>
				<NcIconSvgWrapper :path="mdiNoteTextOutline" />
			</template>
		</NcEmptyContent>
		<template v-else>
			<header class="note-view__header">
				<h2 class="note-view__title" :class="{ 'note-view__title--done': note.isTodo && note.todoCompleted }">
					<NcIconSvgWrapper v-if="note.isTodo"
						inline
						:path="note.todoCompleted ? mdiCheckboxMarkedOutline : mdiCheckboxBlankOutline" />
					{{ note.title || t('Untitled') }}
				</h2>
				<div class="note-view__meta">
					<a v-if="folderTitle"
						href="#"
						class="note-view__folder"
						@click.prevent="$emit('select-folder', note.parentId)">
						<NcIconSvgWrapper :path="mdiFolderOutline" :size="16" inline />{{ folderTitle }}
					</a>
					<span :title="t('Created {date}', { date: formatDateTime(note.createdTime) })">
						{{ t('Updated {date}', { date: formatDateTime(note.updatedTime) }) }}
					</span>
					<span v-if="note.isTodo && note.todoDue"
						class="note-view__due"
						:class="{ 'note-view__due--overdue': isOverdue(note) }">
						<NcIconSvgWrapper :path="mdiAlarm" :size="16" inline />
						{{ t('Due {date}', { date: formatDateTime(note.todoDue) }) }}
					</span>
					<span v-if="note.isTodo && note.todoCompleted">
						{{ t('Completed {date}', { date: formatDateTime(note.todoCompleted) }) }}
					</span>
					<span v-if="note.author">{{ t('Author: {author}', { author: note.author }) }}</span>
					<a v-if="safeSourceUrl"
						:href="safeSourceUrl"
						target="_blank"
						rel="noopener noreferrer"
						class="note-view__source"
						:title="note.sourceUrl">
						<NcIconSvgWrapper :path="mdiOpenInNew" :size="16" inline />{{ sourceHost }}
					</a>
					<a v-if="note.latitude || note.longitude"
						:href="mapUrl"
						target="_blank"
						rel="noopener noreferrer"
						class="note-view__source">
						<NcIconSvgWrapper :path="mdiMapMarkerOutline" :size="16" inline />{{ t('Location') }}
					</a>
				</div>
				<div v-if="note.tags.length" class="note-view__tags">
					<button v-for="tag in note.tags"
						:key="tag.id"
						type="button"
						class="note-view__tag"
						@click="$emit('select-tag', tag.id)">
						<NcIconSvgWrapper :path="mdiTagOutline" :size="14" inline />{{ tag.title }}
					</button>
				</div>
				<NcNoteCard v-if="note.deletedTime"
					type="info"
					:text="t('This note is in the trash since {date}.', { date: formatDateTime(note.deletedTime) })" />
				<NcNoteCard v-if="note.isConflict" type="warning" :text="t('This is a conflict copy created by Joplin.')" />
				<div v-if="attachments.length" class="note-view__attachments">
					<button type="button"
						class="note-view__attachments-toggle"
						:aria-expanded="showAttachments ? 'true' : 'false'"
						@click="showAttachments = !showAttachments">
						<NcIconSvgWrapper :path="showAttachments ? mdiChevronDown : mdiChevronRight" :size="16" inline />
						<NcIconSvgWrapper :path="mdiPaperclip" :size="16" inline />
						{{ n('{n} attachment', '{n} attachments', attachments.length) }}
					</button>
					<ul v-if="showAttachments" class="note-view__attachment-list">
						<li v-for="res in attachments" :key="res.id">
							<a :href="resourceUrl(res.id)" target="_blank" rel="noopener">
								<NcIconSvgWrapper :path="attachmentIcon(res.mime)" :size="16" inline />
								{{ res.title || res.id }}
							</a>
							<span class="note-view__attachment-size">{{ formatSize(res.size) }}</span>
							<a :href="resourceUrl(res.id, true)"
								class="note-view__attachment-download"
								:title="t('Download')"
								:aria-label="t('Download {name}', { name: res.title || res.id })">
								<NcIconSvgWrapper :path="mdiDownload" :size="16" inline />
							</a>
						</li>
					</ul>
				</div>
			</header>
			<div v-if="rendering && !html" class="note-view__loading">
				<NcLoadingIcon />
			</div>
			<iframe v-else
				ref="frame"
				class="note-view__frame"
				sandbox="allow-same-origin allow-popups allow-popups-to-escape-sandbox"
				:srcdoc="html"
				:title="note.title"
				@load="onFrameLoad" />
		</template>
	</div>
</template>

<script>
import {
	mdiAlarm, mdiAlertCircleOutline, mdiCheckboxBlankOutline, mdiCheckboxMarkedOutline, mdiChevronDown,
	mdiChevronRight, mdiDownload, mdiFileDocumentOutline, mdiFileImageOutline, mdiFileMusicOutline,
	mdiFileOutline, mdiFilePdfBox, mdiFileVideoOutline, mdiFolderOutline, mdiMapMarkerOutline, mdiNoteTextOutline,
	mdiOpenInNew, mdiPaperclip, mdiTagOutline,
} from '@mdi/js'
import { translatePlural } from '@nextcloud/l10n'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { resourceUrl } from '../api.js'
import { formatDateTime, formatSize, isOverdue, t } from '../util.js'

/** Joplin's renderer is large; it is loaded on first use so the app opens quickly. */
let rendererPromise = null
const loadRenderer = () => {
	rendererPromise ??= import('../renderer.js')
	return rendererPromise
}

export default {
	name: 'NoteView',
	components: { NcEmptyContent, NcIconSvgWrapper, NcLoadingIcon, NcNoteCard },
	props: {
		note: { type: Object, default: null },
		error: { type: String, default: '' },
		folderTitle: { type: String, default: '' },
		loading: { type: Boolean, default: false },
		/** Search words to highlight in the note. */
		highlight: { type: String, default: '' },
	},
	emits: ['open-note', 'select-tag', 'select-folder'],
	data() {
		return {
			html: '',
			rendering: false,
			renderedId: '',
			showAttachments: false,
			mdiAlarm, mdiAlertCircleOutline, mdiCheckboxBlankOutline, mdiCheckboxMarkedOutline, mdiChevronDown,
			mdiChevronRight, mdiDownload, mdiFolderOutline, mdiMapMarkerOutline, mdiNoteTextOutline, mdiOpenInNew,
			mdiPaperclip, mdiTagOutline,
		}
	},
	computed: {
		attachments() {
			return Object.values(this.note?.resources || {})
		},
		safeSourceUrl() {
			const url = this.note?.sourceUrl || ''
			return /^https?:\/\//i.test(url) ? url : ''
		},
		sourceHost() {
			try {
				return new URL(this.safeSourceUrl).host
			} catch (e) {
				return this.safeSourceUrl
			}
		},
		mapUrl() {
			const { latitude: lat, longitude: lon } = this.note
			return `https://www.openstreetmap.org/?mlat=${lat}&mlon=${lon}#map=15/${lat}/${lon}`
		},
	},
	watch: {
		note: {
			immediate: true,
			handler(note, old) {
				if (note?.id !== old?.id) this.showAttachments = false
				this.render(note)
			},
		},
		highlight() {
			this.applyHighlight()
		},
	},
	methods: {
		t,
		n: (singular, plural, count) => translatePlural('joplinnc', singular, plural, count, { n: count }),
		formatDateTime,
		formatSize,
		isOverdue,
		resourceUrl,
		async render(note) {
			if (!note) {
				this.html = ''
				this.renderedId = ''
				return
			}
			// Keep showing the previous note while the next one renders, except on the first load.
			this.rendering = true
			try {
				const { nextcloudTheme, renderNote } = await loadRenderer()
				const html = await renderNote(note, nextcloudTheme())
				if (this.note?.id !== note.id) return
				this.html = html
			} catch (e) {
				console.error('JoplinNC: rendering failed', e)
				const pre = document.createElement('pre')
				pre.style.whiteSpace = 'pre-wrap'
				pre.textContent = note.body
				this.html = '<!DOCTYPE html><html><body style="font-family:sans-serif;padding:0 20px">'
					+ pre.outerHTML + '</body></html>'
			} finally {
				this.renderedId = note.id
				this.rendering = false
			}
		},
		attachmentIcon(mime = '') {
			if (mime.startsWith('image/')) return mdiFileImageOutline
			if (mime.startsWith('audio/')) return mdiFileMusicOutline
			if (mime.startsWith('video/')) return mdiFileVideoOutline
			if (mime === 'application/pdf') return mdiFilePdfBox
			if (mime.startsWith('text/') || mime.includes('document')) return mdiFileDocumentOutline
			return mdiFileOutline
		},
		onFrameLoad() {
			const doc = this.$refs.frame?.contentDocument
			if (!doc) return
			doc.addEventListener('click', (event) => this.onClick(event))
			this.applyHighlight()
		},
		/** Marks the search words in the rendered note and scrolls to the first match. */
		applyHighlight() {
			const doc = this.$refs.frame?.contentDocument
			const root = doc?.getElementById('rendered-md')
			if (!root) return
			for (const mark of root.querySelectorAll('mark.joplinnc-hit')) {
				mark.replaceWith(doc.createTextNode(mark.textContent))
			}
			root.normalize()
			const words = this.highlight.trim().split(/\s+/).filter(Boolean)
				.map((w) => w.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'))
			if (!words.length) return
			const re = new RegExp(words.join('|'), 'gi')
			const walker = doc.createTreeWalker(root, NodeFilter.SHOW_TEXT, {
				acceptNode: (node) => node.parentElement.closest('script, style, .joplin-source')
					? NodeFilter.FILTER_REJECT
					: NodeFilter.FILTER_ACCEPT,
			})
			const nodes = []
			while (walker.nextNode()) nodes.push(walker.currentNode)
			let first = null
			for (const node of nodes) {
				const text = node.nodeValue
				re.lastIndex = 0
				if (!re.test(text)) continue
				const frag = doc.createDocumentFragment()
				let last = 0
				text.replace(re, (match, offset) => {
					frag.append(text.slice(last, offset))
					const mark = doc.createElement('mark')
					mark.className = 'joplinnc-hit'
					mark.textContent = match
					frag.append(mark)
					first ??= mark
					last = offset + match.length
					return match
				})
				frag.append(text.slice(last))
				node.replaceWith(frag)
			}
			first?.scrollIntoView({ block: 'center' })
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
.note-view__loading { margin-top: 40px; display: flex; justify-content: center; }
.note-view__header { padding: 12px 20px 8px 20px; border-bottom: 1px solid var(--color-border); display: flex; flex-direction: column; gap: 4px; }
.note-view__title { margin: 0; font-size: 22px; display: flex; align-items: center; gap: 6px; }
.note-view__title--done { text-decoration: line-through; color: var(--color-text-maxcontrast); }
.note-view__meta { color: var(--color-text-maxcontrast); display: flex; flex-wrap: wrap; column-gap: 14px; row-gap: 2px; align-items: center; }
.note-view__meta a { color: var(--color-text-maxcontrast); }
.note-view__meta a:hover, .note-view__meta a:focus-visible { color: var(--color-main-text); text-decoration: underline; }
.note-view__folder, .note-view__source, .note-view__due { display: inline-flex; align-items: center; gap: 3px; }
.note-view__due--overdue { color: var(--color-error-text, var(--color-error)); font-weight: bold; }
.note-view__tags { display: flex; flex-wrap: wrap; gap: 4px; }
.note-view__tag {
	display: inline-flex; align-items: center; gap: 3px; margin: 0; min-height: 0; padding: 0 8px;
	border: 0; border-radius: var(--border-radius-pill); background: var(--color-background-dark);
	color: var(--color-main-text); font-weight: normal; font-size: 13px; line-height: 22px; cursor: pointer;
}
.note-view__tag:hover, .note-view__tag:focus-visible { background: var(--color-background-darker); }
.note-view__attachments-toggle {
	display: inline-flex; align-items: center; gap: 3px; margin: 0; padding: 0 4px 0 0; min-height: 0;
	border: 0; background: none; color: var(--color-text-maxcontrast); font-weight: normal; cursor: pointer;
}
.note-view__attachments-toggle:hover, .note-view__attachments-toggle:focus-visible { color: var(--color-main-text); }
.note-view__attachment-list { margin: 2px 0 0 20px; max-height: 30vh; overflow-y: auto; }
.note-view__attachment-list li { display: flex; align-items: center; gap: 8px; line-height: 26px; }
.note-view__attachment-list a { display: inline-flex; align-items: center; gap: 4px; }
.note-view__attachment-list a:hover, .note-view__attachment-list a:focus-visible { text-decoration: underline; }
.note-view__attachment-size { color: var(--color-text-maxcontrast); font-size: 13px; }
.note-view__attachment-download { color: var(--color-text-maxcontrast); }
.note-view__frame { flex: 1; width: 100%; border: 0; min-height: 0; background: var(--color-main-background); }
</style>
