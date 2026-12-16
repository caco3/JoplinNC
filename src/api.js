// SPDX-License-Identifier: AGPL-3.0-or-later
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'

export const appUrl = (path) => generateUrl('/apps/joplinnc' + path)

async function call(method, path, data, params) {
	try {
		const response = await axios({ method, url: appUrl(path), data, params })
		return response.data
	} catch (e) {
		const error = new Error(e.response?.data?.error || e.message)
		error.status = e.response?.status || 0
		throw error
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
	createNote: (data) => call('post', '/api/notes', data),
	updateNote: (id, changes) => call('put', '/api/notes/' + id, changes),
	trashNote: (id) => call('post', '/api/notes/' + id + '/trash'),
	restoreNote: (id) => call('post', '/api/notes/' + id + '/restore'),
	createFolder: (title, parentId = '') => call('post', '/api/folders', { title, parentId }),
	renameFolder: (id, title) => call('put', '/api/folders/' + id, { title }),
	connection: () => call('get', '/api/connection'),
	saveConnection: (data) => call('post', '/api/connection', data),
	testConnection: () => call('post', '/api/connection/test'),
	deleteConnection: () => call('delete', '/api/connection'),
}

export const resourceUrl = (id, download = false) => appUrl('/api/resources/' + id) + (download ? '?download=1' : '')
