// SPDX-License-Identifier: AGPL-3.0-or-later
import { readdirSync, readFileSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'
import { jsFor, uiStrings } from '../../tools/l10n.mjs'

const ROOT = join(import.meta.dirname, '../..')
const placeholders = (s) => (s.match(/\{\w+\}/g) || []).sort()
const languages = readdirSync(join(ROOT, 'l10n')).filter((f) => f.endsWith('.json'))

describe.each(languages)('translation %s', (file) => {
	const data = JSON.parse(readFileSync(join(ROOT, 'l10n', file), 'utf8'))

	// en_GB is the English source as it is: it only keeps Nextcloud from falling back to the browser's language.
	it.skipIf(file.startsWith('en'))('translates every string of the UI', () => {
		expect(uiStrings().filter((s) => !(s in data.translations))).toEqual([])
	})

	it('keeps the placeholders', () => {
		for (const [key, value] of Object.entries(data.translations)) {
			const keys = key.startsWith('_') ? key.slice(1, -1).split('_::_') : [key]
			for (const v of [].concat(value)) expect(placeholders(v), key).toEqual(placeholders(keys.at(-1)))
		}
	})

	it('has an up-to-date .js file', () => {
		expect(readFileSync(join(ROOT, 'l10n', file.replace(/\.json$/, '.js')), 'utf8')).toBe(jsFor(data))
	})
})
