// SPDX-License-Identifier: AGPL-3.0-or-later
import { afterEach, describe, expect, it, vi } from 'vitest'
import { createEditor } from '../../src/editor.js'

let editor = null
const make = (text, onChange = () => {}, onFiles = () => {}) => {
	const parent = document.createElement('div')
	document.body.append(parent)
	editor = createEditor(parent, text, onChange, 'Type here', onFiles)
	return { editor, parent }
}

afterEach(() => {
	editor?.destroy()
	document.body.innerHTML = ''
})

describe('createEditor', () => {
	it('shows the text and reports changes', () => {
		const onChange = vi.fn()
		const { editor } = make('Hello', onChange)
		expect(editor.getText()).toBe('Hello')
		editor.insert(' world')
		expect(onChange).toHaveBeenLastCalledWith(' worldHello')
		expect(editor.currentLine()).toBe(' worldHello')
		expect(editor.selectedText()).toBe('')
	})

	it('shows the placeholder while empty', () => {
		const { parent } = make('')
		expect(parent.querySelector('.cm-placeholder')?.textContent).toBe('Type here')
	})

	it('replaces all matches and counts only real changes', () => {
		const onChange = vi.fn()
		const { editor } = make('a1 b2 a3', onChange)
		expect(editor.replaceAll(/a(\d)/g, (m, d) => `x${d}`)).toBe(2)
		expect(editor.getText()).toBe('x1 b2 x3')
		expect(editor.replaceAll(/b2/g, 'b2')).toBe(0)
		expect(onChange).toHaveBeenCalledTimes(1)
	})

	it('takes over merged text without moving the cursor or adding it to the undo history', () => {
		const onChange = vi.fn()
		const { editor, parent } = make('one\ntwo\nthree', onChange)
		editor.insert('my ')
		editor.mergeText('my one\ntwo\nTHREE')
		expect(onChange).toHaveBeenLastCalledWith('my one\ntwo\nTHREE')
		editor.insert('own ')
		expect(editor.getText()).toBe('my own one\ntwo\nTHREE')
		const undo = () => parent.querySelector('.cm-content').dispatchEvent(new KeyboardEvent('keydown', { key: 'z', code: 'KeyZ', keyCode: 90, ctrlKey: true, bubbles: true, cancelable: true }))
		undo()
		undo()
		expect(editor.getText()).toBe('one\ntwo\nTHREE')
		editor.mergeText('one\ntwo\nTHREE')
		expect(onChange).toHaveBeenLastCalledWith('one\ntwo\nTHREE')
	})

	it('takes over text with Windows line ends without extra lines', () => {
		const { editor } = make('one\r\ntwo\r\nthree', () => {})
		editor.mergeText('one\r\nTWO\r\nthree\r\n')
		expect(editor.getText()).toBe('one\nTWO\nthree\n')
	})

	it('formats with the keyboard and from the toolbar', () => {
		const { editor, parent } = make('word')
		const event = new KeyboardEvent('keydown', { key: 'b', code: 'KeyB', keyCode: 66, ctrlKey: true, bubbles: true, cancelable: true })
		const outside = vi.fn()
		document.addEventListener('keydown', outside, { once: true })
		parent.querySelector('.cm-content').dispatchEvent(event)
		expect(editor.getText()).toBe('**word**')
		expect(event.defaultPrevented).toBe(true)
		expect(outside, 'no shortcut of Nextcloud as well').not.toHaveBeenCalled()
		document.removeEventListener('keydown', outside)
		editor.format('bold')
		expect(editor.getText()).toBe('word')
	})

	it('finds and replaces text', () => {
		const { editor, parent } = make('one two one')
		editor.find()
		const field = (name) => parent.querySelector(`.cm-search [name="${name}"]`)
		expect(field('search').placeholder).toBe('Find')
		field('search').value = 'one'
		field('replace').value = '1'
		field('replace').dispatchEvent(new Event('change', { bubbles: true }))
		field('search').dispatchEvent(new Event('change', { bubbles: true }))
		field('replaceAll').click()
		expect(editor.getText()).toBe('1 two 1')
	})

	it('hands pasted files to the caller', () => {
		const onFiles = vi.fn()
		const { parent } = make('', () => {}, onFiles)
		const file = new File(['x'], 'a.png', { type: 'image/png' })
		const event = new Event('paste', { bubbles: true, cancelable: true })
		event.clipboardData = { files: [file] }
		parent.querySelector('.cm-content').dispatchEvent(event)
		expect(onFiles).toHaveBeenCalledWith([file])
		expect(event.defaultPrevented).toBe(true)
	})

	it('leaves pasted text to the editor', () => {
		const onFiles = vi.fn()
		const { parent } = make('', () => {}, onFiles)
		const event = new Event('paste', { bubbles: true, cancelable: true })
		event.clipboardData = { files: [], getData: () => '' }
		parent.querySelector('.cm-content').dispatchEvent(event)
		expect(onFiles).not.toHaveBeenCalled()
	})
})
