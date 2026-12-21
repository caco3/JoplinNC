// SPDX-License-Identifier: AGPL-3.0-or-later
import vue from '@vitejs/plugin-vue'
import { defineConfig } from 'vitest/config'
import lazyRenderer from './vite.lazy.js'

export default defineConfig({
	plugins: [vue(), lazyRenderer()],
	define: {
		'process.env.NODE_ENV': JSON.stringify('test'),
	},
	test: {
		environment: 'jsdom',
		include: ['tests/js/**/*.test.js'],
		setupFiles: ['tests/js/setup.js'],
		// @nextcloud/vue imports stylesheets: let Vite process it instead of Node.
		server: { deps: { inline: [/@nextcloud\/vue/] } },
		// Process the stylesheets the renderer inlines (default: they are empty in tests).
		css: { include: [/katex/, /highlight\.js/] },
	},
})
