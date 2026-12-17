// SPDX-License-Identifier: AGPL-3.0-or-later
// Prints a fingerprint of everything stored on the test Joplin Server (name and update time of
// every item), so the integration test can prove that disconnecting JoplinNC changes nothing there.
const base = 'http://joplin:22300'
const login = await fetch(base + '/api/sessions', {
	method: 'POST',
	headers: { 'Content-Type': 'application/json' },
	body: JSON.stringify({ email: 'admin@localhost', password: 'admin' }),
})
const { id } = await login.json()
const lines = []
let cursor = ''
for (;;) {
	const res = await fetch(`${base}/api/items/root:/:/children?limit=100${cursor ? '&cursor=' + cursor : ''}`, { headers: { 'X-API-AUTH': id } })
	const page = await res.json()
	for (const item of page.items) lines.push(`${item.name} ${item.updated_time}`)
	if (!page.has_more) break
	cursor = page.cursor
}
console.log(lines.sort().join('\n'))
