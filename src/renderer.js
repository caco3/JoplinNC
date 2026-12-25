// SPDX-License-Identifier: AGPL-3.0-or-later
// Renders a Joplin note exactly like the Joplin apps do, using Joplin's own
// renderer (@joplin/renderer, AGPL-3.0), then sanitizes the result.
import MarkupToHtml from '@joplin/renderer/MarkupToHtml.js'
import DOMPurify from 'dompurify'
import { resourceUrl } from './api.js'
import { loadHighlight } from './lazy/highlight.js'
import { katexCss, loadKatex } from './lazy/katex.js'

import hljsDark from 'highlight.js/styles/atom-one-dark.css?inline'
import hljsLight from 'highlight.js/styles/atom-one-light.css?inline'

const IMAGE_MIMES = ['image/png', 'image/jpeg', 'image/jpg', 'image/gif', 'image/webp', 'image/avif', 'image/bmp', 'image/svg+xml']

const ResourceModel = {
	isResourceUrl: (url) => typeof url === 'string' && /^:\/[a-f0-9]{32}/i.test(url),
	urlToId: (url) => url.substr(2, 32).toLowerCase(),
	filename: (resource) => resource.id,
	isSupportedImageMimeType: (mime) => IMAGE_MIMES.includes((mime || '').toLowerCase()),
}

const markupToHtml = new MarkupToHtml({ ResourceModel })

/**
 * @param {object} note note from /api/notes/{id}
 * @param {object} theme colours taken from the Nextcloud theme
 * @return {Promise<string>} a complete HTML document for a sandboxed iframe
 */
/** Joplin theme values derived from the current Nextcloud theme. */
export function nextcloudTheme() {
	const css = getComputedStyle(document.body)
	const v = (name, fallback) => css.getPropertyValue(name).trim() || fallback
	const background = v('--color-main-background', '#ffffff')
	const dark = isDark(background)
	return {
		appearance: dark ? 'dark' : 'light',
		color: v('--color-main-text', dark ? '#dddddd' : '#222222'),
		backgroundColor: background,
		colorFaded: v('--color-text-maxcontrast', '#767676'),
		urlColor: v('--color-primary-element', '#0082c9'),
		codeColor: v('--color-main-text', '#222222'),
		codeBackgroundColor: v('--color-background-dark', '#f0f0f0'),
		codeBorderColor: v('--color-border', '#dddddd'),
		tableBackgroundColor: background,
		oddBackgroundColor: v('--color-background-hover', '#f5f5f5'),
		fontFamily: v('--font-face', 'sans-serif'),
		noteViewerFontSize: 15,
	}
}

/** Black on white, whatever the theme of the user is. */
export const printTheme = () => ({
	appearance: 'light',
	color: '#000000',
	backgroundColor: '#ffffff',
	colorFaded: '#555555',
	urlColor: '#00578a',
	codeColor: '#000000',
	codeBackgroundColor: '#f3f3f3',
	codeBorderColor: '#cccccc',
	tableBackgroundColor: '#ffffff',
	oddBackgroundColor: '#f6f6f6',
	fontFamily: 'sans-serif',
	noteViewerFontSize: 14,
})

function isDark(color) {
	const m = color.match(/^#?([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})/i)
	if (!m) return false
	const [r, g, b] = m.slice(1).map((h) => parseInt(h, 16))
	return (0.299 * r + 0.587 * g + 0.114 * b) < 128
}

/**
 * Loads the parts of the renderer a note needs: highlight.js for code blocks and front matter,
 * KaTeX for maths. Generous on purpose: a missed part only means plain text.
 */
function loadParts(body) {
	const parts = []
	if (/(^|\n)\s*(```|~~~)|^---\s*\n/.test(body)) parts.push(loadHighlight())
	if (body.includes('$')) parts.push(loadKatex())
	return Promise.all(parts)
}

export async function renderNote(note, theme) {
	const resources = {}
	for (const r of Object.values(note.resources || {})) {
		resources[r.id] = {
			item: { id: r.id, mime: r.mime, title: r.title, updated_time: r.updatedTime, file_extension: r.fileExtension },
			localState: { fetch_status: 2 }, // "done": the server fetches it on demand
		}
	}

	await loadParts(note.body || '')
	const result = await markupToHtml.render(note.markupLanguage || 1, note.body || '', theme, {
		bodyOnly: true,
		splitted: true,
		resources,
		linkRenderingType: 2,
		itemIdToUrl: (id) => (resources[id] ? resourceUrl(id) : null),
		plugins: {},
	})

	const html = DOMPurify.sanitize(result.html, {
		ADD_ATTR: ['data-resource-id', 'data-joplin-language', 'data-joplin-source-open', 'data-joplin-source-close', 'target'],
		FORBID_TAGS: ['style', 'form'],
	})
	const css = (result.cssStrings || []).join('\n')

	return `<!DOCTYPE html><html><head><meta charset="utf-8">
<style>${katexCss()}</style><style>${theme.appearance === 'dark' ? hljsDark : hljsLight}</style><style>${css}</style>
<style>
	html, body { margin: 0; padding: 0; }
	#rendered-md { padding: 4px 20px 40px 32px; }
	img { max-width: 100%; height: auto; }
	.joplin-source { display: none; }
	input[type=checkbox] { cursor: pointer; }
	body.joplinnc-readonly input[type=checkbox] { pointer-events: none; }
	mark.joplinnc-hit { background: #ffe066; color: #000; border-radius: 2px; }
</style></head>
<body><div id="rendered-md">${html}</div></body></html>`
}
