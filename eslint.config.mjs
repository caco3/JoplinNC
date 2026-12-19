// SPDX-License-Identifier: AGPL-3.0-or-later
import { recommended } from '@nextcloud/eslint-config'

export default [
	...recommended,
	{
		ignores: ['js/', 'css/', 'vendor/', 'build/', 'tests/integration/results/'],
	},
	{
		// House style of this code base, kept where it differs from Nextcloud's.
		rules: {
			curly: ['error', 'multi-line'],
			'no-console': ['error', { allow: ['error', 'warn'] }],
			'@stylistic/list-style': 'off',
			'antfu/top-level-function': 'off',
			'vue/new-line-between-multi-line-property': 'off',
			'vue/first-attribute-linebreak': 'off',
			'vue/attribute-hyphenation': 'off',
			'vue/v-on-event-hyphenation': 'off',
			'vue/custom-event-name-casing': 'off',
			'jsdoc/require-jsdoc': 'off',
			'jsdoc/require-param': 'off',
			'jsdoc/require-param-description': 'off',
		},
	},
	{
		// Command-line scripts (integration tests, tools) run in Node and report on stdout.
		files: ['tests/integration/**', 'tools/**'],
		languageOptions: { globals: { process: 'readonly' } },
		rules: {
			'no-console': 'off',
			'@nextcloud/no-deprecated-globals': 'off',
		},
	},
]
