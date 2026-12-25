// SPDX-License-Identifier: AGPL-3.0-or-later
import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent } from 'vue'

const api = { updateNote: vi.fn(), revisions: vi.fn(), saveRevision: vi.fn(), uploadResource: vi.fn() }
const renderNote = vi.fn()
const drawio = { url: 'https://draw.example/', loadDiagram: vi.fn(), saveDiagram: vi.fn() }
let fake
let onChange
let onFiles

vi.mock('../../../src/api.js', () => ({ api }))
vi.mock('../../../src/renderer.js', () => ({ renderNote: (...args) => renderNote(...args), nextcloudTheme: () => ({}) }))
vi.mock('../../../src/editor.js', () => ({
	createEditor: (parent, doc, change, placeholder, files) => {
		onChange = change
		onFiles = files
		fake = {
			doc, placeholder, line: '', selection: '',
			focus: vi.fn(), destroy: vi.fn(), insert: vi.fn(), replaceAll: vi.fn(),
			mergeText: vi.fn((text) => change(text)), format: vi.fn(), find: vi.fn(),
			currentLine() {
				return this.line
			},
			selectedText() {
				return this.selection
			},
		}
		return fake
	},
}))
vi.mock('../../../src/drawio.js', async (importOriginal) => ({
	...await importOriginal(),
	drawioUrl: () => drawio.url,
	loadDiagram: (...args) => drawio.loadDiagram(...args),
	saveDiagram: (...args) => drawio.saveDiagram(...args),
}))
vi.mock('../../../src/components/NoteLinkDialog.vue', () => ({
	default: defineComponent({ name: 'NoteLinkDialog', props: ['excludeId'], emits: ['pick', 'close'], template: '<div class="link-stub" />' }),
}))
vi.mock('../../../src/components/DiagramDialog.vue', () => ({
	default: defineComponent({ name: 'DiagramDialog', props: ['data', 'save'], emits: ['close'], template: '<div class="diagram-stub" />' }),
}))

const { default: NoteEditor } = await import('../../../src/components/NoteEditor.vue')

const ID = 'a'.repeat(32)
const OTHER = 'b'.repeat(32)
const note = { id: 'n1', title: 'My note', body: 'text', baseUpdatedTime: Date.now() - 1000, resources: {} }
const mounted = []

async function edit(props = {}) {
	const wrapper = mount(NoteEditor, { props: { note, ...props }, attachTo: document.body })
	mounted.push(wrapper)
	await flushPromises()
	return wrapper
}
const type = (wrapper, text) => {
	onChange(text)
	return wrapper.vm.$nextTick()
}

describe('NoteEditor', () => {
	beforeEach(() => {
		Object.values(api).forEach((f) => f.mockReset())
		api.updateNote.mockImplementation(async (id, data) => ({ note: { ...note, ...data, baseUpdatedTime: 2000 } }))
		api.revisions.mockResolvedValue({ revisions: [] })
		api.saveRevision.mockResolvedValue({})
		renderNote.mockReset()
		renderNote.mockResolvedValue('<p>preview</p>')
		drawio.url = 'https://draw.example/'
		drawio.loadDiagram.mockReset()
		drawio.saveDiagram.mockReset()
	})
	afterEach(() => {
		vi.useRealTimers()
		vi.restoreAllMocks()
		mounted.splice(0).forEach((w) => w.unmount())
		document.body.innerHTML = ''
	})

	describe('starting', () => {
		it('shows the note in the editor and focuses the text, or the title of a new note', async () => {
			const wrapper = await edit()
			expect(fake.doc).toBe('text')
			expect(wrapper.find('.note-editor__title').element.value).toBe('My note')
			expect(fake.focus).toHaveBeenCalled()
			const fresh = await edit({ note: { ...note, id: 'n2', title: '' } })
			expect(document.activeElement).toBe(fresh.find('.note-editor__title').element)
		})

		it('starts "saved" and moves from the title to the text with Enter', async () => {
			const wrapper = await edit()
			expect(wrapper.find('[role=status]').text()).toBe('Saved')
			fake.focus.mockClear()
			await wrapper.find('.note-editor__title').trigger('keydown.enter')
			expect(fake.focus).toHaveBeenCalled()
		})

		it('has no editor if it is closed before CodeMirror was loaded', async () => {
			const wrapper = mount(NoteEditor, { props: { note }, attachTo: document.body })
			wrapper.unmount()
			await flushPromises()
			expect(wrapper.vm.editor).toBeNull()
		})

		it('only offers diagrams when the administrator allowed them', async () => {
			const on = await edit()
			expect(on.find('button[aria-label=Diagram]').exists()).toBe(true)
			drawio.url = ''
			const off = await edit()
			expect(off.find('button[aria-label=Diagram]').exists()).toBe(false)
		})
	})

	describe('saving', () => {
		it('saves a moment after the last keystroke, with the base time', async () => {
			vi.useFakeTimers()
			const wrapper = await edit()
			await type(wrapper, 'one')
			expect(wrapper.find('[role=status]').text()).toBe('Unsaved changes')
			await vi.advanceTimersByTimeAsync(1000)
			expect(api.updateNote).not.toHaveBeenCalled()
			await type(wrapper, 'one two')
			await vi.advanceTimersByTimeAsync(1000)
			expect(api.updateNote).not.toHaveBeenCalled()
			await vi.advanceTimersByTimeAsync(1000)
			expect(api.updateNote).toHaveBeenCalledTimes(1)
			expect(api.updateNote).toHaveBeenCalledWith('n1', { baseUpdatedTime: note.baseUpdatedTime, title: 'My note', body: 'one two', merge: true })
			expect(wrapper.find('[role=status]').text()).toBe('Saved')
			expect(wrapper.emitted('saved')[0][0].baseUpdatedTime).toBe(2000)
		})

		it('uses the new base time for the next save', async () => {
			const wrapper = await edit()
			await type(wrapper, 'one')
			await wrapper.vm.save()
			await type(wrapper, 'two')
			await wrapper.vm.save()
			expect(api.updateNote.mock.calls[1][1].baseUpdatedTime).toBe(2000)
		})

		it('saves a changed title', async () => {
			const wrapper = await edit()
			await wrapper.find('.note-editor__title').setValue('New title')
			await wrapper.vm.save()
			expect(api.updateNote.mock.calls[0][1].title).toBe('New title')
		})

		it('does nothing when nothing changed', async () => {
			const wrapper = await edit()
			await wrapper.vm.save()
			expect(api.updateNote).not.toHaveBeenCalled()
		})

		it('keeps the text and offers to try again when saving fails', async () => {
			api.updateNote.mockRejectedValueOnce(new Error('offline'))
			const wrapper = await edit()
			await type(wrapper, 'one')
			await wrapper.vm.save()
			await flushPromises()
			expect(wrapper.vm.dirty).toBe(true)
			expect(wrapper.find('[role=status]').text()).toBe('Not saved')
			expect(wrapper.text()).toContain('Could not save: offline')
			await wrapper.findAll('button').find((b) => b.text() === 'Try again').trigger('click')
			await flushPromises()
			expect(api.updateNote).toHaveBeenCalledTimes(2)
			expect(wrapper.vm.dirty).toBe(false)
			expect(wrapper.vm.errorText).toBe('')
		})

		it('tells the parent when the note was deleted elsewhere', async () => {
			api.updateNote.mockRejectedValue(Object.assign(new Error('Not found'), { status: 404 }))
			const wrapper = await edit()
			await type(wrapper, 'one')
			await wrapper.vm.save()
			expect(wrapper.emitted('deleted')).toHaveLength(1)
		})

		it('hands over a conflict instead of saving', async () => {
			api.updateNote.mockResolvedValue({ conflictId: 'c1', note: { id: 'n1' } })
			const wrapper = await edit()
			await type(wrapper, 'mine')
			await wrapper.vm.save()
			expect(wrapper.emitted('conflict')).toEqual([[{ conflictId: 'c1', note: { id: 'n1' } }]])
			expect(wrapper.emitted('saved')).toBeUndefined()
		})

		it('merges what was changed elsewhere, also with text typed while saving', async () => {
			const base = { ...note, body: 'a\nb\nc\nd\ne' }
			api.updateNote.mockImplementationOnce(async () => {
				onChange('A\nb\nc typed\nd\ne')
				return { changedElsewhere: true, note: { ...base, title: 'Theirs', body: 'a\nb\nc\nd\nE', baseUpdatedTime: 3000 } }
			})
			const wrapper = await edit({ note: base })
			await type(wrapper, 'A\nb\nc\nd\ne')
			await wrapper.vm.save()
			await flushPromises()
			const merged = { title: 'Theirs', body: 'A\nb\nc typed\nd\nE' }
			expect(api.updateNote).toHaveBeenCalledTimes(2)
			expect(api.updateNote.mock.calls[1][1]).toEqual({ ...merged, baseUpdatedTime: 3000, merge: true })
			expect(fake.mergeText).toHaveBeenCalledWith(merged.body)
			expect(wrapper.vm.title).toBe('Theirs')
			expect(wrapper.vm.dirty).toBe(false)
			expect(wrapper.find('[role=status]').text()).toBe('Saved, with changes from another Joplin app')
			expect(wrapper.emitted('conflict')).toBeUndefined()
		})

		it('keeps the merged text when saving it fails, and tries again on top of the other version', async () => {
			const base = { ...note, body: 'a\nb\nc' }
			api.updateNote
				.mockResolvedValueOnce({ changedElsewhere: true, note: { ...base, body: 'a\nb\nC', baseUpdatedTime: 3000 } })
				.mockRejectedValueOnce(new Error('offline'))
			const wrapper = await edit({ note: base })
			await type(wrapper, 'A\nb\nc')
			await wrapper.vm.save()
			expect(wrapper.vm.dirty).toBe(true)
			expect(wrapper.vm.body).toBe('A\nb\nC')
			await wrapper.vm.save()
			expect(api.updateNote.mock.calls[2][1]).toMatchObject({ body: 'A\nb\nC', baseUpdatedTime: 3000 })
			expect(wrapper.vm.dirty).toBe(false)
		})

		it('saves only once for several callers at the same time, and again for text typed meanwhile', async () => {
			let release
			api.updateNote.mockImplementationOnce(() => new Promise((resolve) => {
				release = () => resolve({ note: { ...note, baseUpdatedTime: 2000 } })
			}))
			const wrapper = await edit()
			await type(wrapper, 'one')
			const first = wrapper.vm.save()
			await flushPromises()
			await type(wrapper, 'one two')
			const second = wrapper.vm.save()
			release()
			await Promise.all([first, second])
			expect(api.updateNote).toHaveBeenCalledTimes(2)
			expect(api.updateNote.mock.calls[1][1].body).toBe('one two')
			expect(wrapper.vm.dirty).toBe(false)
		})

		it('sends unsaved text when the editor is closed, e.g. by switching notes', async () => {
			const wrapper = await edit()
			await type(wrapper, 'last words')
			wrapper.unmount()
			mounted.pop()
			await flushPromises()
			expect(api.updateNote).toHaveBeenCalledWith('n1', expect.objectContaining({ body: 'last words' }))
			expect(fake.destroy).toHaveBeenCalled()
		})
	})

	describe('the formatting toolbar', () => {
		const press = (wrapper, label) => wrapper.find(`[role=toolbar] button[aria-label="${label}"]`).trigger('click')

		it('runs the commands of the editor', async () => {
			const wrapper = await edit()
			await press(wrapper, 'Bold')
			await press(wrapper, 'Checklist')
			expect(fake.format.mock.calls).toEqual([['bold'], ['check']])
			await press(wrapper, 'Find and replace')
			expect(fake.find).toHaveBeenCalledTimes(1)
			expect(wrapper.find('[role=toolbar] button[aria-label=Bold]').attributes('title')).toBe('Bold (Ctrl+B)')
		})

		it('is hidden while only the preview is shown', async () => {
			const wrapper = await edit()
			wrapper.vm.layout = 'preview'
			await wrapper.vm.$nextTick()
			expect(wrapper.find('[role=toolbar]').isVisible()).toBe(false)
		})

		it('has only commands the editor knows', async () => {
			const { COMMANDS } = await import('../../../src/format.js')
			const wrapper = await edit()
			expect(wrapper.vm.formats.map((f) => f.command).filter((c) => c !== 'find')).toEqual(expect.arrayContaining(Object.keys(COMMANDS)))
			expect(wrapper.vm.formats).toHaveLength(Object.keys(COMMANDS).length + 1)
		})
	})

	describe('Done', () => {
		it('saves, then closes', async () => {
			const wrapper = await edit()
			await type(wrapper, 'one')
			await wrapper.findAll('button').find((b) => b.text() === 'Done').trigger('click')
			await flushPromises()
			expect(api.updateNote).toHaveBeenCalledTimes(1)
			expect(wrapper.emitted('done')).toHaveLength(1)
		})

		it('stays open when the text cannot be saved', async () => {
			api.updateNote.mockRejectedValue(new Error('offline'))
			const wrapper = await edit()
			await type(wrapper, 'one')
			await wrapper.vm.done()
			expect(wrapper.emitted('done')).toBeUndefined()
			expect(wrapper.vm.dirty).toBe(true)
		})

		it('flush says whether everything is saved', async () => {
			const wrapper = await edit()
			expect(await wrapper.vm.flush()).toBe(true)
			api.updateNote.mockRejectedValue(new Error('offline'))
			await type(wrapper, 'one')
			expect(await wrapper.vm.flush()).toBe(false)
		})
	})

	describe('the history', () => {
		const old = { ...note, baseUpdatedTime: Date.now() - 3600 * 1000 }

		it('saves the old text of a note that was not changed for a while before the first change', async () => {
			const wrapper = await edit({ note: old })
			await type(wrapper, 'new')
			await wrapper.vm.save()
			expect(api.saveRevision).toHaveBeenCalledTimes(1)
			expect(api.saveRevision.mock.calls[0][1]).toMatchObject({ parentId: '', baseUpdatedTime: old.baseUpdatedTime })
			await type(wrapper, 'newer')
			await wrapper.vm.save()
			expect(api.saveRevision).toHaveBeenCalledTimes(1)
			expect(api.revisions).toHaveBeenCalledTimes(1)
		})

		it('leaves recently changed notes alone', async () => {
			const wrapper = await edit()
			await type(wrapper, 'new')
			await wrapper.vm.save()
			expect(api.revisions).not.toHaveBeenCalled()
		})

		it('saves the note even when the history cannot be written', async () => {
			vi.spyOn(console, 'warn').mockImplementation(() => {})
			api.revisions.mockRejectedValue(new Error('no history'))
			const wrapper = await edit({ note: old })
			await type(wrapper, 'new')
			await wrapper.vm.save()
			expect(api.updateNote).toHaveBeenCalledTimes(1)
			expect(wrapper.vm.status).toBe('saved')
		})
	})

	describe('attachments', () => {
		it('uploads a file and inserts a link, an image as an image', async () => {
			api.uploadResource.mockResolvedValueOnce({ resource: { id: ID, title: 'pic [1].png', mime: 'image/png' } })
				.mockResolvedValueOnce({ resource: { id: OTHER, title: 'doc.pdf', mime: 'application/pdf' } })
			const wrapper = await edit()
			await wrapper.vm.upload([new File(['x'], 'pic.png'), new File(['y'], 'doc.pdf')])
			expect(fake.insert.mock.calls).toEqual([[`![pic 1.png](:/${ID})\n`], [`[doc.pdf](:/${OTHER})\n`]])
			expect(Object.keys(wrapper.vm.newResources)).toEqual([ID, OTHER])
			expect(wrapper.vm.uploading).toBe(0)
		})

		it('uploads files pasted or dropped into the text', async () => {
			api.uploadResource.mockResolvedValue({ resource: { id: ID, title: '', mime: 'text/plain' } })
			await edit()
			await onFiles([new File(['x'], 'a.txt')])
			expect(api.uploadResource).toHaveBeenCalledTimes(1)
			expect(fake.insert).toHaveBeenCalledWith(`[file](:/${ID})\n`)
		})

		it('names the file that could not be uploaded and carries on with the next', async () => {
			api.uploadResource.mockRejectedValueOnce(new Error('too big'))
				.mockResolvedValueOnce({ resource: { id: ID, title: 'b.txt', mime: 'text/plain' } })
			const wrapper = await edit()
			await wrapper.vm.upload([new File(['x'], 'a.txt'), new File(['y'], 'b.txt')])
			expect(fake.insert).toHaveBeenCalledTimes(1)
			expect(wrapper.vm.uploading).toBe(0)
			expect(wrapper.vm.errorText).toBe('')
		})

		it('shows the error of the last upload', async () => {
			api.uploadResource.mockRejectedValue(new Error('too big'))
			const wrapper = await edit()
			await wrapper.vm.upload([new File(['x'], 'a.txt')])
			expect(wrapper.vm.errorText).toContain('a.txt')
			expect(wrapper.vm.errorText).toContain('too big')
		})

		it('takes the files of the file picker and resets it', async () => {
			api.uploadResource.mockResolvedValue({ resource: { id: ID, title: 'a', mime: 'text/plain' } })
			const wrapper = await edit()
			const target = { files: [new File(['x'], 'a.txt')], value: 'C:\\a.txt' }
			wrapper.vm.onPickFiles({ target })
			await flushPromises()
			expect(api.uploadResource).toHaveBeenCalledTimes(1)
			expect(target.value).toBe('')
		})
	})

	describe('links to notes', () => {
		it('inserts a link with the selected text or the title of the note', async () => {
			const wrapper = await edit()
			wrapper.vm.insertNoteLink({ id: ID, title: 'Other [note]' })
			expect(fake.insert).toHaveBeenLastCalledWith(`[Other \\[note\\]](:/${ID})`)
			fake.selection = 'see this'
			wrapper.vm.insertNoteLink({ id: ID, title: 'Other' })
			expect(fake.insert).toHaveBeenLastCalledWith(`[see this](:/${ID})`)
		})

		it('opens and closes the dialog', async () => {
			const wrapper = await edit()
			await wrapper.find('button[aria-label="Link to note"]').trigger('click')
			const dialog = wrapper.findComponent({ name: 'NoteLinkDialog' })
			expect(dialog.props('excludeId')).toBe('n1')
			dialog.vm.$emit('pick', { id: ID, title: 'T' })
			await wrapper.vm.$nextTick()
			expect(wrapper.findComponent({ name: 'NoteLinkDialog' }).exists()).toBe(false)
			wrapper.vm.linking = true
			fake.focus.mockClear()
			wrapper.vm.closeLinking()
			expect(fake.focus).toHaveBeenCalled()
		})
	})

	describe('diagrams', () => {
		it('starts a new one when the cursor line has none', async () => {
			const wrapper = await edit()
			wrapper.vm.diagramAtCursor()
			expect(wrapper.vm.diagram).toEqual({ id: null, data: '', title: '' })
		})

		it('edits the one on the cursor line', async () => {
			drawio.loadDiagram.mockResolvedValue('data:image/svg+xml;base64,AAA')
			const wrapper = await edit({ note: { ...note, resources: { [ID]: { id: ID, title: 'drawio-x' } } } })
			fake.line = `![drawio](:/${ID})`
			wrapper.vm.diagramAtCursor()
			await flushPromises()
			expect(drawio.loadDiagram).toHaveBeenCalledWith(ID)
			expect(wrapper.vm.diagram).toEqual({ id: ID, data: 'data:image/svg+xml;base64,AAA', title: 'drawio-x' })
		})

		it('shows why a diagram could not be loaded', async () => {
			drawio.loadDiagram.mockRejectedValue(new Error('404'))
			const wrapper = await edit()
			await wrapper.vm.openDiagram(ID)
			expect(wrapper.vm.errorText).toContain('404')
			expect(wrapper.vm.diagram).toBeNull()
		})

		it('inserts a new diagram as a link', async () => {
			drawio.saveDiagram.mockResolvedValue({ id: ID, title: 'drawio-{}' })
			const wrapper = await edit()
			wrapper.vm.diagram = { id: null, data: '', title: '' }
			await wrapper.vm.saveDiagram('data:,')
			expect(fake.insert).toHaveBeenCalledWith(`![drawio](:/${ID})\n\n`)
			expect(wrapper.vm.diagram.id).toBe(ID)
		})

		it('points the links of an edited diagram to the new attachment, other images stay', async () => {
			drawio.saveDiagram.mockResolvedValue({ id: OTHER, title: 'drawio-{}' })
			const wrapper = await edit()
			wrapper.vm.diagram = { id: ID, data: '', title: 't' }
			await wrapper.vm.saveDiagram('data:,')
			const [regex, replace] = fake.replaceAll.mock.calls[0]
			expect(`![drawio](:/${ID.toUpperCase()})`.replace(regex, replace)).toBe(`![drawio](:/${OTHER})`)
			const stay = `![drawio](:/${'c'.repeat(32)})`
			expect(stay.replace(regex, replace)).toBe(stay)
			expect(wrapper.vm.diagram.id).toBe(OTHER)
		})

		it('closing the diagram returns to the text', async () => {
			const wrapper = await edit()
			wrapper.vm.diagram = { id: null, data: '', title: '' }
			fake.focus.mockClear()
			wrapper.vm.closeDiagram()
			expect(wrapper.vm.diagram).toBeNull()
			expect(fake.focus).toHaveBeenCalled()
		})
	})

	describe('the preview', () => {
		it('is not rendered in the editor-only layout', async () => {
			const wrapper = await edit()
			expect(wrapper.vm.layout).toBe('editor')
			expect(wrapper.find('iframe').exists()).toBe(false)
			expect(renderNote).not.toHaveBeenCalled()
		})

		it('is rendered when the layout shows it, with the new attachments', async () => {
			const wrapper = await edit()
			wrapper.vm.newResources = { [ID]: { id: ID } }
			await wrapper.findAll('.note-editor__layouts button')[1].trigger('click')
			await flushPromises()
			expect(wrapper.vm.layout).toBe('split')
			expect(wrapper.find('iframe').attributes('srcdoc')).toBe('<p>preview</p>')
			expect(renderNote.mock.calls[0][0]).toMatchObject({ title: 'My note', body: 'text', resources: { [ID]: { id: ID } } })
		})

		it('follows the text after a short pause', async () => {
			vi.useFakeTimers()
			const wrapper = await edit()
			wrapper.vm.layout = 'split'
			await vi.advanceTimersByTimeAsync(10)
			renderNote.mockClear()
			await type(wrapper, 'x')
			await type(wrapper, 'xy')
			await vi.advanceTimersByTimeAsync(300)
			expect(renderNote).not.toHaveBeenCalled()
			await vi.advanceTimersByTimeAsync(200)
			expect(renderNote).toHaveBeenCalledTimes(1)
			expect(renderNote.mock.calls[0][0].body).toBe('xy')
		})

		it('switches between the three layouts', async () => {
			const wrapper = await edit()
			const buttons = wrapper.findAll('.note-editor__layouts button')
			await buttons[2].trigger('click')
			expect(wrapper.classes()).toContain('note-editor--preview')
			await buttons[0].trigger('click')
			expect(wrapper.classes()).toContain('note-editor--editor')
		})

		describe('clicks', () => {
			async function preview(html) {
				drawio.loadDiagram.mockResolvedValue('data:,')
				const wrapper = await edit()
				wrapper.vm.layout = 'split'
				await flushPromises()
				const doc = new DOMParser().parseFromString('<html><body>' + html + '</body></html>', 'text/html')
				wrapper.vm.onPreviewLoad({ target: { contentDocument: doc, contentWindow: null } })
				return { wrapper, doc }
			}
			const clickOn = (doc, selector) => {
				const event = new MouseEvent('click', { bubbles: true, cancelable: true })
				doc.querySelector(selector).dispatchEvent(event)
				return event
			}

			it('opens web links in a new window, never in the preview itself', async () => {
				const open = vi.spyOn(window, 'open').mockImplementation(() => null)
				const { doc } = await preview('<a id="w" href="https://example.com/">w</a><a id="j" href="javascript:alert(1)">j</a><a id="r" href="relative">r</a>')
				expect(clickOn(doc, '#w').defaultPrevented).toBe(true)
				expect(open).toHaveBeenCalledWith('https://example.com/', '_blank', 'noopener,noreferrer')
				expect(clickOn(doc, '#j').defaultPrevented).toBe(true)
				expect(clickOn(doc, '#r').defaultPrevented).toBe(true)
				expect(open).toHaveBeenCalledTimes(1)
			})

			it('scrolls to anchors', async () => {
				const scroll = vi.spyOn(Element.prototype, 'scrollIntoView')
				const { doc } = await preview('<a id="a" href="#t">a</a><h2 id="t">T</h2>')
				clickOn(doc, '#a')
				expect(scroll.mock.contexts[0]).toBe(doc.getElementById('t'))
			})

			it('edits a diagram on a click', async () => {
				const { wrapper, doc } = await preview(`<img alt="drawio" data-resource-id="${ID}" src="x">`)
				expect(doc.querySelector('img').style.cursor).toBe('pointer')
				clickOn(doc, 'img')
				await flushPromises()
				expect(drawio.loadDiagram).toHaveBeenCalledWith(ID)
				expect(wrapper.vm.diagram.id).toBe(ID)
			})

			it('leaves clicks on other things alone', async () => {
				const { doc } = await preview('<p id="p">text</p>')
				expect(clickOn(doc, '#p').defaultPrevented).toBe(false)
			})
		})
	})

	describe('leaving the page', () => {
		it('warns about unsaved text and saves it', async () => {
			const wrapper = await edit()
			await type(wrapper, 'one')
			const event = new Event('beforeunload', { cancelable: true })
			window.dispatchEvent(event)
			expect(event.defaultPrevented).toBe(true)
			await flushPromises()
			expect(api.updateNote).toHaveBeenCalledTimes(1)
		})

		it('lets the user go when everything is saved, and stops listening when closed', async () => {
			const wrapper = await edit()
			const event = new Event('beforeunload', { cancelable: true })
			window.dispatchEvent(event)
			expect(event.defaultPrevented).toBe(false)
			wrapper.unmount()
			mounted.pop()
			const later = new Event('beforeunload', { cancelable: true })
			wrapper.vm.dirty = true
			window.dispatchEvent(later)
			expect(later.defaultPrevented).toBe(false)
		})
	})
})
