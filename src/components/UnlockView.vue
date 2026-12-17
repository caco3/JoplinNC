<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<template>
	<NcEmptyContent class="unlock"
		:name="t('Your notes are end-to-end encrypted')"
		:description="t('Enter your Joplin master password to read and edit them. It is kept only for this session and forgotten when you log out or lock.')">
		<template #icon>
			<NcIconSvgWrapper :path="mdiLockOutline" />
		</template>
		<template #action>
			<form class="unlock__form" @submit.prevent="unlock">
				<NcPasswordField v-model="password"
					:label="t('Master password')"
					autocomplete="off"
					:error="!!error"
					:helper-text="error" />
				<NcButton type="submit" variant="primary" :disabled="!password || busy">
					<template #icon>
						<NcLoadingIcon v-if="busy" :size="20" />
						<NcIconSvgWrapper v-else :path="mdiLockOpenVariantOutline" />
					</template>
					{{ busy ? t('Unlocking…') : t('Unlock') }}
				</NcButton>
			</form>
		</template>
	</NcEmptyContent>
</template>

<script>
import { mdiLockOpenVariantOutline, mdiLockOutline } from '@mdi/js'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcPasswordField from '@nextcloud/vue/components/NcPasswordField'
import { api } from '../api.js'
import { t } from '../util.js'

/** Asks for the Joplin master password; emits 'unlocked' with the new e2ee status. */
export default {
	name: 'UnlockView',
	components: { NcButton, NcEmptyContent, NcIconSvgWrapper, NcLoadingIcon, NcPasswordField },
	emits: ['unlocked'],
	data() {
		return { password: '', busy: false, error: '', mdiLockOutline, mdiLockOpenVariantOutline }
	},
	methods: {
		t,
		async unlock() {
			this.busy = true
			this.error = ''
			try {
				let status = (await api.unlock(this.password)).e2ee
				this.password = ''
				// Decrypt what arrived while locked (the server works for ~20 s per request).
				for (let i = 0; i < 30 && status.pending > 0; i++) {
					const before = status.pending
					status = (await api.decrypt()).e2ee
					if (status.pending >= before) break
				}
				this.$emit('unlocked', status)
			} catch (e) {
				this.error = e.message
			} finally {
				this.busy = false
			}
		},
	},
}
</script>

<style scoped>
.unlock__form { display: flex; flex-direction: column; align-items: stretch; gap: 12px; width: min(360px, 90vw); }
</style>
