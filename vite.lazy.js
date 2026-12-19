// SPDX-License-Identifier: AGPL-3.0-or-later
// Keeps highlight.js and KaTeX out of the renderer chunk: Joplin's renderer requires them
// up front, this plugin hands it the stand-ins in src/lazy, which load them when a note needs them.
import { fileURLToPath } from 'node:url'

const stub = (name) => fileURLToPath(new URL(`./src/lazy/${name}.js`, import.meta.url))

export default function lazyRenderer() {
	return {
		name: 'joplinnc-lazy-renderer',
		enforce: 'pre',
		resolveId(source, importer) {
			if (!importer || !/[\\/]@joplin[\\/]renderer[\\/]/.test(importer)) return null
			const from = importer.replace(/\?.*$/, '')
			if (/^\.\/MdToHtml\/rules\/katex(\.js)?$/.test(source) && /[\\/]MdToHtml\.js$/.test(from)) return stub('katex')
			if (/^(\.\/|\.\.\/\.\.\/)highlight(\.js)?$/.test(source)) return stub('highlight')
			return null
		},
	}
}
