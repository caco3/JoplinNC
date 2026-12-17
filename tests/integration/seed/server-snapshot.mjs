// SPDX-License-Identifier: AGPL-3.0-or-later
// Prints a fingerprint of everything stored on the test Joplin Server (name and update time of
// every item) of one account, so the integration test can prove that disconnecting JoplinNC changes nothing there.
const base = 'http://joplin:22300'
const [email = 'admin@localhost', password = 'admin'] = process.argv.slice(2)
// Joplin Server limits logins per address; the terminal app in the same container logs in often.
let id
for (let attempt = 1; !id; attempt++) {
	const login = await fetch(base + '/api/sessions', {
		method: 'POST',
		headers: { 'Content-Type': 'application/json' },
		body: JSON.stringify({ email, password }),
	})
	if (login.status === 429 && attempt < 10) {
		await new Promise((resolve) => setTimeout(resolve, 3000))
		continue
	}
	if (!login.ok) throw new Error(`login: ${login.status} ${await login.text()}`)
	id = (await login.json()).id
}
const lines = []
let cursor = ''
for (;;) {
	const res = await fetch(`${base}/api/items/root:/:/children?limit=100${cursor ? '&cursor=' + cursor : ''}`, { headers: { 'X-API-AUTH': id } })
	if (!res.ok) throw new Error(`list: ${res.status} ${await res.text()}`)
	const page = await res.json()
	for (const item of page.items) lines.push(`${item.name} ${item.updated_time}`)
	if (!page.has_more) break
	cursor = page.cursor
}
console.log(lines.sort().join('\n'))
