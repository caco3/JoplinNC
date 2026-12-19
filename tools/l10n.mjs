#!/usr/bin/env node
// SPDX-License-Identifier: AGPL-3.0-or-later
// Translations: l10n/<lang>.json is the source (Nextcloud's format); this writes the matching
// l10n/<lang>.js that Nextcloud loads in the browser, and lists strings of the UI that a
// language does not translate yet.
//   node tools/l10n.mjs            regenerate the .js files, report missing strings
//   node tools/l10n.mjs --check    only report (exit code 1 when something is missing or stale)
import { readdirSync, readFileSync, writeFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..')
const check = process.argv.includes('--check')

/** Strings passed to t() and n() in src/. */
export function uiStrings(root = ROOT) {
	const files = ['src', 'src/components'].flatMap((d) => readdirSync(join(root, d)).filter((f) => /\.(js|vue)$/.test(f)).map((f) => join(root, d, f)))
	const str = '\'((?:[^\'\\\\]|\\\\.)*)\''
	const singles = new Set()
	const plurals = new Set()
	for (const f of files) {
		const s = readFileSync(f, 'utf8')
		for (const m of s.matchAll(new RegExp(`\\bt\\(\\s*${str}`, 'g'))) singles.add(m[1].replace(/\\'/g, '\''))
		for (const m of s.matchAll(new RegExp(`\\bn\\(\\s*${str}\\s*,\\s*${str}`, 'g'))) plurals.add(`_${m[1]}_::_${m[2]}_`)
	}
	return [...singles, ...plurals]
}

export function jsFor(data) {
	return 'OC.L10N.register(\n\t"joplinnc",\n\t' + JSON.stringify(data.translations, null, '\t').replace(/\n/g, '\n\t') + ',\n"' + data.pluralForm + '");\n'
}

if (process.argv[1] === fileURLToPath(import.meta.url)) {
	const wanted = uiStrings()
	let problems = 0
	for (const file of readdirSync(join(ROOT, 'l10n')).filter((f) => f.endsWith('.json'))) {
		const data = JSON.parse(readFileSync(join(ROOT, 'l10n', file), 'utf8'))
		// en_GB only exists so that Nextcloud does not fall back to the browser's language: English is the source.
		const missing = file.startsWith('en') ? [] : wanted.filter((s) => !(s in data.translations))
		for (const s of missing) console.log(`${file}: missing ${JSON.stringify(s)}`)
		problems += missing.length
		const jsFile = join(ROOT, 'l10n', file.replace(/\.json$/, '.js'))
		const js = jsFor(data)
		let current = ''
		try {
			current = readFileSync(jsFile, 'utf8')
		} catch {
			// not written yet
		}
		if (current !== js) {
			if (check) {
				console.log(`${file}: the .js file is out of date (run node tools/l10n.mjs)`)
				problems++
			} else {
				writeFileSync(jsFile, js)
				console.log(`wrote ${jsFile}`)
			}
		}
	}
	process.exit(check && problems ? 1 : 0)
}
