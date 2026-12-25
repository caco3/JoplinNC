// SPDX-License-Identifier: AGPL-3.0-or-later
import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent } from 'vue'

const renderNote = vi.fn()
const drawio = { url: 'https://draw.example/', loadDiagram: vi.fn(), saveDiagram: vi.fn() }
vi.mock('../../../src/renderer.js', () => ({ renderNote: (...args) => renderNote(...args), nextcloudTheme: () => ({}) }))
vi.mock('../../../src/api.js', () => ({ api: { revisions: vi.fn().mockResolvedValue({ revisions: [] }) }, resourceUrl: (id, download) => '/res/' + id + (download ? '?download=1' : '') }))
vi.mock('../../../src/drawio.js', async (importOriginal) => ({
	...await importOriginal(),
	drawioUrl: () => drawio.url,
	loadDiagram: (...args) => drawio.loadDiagram(...args),
	saveDiagram: (...args) => drawio.saveDiagram(...args),
}))
const printNote = vi.fn()
vi.mock('../../../src/print.js', () => ({ printNote: (...args) => printNote(...args) }))
vi.mock('../../../src/components/NoteEditor.vue', () => ({
	default: defineComponent({ name: 'NoteEditor', props: ['note'], template: '<div class="editor-stub" />' }),
}))
vi.mock('../../../src/components/DiagramDialog.vue', () => ({
	default: defineComponent({ name: 'DiagramDialog', props: ['data', 'save'], emits: ['close'], template: '<div class="diagram-stub" />' }),
}))

const { default: NoteView } = await import('../../../src/components/NoteView.vue')

const ID = 'a'.repeat(32)
const OTHER = 'b'.repeat(32)
const baseNote = {
	id: 'n1', title: 'My note', body: '- [ ] one\n- [x] two', parentId: 'f1', baseUpdatedTime: 500, updatedTime: 500, createdTime: 100,
	tags: [], resources: {}, backlinks: [],
}

const mounted = []
async function show(note = baseNote, props = {}) {
	const saveChanges = vi.fn().mockResolvedValue(undefined)
	const wrapper = mount(NoteView, { props: { note, saveChanges, folderTitle: 'Work', ...props }, attachTo: document.body })
	mounted.push(wrapper)
	await flushPromises()
	return { wrapper, saveChanges }
}

/** A rendered note as the iframe shows it, with the iframe's document handed to the component. */
function renderedDocument(wrapper, html) {
	const doc = new DOMParser().parseFromString('<!DOCTYPE html><html><body><div id="rendered-md">' + html + '</div></body></html>', 'text/html')
	Object.defineProperty(wrapper.find('iframe').element, 'contentDocument', { value: doc, configurable: true })
	return doc
}
const click = (wrapper, el, extra = {}) => {
	const event = new MouseEvent('click', { bubbles: true, cancelable: true, ...extra })
	Object.defineProperty(event, 'target', { value: el })
	wrapper.vm.onClick(event)
	return event
}

describe('NoteView', () => {
	beforeEach(() => {
		renderNote.mockReset()
		renderNote.mockResolvedValue('<p>rendered</p>')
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

	describe('states', () => {
		it('says that a note is locked and offers no editing', async () => {
			const { wrapper } = await show({ ...baseNote, body: '', isLocked: true })
			expect(wrapper.text()).toContain('This note is locked')
			expect(wrapper.text()).not.toContain('Edit')
			const open = await show()
			expect(open.wrapper.text()).toContain('Edit')
			expect(open.wrapper.text()).not.toContain('This note is locked')
		})

		it('shows a spinner while the first note loads, an error, or "no note selected"', () => {
			const loading = mount(NoteView, { props: { note: null, loading: true, saveChanges: vi.fn() } })
			expect(loading.findComponent({ name: 'NcLoadingIcon' }).exists()).toBe(true)
			const failed = mount(NoteView, { props: { note: null, error: 'Gone', saveChanges: vi.fn() } })
			expect(failed.text()).toContain('The note could not be loaded')
			expect(failed.text()).toContain('Gone')
			const none = mount(NoteView, { props: { note: null, saveChanges: vi.fn() } })
			expect(none.text()).toContain('No note selected')
			;[loading, failed, none].forEach((w) => w.unmount())
		})

		it('does not change notes shared in clear while encryption is used', async () => {
			const note = { ...baseNote, isSharedInClear: true }
			const { wrapper } = await show(note, { encrypted: true })
			expect(wrapper.text()).toContain('published or shared without encryption')
			expect(wrapper.text()).not.toContain('Edit')
			expect(wrapper.text()).not.toContain('Add tag')
			// The menu offers neither changes nor what is meant for notes in the trash.
			await wrapper.find('button[aria-label="Note actions"]').trigger('click')
			await vi.waitFor(() => expect(document.body.textContent).toContain('Note history'))
			for (const label of ['Move to', 'Convert to', 'Restore', 'Delete permanently']) {
				expect(document.body.textContent).not.toContain(label)
			}
			const plain = await show(note)
			expect(plain.wrapper.text()).toContain('Edit')
			expect(plain.wrapper.text()).not.toContain('published or shared')
		})

		it('shows the editor while editing and renders nothing itself', async () => {
			const { wrapper } = await show(baseNote, { editing: true })
			expect(wrapper.find('.editor-stub').exists()).toBe(true)
			expect(renderNote).not.toHaveBeenCalled()
			expect(wrapper.find('iframe').exists()).toBe(false)
		})

		it('renders the note in a sandboxed frame', async () => {
			const { wrapper } = await show()
			const frame = wrapper.find('iframe')
			expect(frame.attributes('srcdoc')).toBe('<p>rendered</p>')
			expect(frame.attributes('sandbox')).toBe('allow-same-origin allow-popups allow-popups-to-escape-sandbox')
			expect(frame.attributes('sandbox')).not.toContain('allow-scripts')
			expect(wrapper.text()).toContain('My note')
		})

		it('shows the text as it is when rendering fails', async () => {
			vi.spyOn(console, 'error').mockImplementation(() => {})
			renderNote.mockRejectedValue(new Error('boom'))
			const { wrapper } = await show({ ...baseNote, body: '<script>x</script> text' })
			const html = wrapper.find('iframe').attributes('srcdoc')
			expect(html).toContain('&lt;script&gt;x&lt;/script&gt; text')
			expect(html).not.toContain('<script>')
		})

		it('renders again when the editor is left', async () => {
			const { wrapper } = await show(baseNote, { editing: true })
			await wrapper.setProps({ editing: false })
			await flushPromises()
			expect(renderNote).toHaveBeenCalledTimes(1)
		})

		it('ignores a rendering that finished after another note was shown', async () => {
			let finish
			renderNote.mockReturnValueOnce(new Promise((resolve) => {
				finish = resolve
			}))
			const { wrapper } = await show()
			renderNote.mockResolvedValue('<p>second</p>')
			await wrapper.setProps({ note: { ...baseNote, id: 'n2' } })
			await flushPromises()
			finish('<p>first</p>')
			await flushPromises()
			expect(wrapper.vm.html).toBe('<p>second</p>')
		})
	})

	describe('the header', () => {
		it('says untitled for no title, and shows notebook, author and dates', async () => {
			const { wrapper } = await show({ ...baseNote, title: '', author: 'Alice' })
			expect(wrapper.find('.note-view__title').text()).toBe('Untitled')
			expect(wrapper.find('.note-view__folder').text()).toBe('Work')
			expect(wrapper.text()).toContain('Author: Alice')
			expect(wrapper.text()).toContain('Updated')
		})

		it('opens the notebook and the tags', async () => {
			const { wrapper } = await show({ ...baseNote, tags: [{ id: 't1', title: 'urgent' }] })
			await wrapper.find('.note-view__folder').trigger('click')
			await wrapper.find('.note-view__tag-name').trigger('click')
			expect(wrapper.emitted('select-folder')).toEqual([['f1']])
			expect(wrapper.emitted('select-tag')).toEqual([['t1']])
		})

		it('only links to http(s) sources and shows the host', async () => {
			const ok = await show({ ...baseNote, sourceUrl: 'https://example.com/page?x=1' })
			expect(ok.wrapper.find('.note-view__source').attributes('href')).toBe('https://example.com/page?x=1')
			expect(ok.wrapper.find('.note-view__source').text()).toBe('example.com')
			const bad = await show({ ...baseNote, sourceUrl: 'javascript:alert(1)' })
			expect(bad.wrapper.find('.note-view__source').exists()).toBe(false)
			expect(bad.wrapper.vm.safeSourceUrl).toBe('')
		})

		it('links the location to OpenStreetMap', async () => {
			const { wrapper } = await show({ ...baseNote, latitude: 47.5, longitude: 8.25 })
			expect(wrapper.vm.mapUrl).toBe('https://www.openstreetmap.org/?mlat=47.5&mlon=8.25#map=15/47.5/8.25')
		})

		it('shows the due date of a to-do, red when overdue, and the completion', async () => {
			const { wrapper } = await show({ ...baseNote, isTodo: true, todoDue: Date.now() - 86400000, todoCompleted: 0 })
			expect(wrapper.find('.note-view__due--overdue').exists()).toBe(true)
			const done = await show({ ...baseNote, isTodo: true, todoDue: Date.now() - 86400000, todoCompleted: 1000 })
			expect(done.wrapper.find('.note-view__due--overdue').exists()).toBe(false)
			expect(done.wrapper.text()).toContain('Completed')
		})

		it('ticks a to-do from the title', async () => {
			const { wrapper } = await show({ ...baseNote, isTodo: true, todoCompleted: 0 })
			await wrapper.find('.note-view__todo').trigger('click')
			expect(wrapper.emitted('update')).toEqual([[{ todoCompleted: true }]])
		})

		it('asks to edit', async () => {
			const { wrapper } = await show()
			await wrapper.findAll('button').find((b) => b.text() === 'Edit').trigger('click')
			expect(wrapper.emitted('edit')).toHaveLength(1)
		})
	})

	describe('read-only notes', () => {
		it.each([
			['in the trash', { deletedTime: 5 }],
			['a conflict copy', { isConflict: 1, conflictOriginalId: ID }],
		])('%s cannot be edited or tagged', async (name, extra) => {
			const { wrapper } = await show({ ...baseNote, ...extra, tags: [{ id: 't1', title: 'x' }] })
			expect(wrapper.vm.readonly).toBe(true)
			expect(wrapper.findAll('button').some((b) => b.text() === 'Edit')).toBe(false)
			expect(wrapper.find('.note-view__tag-remove').exists()).toBe(false)
			expect(wrapper.find('.note-view__tag--add').exists()).toBe(false)
		})

		it('explains the trash and a conflict copy, and opens the original', async () => {
			const trash = await show({ ...baseNote, deletedTime: 5 })
			expect(trash.wrapper.text()).toContain('This note is in the trash since')
			const conflict = await show({ ...baseNote, isConflict: 1, conflictOriginalId: ID })
			expect(conflict.wrapper.text()).toContain('conflict copy')
			await conflict.wrapper.findAll('button').find((b) => b.text() === 'Open original note').trigger('click')
			expect(conflict.wrapper.emitted('open-note')).toEqual([[ID]])
		})

		it('marks a read-only document so its checkboxes cannot be used', async () => {
			const { wrapper } = await show({ ...baseNote, deletedTime: 5 })
			const doc = renderedDocument(wrapper, '')
			wrapper.vm.onFrameLoad()
			expect(doc.body.classList.contains('joplinnc-readonly')).toBe(true)
		})
	})

	describe('tags', () => {
		it('removes a tag', async () => {
			const { wrapper } = await show({ ...baseNote, tags: [{ id: 't1', title: 'x' }] })
			await wrapper.find('.note-view__tag-remove').trigger('click')
			expect(wrapper.emitted('remove-tag')).toEqual([['t1']])
		})

		it('adds a tag by name, trimmed, and ignores an empty one', async () => {
			const { wrapper } = await show()
			await wrapper.find('.note-view__tag--add').trigger('click')
			expect(wrapper.vm.addingTag).toBe(true)
			await wrapper.find('.note-view__tag-input').setValue('  new tag ')
			await wrapper.find('form').trigger('submit')
			expect(wrapper.emitted('add-tag')).toEqual([['new tag']])
			expect(wrapper.vm.addingTag).toBe(false)
			wrapper.vm.newTag = '   '
			wrapper.vm.submitTag()
			expect(wrapper.emitted('add-tag')).toHaveLength(1)
		})

		it('suggests the tags the note does not have yet', async () => {
			const { wrapper } = await show({ ...baseNote, tags: [{ id: 't1', title: 'a' }] }, { allTags: [{ id: 't1', title: 'a' }, { id: 't2', title: 'b' }] })
			expect(wrapper.vm.tagSuggestions.map((t) => t.id)).toEqual(['t2'])
		})
	})

	describe('attachments and backlinks', () => {
		const resources = { [ID]: { id: ID, title: 'photo.png', mime: 'image/png', size: 2048 }, [OTHER]: { id: OTHER, title: '', mime: 'application/pdf', size: 10 } }

		it('lists attachments, collapsed at first, with links to open and download', async () => {
			const { wrapper } = await show({ ...baseNote, resources })
			expect(wrapper.text()).toContain('2 attachments')
			expect(wrapper.find('.note-view__attachment-list').exists()).toBe(false)
			await wrapper.find('.note-view__attachments-toggle').trigger('click')
			const hrefs = wrapper.findAll('.note-view__attachment-list a').map((a) => a.attributes('href'))
			expect(hrefs).toContain('/res/' + ID)
			expect(hrefs).toContain('/res/' + ID + '?download=1')
			expect(wrapper.text()).toContain('photo.png')
		})

		it('collapses the list again for another note', async () => {
			const { wrapper } = await show({ ...baseNote, resources })
			await wrapper.find('.note-view__attachments-toggle').trigger('click')
			await wrapper.setProps({ note: { ...baseNote, id: 'n2', resources } })
			expect(wrapper.find('.note-view__attachment-list').exists()).toBe(false)
		})

		it('picks an icon by type', async () => {
			const { wrapper } = await show()
			const icons = ['image/png', 'audio/mp3', 'video/mp4', 'application/pdf', 'text/plain', 'application/zip', undefined].map((m) => wrapper.vm.attachmentIcon(m))
			expect(new Set(icons).size).toBe(6)
		})

		it('lists the notes linking here and opens one', async () => {
			const { wrapper } = await show({ ...baseNote, backlinks: [{ id: ID, title: 'Linking' }, { id: OTHER, title: '' }] })
			expect(wrapper.text()).toContain('Linked from 2 notes')
			await wrapper.find('.note-view__backlinks .note-view__attachments-toggle').trigger('click')
			const links = wrapper.findAll('.note-view__backlinks li a')
			expect(links.map((a) => a.text())).toEqual(['Linking', 'Untitled'])
			await links[0].trigger('click')
			expect(wrapper.emitted('open-note')).toEqual([[ID]])
		})
	})

	describe('the note actions', () => {
		it('sets and clears the due date of a to-do', async () => {
			const { wrapper } = await show({ ...baseNote, isTodo: true, todoDue: 0 })
			wrapper.vm.dueDraft = new Date('2026-05-01T10:00')
			wrapper.vm.setDue()
			expect(wrapper.emitted('update')[0][0].todoDue).toBe(new Date('2026-05-01T10:00').getTime())
			wrapper.vm.dueDraft = null
			wrapper.vm.setDue()
			expect(wrapper.emitted('update')[1]).toEqual([{ todoDue: 0 }])
		})

		it('prints the note, and says so when that fails', async () => {
			const alert = vi.spyOn(window, 'alert').mockImplementation(() => {})
			vi.spyOn(console, 'error').mockImplementation(() => {})
			const { wrapper } = await show()
			await wrapper.vm.print()
			expect(printNote).toHaveBeenCalledWith(baseNote)
			expect(alert).not.toHaveBeenCalled()
			printNote.mockRejectedValueOnce(new Error('no printer'))
			await wrapper.vm.print()
			expect(alert).toHaveBeenCalledWith('The note could not be printed: no printer')
		})

		it('restores a version of the history with the base time, and closes the history', async () => {
			const { wrapper } = await show()
			wrapper.vm.showHistory = true
			wrapper.vm.restoreVersion({ title: 'Old', body: 'old text' })
			expect(wrapper.emitted('update')).toEqual([[{ title: 'Old', body: 'old text', baseUpdatedTime: 500 }]])
			expect(wrapper.vm.showHistory).toBe(false)
		})
	})

	describe('clicks in the rendered note', () => {
		const html = '<ul><li class="md-checkbox"><input type="checkbox"> one</li><li class="md-checkbox"><input type="checkbox" checked> two</li></ul>'
			+ '<input type="checkbox" id="raw">'
			+ `<a id="res" data-resource-id="${ID}">file</a><a id="note" data-resource-id="${OTHER}">note</a><a id="bad" data-resource-id="../x">bad</a>`
			+ '<a id="web" href="https://example.com/">web</a><a id="mail" href="mailto:a@example.com">mail</a>'
			+ '<a id="js" href="javascript:alert(1)">js</a><a id="anchor" href="#target">anchor</a><h2 id="target">T</h2>'

		async function rendered(note = { ...baseNote, resources: { [ID]: { id: ID } } }, props = {}) {
			const view = await show(note, props)
			const doc = renderedDocument(view.wrapper, html)
			return { ...view, doc }
		}

		it('ticks the n-th Markdown task, in the note text', async () => {
			const { wrapper, doc } = await rendered()
			const event = click(wrapper, doc.querySelectorAll('input')[1])
			expect(event.defaultPrevented).toBe(true)
			expect(wrapper.emitted('update')).toEqual([[{ body: '- [ ] one\n- [ ] two', baseUpdatedTime: 500 }]])
		})

		it('ignores checkboxes that are not Markdown tasks, and does nothing while busy or read-only', async () => {
			const { wrapper, doc } = await rendered()
			click(wrapper, doc.getElementById('raw'))
			expect(wrapper.emitted('update')).toBeUndefined()
			await wrapper.setProps({ busy: true })
			click(wrapper, doc.querySelectorAll('input')[0])
			await wrapper.setProps({ busy: false, note: { ...wrapper.props('note'), deletedTime: 1 } })
			click(wrapper, doc.querySelectorAll('input')[0])
			expect(wrapper.emitted('update')).toBeUndefined()
		})

		it('opens an attachment of the note in a new window', async () => {
			const open = vi.spyOn(window, 'open').mockImplementation(() => null)
			const { wrapper, doc } = await rendered()
			click(wrapper, doc.getElementById('res'))
			expect(open).toHaveBeenCalledWith('/res/' + ID, '_blank', 'noopener')
		})

		it('opens a linked note, and nothing for a malformed id', async () => {
			const open = vi.spyOn(window, 'open').mockImplementation(() => null)
			const { wrapper, doc } = await rendered()
			click(wrapper, doc.getElementById('note'))
			expect(wrapper.emitted('open-note')).toEqual([[OTHER]])
			const bad = click(wrapper, doc.getElementById('bad'))
			expect(bad.defaultPrevented).toBe(true)
			expect(wrapper.emitted('open-note')).toHaveLength(1)
			expect(open).not.toHaveBeenCalled()
		})

		it('opens web and mail links in a new window without the opener, and blocks everything else', async () => {
			const open = vi.spyOn(window, 'open').mockImplementation(() => null)
			const { wrapper, doc } = await rendered()
			click(wrapper, doc.getElementById('web'))
			click(wrapper, doc.getElementById('mail'))
			expect(open.mock.calls).toEqual([
				['https://example.com/', '_blank', 'noopener,noreferrer'],
				['mailto:a@example.com', '_blank', 'noopener,noreferrer'],
			])
			const js = click(wrapper, doc.getElementById('js'))
			expect(js.defaultPrevented).toBe(true)
			expect(open).toHaveBeenCalledTimes(2)
		})

		it('scrolls to an anchor inside the note', async () => {
			const { wrapper, doc } = await rendered()
			const scroll = vi.fn()
			doc.getElementById('target').scrollIntoView = scroll
			const event = click(wrapper, doc.getElementById('anchor'))
			expect(event.defaultPrevented).toBe(true)
			expect(scroll).toHaveBeenCalled()
		})
	})

	describe('diagrams', () => {
		const diagramHtml = `<img alt="drawio" data-resource-id="${ID}" src="x">`

		it('opens the editor on a click, with the loaded data', async () => {
			drawio.loadDiagram.mockResolvedValue('data:image/svg+xml;base64,AAA')
			const { wrapper } = await show({ ...baseNote, resources: { [ID]: { id: ID, title: 'drawio-x' } } })
			const doc = renderedDocument(wrapper, diagramHtml)
			click(wrapper, doc.querySelector('img'))
			await flushPromises()
			expect(drawio.loadDiagram).toHaveBeenCalledWith(ID)
			expect(wrapper.findComponent({ name: 'DiagramDialog' }).props('data')).toBe('data:image/svg+xml;base64,AAA')
		})

		it('does not open it when diagrams are off or the note is read-only', async () => {
			drawio.url = ''
			const off = await show()
			click(off.wrapper, renderedDocument(off.wrapper, diagramHtml).querySelector('img'))
			drawio.url = 'https://draw.example/'
			const ro = await show({ ...baseNote, deletedTime: 1 })
			click(ro.wrapper, renderedDocument(ro.wrapper, diagramHtml).querySelector('img'))
			expect(drawio.loadDiagram).not.toHaveBeenCalled()
		})

		it('tells the user when the diagram cannot be loaded', async () => {
			const alert = vi.spyOn(window, 'alert').mockImplementation(() => {})
			drawio.loadDiagram.mockRejectedValue(new Error('404'))
			const { wrapper } = await show()
			await wrapper.vm.openDiagram(ID)
			expect(alert.mock.calls[0][0]).toContain('404')
			expect(wrapper.findComponent({ name: 'DiagramDialog' }).exists()).toBe(false)
		})

		it('saves an edited diagram as a new attachment and points the note to it', async () => {
			drawio.loadDiagram.mockResolvedValue('data:image/svg+xml;base64,AAA')
			drawio.saveDiagram.mockResolvedValue({ id: OTHER })
			const body = `text\n![drawio](:/${ID})\nmore`
			const { wrapper, saveChanges } = await show({ ...baseNote, body, resources: { [ID]: { id: ID, title: 'drawio-x' } } })
			await wrapper.vm.openDiagram(ID)
			await wrapper.vm.saveDiagram('data:image/svg+xml;base64,BBB')
			expect(drawio.saveDiagram).toHaveBeenCalledWith('data:image/svg+xml;base64,BBB', 'drawio-x')
			expect(saveChanges).toHaveBeenCalledWith({ body: `text\n![drawio](:/${OTHER})\nmore`, baseUpdatedTime: 500 })
			expect(wrapper.vm.diagram.id).toBe(OTHER)
		})

		it('keeps the diagram id when saving the note fails', async () => {
			drawio.loadDiagram.mockResolvedValue('data:,')
			drawio.saveDiagram.mockResolvedValue({ id: OTHER })
			const { wrapper, saveChanges } = await show({ ...baseNote, body: `![drawio](:/${ID})` })
			saveChanges.mockRejectedValue(new Error('conflict'))
			await wrapper.vm.openDiagram(ID)
			await expect(wrapper.vm.saveDiagram('data:,')).rejects.toThrow('conflict')
			expect(wrapper.vm.diagram.id).toBe(ID)
		})

		it('marks the diagrams as editable after loading the note', async () => {
			const { wrapper } = await show()
			const doc = renderedDocument(wrapper, diagramHtml)
			wrapper.vm.onFrameLoad()
			expect(doc.querySelector('img').style.cursor).toBe('pointer')
		})
	})

	describe('highlighting search words', () => {
		const text = '<p>The Quick brown fox, the quick one</p><pre class="joplin-source">quick</pre>'

		it('marks every match, ignoring case and the source view', async () => {
			const { wrapper } = await show(baseNote, { highlight: ['quick'] })
			const doc = renderedDocument(wrapper, text)
			const scroll = vi.spyOn(Element.prototype, 'scrollIntoView')
			wrapper.vm.applyHighlight()
			expect([...doc.querySelectorAll('mark.joplinnc-hit')].map((m) => m.textContent)).toEqual(['Quick', 'quick'])
			expect(scroll).toHaveBeenCalledTimes(1)
			expect(scroll.mock.contexts[0]).toBe(doc.querySelector('mark'))
		})

		it('takes the words literally, not as a pattern', async () => {
			const { wrapper } = await show(baseNote, { highlight: ['.*'] })
			const doc = renderedDocument(wrapper, '<p>a.* b</p><p>other</p>')
			wrapper.vm.applyHighlight()
			expect([...doc.querySelectorAll('mark')].map((m) => m.textContent)).toEqual(['.*'])
		})

		it('replaces earlier marks and removes them for an empty search', async () => {
			const { wrapper } = await show(baseNote, { highlight: ['fox'] })
			const doc = renderedDocument(wrapper, text)
			wrapper.vm.applyHighlight()
			wrapper.vm.applyHighlight()
			expect(doc.querySelectorAll('mark')).toHaveLength(1)
			await wrapper.setProps({ highlight: [] })
			wrapper.vm.applyHighlight()
			expect(doc.querySelectorAll('mark')).toHaveLength(0)
			expect(doc.getElementById('rendered-md').textContent).toContain('The Quick brown fox')
		})

		it('waits for a pause in typing', async () => {
			vi.useFakeTimers()
			const { wrapper } = await show()
			const apply = vi.spyOn(wrapper.vm, 'applyHighlight')
			await wrapper.setProps({ highlight: ['a'] })
			await wrapper.setProps({ highlight: ['ab'] })
			expect(apply).not.toHaveBeenCalled()
			vi.advanceTimersByTime(300)
			expect(apply).toHaveBeenCalledTimes(1)
		})
	})
})
