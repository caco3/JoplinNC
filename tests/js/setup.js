// SPDX-License-Identifier: AGPL-3.0-or-later
// What jsdom lacks and @nextcloud/vue components (popovers, lists) use.
globalThis.ResizeObserver ??= class {
	observe() {}
	unobserve() {}
	disconnect() {}
}
globalThis.IntersectionObserver ??= class {
	observe() {}
	unobserve() {}
	disconnect() {}
	takeRecords() { return [] }
}
window.matchMedia ??= (query) => ({
	matches: false, media: query, addEventListener() {}, removeEventListener() {}, addListener() {}, removeListener() {},
})
Element.prototype.scrollIntoView ??= function() {}
// In browsers for years; src/archive.js unpacks files with it.
Blob.prototype.stream ??= function() {
	const read = this.arrayBuffer()
	return new ReadableStream({
		async start(controller) {
			controller.enqueue(new Uint8Array(await read))
			controller.close()
		},
	})
}
