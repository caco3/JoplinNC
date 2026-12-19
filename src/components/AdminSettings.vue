<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<!-- Plain elements styled by Nextcloud's own settings CSS: keeps this page independent of the app bundle. -->
<template>
	<div class="section joplinnc-admin">
		<h2>JoplinNC</h2>
		<p class="settings-hint">
			{{ t('Settings for all users of the Joplin app.') }}
		</p>
		<form @submit.prevent="save">
			<p>
				<input id="joplinnc-drawio-on"
					v-model="drawioOn"
					type="checkbox"
					class="checkbox">
				<label for="joplinnc-drawio-on">{{ t('Allow draw.io diagrams') }}</label>
			</p>
			<p v-if="drawioOn">
				<label for="joplinnc-drawio-url">{{ t('Address of the draw.io editor') }}</label><br>
				<input id="joplinnc-drawio-url"
					v-model="drawioUrl"
					type="url"
					style="width: min(100%, 500px)"
					:placeholder="settings.drawioDefault"
					required>
				<br>
				<em>{{ t('The default editor is loaded from diagrams.net; diagrams stay in the browser. You can run your own copy, for example with the jgraph/drawio Docker image.') }}</em>
			</p>
			<p>
				<label for="joplinnc-sync-interval">{{ t('Background sync every … minutes') }}</label><br>
				<input id="joplinnc-sync-interval"
					v-model="syncInterval"
					type="number"
					min="5"
					max="1440"
					required>
				<br>
				<em>{{ t('Between 5 and 1440. The app also syncs when it is opened. Takes effect with the next background job run.') }}</em>
			</p>
			<p>
				<button type="submit" class="primary" :disabled="saving">
					{{ t('Save') }}
				</button>
				<span v-if="message"
					class="joplinnc-admin__message"
					:class="{ 'joplinnc-admin__message--error': error }"
					role="status">{{ message }}</span>
			</p>
		</form>
	</div>
</template>

<script>
import axios from '@nextcloud/axios'
import { loadState } from '@nextcloud/initial-state'
import { generateUrl } from '@nextcloud/router'
import { t } from '../util.js'

export default {
	name: 'AdminSettings',
	data() {
		const settings = loadState('joplinnc', 'admin-settings')
		return {
			settings,
			drawioOn: settings.drawioUrl !== '',
			drawioUrl: settings.drawioUrl || settings.drawioDefault,
			syncInterval: String(settings.syncInterval),
			saving: false,
			message: '',
			error: false,
		}
	},
	methods: {
		t,
		async save() {
			this.saving = true
			this.message = ''
			try {
				const { data } = await axios.post(generateUrl('/apps/joplinnc/api/admin/settings'), {
					drawioUrl: this.drawioOn ? this.drawioUrl.trim() : '',
					syncInterval: parseInt(this.syncInterval, 10),
				})
				this.settings = data.settings
				this.error = false
				this.message = t('Saved')
			} catch (e) {
				this.error = true
				this.message = e.response?.data?.error || e.message
			} finally {
				this.saving = false
			}
		},
	},
}
</script>

<style scoped>
.joplinnc-admin em { color: var(--color-text-maxcontrast); }
.joplinnc-admin p { margin-bottom: 12px; }
.joplinnc-admin__message { margin-inline-start: 12px; }
.joplinnc-admin__message--error { color: var(--color-error-text, var(--color-error)); }
</style>
