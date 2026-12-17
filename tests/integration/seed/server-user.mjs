// SPDX-License-Identifier: AGPL-3.0-or-later
// Creates a second account on the test Joplin Server (for the end-to-end encrypted scenario):
//   node server-user.mjs <email> <password>
const [email, password] = process.argv.slice(2)
const base = 'http://joplin:22300'
const call = async (method, path, body, session) => {
	let res
	for (let attempt = 1; ; attempt++) {
		res = await fetch(base + path, {
			method,
			headers: { 'Content-Type': 'application/json', ...(session ? { 'X-API-AUTH': session } : {}) },
			body: body ? JSON.stringify(body) : undefined,
		})
		// Joplin Server limits logins per address.
		if (res.status !== 429 || attempt === 10) break
		await new Promise((resolve) => setTimeout(resolve, 3000))
	}
	const text = await res.text()
	if (!res.ok) throw new Error(`${method} ${path}: ${res.status} ${text}`)
	return text ? JSON.parse(text) : {}
}
const admin = (await call('POST', '/api/sessions', { email: 'admin@localhost', password: 'admin' })).id
const user = await call('POST', '/api/users', { email, full_name: 'E2EE test' }, admin)
await call('PATCH', '/api/users/' + user.id, { password, must_set_password: 0 }, admin)
await call('POST', '/api/sessions', { email, password })
console.log('created ' + email)
