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
		<!-- App.vue flushes the editor through this ref. -->
		<!-- eslint-disable vue/no-unused-refs -->
		<NoteEditor v-else-if="editing"
			ref="editor"
			:key="note.id"
			:note="note"
			@saved="$emit('saved', $event)"
			@conflict="$emit('conflict', $event)"
			@deleted="$emit('deleted')"
			@done="$emit('done-editing')" />
		<!-- eslint-enable vue/no-unused-refs -->
		<template v-else>
			<header class="note-view__header">
				<div class="note-view__titlebar">
					<h2 class="note-view__title" :class="{ 'note-view__title--done': note.isTodo && note.todoCompleted }">
						<button v-if="note.isTodo"
							type="button"
							class="note-view__todo"
							:disabled="readonly || busy"
							:aria-label="note.todoCompleted ? t('Mark as not completed') : t('Mark as completed')"
							@click="$emit('update', { todoCompleted: !note.todoCompleted })">
							<NcIconSvgWrapper :path="note.todoCompleted ? mdiCheckboxMarkedOutline : mdiCheckboxBlankOutline" />
						</button>
						{{ note.title || t('Untitled') }}
					</h2>
					<NcLoadingIcon v-if="busy" :size="20" />
					<NcButton v-if="!readonly && !note.isLocked"
						variant="secondary"
						:disabled="busy"
						@click="$emit('edit')">
						<template #icon>
							<NcIconSvgWrapper :path="mdiPencilOutline" />
						</template>
						{{ t('Edit') }}
					</NcButton>
					<NcActions :disabled="busy" :aria-label="t('Note actions')">
						<template v-if="!note.deletedTime && !sharedInClear">
							<NcActionButton :close-after-click="true" @click="$emit('update', { isTodo: !note.isTodo })">
								<template #icon>
									<NcIconSvgWrapper :path="note.isTodo ? mdiNoteTextOutline : mdiCheckboxMarkedOutline" />
								</template>
								{{ note.isTodo ? t('Convert to note') : t('Convert to to-do') }}
							</NcActionButton>
							<NcActionInput v-if="note.isTodo"
								type="datetime-local"
								:model-value="dueDraft"
								:label="t('Due date')"
								@update:model-value="dueDraft = $event"
								@submit="setDue">
								<template #icon>
									<NcIconSvgWrapper :path="mdiAlarm" />
								</template>
							</NcActionInput>
							<NcActionButton v-if="note.isTodo && note.todoDue" :close-after-click="true" @click="$emit('update', { todoDue: 0 })">
								<template #icon>
									<NcIconSvgWrapper :path="mdiAlarmOff" />
								</template>
								{{ t('Remove due date') }}
							</NcActionButton>
							<NcActionButton :close-after-click="true" @click="$emit('move')">
								<template #icon>
									<NcIconSvgWrapper :path="mdiFolderMoveOutline" />
								</template>
								{{ t('Move to notebook') }}
							</NcActionButton>
							<NcActionButton v-if="!note.isLocked" :close-after-click="true" @click="$emit('duplicate')">
								<template #icon>
									<NcIconSvgWrapper :path="mdiContentDuplicate" />
								</template>
								{{ t('Duplicate') }}
							</NcActionButton>
							<NcActionButton :close-after-click="true" @click="$emit('trash')">
								<template #icon>
									<NcIconSvgWrapper :path="mdiDeleteOutline" />
								</template>
								{{ t('Move to trash') }}
							</NcActionButton>
						</template>
						<template v-else-if="note.deletedTime">
							<NcActionButton :close-after-click="true" @click="$emit('restore')">
								<template #icon>
									<NcIconSvgWrapper :path="mdiDeleteRestore" />
								</template>
								{{ t('Restore') }}
							</NcActionButton>
							<NcActionButton :close-after-click="true" @click="$emit('delete')">
								<template #icon>
									<NcIconSvgWrapper :path="mdiDeleteForeverOutline" />
								</template>
								{{ t('Delete permanently') }}
							</NcActionButton>
						</template>
						<NcActionButton v-if="!note.isLocked" :close-after-click="true" @click="showHistory = true">
							<template #icon>
								<NcIconSvgWrapper :path="mdiHistory" />
							</template>
							{{ t('Note history') }}
						</NcActionButton>
						<NcActionButton v-if="!note.isLocked" :close-after-click="true" @click="print">
							<template #icon>
								<NcIconSvgWrapper :path="mdiPrinterOutline" />
							</template>
							{{ t('Print or save as PDF') }}
						</NcActionButton>
						<NcActionButton v-if="!note.deletedTime && !note.isConflict" :close-after-click="true" @click="$emit('export')">
							<template #icon>
								<NcIconSvgWrapper :path="mdiExportVariant" />
							</template>
							{{ t('Export') }}
						</NcActionButton>
						<NcActionLink :href="noteLink" :close-after-click="true" target="_blank">
							<template #icon>
								<NcIconSvgWrapper :path="mdiOpenInNew" />
							</template>
							{{ t('Open in new tab') }}
						</NcActionLink>
					</NcActions>
				</div>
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
				<div v-if="note.tags.length || !readonly" class="note-view__tags">
					<span v-for="tag in note.tags" :key="tag.id" class="note-view__tag">
						<button type="button" class="note-view__tag-name" @click="$emit('select-tag', tag.id)">
							<NcIconSvgWrapper :path="mdiTagOutline" :size="14" inline />{{ tag.title }}
						</button>
						<button v-if="!readonly"
							type="button"
							class="note-view__tag-remove"
							:disabled="busy"
							:aria-label="t('Remove tag {tag}', { tag: tag.title })"
							:title="t('Remove tag')"
							@click="$emit('remove-tag', tag.id)">
							<NcIconSvgWrapper :path="mdiClose" :size="14" />
						</button>
					</span>
					<form v-if="!readonly && addingTag" class="note-view__tag-form" @submit.prevent="submitTag">
						<input ref="tagInput"
							v-model="newTag"
							class="note-view__tag-input"
							:list="'joplinnc-tags-' + note.id"
							:placeholder="t('Tag name')"
							:aria-label="t('Tag name')"
							@keydown.esc="addingTag = false"
							@blur="submitTag">
						<datalist :id="'joplinnc-tags-' + note.id">
							<option v-for="tag in tagSuggestions" :key="tag.id" :value="tag.title" />
						</datalist>
					</form>
					<button v-else-if="!readonly"
						type="button"
						class="note-view__tag note-view__tag--add"
						:disabled="busy"
						@click="startAddTag">
						<NcIconSvgWrapper :path="mdiTagPlusOutline" :size="14" inline />{{ t('Add tag') }}
					</button>
				</div>
				<NcNoteCard v-if="note.deletedTime"
					type="info"
					:text="t('This note is in the trash since {date}.', { date: formatDateTime(note.deletedTime) })" />
				<NcNoteCard v-if="note.isLocked"
					type="info"
					:text="t('This note is locked. Open it in a Joplin app to read or change it.')" />
				<NcNoteCard v-if="note.isConflict" type="warning">
					<p>{{ t('This is a conflict copy: the note was changed in two places at the same time, and this version could not be saved over the other one.') }}</p>
					<p>{{ t('Compare it with the original, copy what you need, then move this copy to the trash. Or move it to a notebook to keep it as a note of its own.') }}</p>
					<NcButton v-if="note.conflictOriginalId" variant="secondary" @click="$emit('open-note', note.conflictOriginalId)">
						{{ t('Open original note') }}
					</NcButton>
				</NcNoteCard>
				<NcNoteCard v-if="sharedInClear"
					type="info"
					:text="t('This note is published or shared without encryption. Change it in a Joplin app, so that others can still read it.')" />
				<NcNoteCard v-if="message" :type="message.type" :text="message.text" />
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
				<div v-if="backlinks.length" class="note-view__attachments note-view__backlinks">
					<button type="button"
						class="note-view__attachments-toggle"
						:aria-expanded="showBacklinks ? 'true' : 'false'"
						@click="showBacklinks = !showBacklinks">
						<NcIconSvgWrapper :path="showBacklinks ? mdiChevronDown : mdiChevronRight" :size="16" inline />
						<NcIconSvgWrapper :path="mdiLinkVariant" :size="16" inline />
						{{ n('Linked from {n} note', 'Linked from {n} notes', backlinks.length) }}
					</button>
					<ul v-if="showBacklinks" class="note-view__attachment-list">
						<li v-for="link in backlinks" :key="link.id">
							<a href="#" @click.prevent="$emit('open-note', link.id)">
								<NcIconSvgWrapper :path="mdiNoteTextOutline" :size="16" inline />
								{{ link.title || t('Untitled') }}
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
		<DiagramDialog v-if="diagram"
			:data="diagram.data"
			:save="saveDiagram"
			@close="diagram = null" />
		<HistoryDialog v-if="showHistory && note"
			:note="note"
			:readonly="readonly || busy"
			@restore="restoreVersion"
			@close="showHistory = false" />
	</div>
</template>

<script>
import {
	mdiAlarm, mdiAlarmOff, mdiAlertCircleOutline, mdiCheckboxBlankOutline, mdiCheckboxMarkedOutline, mdiChevronDown,
	mdiChevronRight, mdiClose, mdiContentDuplicate, mdiDeleteForeverOutline, mdiDeleteOutline, mdiDeleteRestore,
	mdiDownload, mdiExportVariant, mdiFileDocumentOutline, mdiFileImageOutline, mdiFileMusicOutline, mdiFileOutline,
	mdiFilePdfBox, mdiFileVideoOutline, mdiFolderMoveOutline, mdiFolderOutline, mdiHistory, mdiLinkVariant,
	mdiMapMarkerOutline, mdiNoteTextOutline, mdiOpenInNew, mdiPaperclip, mdiPencilOutline, mdiPrinterOutline,
	mdiTagOutline, mdiTagPlusOutline,
} from '@mdi/js'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActionInput from '@nextcloud/vue/components/NcActionInput'
import NcActionLink from '@nextcloud/vue/components/NcActionLink'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import DiagramDialog from './DiagramDialog.vue'
import HistoryDialog from './HistoryDialog.vue'
import NoteEditor from './NoteEditor.vue'
import { resourceUrl } from '../api.js'
import { clickedDiagramId, drawioUrl, loadDiagram, markDiagrams, replaceDiagram, saveDiagram } from '../drawio.js'
import { printNote } from '../print.js'
import { formatDateTime, formatSize, isOverdue, ITEM_ID_RE, n, t, toggleTask } from '../util.js'

/** Milliseconds without a change in the search before its words are marked. */
const HIGHLIGHT_DELAY = 250

/** Joplin's renderer is large; it is loaded on first use so the app opens quickly. */
let rendererPromise = null
const loadRenderer = () => {
	rendererPromise ??= import('../renderer.js')
	return rendererPromise
}

export default {
	name: 'NoteView',
	components: {
		NcActionButton, NcActionInput, NcActionLink, NcActions, NcButton, NcEmptyContent, NcIconSvgWrapper,
		NcLoadingIcon, NcNoteCard, NoteEditor, DiagramDialog, HistoryDialog,
	},
	props: {
		note: { type: Object, default: null },
		error: { type: String, default: '' },
		folderTitle: { type: String, default: '' },
		loading: { type: Boolean, default: false },
		/** Search words to highlight in the note. */
		highlight: { type: Array, default: () => [] },
		editing: { type: Boolean, default: false },
		/** End-to-end encryption is used. */
		encrypted: { type: Boolean, default: false },
		/** A change is being written to Joplin Server. */
		busy: { type: Boolean, default: false },
		/** Result of the last change: { type: 'error' | 'warning' | 'success', text } */
		message: { type: Object, default: null },
		/** Saves changes to the note; resolves when saved, rejects with the error (see App.saveNoteChanges). */
		saveChanges: { type: Function, required: true },
		noteLink: { type: String, default: '#' },
		/** All tags, for suggestions when adding one. */
		allTags: { type: Array, default: () => [] },
	},
	emits: ['open-note', 'select-tag', 'select-folder', 'edit', 'done-editing', 'saved', 'conflict', 'deleted',
		'update', 'move', 'duplicate', 'export', 'trash', 'restore', 'delete', 'add-tag', 'remove-tag'],
	data() {
		return {
			html: '',
			rendering: false,
			renderedId: '',
			showAttachments: false,
			showBacklinks: false,
			showHistory: false,
			mdiHistory,
			mdiLinkVariant,
			dueDraft: null,
			mdiAlarm, mdiAlertCircleOutline, mdiCheckboxBlankOutline, mdiCheckboxMarkedOutline, mdiChevronDown,
			mdiChevronRight, mdiDownload, mdiFolderOutline, mdiMapMarkerOutline, mdiNoteTextOutline, mdiOpenInNew,
			mdiPaperclip, mdiTagOutline, mdiAlarmOff, mdiDeleteOutline, mdiDeleteRestore, mdiFolderMoveOutline,
			mdiPencilOutline, mdiClose, mdiDeleteForeverOutline, mdiTagPlusOutline, mdiPrinterOutline, mdiContentDuplicate, mdiExportVariant,
			addingTag: false,
			newTag: '',
			/** draw.io diagram being edited: { id, data, title } */
			diagram: null,
		}
	},
	computed: {
		/** Notes in the trash and conflict copies are not edited here. */
		readonly() {
			return !!this.note?.deletedTime || !!this.note?.isConflict || this.sharedInClear
		},
		/** With end-to-end encryption, the server refuses to change notes others read without a key. */
		sharedInClear() {
			return this.encrypted && !!this.note?.isSharedInClear
		},
		tagSuggestions() {
			const used = new Set((this.note?.tags || []).map((tag) => tag.id))
			return this.allTags.filter((tag) => !used.has(tag.id))
		},
		attachments() {
			return Object.values(this.note?.resources || {})
		},
		backlinks() {
			return this.note?.backlinks || []
		},
		safeSourceUrl() {
			const url = this.note?.sourceUrl || ''
			return /^https?:\/\//i.test(url) ? url : ''
		},
		sourceHost() {
			try {
				return new URL(this.safeSourceUrl).host
			} catch {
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
				this.dueDraft = note?.todoDue ? new Date(note.todoDue) : null
				// While editing, the editor renders its own preview; the view is rendered on leaving it.
				if (!this.editing) this.render(note)
			},
		},
		editing(editing) {
			if (!editing) this.render(this.note)
		},
		highlight() {
			// Typing a search changes this on every key: mark the words once typing pauses.
			clearTimeout(this.highlightTimer)
			this.highlightTimer = setTimeout(() => this.applyHighlight(), HIGHLIGHT_DELAY)
		},
	},
	beforeUnmount() {
		clearTimeout(this.highlightTimer)
	},
	methods: {
		t,
		n,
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
		async print() {
			try {
				await printNote(this.note)
			} catch (e) {
				console.error('JoplinNC: printing failed', e)
				window.alert(t('The note could not be printed: {error}', { error: e.message }))
			}
		},
		restoreVersion({ title, body }) {
			this.showHistory = false
			this.$emit('update', { title, body, baseUpdatedTime: this.note.baseUpdatedTime })
		},
		async startAddTag() {
			this.newTag = ''
			this.addingTag = true
			await this.$nextTick()
			this.$refs.tagInput?.focus()
		},
		submitTag() {
			const title = this.newTag.trim()
			this.addingTag = false
			this.newTag = ''
			if (title) this.$emit('add-tag', title)
		},
		setDue() {
			const ms = this.dueDraft ? new Date(this.dueDraft).getTime() : 0
			if (!Number.isNaN(ms)) this.$emit('update', { todoDue: ms })
		},
		attachmentIcon(mime = '') {
			if (mime.startsWith('image/')) return mdiFileImageOutline
			if (mime.startsWith('audio/')) return mdiFileMusicOutline
			if (mime.startsWith('video/')) return mdiFileVideoOutline
			if (mime === 'application/pdf') return mdiFilePdfBox
			if (mime.startsWith('text/') || mime.includes('document')) return mdiFileDocumentOutline
			return mdiFileOutline
		},
		async openDiagram(id) {
			try {
				const data = await loadDiagram(id)
				this.diagram = { id, data, title: this.note.resources?.[id]?.title || '' }
			} catch (e) {
				window.alert(t('The diagram could not be loaded: {error}', { error: e.message }))
			}
		},
		/** Saves the edited diagram as a new attachment and points the note to it (like the Joplin plugin). */
		async saveDiagram(dataUrl) {
			const resource = await saveDiagram(dataUrl, this.diagram.title)
			const body = replaceDiagram(this.note.body, this.diagram.id, resource.id)
			// Resolves once the note is saved (and this.note updated), so draw.io only reports
			// "saved" then, and a second save starts from the saved note; rejects with the error.
			await this.saveChanges({ body, baseUpdatedTime: this.note.baseUpdatedTime })
			this.diagram.id = resource.id
		},
		onFrameLoad() {
			const doc = this.$refs.frame?.contentDocument
			if (!doc) return
			doc.addEventListener('click', (event) => this.onClick(event))
			if (this.readonly) doc.body.classList.add('joplinnc-readonly')
			else if (drawioUrl()) markDiagrams(doc, t('Click to edit the diagram'))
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
			const words = this.highlight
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
			if (event.target.matches?.('input[type=checkbox]')) {
				event.preventDefault()
				if (this.readonly || this.busy) return
				// Only the checkboxes of Markdown tasks: toggleTask counts those, not checkboxes in raw HTML.
				const boxes = [...event.target.ownerDocument.querySelectorAll('#rendered-md li.md-checkbox input[type=checkbox]')]
				if (!boxes.includes(event.target)) return
				const body = toggleTask(this.note.body, boxes.indexOf(event.target))
				if (body !== null) this.$emit('update', { body, baseUpdatedTime: this.note.baseUpdatedTime })
				return
			}
			const diagramId = !this.readonly && drawioUrl() ? clickedDiagramId(event.target) : null
			if (diagramId) {
				event.preventDefault()
				this.openDiagram(diagramId)
				return
			}
			const target = event.target.closest('[data-resource-id], a[href]')
			if (!target) return
			const id = target.getAttribute('data-resource-id')
			if (id) {
				event.preventDefault()
				// The attribute comes from the note: anything but an item id could steer a request elsewhere.
				if (!ITEM_ID_RE.test(id)) return
				if (Object.hasOwn(this.note.resources || {}, id)) {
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
.note-view__titlebar { display: flex; align-items: center; gap: 8px; }
.note-view__title { margin: 0; font-size: 22px; display: flex; align-items: center; gap: 6px; flex: 1; min-width: 0; overflow-wrap: anywhere; }
.note-view__todo { margin: 0; padding: 0; min-height: 0; border: 0; background: none; cursor: pointer; display: inline-flex; color: inherit; }
.note-view__todo:disabled { cursor: default; }
.note-view__title--done { text-decoration: line-through; color: var(--color-text-maxcontrast); }
.note-view__meta { color: var(--color-text-maxcontrast); display: flex; flex-wrap: wrap; column-gap: 14px; row-gap: 2px; align-items: center; }
.note-view__meta a { color: var(--color-text-maxcontrast); }
.note-view__meta a:hover, .note-view__meta a:focus-visible { color: var(--color-main-text); text-decoration: underline; }
.note-view__folder, .note-view__source, .note-view__due { display: inline-flex; align-items: center; gap: 3px; }
.note-view__due--overdue { color: var(--color-error-text, var(--color-error)); font-weight: bold; }
.note-view__tags { display: flex; flex-wrap: wrap; gap: 4px; }
.note-view__tag {
	display: inline-flex; align-items: center; margin: 0; min-height: 0; padding: 0;
	border: 0; border-radius: var(--border-radius-pill); background: var(--color-background-dark);
	color: var(--color-main-text); font-weight: normal; font-size: 13px; line-height: 22px;
}
.note-view__tag button, button.note-view__tag {
	display: inline-flex !important; align-items: center; gap: 3px; margin: 0 !important; min-height: 0 !important; height: 24px !important;
	border: 0; background: none; color: inherit; font: inherit; line-height: 24px; cursor: pointer; border-radius: var(--border-radius-pill);
}
.note-view__tag-name, button.note-view__tag { padding: 0 8px !important; }
.note-view__tag-name:has(+ .note-view__tag-remove) { padding-right: 2px !important; }
.note-view__tag-remove { padding: 0 6px 0 2px !important; color: var(--color-text-maxcontrast) !important; }
.note-view__tag-remove :deep(.icon-vue) { min-width: 0 !important; min-height: 0 !important; }
.note-view__tag button:hover, .note-view__tag button:focus-visible, button.note-view__tag:hover { background: var(--color-background-darker); }
.note-view__tag--add { color: var(--color-text-maxcontrast); background: none; border: 1px dashed var(--color-border-dark); }
.note-view__tag-form { display: inline-flex; }
.note-view__tag-input { margin: 0; height: 24px; min-height: 0; font-size: 13px; padding: 0 8px; border-radius: var(--border-radius-pill); }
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
