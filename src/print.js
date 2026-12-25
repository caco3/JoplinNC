// SPDX-License-Identifier: AGPL-3.0-or-later

/** Rendered images are loaded from the server; print without those that take longer. */
const IMAGE_TIMEOUT_MS = 15000

let lastFrame = null

/** Removes the note printed last from the page. */
export function forgetPrinted() {
	lastFrame?.remove()
	lastFrame = null
}

/**
 * Prints a note, or saves it as a PDF with the print dialog of the browser: only the note, in light
 * colours, from a hidden frame. The frame cannot run scripts, like the one of the note view.
 *
 * @param {object} note
 */
export async function printNote(note) {
	const { printTheme, renderNote } = await import('./renderer.js')
	const html = await renderNote(note, printTheme())
	lastFrame?.remove()
	const frame = lastFrame = document.createElement('iframe')
	frame.setAttribute('sandbox', 'allow-same-origin allow-modals')
	frame.setAttribute('aria-hidden', 'true')
	frame.tabIndex = -1
	frame.style.cssText = 'position: fixed; inset-inline-start: -10000px; width: 800px; height: 600px; border: 0;'
	frame.srcdoc = html
	const loaded = new Promise((resolve) => frame.addEventListener('load', resolve, { once: true }))
	document.body.append(frame)
	await loaded

	const doc = frame.contentDocument
	const style = doc.createElement('style')
	style.textContent = '@page { margin: 18mm 16mm; } body { background: #fff; } #rendered-md { padding: 0 !important; } '
		+ '.joplinnc-title { font: bold 24px sans-serif; margin: 0 0 16px; } '
		+ 'pre, img, table, blockquote { break-inside: avoid; } h1, h2, h3, h4 { break-after: avoid; } pre { white-space: pre-wrap !important; }'
	doc.head.append(style)
	if (note.title) {
		const heading = doc.createElement('h1')
		heading.className = 'joplinnc-title'
		heading.textContent = note.title
		doc.body.prepend(heading)
	}
	// The name suggested for a PDF.
	doc.title = note.title || 'Joplin'
	const pageTitle = document.title
	document.title = doc.title

	const images = [...doc.images].filter((image) => !image.complete)
		.map((image) => new Promise((resolve) => ['load', 'error'].forEach((event) => image.addEventListener(event, resolve, { once: true }))))
	await Promise.race([Promise.all(images), new Promise((resolve) => setTimeout(resolve, IMAGE_TIMEOUT_MS))])
	try {
		frame.contentWindow.focus()
		// The frame stays until the next time: some browsers return before the dialog is closed.
		frame.contentWindow.print()
	} finally {
		document.title = pageTitle
	}
}
