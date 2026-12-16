// SPDX-License-Identifier: AGPL-3.0-or-later
import { translate } from '@nextcloud/l10n'

export const t = (text, vars) => translate('joplinnc', text, vars)

export function formatDate(ms) {
	if (!ms) return ''
	const d = new Date(ms)
	const now = new Date()
	if (d.toDateString() === now.toDateString()) {
		return d.toLocaleTimeString(undefined, { hour: '2-digit', minute: '2-digit' })
	}
	return d.toLocaleDateString(undefined, { year: d.getFullYear() === now.getFullYear() ? undefined : 'numeric', month: 'short', day: 'numeric' })
}

export function formatDateTime(ms) {
	return ms ? new Date(ms).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' }) : ''
}

export function formatRelative(seconds) {
	if (!seconds) return t('never')
	const diff = Math.max(0, Math.round(Date.now() / 1000 - seconds))
	if (diff < 60) return t('just now')
	if (diff < 3600) return t('{n} min ago', { n: Math.round(diff / 60) })
	return formatDateTime(seconds * 1000)
}
