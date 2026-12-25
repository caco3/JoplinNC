<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<template>
	<!-- Nextcloud's settings dialog: sections with a sidebar to jump between them. -->
	<NcAppSettingsDialog :open="open"
		:name="t('JoplinNC settings')"
		show-navigation
		@update:open="$emit('update:open', $event)">
		<NcAppSettingsSection id="joplinnc-sync-target" :name="t('Sync target')">
			<p class="connection__hint">
				{{ t('JoplinNC syncs your notes on this Nextcloud server, from the place your Joplin apps sync to. Your password is stored encrypted and never sent to the browser.') }}
			</p>
			<div role="radiogroup" :aria-label="t('Sync target')">
				<NcCheckboxRadioSwitch v-for="option in targets"
					:key="option.value"
					v-model="target"
					:value="option.value"
					:disabled="targetLocked"
					type="radio"
					name="joplinnc-target">
					<span class="connection__target">
						<span class="connection__target-name">{{ option.name }}</span>
						<span class="connection__target-text">{{ option.text }}</span>
					</span>
				</NcCheckboxRadioSwitch>
			</div>
			<p v-if="targetLocked" class="connection__hint">
				{{ t('To use another sync target (another kind, address or account), disconnect first. Your notes stay on the sync target: JoplinNC only clears its cache and reads them again after you connect.') }}
			</p>
		</NcAppSettingsSection>
		<NcAppSettingsSection id="joplinnc-connection" :name="t('Connection')">
			<form class="connection" @submit.prevent="save">
				<template v-if="target === 'folder'">
					<NcTextField v-model="serverUrl"
						:label="t('Folder of the Joplin sync data in your files')"
						placeholder="/Joplin"
						:disabled="targetLocked"
						required />
				</template>
				<template v-else-if="target === 'webdav'">
					<p class="connection__hint">
						{{ t('Use the same WebDAV URL, user name and password as in Joplin (Synchronisation → WebDAV or Nextcloud).') }}
					</p>
					<div v-if="!targetLocked">
						<NcButton variant="secondary" @click="useThisNextcloud">
							{{ t('Joplin syncs to this Nextcloud') }}
						</NcButton>
					</div>
					<NcTextField v-model="serverUrl"
						type="url"
						:label="t('WebDAV URL of the Joplin sync folder')"
						placeholder="https://cloud.example.com/remote.php/dav/files/alice/Joplin"
						:disabled="targetLocked"
						required />
					<NcTextField v-model="email"
						:label="t('User name')"
						:disabled="targetLocked"
						autocomplete="username"
						required />
				</template>
				<template v-else>
					<NcTextField v-model="serverUrl"
						type="url"
						:label="t('Joplin Server URL')"
						placeholder="https://joplin.example.com"
						:disabled="targetLocked"
						required />
					<NcTextField v-model="email"
						type="email"
						:label="t('E-mail')"
						:disabled="targetLocked"
						required />
				</template>
				<NcNoteCard v-if="insecure"
					type="warning"
					:text="t('This address uses http:// instead of https://: your password and the sync data travel unencrypted. Use it only inside a trusted network.')" />
				<NcPasswordField v-if="target !== 'folder'"
					v-model="password"
					:label="t('Password')"
					:helper-text="passwordHint"
					autocomplete="new-password" />
				<div class="connection__buttons">
					<NcButton v-if="changed"
						type="submit"
						variant="primary"
						:disabled="busy">
						{{ configured ? t('Test and save') : t('Connect') }}
					</NcButton>
					<NcButton v-if="configured"
						variant="error"
						:disabled="busy"
						@click="forget">
						{{ t('Disconnect') }}
					</NcButton>
				</div>
				<NcLoadingIcon v-if="busy" />
				<NcNoteCard v-if="error" type="error" :text="error" />
				<NcNoteCard v-else-if="result && result.ok"
					type="success"
					:text="t('Connected. {n} items in the sync target.', { n: result.counts.items })" />
				<NcNoteCard v-if="result && result.info && result.info.e2ee"
					type="info"
					:text="t('End-to-end encryption is enabled in Joplin. After syncing, JoplinNC asks for your master password once per session.')" />
			</form>
		</NcAppSettingsSection>
		<NcAppSettingsSection v-if="configured" id="joplinnc-reminders" :name="t('Reminders')">
			<NcCheckboxRadioSwitch :model-value="reminders"
				type="switch"
				@update:model-value="$emit('update:reminders', $event)">
				{{ t('Notify me when a to-do is due') }}
			</NcCheckboxRadioSwitch>
			<p class="connection__hint">
				{{ t('Nextcloud then sends a notification at the due time, in the browser and in the Nextcloud apps on your phone and computer. If Joplin also reminds you there, you get both.') }}
			</p>
		</NcAppSettingsSection>
		<NcAppSettingsSection v-if="configured" id="joplinnc-files" :name="t('Import and export')">
			<p class="connection__hint">
				{{ t('Notes, notebooks, tags and attachments as a file of the Joplin apps (JEX) or as Markdown files. You can export single notebooks and notes from their menus.') }}
			</p>
			<div class="connection__files">
				<NcButton @click="$emit('import')">
					{{ t('Import') }}
				</NcButton>
				<NcButton @click="$emit('export')">
					{{ t('Export all notes') }}
				</NcButton>
			</div>
		</NcAppSettingsSection>
		<!-- Only for admins: where the settings for all users are. -->
		<NcAppSettingsSection v-if="isAdmin" id="joplinnc-admin" :name="t('For all users')">
			<p class="connection__hint">
				{{ t('As an administrator, you set draw.io diagrams and the background sync interval for all users in the administration settings.') }}
			</p>
			<div>
				<NcButton variant="secondary" :href="adminSettingsUrl">
					{{ t('Open the administration settings') }}
				</NcButton>
			</div>
		</NcAppSettingsSection>
	</NcAppSettingsDialog>
</template>

<script>
import { getCurrentUser } from '@nextcloud/auth'
import { generateRemoteUrl, generateUrl } from '@nextcloud/router'
import NcAppSettingsDialog from '@nextcloud/vue/components/NcAppSettingsDialog'
import NcAppSettingsSection from '@nextcloud/vue/components/NcAppSettingsSection'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcPasswordField from '@nextcloud/vue/components/NcPasswordField'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { api } from '../api.js'
import { t } from '../util.js'

export default {
	name: 'SettingsDialog',
	components: { NcAppSettingsDialog, NcAppSettingsSection, NcButton, NcCheckboxRadioSwitch, NcLoadingIcon, NcNoteCard, NcPasswordField, NcTextField },
	props: {
		open: { type: Boolean, default: false },
		/** Saves the text of an open editor; resolves with false if that failed. */
		saveOpenNote: { type: Function, default: async () => true },
		/** The user setting: notifications for to-dos that are due. */
		reminders: { type: Boolean, default: false },
	},
	emits: ['update:open', 'update:reminders', 'changed', 'import', 'export'],
	data() {
		return { target: 'joplinserver', serverUrl: '', email: '', password: '', configured: false, saved: null, targetLocked: false, busy: false, error: '', result: null, loading: false }
	},
	computed: {
		/** The sync targets with what each one needs. */
		targets() {
			return [
				{ value: 'joplinserver', name: t('Joplin Server'), text: t('Your Joplin Server, self-hosted or from a provider. You need its address, your e-mail and your password.') },
				{ value: 'webdav', name: t('WebDAV / Nextcloud'), text: t('Your Joplin apps sync to a WebDAV folder on any WebDAV server or Nextcloud. You need the folder\'s WebDAV address, your user name and your password. This also works with this Nextcloud, but there "Folder in my files" is simpler and faster.') },
				{ value: 'folder', name: t('Folder in my files'), text: t('Your Joplin apps sync to a folder in this Nextcloud (Synchronisation → Nextcloud). JoplinNC reads it directly from your files: no password, and faster than WebDAV.') },
			]
		},
		/**
		 * True when there is something to save: no connection yet, or a field differs from the stored one
		 * (after the first sync only the password can change: address and account are locked like the kind).
		 * Like Nextcloud's own settings, the dialog has no save or close button otherwise (it closes with ×).
		 */
		changed() {
			if (!this.configured || !this.saved) return true
			return this.password !== ''
				|| this.target !== this.saved.target
				|| this.serverUrl !== this.saved.serverUrl
				|| this.email !== this.saved.email
		},
		isAdmin() {
			return !!getCurrentUser()?.isAdmin
		},
		/** JoplinNC's admin settings are in the "Additional settings" section. */
		adminSettingsUrl() {
			return generateUrl('/settings/admin/additional')
		},
		/** True for an unencrypted http:// address. */
		insecure() {
			return this.target !== 'folder' && /^\s*http:\/\//i.test(this.serverUrl)
		},
		passwordHint() {
			const parts = []
			if (this.target === 'webdav') parts.push(t('With two-factor authentication, use an app password (Settings → Security).'))
			if (this.configured) parts.push(t('Leave empty to keep the stored password.'))
			return parts.join(' ')
		},
	},
	watch: {
		target(target, old) {
			if (this.loading) return
			// The address of one kind of target makes no sense for another.
			if (target === 'folder' && old !== 'folder') this.serverUrl = '/Joplin'
			else if (old === 'folder' && target !== 'folder') this.serverUrl = ''
		},
		open: {
			immediate: true,
			async handler(open) {
				if (!open) return
				this.error = ''
				this.result = null
				this.password = ''
				this.loading = true
				const conn = await api.connection()
				this.target = conn.target || 'joplinserver'
				this.serverUrl = conn.serverUrl
				this.email = conn.email
				this.configured = conn.configured
				this.remember()
				this.targetLocked = !!conn.targetLocked
				await this.$nextTick()
				this.loading = false
			},
		},
	},
	methods: {
		t,
		/** Remembers the stored connection, to tell whether the form was changed. */
		remember() {
			this.saved = { target: this.target, serverUrl: this.serverUrl, email: this.email }
		},
		useThisNextcloud() {
			const uid = getCurrentUser()?.uid || ''
			// generateRemoteUrl includes the web root of Nextcloud installs in a sub-folder.
			this.serverUrl = `${generateRemoteUrl('dav')}/files/${encodeURIComponent(uid)}/Joplin`
			this.email = uid
		},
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
			const result = await this.run(api.saveConnection({ target: this.target, serverUrl: this.serverUrl, email: this.email, password: this.password }))
			this.password = ''
			if (result?.ok) {
				this.configured = true
				this.remember()
				this.$emit('changed')
			}
		},
		async forget() {
			const question = t('Disconnect? JoplinNC clears its cache (notes and attachments) and forgets the connection and the keys. Your notes on the sync target are not touched.')
			const unsaved = await this.saveOpenNote() ? '' : t('The open note has text that could not be saved. It will be lost.') + '\n\n'
			if (!window.confirm(unsaved + question)) return
			await api.deleteConnection()
			this.configured = false
			this.targetLocked = false
			this.serverUrl = ''
			this.email = ''
			this.$emit('changed')
		},
	},
}
</script>

<style scoped>
.connection { display: flex; flex-direction: column; gap: 12px; }
.connection__hint { color: var(--color-text-maxcontrast); margin-bottom: 8px; }
.connection__buttons, .connection__files { display: flex; gap: 8px; flex-wrap: wrap; }
.connection__target { display: flex; flex-direction: column; padding: 2px 0; }
.connection__target-name { font-weight: bold; }
.connection__target-text { color: var(--color-text-maxcontrast); }
</style>
