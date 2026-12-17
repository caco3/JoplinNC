// SPDX-License-Identifier: AGPL-3.0-or-later
import { describe, expect, it } from 'vitest'
import { clickedDiagramId, diagramIdIn, diagramIds, diagramLink, replaceDiagram } from '../../src/drawio.js'

const A = 'a'.repeat(32)
const B = 'b'.repeat(32)
const C = 'c'.repeat(32)

describe('draw.io links (Joplin draw.io plugin format)', () => {
	it('writes links like the plugin', () => {
		expect(diagramLink(A)).toBe(`![drawio](:/${A})`)
	})

	it('finds diagrams but not other images', () => {
		const body = `![drawio](:/${A})\n![photo](:/${B})\ntext ![DrawIO](:/${C.toUpperCase()})`
		expect(diagramIds(body)).toEqual([A, C])
		expect(diagramIdIn(`see ![drawio](:/${A}) here`)).toBe(A)
		expect(diagramIdIn(`![photo](:/${B})`)).toBeNull()
	})

	it('replaces every link to the edited diagram and nothing else', () => {
		const body = `![drawio](:/${A})\n![drawio](:/${C})\n![drawio](:/${A})`
		expect(replaceDiagram(body, A, B)).toBe(`![drawio](:/${B})\n![drawio](:/${C})\n![drawio](:/${B})`)
	})
})

describe('clickedDiagramId', () => {
	it('returns the resource id of a clicked diagram image', () => {
		document.body.innerHTML = `<p><img alt="drawio" data-resource-id="${A}" src="x"><img alt="photo" data-resource-id="${B}" src="y"></p>`
		const [diagram, photo] = document.querySelectorAll('img')
		expect(clickedDiagramId(diagram)).toBe(A)
		expect(clickedDiagramId(photo)).toBeNull()
		expect(clickedDiagramId(document.body)).toBeNull()
	})
})
