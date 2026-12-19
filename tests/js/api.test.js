// SPDX-License-Identifier: AGPL-3.0-or-later
import { beforeEach, describe, expect, it, vi } from 'vitest'

const axios = vi.fn()
vi.mock('@nextcloud/axios', () => ({ default: (...args) => axios(...args) }))
vi.mock('@nextcloud/router', () => ({ generateUrl: (path) => '/index.php' + path }))

const { api, appUrl, resourceUrl } = await import('../../src/api.js')

describe('api', () => {
	beforeEach(() => {
		axios.mockReset()
	})

	it('calls the app routes and returns the data', async () => {
		axios.mockResolvedValue({ data: { ok: true } })
		expect(await api.updateNote('abc', { title: 'T' })).toEqual({ ok: true })
		expect(axios).toHaveBeenCalledWith({ method: 'put', url: '/index.php/apps/joplinnc/api/notes/abc', data: { title: 'T' }, params: undefined })
	})

	it('passes list filters as query parameters', async () => {
		axios.mockResolvedValue({ data: [] })
		await api.notes({ folderId: 'f', search: 'x' })
		expect(axios.mock.calls[0][0]).toMatchObject({ method: 'get', url: '/index.php/apps/joplinnc/api/notes', params: { folderId: 'f', search: 'x' } })
	})

	it('turns server errors into an Error with the message and status', async () => {
		axios.mockImplementation(async () => {
			throw Object.assign(new Error('Request failed'), { response: { status: 409, data: { error: 'Conflict' } } })
		})
		const error = await api.sync().catch((e) => e)
		expect(error.message).toBe('Conflict')
		expect(error.status).toBe(409)
	})

	it('reports network errors with status 0', async () => {
		axios.mockImplementation(async () => {
			throw new Error('Network Error')
		})
		const error = await api.state().catch((e) => e)
		expect(error.message).toBe('Network Error')
		expect(error.status).toBe(0)
	})

	it('uploads attachments as a form with a file name', async () => {
		axios.mockResolvedValue({ data: { id: 'r' } })
		await api.uploadResource(new Blob(['x'], { type: 'image/png' }), 'drawio-{}')
		const { data } = axios.mock.calls[0][0]
		expect(data).toBeInstanceOf(FormData)
		expect(data.get('file').name).toBe('pasted-file')
		expect(data.get('title')).toBe('drawio-{}')
	})

	it('builds resource links', () => {
		expect(appUrl('/x')).toBe('/index.php/apps/joplinnc/x')
		expect(resourceUrl('r1')).toBe('/index.php/apps/joplinnc/api/resources/r1')
		expect(resourceUrl('r1', true)).toBe('/index.php/apps/joplinnc/api/resources/r1?download=1')
	})
})
