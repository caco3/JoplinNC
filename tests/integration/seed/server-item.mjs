// SPDX-License-Identifier: AGPL-3.0-or-later
// Reads or writes one raw sync item on the test Joplin Server, bypassing JoplinNC and the Joplin
// apps (the integration test uses it to put an older version of a note back):
//   node server-item.mjs <email> <password> get <name>     prints the content as base64
//   node server-item.mjs <email> <password> put <name>     reads base64 content from stdin
const base = 'http://joplin:22300'
const [email, password, action, name] = process.argv.slice(2)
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
const url = `${base}/api/items/root:/${encodeURIComponent(name)}:/content`
if (action === 'get') {
	const res = await fetch(url, { headers: { 'X-API-AUTH': id } })
	if (!res.ok) throw new Error(`get: ${res.status} ${await res.text()}`)
	process.stdout.write(Buffer.from(await res.arrayBuffer()).toString('base64'))
} else if (action === 'put') {
	const chunks = []
	for await (const chunk of process.stdin) chunks.push(chunk)
	const res = await fetch(url, {
		method: 'PUT',
		headers: { 'X-API-AUTH': id, 'Content-Type': 'application/octet-stream' },
		body: Buffer.from(Buffer.concat(chunks).toString(), 'base64'),
	})
	if (!res.ok) throw new Error(`put: ${res.status} ${await res.text()}`)
} else {
	throw new Error('usage: server-item.mjs <email> <password> get|put <name>')
}
