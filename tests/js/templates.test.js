// SPDX-License-Identifier: AGPL-3.0-or-later
import { describe, expect, it } from 'vitest'
import { fillVariables, formatPattern, fromTemplate } from '../../src/templates.js'

/** Friday */
const NOW = new Date(2026, 11, 25, 9, 5, 7)
const fill = (text) => fillVariables(text, NOW, 'de')

describe('fillVariables', () => {
	it('replaces dates and times in the format of the language', () => {
		expect(fill('{{date}} | {{time}} | {{ datetime }}')).toBe('25.12.2026 | 09:05 | 25.12.2026 09:05')
		expect(fillVariables('{{date}}', NOW, 'en-GB')).toBe('25/12/2026')
	})

	it('knows the beginning of the week', () => {
		expect(fill('{{bowm}} {{bows}}')).toBe('21.12.2026 20.12.2026')
		expect(fillVariables('{{bowm}} {{bows}}', new Date(2026, 11, 27), 'de')).toBe('21.12.2026 27.12.2026')
	})

	it('has own date formats', () => {
		expect(fill('{{#custom_datetime}}YYYY-MM-DD{{/custom_datetime}} and {{#custom_datetime}}HH:mm{{/custom_datetime}}')).toBe('2026-12-25 and 09:05')
	})

	it('leaves everything else as it is', () => {
		expect(fill('{{project}} {{#if x}} $& {date}')).toBe('{{project}} {{#if x}} $& {date}')
	})
})

describe('formatPattern', () => {
	it.each([
		['dddd, D. MMMM YYYY [um] HH:mm', 'Freitag, 25. Dezember 2026 um 09:05'],
		['[Week] W/YY', 'Week 52/26'],
		['h:mm:ss a A', '9:05:07 am AM'],
	])('%s', (pattern, expected) => expect(formatPattern(NOW, pattern, 'de')).toBe(expected))

	it.each([[2026, 0, 1, '01'], [2027, 0, 3, '53'], [2024, 11, 30, '01'], [2026, 5, 15, '25']])('ISO week of %d-%d-%d', (y, m, d, expected) => {
		expect(formatPattern(new Date(y, m, d), 'WW')).toBe(expected)
	})
})

describe('fromTemplate', () => {
	it('uses the title and the text of the template', () => {
		expect(fromTemplate({ title: 'Diary {{date}}', body: 'At {{time}}' }, NOW, 'de')).toEqual({ title: 'Diary 25.12.2026', body: 'At 09:05', tags: [] })
	})

	it('takes title and tags from the settings of the Joplin plugin', () => {
		const body = '---\r\ntemplate_title: "Meeting: {{date}}"\r\ntemplate_tags: work, meeting , work,\r\n---\r\n\r\n# Agenda\r\n'
		expect(fromTemplate({ title: 'Meeting template', body }, NOW, 'de')).toEqual({ title: 'Meeting: 25.12.2026', body: '# Agenda\n', tags: ['work', 'meeting'] })
	})

	it('keeps a front matter that is not for the plugin', () => {
		const body = '---\ntitle: x\n---\ntext'
		expect(fromTemplate({ title: 'T', body }, NOW, 'de').body).toBe(body)
	})
})
