// SPDX-License-Identifier: AGPL-3.0-or-later
// Stands in for Joplin's KaTeX rule (@joplin/renderer/MdToHtml/rules/katex.js, which pulls in
// KaTeX). The build points Joplin's renderer here (vite.lazy.js); renderer.js loads the real
// rule before rendering a note that may contain maths.

let rule = null
let css = ''
let loading = null

/** Loads KaTeX and Joplin's rule once. */
export function loadKatex() {
	loading ??= Promise.all([
		import('@joplin/renderer/MdToHtml/rules/katex.js'),
		import('katex/dist/katex.min.css?inline'),
	]).then(([m, style]) => {
		const mod = m.default ?? m
		rule = mod.plugin ? mod : mod.default
		css = style.default
	})
	return loading
}

/** KaTeX's stylesheet, empty until KaTeX is loaded. */
export const katexCss = () => css

// Until KaTeX is loaded, $…$ stays plain text.
export default {
	plugin: (markdownIt, options) => rule?.plugin(markdownIt, options),
	assets: (theme) => (rule ? rule.assets(theme) : []),
}
