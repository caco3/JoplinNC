// SPDX-License-Identifier: AGPL-3.0-or-later
import { createAppConfig } from '@nextcloud/vite-config'
import lazyRenderer from './vite.lazy.js'

export default createAppConfig({
	main: 'src/main.js',
	admin: 'src/admin.js',
}, {
	inlineCSS: true,
	// Joplin's renderer is CommonJS and references a few Node globals.
	config: {
		plugins: [lazyRenderer()],
		define: {
			'process.env.NODE_ENV': JSON.stringify('production'),
		},
		build: {
			chunkSizeWarningLimit: 4000,
		},
	},
})
