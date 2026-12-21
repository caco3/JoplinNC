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
