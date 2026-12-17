// SPDX-License-Identifier: AGPL-3.0-or-later
import { defineConfig } from 'vitest/config'

export default defineConfig({
	define: {
		'process.env.NODE_ENV': JSON.stringify('test'),
	},
	test: {
		environment: 'jsdom',
		include: ['tests/js/**/*.test.js'],
	},
})
