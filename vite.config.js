// SPDX-License-Identifier: AGPL-3.0-or-later

import { createAppConfig } from '@nextcloud/vite-config'
import { execFileSync } from 'node:child_process'
import lazyRenderer from './vite.lazy.js'

/**
 * The settings dialog of @nextcloud/vue shows "<app> <version>". @nextcloud/vite-config bakes in the version
 * of appinfo/info.xml, the 0.0.0 placeholder of the repository; the real one comes from git (tools/version.sh).
 */
const version = execFileSync('tools/version.sh', { encoding: 'utf8' }).trim()
const appName = 'joplinnc'

export default createAppConfig({
	main: 'src/main.js',
	admin: 'src/admin.js',
}, {
	appName,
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
			rollupOptions: {
				output: {
					// The same global variables as @nextcloud/vite-config sets, with the git version.
					intro: `const appName = ${JSON.stringify(appName)}; const appVersion = ${JSON.stringify(version)};`,
				},
			},
		},
	},
})
