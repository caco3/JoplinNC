<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<!-- Asks for one line of text, e.g. the name of a new notebook. -->
<template>
	<NcDialog :name="name"
		:open="true"
		:buttons="buttons"
		is-form
		@submit="submit"
		@update:open="$event || $emit('close')">
		<NcTextField ref="field"
			v-model="value"
			:label="label"
			:list="suggestions.length ? 'joplinnc-prompt-suggestions' : undefined" />
		<datalist v-if="suggestions.length" id="joplinnc-prompt-suggestions">
			<option v-for="text in suggestions" :key="text" :value="text" />
		</datalist>
	</NcDialog>
</template>

<script>
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { t } from '../util.js'

export default {
	name: 'PromptDialog',
	components: { NcDialog, NcTextField },
	props: {
		/** Title of the dialog. */
		name: { type: String, required: true },
		label: { type: String, required: true },
		/** Text of the button that accepts the input. */
		action: { type: String, required: true },
		suggestions: { type: Array, default: () => [] },
	},
	emits: ['submit', 'close'],
	data() {
		return { value: '' }
	},
	computed: {
		buttons() {
			return [
				{ label: t('Cancel'), type: 'button', callback: () => this.$emit('close') },
				{ label: this.action, type: 'submit', variant: 'primary' },
			]
		},
	},
	async mounted() {
		await this.$nextTick()
		this.$refs.field?.focus()
	},
	methods: {
		submit() {
			const value = this.value.trim()
			if (value) this.$emit('submit', value)
			this.$emit('close')
		},
	},
}
</script>
