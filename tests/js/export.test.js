// SPDX-License-Identifier: AGPL-3.0-or-later
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

const api = { exportNotes: vi.fn() }
vi.mock('../../src/api.js', () => ({ api }))
const { saveExport } = await import('../../src/export.js')

const zipEnd = new Uint8Array([0x50, 0x4B, 5, 6, ...Array(18).fill(0)])

describe('saveExport', () => {
	let saved
	beforeEach(() => {
		saved = []
		URL.createObjectURL = vi.fn(() => 'blob:x')
		URL.revokeObjectURL = vi.fn()
		vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(function() {
			saved.push([this.download, this.href])
		})
	})
	afterEach(() => vi.restoreAllMocks())

	it('saves the archive under the name of what was exported', async () => {
		api.exportNotes.mockResolvedValue(new Blob(['data', zipEnd]))
		expect(await saveExport('md', { folder: 'f1' }, 'Work: plans/2027?')).toEqual({ complete: true })
		expect(api.exportNotes).toHaveBeenCalledWith({ format: 'md', folder: 'f1' })
		api.exportNotes.mockResolvedValue(new Blob([new Uint8Array(1536)]))
		await saveExport('jex', { notes: ['n1'] }, 'Joplin')
		expect(saved).toEqual([['Work plans 2027.zip', 'blob:x'], ['Joplin.jex', 'blob:x']])
	})

	it('tells when the archive lists something that is missing in it', async () => {
		api.exportNotes.mockResolvedValue(new Blob(['x'.repeat(300_000), 'not-exported.txt', zipEnd]))
		expect(await saveExport('md', {}, 'Joplin')).toEqual({ complete: false })
	})

	it.each([['md', new Uint8Array(100)], ['md', new Uint8Array(0)], ['jex', new Uint8Array(1000)], ['jex', new Uint8Array(1024).fill(1)]])('saves nothing that is cut off: %s', async (format, data) => {
		api.exportNotes.mockResolvedValue(new Blob([data]))
		await expect(saveExport(format, {}, 'Joplin')).rejects.toThrow('did not arrive completely')
		expect(saved).toEqual([])
	})
})
