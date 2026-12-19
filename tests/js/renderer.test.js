// SPDX-License-Identifier: AGPL-3.0-or-later
import { describe, expect, it, vi } from 'vitest'
import { renderNote } from '../../src/renderer.js'

const theme = { appearance: 'light', color: '#222', backgroundColor: '#fff', noteViewerFontSize: 15 }
const render = (body, resources = {}) => renderNote({ markupLanguage: 1, body, resources }, theme)
const bodyOf = (html) => new DOMParser().parseFromString(html, 'text/html').getElementById('rendered-md') ?? new DOMParser().parseFromString(html, 'text/html').body

describe('renderNote', () => {
	it('renders Markdown, checklists and math', async () => {
		const doc = bodyOf(await render('# Title\n\n- [ ] task\n\n$a^2$'))
		expect(doc.querySelector('h1').textContent).toBe('Title')
		expect(doc.querySelector('input[type=checkbox]')).not.toBeNull()
		expect(doc.querySelector('.katex')).not.toBeNull()
	})

	it('highlights code blocks and front matter', async () => {
		const doc = bodyOf(await render('---\ntitle: x\n---\n\n```js\nconst a = 1\n```\n\n```\nplain\n```'))
		expect(doc.querySelector('code .hljs-keyword')?.textContent).toBe('const')
		expect(doc.querySelector('.joplin-frontmatter-rendered .hljs-attr')).not.toBeNull()
		expect(doc.textContent).toContain('plain')
	})

	it('removes scripts, event handlers and javascript: links', async () => {
		const html = await render([
			'<script>window.bad = 1</script>',
			'<img src="x" onerror="window.bad = 2">',
			'[link](javascript:alert(1))',
			'<a href="javascript:alert(1)">html link</a>',
			'<iframe src="https://example.com"></iframe>',
			'<form action="https://example.com"><input name="password"></form>',
		].join('\n\n'))
		const doc = bodyOf(html)
		expect(doc.querySelector('script')).toBeNull()
		expect(doc.querySelector('iframe')).toBeNull()
		expect(doc.querySelector('form')).toBeNull()
		expect(html).not.toMatch(/onerror/i)
		for (const a of doc.querySelectorAll('a')) {
			expect(a.getAttribute('href') || '').not.toMatch(/^\s*javascript:/i)
		}
	})

	it('links attachments through the app', async () => {
		const id = 'c'.repeat(32)
		const html = await render(`![photo](:/${id})`, { [id]: { id, mime: 'image/png', title: 'photo.png', updatedTime: 1, fileExtension: 'png' } })
		const img = bodyOf(html).querySelector('img')
		expect(img.getAttribute('data-resource-id')).toBe(id)
		expect(img.getAttribute('src')).toContain('/apps/joplinnc/api/resources/' + id)
	})
})

describe('lazy renderer parts', () => {
	it('leave code and maths as text until they are loaded', async () => {
		vi.resetModules()
		const hl = await import('../../src/lazy/highlight.js')
		const katex = await import('../../src/lazy/katex.js')
		expect(hl.default.getLanguage('js')).toBeUndefined()
		expect(() => hl.default.highlightAuto('x')).toThrow()
		expect(katex.default.assets({})).toEqual([])
		expect(katex.katexCss()).toBe('')
		await Promise.all([hl.loadHighlight(), katex.loadKatex()])
		expect(hl.default.getLanguage('js')).toBeTruthy()
		expect(hl.default.highlight('let x', { language: 'js' }).value).toContain('hljs-keyword')
		expect(katex.default.assets({}).length).toBeGreaterThan(0)
		expect(katex.katexCss()).toContain('.katex')
	})

	it('are not loaded for a note without code or maths', async () => {
		vi.resetModules()
		const { renderNote: renderFresh } = await import('../../src/renderer.js')
		const katex = await import('../../src/lazy/katex.js')
		const html = await renderFresh({ markupLanguage: 1, body: 'Just text', resources: {} }, theme)
		expect(html).toContain('Just text')
		expect(katex.katexCss()).toBe('')
	})
})
