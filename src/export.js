// SPDX-License-Identifier: AGPL-3.0-or-later
/** Saves notes as a file: the server makes the archive (lib/Export/ExportService.php). */
import { api } from './api.js'
import { t } from './util.js'

/** Name of the list in an archive of what could not be exported. */
export const PROBLEMS_FILE = 'not-exported.txt'

/** Whether an archive was received to its end: an error in the middle of it cannot be reported otherwise. */
export async function isComplete(archive, format) {
	if (format === 'md') {
		const end = new Uint8Array(await archive.slice(-22).arrayBuffer())
		return end[0] === 0x50 && end[1] === 0x4B && end[2] === 5 && end[3] === 6
	}
	return archive.size % 512 === 0 && new Uint8Array(await archive.slice(-1024).arrayBuffer()).every((byte) => byte === 0)
}

/** Whether the archive lists something that is missing in it; the list is its last file. */
export async function hasProblems(archive) {
	return (await archive.slice(-262144).text()).includes(PROBLEMS_FILE)
}

/**
 * @param {'jex'|'md'} format
 * @param {{folder?: string, notes?: string[]}} what a notebook, some notes, or everything
 * @param {string} name of the file, without extension
 * @return {Promise<{complete: boolean}>} complete: false if something is missing, which the archive lists
 * @throws {Error} nothing was saved
 */
export async function saveExport(format, what, name) {
	const archive = await api.exportNotes({ format, ...what })
	if (!await isComplete(archive, format)) throw new Error(t('The file did not arrive completely.'))
	const link = document.createElement('a')
	link.href = URL.createObjectURL(archive)
	link.download = name.replace(/[\\/:*?"<>|\s]+/g, ' ').trim().slice(0, 80) + (format === 'md' ? '.zip' : '.jex')
	link.click()
	setTimeout(() => URL.revokeObjectURL(link.href), 60_000)
	return { complete: !await hasProblems(archive) }
}
