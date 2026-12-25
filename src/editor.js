// SPDX-License-Identifier: AGPL-3.0-or-later
// Markdown editor (CodeMirror 6), loaded on demand when a note is edited.
import { defaultKeymap, history, historyKeymap, indentWithTab } from '@codemirror/commands'
import { markdown, markdownLanguage } from '@codemirror/lang-markdown'
import { defaultHighlightStyle, HighlightStyle, syntaxHighlighting } from '@codemirror/language'
import { openSearchPanel, search, searchKeymap } from '@codemirror/search'
import { EditorState, Transaction } from '@codemirror/state'
import { drawSelection, EditorView, highlightActiveLine, keymap, placeholder } from '@codemirror/view'
import { tags } from '@lezer/highlight'
import { COMMANDS } from './format.js'
import { textChanges } from './merge.js'
import { t } from './util.js'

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
	'.cm-panels': { backgroundColor: 'var(--color-main-background)', color: 'var(--color-main-text)', borderBottom: '1px solid var(--color-border)' },
	'.cm-panel.cm-search': { display: 'flex', flexWrap: 'wrap', alignItems: 'center', gap: '4px 8px', padding: '6px 44px 6px 20px', fontSize: '14px' },
	'.cm-panel.cm-search br': { flexBasis: '100%', height: 0, content: '""' },
	'.cm-panel.cm-search .cm-textfield': { fontSize: '14px', margin: 0, minHeight: '34px', width: '200px' },
	'.cm-panel.cm-search .cm-button': { backgroundImage: 'none', border: '1px solid var(--color-border-dark)', borderRadius: 'var(--border-radius, 4px)', fontSize: '14px', fontWeight: 'normal', margin: 0, minHeight: '34px', padding: '0 12px' },
	// Seldom needed, and the panel is narrow next to the preview.
	'.cm-panel.cm-search [name=select]': { display: 'none' },
	'.cm-panel.cm-search label': { display: 'inline-flex', alignItems: 'center', gap: '4px', fontSize: '14px', margin: 0 },
	'.cm-panel.cm-search input[type=checkbox]': { margin: 0, minHeight: 'auto', width: 'auto' },
	'.cm-panel.cm-search [name=close]': { top: '6px', right: '8px', width: '34px', minHeight: '34px', fontSize: '20px' },
	'.cm-searchMatch': { backgroundColor: 'var(--color-warning, #ffe08a)', color: 'inherit' },
	'.cm-searchMatch-selected': { outline: '2px solid var(--color-primary-element)' },
	'.cm-placeholder': { color: 'var(--color-text-maxcontrast)' },
})

/** The shortcuts of Joplin's Markdown editor. */
const FORMAT_KEYS = [['Mod-b', 'bold'], ['Mod-i', 'italic'], ['Mod-`', 'code'], ['Mod-k', 'link']]

/** The texts of CodeMirror's search panel. */
const searchPhrases = () => ({
	Find: t('Find'),
	Replace: t('Replace with'),
	next: t('Next'),
	previous: t('Previous'),
	all: t('Select all matches'),
	'match case': t('Match case'),
	regexp: t('Regular expression'),
	'by word': t('Whole words'),
	replace: t('Replace'),
	'replace all': t('Replace all'),
	close: t('Close'),
	'current match': t('current match'),
	'on line': t('on line'),
	'replaced match on line $': t('Replaced on line $'),
	'replaced $ matches': t('Replaced matches: $'),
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
				search({ top: true }),
				EditorState.phrases.of(searchPhrases()),
				keymap.of([
					...FORMAT_KEYS.map(([key, command]) => ({ key, run: COMMANDS[command], stopPropagation: true })),
					// Not also Nextcloud's own search.
					...searchKeymap.map((binding) => ({ ...binding, stopPropagation: true })),
					...defaultKeymap, ...historyKeymap, indentWithTab,
				]),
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
		/** Runs a formatting command (see format.js) on the selection. */
		format(command) {
			COMMANDS[command](view)
			view.focus()
		},
		/** Opens the panel to find and replace text in the note. */
		find: () => openSearchPanel(view),
		focus: () => view.focus(),
		destroy: () => view.destroy(),
	}
}
