<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<template>
	<Teleport to="body">
		<div class="diagram-dialog" role="dialog" :aria-label="t('Diagram editor')">
			<iframe ref="frame"
				class="diagram-dialog__frame"
				:src="frameUrl"
				:title="t('Diagram editor')"
				sandbox="allow-scripts allow-same-origin allow-popups allow-popups-to-escape-sandbox allow-forms allow-downloads allow-modals" />
			<div v-if="busy" class="diagram-dialog__busy">
				<NcLoadingIcon :size="44" />
				<span>{{ busy }}</span>
			</div>
		</div>
	</Teleport>
</template>

<script>
import { getLanguage } from '@nextcloud/l10n'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import { drawioUrl } from '../drawio.js'
import { t } from '../util.js'

/**
 * Full-window draw.io editor (embed mode, JSON protocol). The diagram data never leaves the
 * browser through draw.io: it is passed in and out with postMessage.
 * `save(dataUrl)` must upload the exported SVG/PNG and resolve when done.
 */
export default {
	name: 'DiagramDialog',
	components: { NcLoadingIcon },
	props: {
		/** data: URL of the diagram to edit (SVG or PNG with the diagram embedded); '' for a new one. */
		data: { type: String, default: '' },
		save: { type: Function, required: true },
	},
	emits: ['close'],
	data() {
		return { busy: t('Loading the diagram editor…'), exitAfterSave: false }
	},
	computed: {
		format() {
			return this.data.startsWith('data:image/png') ? 'xmlpng' : 'xmlsvg'
		},
		origin() {
			return new URL(drawioUrl()).origin
		},
		frameUrl() {
			const dark = window.matchMedia?.('(prefers-color-scheme: dark)').matches
				|| document.body.matches('[data-themes*="dark"]')
			const params = new URLSearchParams({
				embed: '1', proto: 'json', spin: '1', libraries: '1',
				saveAndExit: '1', noSaveBtn: '1', noExitBtn: '0',
				lang: getLanguage().split(/[-_]/)[0], dark: dark ? '1' : '0',
			})
			const url = drawioUrl()
			return url + (url.includes('?') ? '&' : '?') + params
		},
	},
	mounted() {
		window.addEventListener('message', this.onMessage)
		window.addEventListener('keydown', this.onKey, true)
	},
	beforeUnmount() {
		window.removeEventListener('message', this.onMessage)
		window.removeEventListener('keydown', this.onKey, true)
	},
	methods: {
		t,
		post(message) {
			this.$refs.frame?.contentWindow?.postMessage(JSON.stringify(message), this.origin)
		},
		onKey(event) {
			// Nextcloud shortcuts must not fire while the editor is open.
			if (event.key === 'Escape') event.stopPropagation()
		},
		async onMessage(event) {
			if (event.origin !== this.origin || event.source !== this.$refs.frame?.contentWindow) return
			let msg
			try {
				msg = typeof event.data === 'string' ? JSON.parse(event.data) : event.data
			} catch {
				return
			}
			switch (msg?.event) {
				case 'init':
					this.busy = ''
					this.post({ action: 'load', xml: this.data, autosave: 0, modified: 'unsavedChanges', title: '' })
					break
				case 'save':
					this.exitAfterSave = !!msg.exit
					this.post({ action: 'export', format: this.format, xml: msg.xml, spinKey: 'saving', border: 0, scale: 1 })
					break
				case 'export':
					this.busy = t('Saving the diagram…')
					try {
						await this.save(msg.data)
						this.busy = ''
						if (this.exitAfterSave) {
							this.$emit('close')
						} else {
							this.post({ action: 'status', messageKey: 'allChangesSaved', modified: false })
						}
					} catch (e) {
						this.busy = ''
						this.post({ action: 'dialog', title: t('Could not save the diagram'), message: e.message, button: 'OK' })
					}
					break
				case 'exit':
					this.$emit('close')
					break
			}
		},
	},
}
</script>

<style scoped>
.diagram-dialog { position: fixed; inset: 0; z-index: 10000; background: var(--color-main-background); }
.diagram-dialog__frame { width: 100%; height: 100%; border: 0; display: block; }
.diagram-dialog__busy { position: absolute; inset: 0; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 12px; background: color-mix(in srgb, var(--color-main-background) 70%, transparent); }
</style>
