<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<!-- Saves a notebook, some notes or everything as a file. -->
<template>
	<NcDialog :name="t('Export')"
		:open="true"
		:buttons="buttons"
		:no-close="busy"
		@update:open="$event || $emit('close')">
		<p class="export__what">
			{{ subject.text }}
		</p>
		<div role="radiogroup" :aria-label="t('Format')">
			<NcCheckboxRadioSwitch v-for="option in formats"
				:key="option.value"
				v-model="format"
				:value="option.value"
				:disabled="busy"
				type="radio"
				name="joplinnc-export-format">
				<span class="export__format">
					<strong>{{ option.name }}</strong>
					<span class="export__hint">{{ option.text }}</span>
				</span>
			</NcCheckboxRadioSwitch>
		</div>
		<p class="export__hint">
			{{ t('The trash, conflicts and the note history are not exported. The file is not encrypted, also if your notes are.') }}
		</p>
		<NcLoadingIcon v-if="busy" :name="t('Exporting…')" />
		<NcNoteCard v-if="error" type="error" :text="error" />
		<NcNoteCard v-if="saved"
			:type="saved.complete ? 'success' : 'warning'"
			:text="saved.complete ? t('The file was saved.') : t('The file was saved, but something could not be exported. The file not-exported.txt in it lists what is missing.')" />
	</NcDialog>
</template>

<script>
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { saveExport } from '../export.js'
import { t } from '../util.js'

export default {
	name: 'ExportDialog',
	components: { NcCheckboxRadioSwitch, NcDialog, NcLoadingIcon, NcNoteCard },
	props: {
		/** { text: what is exported, file: name of the file, what: { folder } or { notes } or {} } */
		subject: { type: Object, required: true },
	},
	emits: ['close'],
	data() {
		return { format: 'jex', busy: false, error: '', saved: null }
	},
	computed: {
		formats() {
			return [
				{ value: 'jex', name: t('Joplin (JEX)'), text: t('For the Joplin apps and JoplinNC: with all properties of the notes, attachments and tags.') },
				{ value: 'md', name: t('Markdown (ZIP)'), text: t('For other programs: a folder per notebook, a Markdown file per note with its properties at the top, and the attachments.') },
			]
		},
		buttons() {
			if (this.saved) return [{ label: t('Close'), variant: 'primary', callback: () => {} }]
			return [
				{ label: t('Cancel'), disabled: this.busy, callback: () => {} },
				{ label: t('Export'), variant: 'primary', disabled: this.busy, callback: this.save },
			]
		},
	},
	methods: {
		t,
		/** @return {Promise<boolean>} false: the dialog stays open, for the result */
		async save() {
			this.busy = true
			this.error = ''
			try {
				this.saved = await saveExport(this.format, this.subject.what, this.subject.file)
			} catch (e) {
				this.error = t('The export failed: {error}', { error: e.message })
			}
			this.busy = false
			return false
		},
	},
}
</script>

<style scoped>
.export__what { margin-bottom: 8px; }
.export__format { display: flex; flex-direction: column; padding: 2px 0; }
.export__hint { color: var(--color-text-maxcontrast); }
</style>
