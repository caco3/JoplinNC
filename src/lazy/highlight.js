// SPDX-License-Identifier: AGPL-3.0-or-later
// Stands in for @joplin/renderer/highlight.js (highlight.js with about 180 languages, the largest
// part of the renderer). The build points Joplin's renderer here (vite.lazy.js); renderer.js
// loads the real module before rendering a note that has code blocks or front matter.

let hljs = null
let loading = null

/** Loads highlight.js once. */
export function loadHighlight() {
	loading ??= import('@joplin/renderer/highlight.js').then((m) => {
		hljs = m.default?.default ?? m.default ?? m
	})
	return loading
}

const loaded = () => {
	if (!hljs) throw new Error('highlight.js is not loaded')
	return hljs
}

// Without highlight.js, Joplin's renderer shows code blocks as plain text.
export default {
	getLanguage: (name) => hljs?.getLanguage(name),
	highlight: (code, options) => loaded().highlight(code, options),
	highlightAuto: (code, languages) => loaded().highlightAuto(code, languages),
}
