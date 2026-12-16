// SPDX-License-Identifier: AGPL-3.0-or-later
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'

export const appUrl = (path) => generateUrl('/apps/joplinnc' + path)

async function call(method, path, data, params) {
	try {
		const response = await axios({ method, url: appUrl(path), data, params })
		return response.data
	} catch (e) {
		const message = e.response?.data?.error || e.message
		throw new Error(message)
	}
}

export const api = {
	state: () => call('get', '/api/state'),
	sync: () => call('post', '/api/sync'),
	resetSync: () => call('post', '/api/sync/reset'),
	folders: () => call('get', '/api/folders'),
	notes: (params) => call('get', '/api/notes', undefined, params),
	note: (id) => call('get', '/api/notes/' + id),
	saveSettings: (settings) => call('post', '/api/settings', { settings }),
	connection: () => call('get', '/api/connection'),
	saveConnection: (data) => call('post', '/api/connection', data),
	testConnection: () => call('post', '/api/connection/test'),
	deleteConnection: () => call('delete', '/api/connection'),
}

export const resourceUrl = (id, download = false) => appUrl('/api/resources/' + id) + (download ? '?download=1' : '')
