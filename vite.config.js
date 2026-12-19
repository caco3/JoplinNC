// SPDX-License-Identifier: AGPL-3.0-or-later
import { createAppConfig } from '@nextcloud/vite-config'
import lazyRenderer from './vite.lazy.js'

export default createAppConfig({
	main: 'src/main.js',
	admin: 'src/admin.js',
}, {
	inlineCSS: true,
	// No Node crypto in the browser: its polyfill (crypto-browserify) brings elliptic, which has an
	// unfixed advisory (GHSA-848j-6mx2-7j84). Nothing of JoplinNC's needs it; a later import would fail the build.
	nodePolyfills: {
		protocolImports: true,
		exclude: ['crypto'],
	},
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
