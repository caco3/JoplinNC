<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<template>
	<NcDialog :name="t('Joplin Server connection')"
		size="normal"
		:open="open"
		@update:open="$emit('update:open', $event)">
		<form class="connection" @submit.prevent="save">
			<p class="connection__hint">
				{{ t('JoplinNC syncs your notes from Joplin Server on this Nextcloud server. Your password is stored encrypted and never sent to the browser.') }}
			</p>
			<NcTextField v-model="serverUrl" type="url" :label="t('Joplin Server URL')" placeholder="https://joplin.example.com" required />
			<NcTextField v-model="email" type="email" :label="t('E-mail')" required />
			<NcPasswordField v-model="password"
				:label="t('Password')"
				:helper-text="configured ? t('Leave empty to keep the stored password.') : ''"
				autocomplete="new-password" />
			<div class="connection__buttons">
				<NcButton type="submit" variant="primary" :disabled="busy">
					{{ t('Save and test') }}
				</NcButton>
				<NcButton v-if="configured" :disabled="busy" @click="test">
					{{ t('Test') }}
				</NcButton>
				<NcButton v-if="configured" variant="error" :disabled="busy" @click="forget">
					{{ t('Disconnect') }}
				</NcButton>
			</div>
			<NcLoadingIcon v-if="busy" />
			<NcNoteCard v-if="error" type="error" :text="error" />
			<NcNoteCard v-else-if="result && result.ok"
				type="success"
				:text="t('Connected. {n} items on Joplin Server.', { n: result.counts.items })" />
			<NcNoteCard v-if="result && result.info && result.info.e2ee"
				type="warning"
				:text="t('End-to-end encryption is enabled in Joplin. JoplinNC cannot read encrypted notes yet.')" />
		</form>
	</NcDialog>
</template>

<script>
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcPasswordField from '@nextcloud/vue/components/NcPasswordField'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { api } from '../api.js'
import { t } from '../util.js'

export default {
	name: 'ConnectionDialog',
	components: { NcButton, NcDialog, NcLoadingIcon, NcNoteCard, NcPasswordField, NcTextField },
	props: {
		open: { type: Boolean, default: false },
	},
	emits: ['update:open', 'changed'],
	data() {
		return { serverUrl: '', email: '', password: '', configured: false, busy: false, error: '', result: null }
	},
	watch: {
		open: {
			immediate: true,
			async handler(open) {
				if (!open) return
				this.error = ''
				this.result = null
				this.password = ''
				const conn = await api.connection()
				this.serverUrl = conn.serverUrl
				this.email = conn.email
				this.configured = conn.configured
			},
		},
	},
	methods: {
		t,
		async run(promise) {
			this.busy = true
			this.error = ''
			this.result = null
			try {
				const result = await promise
				this.result = result
				if (!result.ok) this.error = result.error
				return result
			} catch (e) {
				this.error = e.message
			} finally {
				this.busy = false
			}
		},
		async save() {
			const result = await this.run(api.saveConnection({ serverUrl: this.serverUrl, email: this.email, password: this.password }))
			this.password = ''
			if (result?.ok) {
				this.configured = true
				this.$emit('changed')
			}
		},
		test() {
			this.run(api.testConnection())
		},
		async forget() {
			await api.deleteConnection()
			await api.resetSync()
			this.configured = false
			this.serverUrl = ''
			this.email = ''
			this.$emit('changed')
		},
	},
}
</script>

<style scoped>
.connection { display: flex; flex-direction: column; gap: 12px; padding-bottom: 12px; }
.connection__hint { color: var(--color-text-maxcontrast); }
.connection__buttons { display: flex; gap: 8px; flex-wrap: wrap; }
</style>
