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
	unlock: (password) => call('post', '/api/e2ee/unlock', { password }),
	lock: () => call('post', '/api/e2ee/lock'),
	decrypt: () => call('post', '/api/e2ee/decrypt'),
	sync: () => call('post', '/api/sync'),
	resetSync: () => call('post', '/api/sync/reset'),
	folders: () => call('get', '/api/folders'),
	notes: (params) => call('get', '/api/notes', undefined, params),
	note: (id) => call('get', '/api/notes/' + id),
	revisions: (id) => call('get', '/api/notes/' + id + '/revisions'),
	saveRevision: (id, data) => call('post', '/api/notes/' + id + '/revisions', data),
	saveSettings: (settings) => call('post', '/api/settings', { settings }),
	createNote: (data) => call('post', '/api/notes', data),
	updateNote: (id, changes) => call('put', '/api/notes/' + id, changes),
	trashNote: (id) => call('post', '/api/notes/' + id + '/trash'),
	restoreNote: (id) => call('post', '/api/notes/' + id + '/restore'),
	createFolder: (title, parentId = '') => call('post', '/api/folders', { title, parentId }),
	renameFolder: (id, title) => call('put', '/api/folders/' + id, { title }),
	moveFolder: (id, parentId) => call('post', '/api/folders/' + id + '/move', { parentId }),
	trashFolder: (id) => call('post', '/api/folders/' + id + '/trash'),
	restoreFolder: (id) => call('post', '/api/folders/' + id + '/restore'),
	/** Changes several notes, see EditController::changeNotes(). */
	changeNotes: (ids, action, value = '') => call('post', '/api/notes/batch', { ids, action, value }),
	renameTag: (id, title) => call('put', '/api/tags/' + id, { title }),
	deleteTag: (id) => call('delete', '/api/tags/' + id),
	emptyTrash: (folder = '') => call('post', '/api/trash/empty', { folder }),
	deleteNote: (id) => call('delete', '/api/notes/' + id),
	addTag: (id, title) => call('post', '/api/notes/' + id + '/tags', { title }),
	removeTag: (id, tagId) => call('delete', '/api/notes/' + id + '/tags/' + tagId),
	uploadResource(file, title = '') {
		const form = new FormData()
		form.append('file', file, file.name || 'pasted-file')
		if (title) form.append('title', title)
		return call('post', '/api/resources', form)
	},
	connection: () => call('get', '/api/connection'),
	saveConnection: (data) => call('post', '/api/connection', data),
	testConnection: () => call('post', '/api/connection/test'),
	deleteConnection: () => call('delete', '/api/connection'),
}

export const resourceUrl = (id, download = false) => appUrl('/api/resources/' + id) + (download ? '?download=1' : '')
