// SPDX-License-Identifier: AGPL-3.0-or-later
// draw.io diagrams in the format of the Joplin draw.io plugin (com.github.marc0l92.joplin-plugin-drawio):
// an SVG or PNG attachment with the diagram embedded, titled `drawio-{"sketch":false}`,
// linked as `![drawio](:/<id>)`. Editing saves a new attachment and replaces the link.
import { loadState } from '@nextcloud/initial-state'
import { api, resourceUrl } from './api.js'

export const DRAWIO_TITLE = 'drawio-{"sketch":false}'

/** URL of the draw.io editor, or '' when the admin turned diagrams off. */
export const drawioUrl = () => {
	try {
		return loadState('joplinnc', 'drawio', '')
	} catch {
		return ''
	}
}

export const diagramLink = (id) => `![drawio](:/${id})`

export const LINK_RE = /!\[drawio\]\(:\/([a-f0-9]{32})\)/gi

/** Id of the first diagram linked in a piece of text, or null. */
export function diagramIdIn(text) {
	const m = /!\[drawio\]\(:\/([a-f0-9]{32})\)/i.exec(text || '')
	return m ? m[1].toLowerCase() : null
}

/** The draw.io diagram id of a clicked element in a rendered note, or null. */
export function clickedDiagramId(target) {
	const img = target?.closest?.('img[alt="drawio" i]')
	const id = img?.getAttribute('data-resource-id') || /:\/?([a-f0-9]{32})|resources\/([a-f0-9]{32})/i.exec(img?.getAttribute('src') || '')?.slice(1).find(Boolean)
	return id ? id.toLowerCase() : null
}

/** Marks diagrams in a rendered note as editable. */
export function markDiagrams(doc, label) {
	for (const img of doc.querySelectorAll('img[alt="drawio" i]')) {
		img.title = label
		img.style.cursor = 'pointer'
		img.style.outlineOffset = '4px'
		img.addEventListener('mouseenter', () => {
			img.style.outline = '2px dashed currentColor'
		})
		img.addEventListener('mouseleave', () => {
			img.style.outline = ''
		})
	}
}

/** Ids of all diagrams in a note body. */
export function diagramIds(body) {
	return [...(body || '').matchAll(LINK_RE)].map((m) => m[1].toLowerCase())
}

/** Replaces every link to diagram oldId with newId. */
export function replaceDiagram(body, oldId, newId) {
	return body.replace(LINK_RE, (match, id) => (id.toLowerCase() === oldId ? diagramLink(newId) : match))
}

/** Loads an attachment as a data: URL for the editor. */
export async function loadDiagram(id) {
	const response = await fetch(resourceUrl(id), { credentials: 'same-origin', cache: 'no-store' })
	if (!response.ok) throw new Error(response.statusText || String(response.status))
	const blob = await response.blob()
	return await new Promise((resolve, reject) => {
		const reader = new FileReader()
		reader.onload = () => resolve(reader.result)
		reader.onerror = () => reject(reader.error)
		reader.readAsDataURL(blob)
	})
}

/** Uploads an exported diagram (data: URL) as a new attachment; returns the resource. */
export async function saveDiagram(dataUrl, title = DRAWIO_TITLE) {
	const match = /^data:(image\/(png|svg\+xml));base64,(.*)$/s.exec(dataUrl)
	if (!match) throw new Error('Unexpected data from draw.io')
	const bytes = Uint8Array.from(atob(match[3]), (c) => c.charCodeAt(0))
	const ext = match[2] === 'png' ? 'png' : 'svg'
	const file = new File([bytes], 'diagram.' + ext, { type: match[1] })
	const { resource } = await api.uploadResource(file, title.startsWith('drawio-') ? title : DRAWIO_TITLE)
	return resource
}
