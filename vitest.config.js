// SPDX-License-Identifier: AGPL-3.0-or-later
import { defineConfig } from 'vitest/config'
import lazyRenderer from './vite.lazy.js'

export default defineConfig({
	plugins: [lazyRenderer()],
	define: {
		'process.env.NODE_ENV': JSON.stringify('test'),
	},
	test: {
		environment: 'jsdom',
		include: ['tests/js/**/*.test.js'],
		// Process the stylesheets the renderer inlines (default: they are empty in tests).
		css: { include: [/katex/, /highlight\.js/] },
	},
})
