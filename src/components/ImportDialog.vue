<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<!-- Imports JEX, Markdown and ZIP files: choose files, choose a notebook, progress, result. -->
<template>
	<NcDialog :name="t('Import')"
		:open="true"
		:buttons="buttons"
		:no-close="running || reading"
		@update:open="$event || $emit('close')">
		<template v-if="result">
			<NcNoteCard :type="result.stopped ? 'error' : result.problems.length ? 'warning' : 'success'">
				<p v-if="result.stopped">
					{{ t('The import ended early: {error}', { error: result.stopped }) }}
				</p>
				<p>{{ t('Imported: {what}', { what: summary(result.notes, result.folders, result.files) }) }}</p>
			</NcNoteCard>
			<ul v-if="result.problems.length" class="import__problems">
				<li v-for="(problem, index) in result.problems" :key="index">
					{{ problem }}
				</li>
			</ul>
		</template>
		<template v-else-if="running">
			<p role="status">
				{{ progress.total ? t('{done} of {total} notes…', progress) : t('Creating notebooks…') }}
			</p>
			<NcProgressBar :value="progress.total ? progress.done / progress.total * 100 : 0" size="medium" />
			<p class="import__hint">
				{{ t('Keep this page open until the import is done.') }}
			</p>
		</template>
		<template v-else>
			<p>{{ t('Choose a JEX file of a Joplin app, Markdown files, or a ZIP archive with Markdown files, folders and attachments.') }}</p>
			<div class="import__choose">
				<NcButton :disabled="reading" @click="$refs.files.click()">
					{{ t('Choose files') }}
				</NcButton>
				<input ref="files"
					type="file"
					class="hidden-visually"
					tabindex="-1"
					multiple
					accept=".jex,.zip,.tar,.md,.markdown,.txt,.html,.htm"
					:aria-label="t('Choose files')"
					@change="read">
				<NcLoadingIcon v-if="reading" />
			</div>
			<template v-if="data">
				<NcNoteCard v-if="!data.notes.length" type="error" :text="t('No notes were found.')" />
				<p v-else>
					{{ t('Found: {what}', { what: summary(data.notes.length, data.folders.length, data.files.size) }) }}
				</p>
				<ul v-if="data.problems.length" class="import__problems">
					<li v-for="(problem, index) in data.problems" :key="index">
						{{ problem }}
					</li>
				</ul>
				<NcSelect v-if="data.notes.length"
					v-model="target"
					class="import__target"
					:options="targets"
					:input-label="t('Import into')"
					:clearable="false"
					label="label" />
				<p class="import__hint">
					{{ t('Notes that you already have are not changed; importing a file twice makes copies.') }}
				</p>
			</template>
		</template>
	</NcDialog>
</template>

<script>
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcProgressBar from '@nextcloud/vue/components/NcProgressBar'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import { api } from '../api.js'
import { readImport, runImport } from '../importer.js'
import { n, t } from '../util.js'

export default {
	name: 'ImportDialog',
	components: { NcButton, NcDialog, NcLoadingIcon, NcNoteCard, NcProgressBar, NcSelect },
	props: {
		/** Existing notebooks: { id, label } */
		notebooks: { type: Array, required: true },
	},
	/** done: something was created, with the id of the first new notebook ('' if there is none) */
	emits: ['close', 'done'],
	data() {
		return { data: null, target: null, reading: false, running: false, cancelled: false, progress: { done: 0, total: 0 }, result: null }
	},
	computed: {
		targets() {
			const options = [{ id: '', wrap: true, label: t('A new notebook "{title}"', { title: this.data.title }) }]
			// Without a notebook, a note cannot be at the top.
			if (this.data.folders.length && this.data.notes.every((note) => note.folder)) {
				options.unshift({ id: '', wrap: false, label: t('The notebooks as they are in the file') })
			}
			return [...options, ...this.notebooks.map(({ id, label }) => ({ id, wrap: false, label }))]
		},
		buttons() {
			if (this.result) return [{ label: t('Close'), variant: 'primary', callback: () => {} }]
			if (this.running) return [{ label: t('Cancel'), disabled: this.cancelled, callback: this.cancel }]
			return [
				{ label: t('Cancel'), disabled: this.reading, callback: () => {} },
				{ label: t('Import'), variant: 'primary', disabled: this.reading || !this.data?.notes.length, callback: this.run },
			]
		},
	},
	beforeUnmount() {
		window.removeEventListener('beforeunload', this.onBeforeUnload)
	},
	methods: {
		t,
		summary(notes, folders, files) {
			return [
				n('{n} note', '{n} notes', notes),
				n('{n} notebook', '{n} notebooks', folders),
				n('{n} attachment', '{n} attachments', files),
			].join(', ')
		},
		async read(event) {
			const files = [...event.target.files]
			event.target.value = '' // the same file can be chosen again
			if (!files.length) return
			this.reading = true
			this.data = null
			try {
				this.data = await readImport(files)
				this.target = this.targets[0]
			} catch (e) {
				this.data = { title: '', folders: [], notes: [], files: new Map(), problems: [e.message] }
			} finally {
				this.reading = false
			}
		},
		// false keeps the dialog open
		cancel() {
			this.cancelled = true
			return false
		},
		async run() {
			this.running = true
			window.addEventListener('beforeunload', this.onBeforeUnload)
			const result = await runImport(this.data, {
				parentId: this.target.id,
				wrap: this.target.wrap,
				api,
				onProgress: (done, total) => { this.progress = { done, total } },
				cancelled: () => this.cancelled,
			})
			window.removeEventListener('beforeunload', this.onBeforeUnload)
			this.running = false
			this.result = result
			if (result.notes || result.folders) this.$emit('done', result.rootId || this.target.id)
			return false
		},
		onBeforeUnload(event) {
			event.preventDefault()
		},
	},
}
</script>

<style scoped>
.import__choose { display: flex; gap: 8px; margin: 12px 0; }
.import__target { width: 100%; }
.import__hint { color: var(--color-text-maxcontrast); margin-top: 8px; }
.import__problems { max-height: 30vh; overflow: auto; list-style: disc; padding-inline-start: 20px; margin-bottom: 8px; }
</style>
