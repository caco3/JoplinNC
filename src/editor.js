// SPDX-License-Identifier: AGPL-3.0-or-later
// Markdown editor (CodeMirror 6), loaded on demand when a note is edited.
import { defaultKeymap, history, historyKeymap, indentWithTab } from '@codemirror/commands'
import { markdown, markdownLanguage } from '@codemirror/lang-markdown'
import { defaultHighlightStyle, HighlightStyle, syntaxHighlighting } from '@codemirror/language'
import { EditorState, Transaction } from '@codemirror/state'
import { drawSelection, EditorView, highlightActiveLine, keymap, placeholder } from '@codemirror/view'
import { tags } from '@lezer/highlight'
import { textChanges } from './merge.js'

const markdownStyle = HighlightStyle.define([
	{ tag: tags.heading1, fontSize: '1.5em', fontWeight: 'bold' },
	{ tag: tags.heading2, fontSize: '1.3em', fontWeight: 'bold' },
	{ tag: tags.heading3, fontSize: '1.15em', fontWeight: 'bold' },
	{ tag: [tags.heading4, tags.heading5, tags.heading6], fontWeight: 'bold' },
	{ tag: tags.strong, fontWeight: 'bold' },
	{ tag: tags.emphasis, fontStyle: 'italic' },
	{ tag: tags.strikethrough, textDecoration: 'line-through' },
	{ tag: [tags.link, tags.url], color: 'var(--color-primary-element)' },
	{ tag: tags.monospace, fontFamily: 'var(--font-face-monospace, monospace)' },
	{ tag: tags.quote, color: 'var(--color-text-maxcontrast)' },
])

const theme = EditorView.theme({
	'&': { height: '100%', fontSize: '15px', color: 'var(--color-main-text)', backgroundColor: 'var(--color-main-background)' },
	'.cm-scroller': { fontFamily: 'var(--font-face, sans-serif)', lineHeight: '1.6', overflow: 'auto' },
	'.cm-content': { padding: '12px 20px 40vh', caretColor: 'var(--color-main-text)' },
	'&.cm-focused': { outline: 'none' },
	'.cm-activeLine': { backgroundColor: 'var(--color-background-hover)' },
	'.cm-selectionBackground, &.cm-focused .cm-selectionBackground, ::selection': { backgroundColor: 'var(--color-primary-element-light) !important' },
	'.cm-cursor': { borderLeftColor: 'var(--color-main-text)' },
	'.cm-placeholder': { color: 'var(--color-text-maxcontrast)' },
})

/**
 * @param {HTMLElement} parent element to mount into
 * @param {string} doc initial text
 * @param {(text: string) => void} onChange called after every change
 * @param {string} placeholderText shown while empty
 * @param {(files: File[]) => void} onFiles called with files pasted or dropped into the editor
 */
export function createEditor(parent, doc, onChange, placeholderText, onFiles = () => {}) {
	const view = new EditorView({
		parent,
		state: EditorState.create({
			doc,
			extensions: [
				history(),
				drawSelection(),
				highlightActiveLine(),
				EditorView.lineWrapping,
				markdown({ base: markdownLanguage }),
				syntaxHighlighting(markdownStyle),
				syntaxHighlighting(defaultHighlightStyle, { fallback: true }),
				keymap.of([...defaultKeymap, ...historyKeymap, indentWithTab]),
				placeholder(placeholderText),
				theme,
				EditorView.domEventHandlers({
					paste(event) {
						const files = [...(event.clipboardData?.files || [])]
						if (!files.length) return false
						event.preventDefault()
						onFiles(files)
						return true
					},
					drop(event, view) {
						const files = [...(event.dataTransfer?.files || [])]
						if (!files.length) return false
						event.preventDefault()
						const pos = view.posAtCoords({ x: event.clientX, y: event.clientY })
						if (pos !== null) view.dispatch({ selection: { anchor: pos } })
						onFiles(files)
						return true
					},
				}),
				EditorView.updateListener.of((update) => {
					if (update.docChanged) onChange(update.state.doc.toString())
				}),
			],
		}),
	})
	return {
		getText: () => view.state.doc.toString(),
		/** Inserts text at the cursor (replacing the selection). */
		insert(text) {
			view.dispatch(view.state.replaceSelection(text))
			view.focus()
		},
		/** The selected text, or '' when nothing is selected. */
		selectedText() {
			const { from, to } = view.state.selection.main
			return view.state.sliceDoc(from, to)
		},
		/** Text of the line with the cursor. */
		currentLine: () => view.state.doc.lineAt(view.state.selection.main.head).text,
		/** Replaces every match of a global regular expression, keeping the cursor and undo history. */
		replaceAll(regex, replacement) {
			const text = view.state.doc.toString()
			const changes = [...text.matchAll(regex)]
				.map((m) => ({ from: m.index, to: m.index + m[0].length, insert: typeof replacement === 'function' ? replacement(...m) : replacement }))
				.filter((c) => c.insert !== text.slice(c.from, c.to))
			if (changes.length) view.dispatch({ changes })
			return changes.length
		},
		/** Takes over changes made elsewhere: the cursor stays, and undo only takes back what was typed here. */
		mergeText(text) {
			// The editor has "\n" as line end, whatever the note has: "\r" would become a line of its own.
			const changes = textChanges(view.state.doc.toString(), text.replace(/\r\n?/g, '\n'))
			if (changes.length) view.dispatch({ changes, annotations: Transaction.addToHistory.of(false) })
		},
		focus: () => view.focus(),
		destroy: () => view.destroy(),
	}
}
