// SPDX-License-Identifier: AGPL-3.0-or-later
import { deflateRawSync } from 'node:zlib'
import { describe, expect, it } from 'vitest'
import { readArchive } from '../../src/archive.js'

const enc = new TextEncoder()
const join = (...parts) => Buffer.concat(parts.map((part) => (typeof part === 'string' ? enc.encode(part) : part)))
const numbers = (...pairs) => join(...pairs.map(([size, value]) => {
	const out = Buffer.alloc(size)
	if (size === 8) out.writeBigUInt64LE(BigInt(value))
	else out.writeUIntLE(value, 0, size)
	return out
}))

/** A ZIP file; per entry: name, text, and what other programs do differently. */
function zip(entries, { comment = '', zip64 = false } = {}) {
	const files = []
	const directory = []
	let offset = 0
	for (const { name, text = '', store = false, utf8 = true, flags = 0, method } of entries) {
		const content = enc.encode(text)
		const data = store ? content : deflateRawSync(content)
		const rawName = typeof name === 'string' ? enc.encode(name) : name
		const common = numbers([2, 20], [2, flags | (utf8 ? 0x800 : 0)], [2, method ?? (store ? 0 : 8)], [4, 0], [4, 0], [4, data.length], [4, content.length], [2, rawName.length])
		const file = join('PK\x03\x04', common, numbers([2, 5]), rawName, 'extra', data)
		const large = zip64 ? numbers([2, 9], [2, 2], [2, 0], [2, 1], [2, 8], [8, offset]) : Buffer.alloc(0)
		directory.push(join('PK\x01\x02', numbers([2, 20]), common, numbers([2, large.length], [2, 0], [2, 0], [2, 0], [4, 0], [4, zip64 ? 0xFFFFFFFF : offset]), rawName, large))
		files.push(file)
		offset += file.length
	}
	const table = join(...directory)
	const count = entries.length
	const end64 = zip64
		? join('PK\x06\x06', numbers([8, 44], [2, 45], [2, 45], [4, 0], [4, 0], [8, count], [8, count], [8, table.length], [8, offset]), 'PK\x06\x07', numbers([4, 0], [8, offset + table.length], [4, 1]))
		: ''
	return new Blob([join(...files, table, end64, 'PK\x05\x06', numbers([2, 0], [2, 0], [2, zip64 ? 0xFFFF : count], [2, zip64 ? 0xFFFF : count], [4, zip64 ? 0xFFFFFFFF : table.length], [4, zip64 ? 0xFFFFFFFF : offset], [2, comment.length]), comment)])
}

function tarFile(name, text, type = '0', prefix = '') {
	const content = enc.encode(text)
	const header = Buffer.alloc(512)
	header.write(name, 0)
	header.write(content.length.toString(8).padStart(11, '0') + '\0', 124)
	header.write(type, 156)
	header.write('ustar\x0000', 257)
	header.write(prefix, 345)
	return join(header, content, Buffer.alloc((512 - content.length % 512) % 512))
}
const tar = (...files) => new Blob([join(...files, Buffer.alloc(1024))])

async function contents(blob) {
	const out = {}
	for (const entry of await readArchive(blob)) out[entry.name] = await (await entry.read()).text()
	return out
}

describe('readArchive', () => {
	it('reads ZIP files: compressed, stored, empty, without folders', async () => {
		expect(await contents(zip([
			{ name: 'Küche/', store: true }, { name: 'Küche/Brot 👋.md', text: 'Mehl\n'.repeat(1000) }, { name: 'a.txt', text: 'x', store: true }, { name: 'empty.md', store: true },
		], { comment: 'made by a test' }))).toEqual({ 'Küche/Brot 👋.md': 'Mehl\n'.repeat(1000), 'a.txt': 'x', 'empty.md': '' })
	})

	it('reads names of old programs', async () => {
		expect(Object.keys(await contents(zip([
			{ name: 'ä.md', utf8: false }, { name: Buffer.from([0xE4, 0x2E, 0x6D, 0x64]), utf8: false }, { name: 'folder\\b.md' },
		])))).toEqual(['ä.md', 'folder/b.md'])
	})

	it('reads large archives (ZIP64)', async () => {
		expect(await contents(zip([{ name: 'a.md', text: 'one' }, { name: 'b.md', text: 'two' }], { zip64: true }))).toEqual({ 'a.md': 'one', 'b.md': 'two' })
	})

	it('refuses what it cannot read', async () => {
		await expect(readArchive(new Blob(['no archive']))).rejects.toThrow('Unknown archive')
		await expect(readArchive(new Blob([]))).rejects.toThrow('Unknown archive')
		await expect(readArchive(zip([{ name: 'a.md', text: 'x' }]).slice(0, 60))).rejects.toThrow('Incomplete ZIP file')
		await expect(readArchive(zip([{ name: 'a.md', text: 'x' }, { name: 'b.md', text: 'x', flags: 1 }]))).rejects.toMatchObject({ password: true })
		await expect(contents(zip([{ name: 'a.md', text: 'x', method: 14 }]))).rejects.toThrow('Unknown compression')
	})

	it('reads tar files with long names', async () => {
		const long = 'folder/'.repeat(20) + 'ä.md'
		const record = ` path=${long}\n`
		const length = enc.encode(record).length + 3
		expect(await contents(tar(
			tarFile('./a.md', 'one'), tarFile('dir/', '', '5'), tarFile('b.md', 'x'.repeat(512), '0', 'some/folder'),
			tarFile('PaxHeader', length + record, 'x'), tarFile('short', 'pax'), tarFile('././@LongLink', 'gnu/' + long + '\0', 'L'), tarFile('short', 'gnu'), tarFile('last', ''),
		))).toEqual({ 'a.md': 'one', 'some/folder/b.md': 'x'.repeat(512), [long]: 'pax', ['gnu/' + long]: 'gnu', last: '' })
	})

	it('notices a tar file that is cut off', async () => {
		await expect(readArchive(tar(tarFile('a.md', 'x'.repeat(2000))).slice(0, 1024))).rejects.toThrow('incomplete')
	})
})
