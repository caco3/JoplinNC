<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<template>
	<div class="note-editor" :class="'note-editor--' + layout">
		<div class="note-editor__bar">
			<input ref="title"
				v-model="title"
				class="note-editor__title"
				type="text"
				:placeholder="t('Title')"
				:aria-label="t('Title')"
				@input="changed"
				@keydown.enter.prevent="editor?.focus()">
			<span class="note-editor__status" :class="'note-editor__status--' + status" role="status">
				<NcLoadingIcon v-if="status === 'saving'" :size="16" />
				{{ statusText }}
			</span>
			<div class="note-editor__layouts" role="group" :aria-label="t('Layout')">
				<NcButton v-for="option in layouts"
					:key="option.value"
					:variant="layout === option.value ? 'secondary' : 'tertiary'"
					:aria-label="option.label"
					:title="option.label"
					:pressed="layout === option.value"
					@click="layout = option.value">
					<template #icon>
						<NcIconSvgWrapper :path="option.icon" />
					</template>
				</NcButton>
			</div>
			<input ref="file"
				type="file"
				multiple
				hidden
				@change="onPickFiles">
			<NcButton variant="tertiary"
				:aria-label="t('Attach file')"
				:title="t('Attach file (or paste / drop it into the text)')"
				:disabled="uploading > 0"
				@click="$refs.file.click()">
				<template #icon>
					<NcLoadingIcon v-if="uploading > 0" :size="20" />
					<NcIconSvgWrapper v-else :path="mdiPaperclip" />
				</template>
			</NcButton>
			<NcButton variant="tertiary"
				:aria-label="t('Link to note')"
				:title="t('Insert a link to another note')"
				@click="linking = true">
				<template #icon>
					<NcIconSvgWrapper :path="mdiLinkVariant" />
				</template>
			</NcButton>
			<NcButton v-if="drawioEnabled"
				variant="tertiary"
				:aria-label="t('Diagram')"
				:title="t('Insert a draw.io diagram, or edit the one on the cursor line')"
				@click="diagramAtCursor">
				<template #icon>
					<NcIconSvgWrapper :path="mdiDraw" />
				</template>
			</NcButton>
			<NcButton variant="primary" @click="done">
				{{ t('Done') }}
			</NcButton>
		</div>
		<div v-show="layout !== 'preview'"
			class="note-editor__format"
			role="toolbar"
			:aria-label="t('Formatting')">
			<NcButton v-for="{ command, label, icon, shortcut } in formats"
				:key="command"
				variant="tertiary"
				:aria-label="label"
				:title="shortcut ? `${label} (${shortcut})` : label"
				:disabled="!editor"
				@mousedown.prevent
				@click="command === 'find' ? editor.find() : editor.format(command)">
				<template #icon>
					<NcIconSvgWrapper :path="icon" />
				</template>
			</NcButton>
		</div>
		<NcNoteCard v-if="errorText" type="error">
			<p>{{ errorText }}</p>
			<NcButton variant="secondary" @click="save">
				{{ t('Try again') }}
			</NcButton>
		</NcNoteCard>
		<div class="note-editor__panes">
			<div v-show="layout !== 'preview'" ref="host" class="note-editor__code">
				<NcLoadingIcon v-if="!editor" class="note-editor__loading" />
			</div>
			<iframe v-if="layout !== 'editor'"
				ref="preview"
				class="note-editor__preview"
				sandbox="allow-same-origin"
				:srcdoc="previewHtml"
				:title="t('Preview')"
				@load="onPreviewLoad" />
		</div>
		<NoteLinkDialog v-if="linking"
			:exclude-id="note.id"
			@pick="insertNoteLink"
			@close="closeLinking" />
		<DiagramDialog v-if="diagram"
			:data="diagram.data"
			:save="saveDiagram"
			@close="closeDiagram" />
	</div>
</template>

<script>
import {
	mdiCodeBraces, mdiCodeTags, mdiDraw, mdiEyeOutline, mdiFormatBold, mdiFormatHeaderPound, mdiFormatItalic, mdiFormatListBulleted,
	mdiFormatListChecks, mdiFormatListNumbered, mdiFormatQuoteClose, mdiFormatStrikethrough, mdiLink, mdiLinkVariant, mdiMinus,
	mdiPaperclip, mdiPencilOutline, mdiTable, mdiTextSearch, mdiViewSplitVertical,
} from '@mdi/js'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import DiagramDialog from './DiagramDialog.vue'
import NoteLinkDialog from './NoteLinkDialog.vue'
import { api } from '../api.js'
import { clickedDiagramId, diagramIdIn, diagramLink, drawioUrl, LINK_RE, loadDiagram, markDiagrams, saveDiagram } from '../drawio.js'
import { saveMerging } from '../merge.js'
import { REVISION_INTERVAL_MS, revisionFor } from '../revisions.js'
import { noteLink, t } from '../util.js'

/** Save this long after the last keystroke. */
const SAVE_DELAY_MS = 1500
const PREVIEW_DELAY_MS = 400

let editorPromise = null
const loadEditor = () => {
	editorPromise ??= import('../editor.js')
	return editorPromise
}

export default {
	name: 'NoteEditor',
	components: { DiagramDialog, NoteLinkDialog, NcButton, NcIconSvgWrapper, NcLoadingIcon, NcNoteCard },
	props: {
		note: { type: Object, required: true },
	},
	emits: ['saved', 'conflict', 'done', 'deleted'],
	data() {
		return {
			title: this.note.title,
			body: this.note.body,
			/** The version on the sync target that the text is based on. */
			base: { title: this.note.title, body: this.note.body, baseUpdatedTime: this.note.baseUpdatedTime },
			editor: null,
			dirty: false,
			status: 'saved',
			errorText: '',
			saveTimer: null,
			saving: null,
			layout: window.innerWidth > 1300 ? 'split' : 'editor',
			previewHtml: '',
			previewScroll: 0,
			previewTimer: null,
			uploading: 0,
			/** Attachments uploaded in this session, so the preview can show them before the next save. */
			newResources: {},
			/** draw.io diagram being edited: { id (null for a new one), data, title } */
			diagram: null,
			drawioEnabled: !!drawioUrl(),
			linking: false,
			/** The note as it was when editing started; saved to the history before the first change. */
			original: { title: this.note.title, body: this.note.body, baseUpdatedTime: this.note.baseUpdatedTime },
			historyChecked: false,
			mdiDraw, mdiEyeOutline, mdiLinkVariant, mdiPaperclip, mdiPencilOutline, mdiViewSplitVertical,
		}
	},
	computed: {
		layouts() {
			return [
				{ value: 'editor', label: t('Editor only'), icon: mdiPencilOutline },
				{ value: 'split', label: t('Editor and preview'), icon: mdiViewSplitVertical },
				{ value: 'preview', label: t('Preview only'), icon: mdiEyeOutline },
			]
		},
		formats() {
			const key = (letter) => (/Mac|iP(hone|ad)/.test(navigator.platform) ? '⌘' : t('Ctrl') + '+') + letter
			return [
				{ command: 'bold', label: t('Bold'), icon: mdiFormatBold, shortcut: key('B') },
				{ command: 'italic', label: t('Italic'), icon: mdiFormatItalic, shortcut: key('I') },
				{ command: 'strikethrough', label: t('Strikethrough'), icon: mdiFormatStrikethrough },
				{ command: 'heading', label: t('Heading (repeat for the next level)'), icon: mdiFormatHeaderPound },
				{ command: 'bullet', label: t('Bulleted list'), icon: mdiFormatListBulleted },
				{ command: 'number', label: t('Numbered list'), icon: mdiFormatListNumbered },
				{ command: 'check', label: t('Checklist'), icon: mdiFormatListChecks },
				{ command: 'quote', label: t('Quote'), icon: mdiFormatQuoteClose },
				{ command: 'link', label: t('Link'), icon: mdiLink, shortcut: key('K') },
				{ command: 'code', label: t('Code'), icon: mdiCodeTags, shortcut: key('`') },
				{ command: 'codeBlock', label: t('Code block'), icon: mdiCodeBraces },
				{ command: 'table', label: t('Table'), icon: mdiTable },
				{ command: 'rule', label: t('Horizontal line'), icon: mdiMinus },
				{ command: 'find', label: t('Find and replace'), icon: mdiTextSearch, shortcut: key('F') },
			]
		},
		statusText() {
			switch (this.status) {
				case 'saving': return t('Saving…')
				case 'unsaved': return t('Unsaved changes')
				case 'error': return t('Not saved')
				case 'merged': return t('Saved, with changes from another Joplin app')
				default: return t('Saved')
			}
		},
	},
	watch: {
		layout() {
			this.updatePreview(true)
		},
	},
	async mounted() {
		window.addEventListener('beforeunload', this.onBeforeUnload)
		this.updatePreview(true)
		const { createEditor } = await loadEditor()
		if (!this.$refs.host) return
		this.editor = createEditor(this.$refs.host, this.body, (text) => {
			this.body = text
			this.changed()
		}, t('Write your note in Markdown…'), (files) => this.upload(files))
		if (this.note.title) {
			this.editor.focus()
		} else {
			this.$refs.title?.focus()
		}
	},
	beforeUnmount() {
		window.removeEventListener('beforeunload', this.onBeforeUnload)
		clearTimeout(this.previewTimer)
		// Unsaved text is sent even when the user switches to another note.
		if (this.dirty) this.save()
		this.editor?.destroy()
	},
	methods: {
		t,
		changed() {
			this.dirty = true
			this.status = 'unsaved'
			clearTimeout(this.saveTimer)
			this.saveTimer = setTimeout(() => this.save(), SAVE_DELAY_MS)
			this.updatePreview()
		},
		/**
		 * Saves the current text; waits for a save already running and saves again if needed.
		 * Several callers (autosave timer, Done, switching notes) can wait at once: the loop makes
		 * each one wait for whichever save started last, so none returns while one is still running.
		 */
		async save() {
			clearTimeout(this.saveTimer)
			while (this.saving) await this.saving
			if (!this.dirty) return
			this.saving = this.doSave()
			try {
				await this.saving
			} finally {
				this.saving = null
			}
		},
		async doSave() {
			this.status = 'saving'
			this.errorText = ''
			try {
				await this.keepOldVersion()
				let merged = false
				const result = await saveMerging(this.note.id, this.base, () => {
					// What is typed from now on needs another save.
					clearTimeout(this.saveTimer)
					this.dirty = false
					return { title: this.title, body: this.body }
				}, (text, base) => {
					merged = true
					this.base = base
					this.title = text.title
					this.body = text.body
					this.editor?.mergeText(text.body)
				})
				if (result.conflictId) {
					// Changed in another Joplin app: our text is now a conflict copy, the other version stays.
					this.$emit('conflict', { conflictId: result.conflictId, note: result.note })
					return
				}
				this.base = result.note
				if (!this.dirty) this.status = merged ? 'merged' : 'saved'
				this.$emit('saved', result.note)
			} catch (e) {
				this.dirty = true
				this.status = 'error'
				this.errorText = t('Could not save: {error}', { error: e.message })
				if (e.status === 404) this.$emit('deleted')
			}
		},
		/**
		 * Like Joplin's RevisionService for a note that had not been changed for a while:
		 * before the first change, its old text is saved to the note history.
		 */
		async keepOldVersion() {
			if (this.historyChecked) return
			this.historyChecked = true
			const old = this.original
			if (!old.baseUpdatedTime || Date.now() - old.baseUpdatedTime < REVISION_INTERVAL_MS) return
			try {
				const data = revisionFor(old, (await api.revisions(this.note.id)).revisions || [])
				if (data) await api.saveRevision(this.note.id, data)
			} catch (e) {
				// The history is a bonus: saving the note matters more.
				console.warn('JoplinNC: could not save the old version to the history', e)
			}
		},
		onPickFiles(event) {
			this.upload([...event.target.files])
			event.target.value = ''
		},
		/** Uploads files to Joplin Server and inserts links to them at the cursor. */
		async upload(files) {
			for (const file of files) {
				this.uploading++
				this.errorText = ''
				try {
					const { resource } = await api.uploadResource(file)
					this.newResources = { ...this.newResources, [resource.id]: resource }
					const name = (resource.title || 'file').replace(/[[\]]/g, '')
					const link = resource.mime.startsWith('image/')
						? `![${name}](:/${resource.id})`
						: `[${name}](:/${resource.id})`
					this.editor?.insert(link + '\n')
				} catch (e) {
					this.errorText = t('Could not upload {name}: {error}', { name: file.name, error: e.message })
				} finally {
					this.uploading--
				}
			}
		},
		/** Edits the diagram linked on the cursor line, or starts a new one. */
		diagramAtCursor() {
			const id = diagramIdIn(this.editor?.currentLine() || '')
			if (id) {
				this.openDiagram(id)
			} else {
				this.diagram = { id: null, data: '', title: '' }
			}
		},
		async openDiagram(id) {
			this.errorText = ''
			try {
				const data = await loadDiagram(id)
				const resources = { ...(this.note.resources || {}), ...this.newResources }
				this.diagram = { id, data, title: resources[id]?.title || '' }
			} catch (e) {
				this.errorText = t('The diagram could not be loaded: {error}', { error: e.message })
			}
		},
		/** Uploads the diagram as a new attachment, then inserts its link or points the old links to it. */
		async saveDiagram(dataUrl) {
			const resource = await saveDiagram(dataUrl, this.diagram.title)
			this.newResources = { ...this.newResources, [resource.id]: resource }
			if (this.diagram.id) {
				const oldId = this.diagram.id
				this.editor?.replaceAll(LINK_RE, (match, id) => (id.toLowerCase() === oldId ? diagramLink(resource.id) : match))
			} else {
				this.editor?.insert(diagramLink(resource.id) + '\n\n')
			}
			this.diagram = { ...this.diagram, id: resource.id, title: resource.title }
		},
		insertNoteLink({ id, title }) {
			this.linking = false
			const text = this.editor?.selectedText() || title
			this.editor?.insert(noteLink(text, id))
		},
		closeLinking() {
			this.linking = false
			this.editor?.focus()
		},
		closeDiagram() {
			this.diagram = null
			this.editor?.focus()
		},
		onPreviewLoad(event) {
			const doc = event.target.contentDocument
			if (!doc) return
			// The preview is re-rendered while typing: keep the reader's place.
			if (this.previewScroll) event.target.contentWindow?.scrollTo(0, this.previewScroll)
			if (this.drawioEnabled) markDiagrams(doc, t('Click to edit the diagram'))
			doc.addEventListener('click', (e) => {
				const id = this.drawioEnabled ? clickedDiagramId(e.target) : null
				if (id) {
					e.preventDefault()
					this.openDiagram(id)
					return
				}
				// Links must not navigate the preview frame itself.
				const link = e.target.closest?.('a[href]')
				if (!link) return
				e.preventDefault()
				const href = link.getAttribute('href') || ''
				if (href.startsWith('#')) {
					doc.getElementById(decodeURIComponent(href.slice(1)))?.scrollIntoView()
				} else if (/^(https?|mailto):/i.test(href)) {
					window.open(href, '_blank', 'noopener,noreferrer')
				}
			})
		},
		async done() {
			if (await this.flush()) this.$emit('done')
		},
		/**
		 * Saves pending changes before the editor is closed. False if they could not be saved:
		 * the editor must then stay open (it shows the error), or the text would be lost.
		 */
		async flush() {
			await this.save()
			return !this.dirty
		},
		/** Text that is only in this editor so far. */
		hasUnsavedText() {
			return this.dirty || !!this.saving
		},
		updatePreview(now = false) {
			if (this.layout === 'editor') return
			clearTimeout(this.previewTimer)
			this.previewTimer = setTimeout(async () => {
				const { nextcloudTheme, renderNote } = await import('../renderer.js')
				const resources = { ...(this.note.resources || {}), ...this.newResources }
				this.previewScroll = this.$refs.preview?.contentWindow?.scrollY || 0
				this.previewHtml = await renderNote({ ...this.note, title: this.title, body: this.body, resources }, nextcloudTheme())
			}, now ? 0 : PREVIEW_DELAY_MS)
		},
		onBeforeUnload(event) {
			if (this.dirty || this.saving) {
				this.save()
				event.preventDefault()
				event.returnValue = ''
			}
		},
	},
}
</script>

<style scoped>
.note-editor { display: flex; flex-direction: column; height: 100%; min-height: 0; }
.note-editor__bar { display: flex; align-items: center; gap: 8px; padding: 8px 12px 8px 20px; border-bottom: 1px solid var(--color-border); flex-wrap: wrap; }
.note-editor__title { flex: 1 1 200px; font-size: 20px; font-weight: bold; margin: 0; border: 0; padding: 4px 0; background: transparent; color: var(--color-main-text); }
.note-editor__title:focus { outline: none; box-shadow: 0 2px 0 var(--color-primary-element); }
.note-editor__status { display: inline-flex; align-items: center; gap: 4px; color: var(--color-text-maxcontrast); font-size: 13px; }
.note-editor__status--error { color: var(--color-error-text, var(--color-error)); font-weight: bold; }
.note-editor__layouts { display: flex; gap: 2px; }
.note-editor__format { display: flex; gap: 2px; padding: 2px 12px; border-bottom: 1px solid var(--color-border); overflow-x: auto; flex-shrink: 0; }
.note-editor__panes { flex: 1; display: flex; min-height: 0; }
.note-editor__code { flex: 1; min-width: 0; min-height: 0; position: relative; }
.note-editor__loading { margin-top: 40px; }
.note-editor__code :deep(.cm-editor), .note-editor__code :deep(.cm-editor.cm-focused) { outline: none !important; box-shadow: none !important; border: 0 !important; }
/* Nextcloud styles every contenteditable element like an input field; CodeMirror's content is one. */
.note-editor__code :deep(.cm-content) { border: 0 !important; border-radius: 0 !important; box-shadow: none !important; outline: none !important; background: transparent !important; margin: 0 !important; }
.note-editor__preview { flex: 1; min-width: 0; border: 0; border-left: 1px solid var(--color-border); background: var(--color-main-background); }
.note-editor--preview .note-editor__preview { border-left: 0; }
</style>
