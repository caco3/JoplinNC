// SPDX-License-Identifier: AGPL-3.0-or-later
/**
 * Reads ZIP and tar files (JEX is a tar file) in the browser. Only the table of contents is read
 * at first; a file in the archive is read when it is needed, so a large archive needs little memory.
 *
 * @typedef {{ name: string, read: () => Promise<Blob> }} Entry a file in the archive; name: its path with "/"
 */

const utf8 = new TextDecoder()

const bytes = async (blob, start, end) => new Uint8Array(await blob.slice(start, end).arrayBuffer())
const view = (data) => new DataView(data.buffer, data.byteOffset, data.byteLength)

/**
 * @param {Blob} file the archive
 * @return {Promise<Entry[]>} its files, without folders
 * @throws {Error} neither a ZIP nor a tar file, or damaged; with password: true if it needs one
 */
export async function readArchive(file) {
	const start = await bytes(file, 0, 265)
	if (start[0] === 0x50 && start[1] === 0x4B) return readZip(file)
	if (utf8.decode(start.subarray(257, 262)) === 'ustar') return readTar(file)
	throw new Error('Unknown archive')
}

async function readZip(file) {
	// The end record is followed by a comment of up to 64 KB.
	const tailStart = Math.max(0, file.size - 65557)
	const tail = await bytes(file, tailStart, file.size)
	let at = tail.length - 22
	while (at >= 0 && view(tail).getUint32(at, true) !== 0x06054B50) at--
	if (at < 0) throw new Error('Incomplete ZIP file')
	let count = view(tail).getUint16(at + 10, true)
	let size = view(tail).getUint32(at + 12, true)
	let offset = view(tail).getUint32(at + 16, true)
	if (at >= 20 && view(tail).getUint32(at - 20, true) === 0x07064B50) {
		// ZIP64: larger numbers in another record
		const start = Number(view(tail).getBigUint64(at - 12, true))
		const record = view(await bytes(file, start, start + 56))
		count = Number(record.getBigUint64(32, true))
		size = Number(record.getBigUint64(40, true))
		offset = Number(record.getBigUint64(48, true))
	}

	const directory = await bytes(file, offset, offset + size)
	const data = view(directory)
	const entries = []
	for (let i = 0, p = 0; i < count; i++) {
		if (p + 46 > directory.length || data.getUint32(p, true) !== 0x02014B50) throw new Error('Damaged ZIP file')
		const flags = data.getUint16(p + 8, true)
		const method = data.getUint16(p + 10, true)
		const nameEnd = p + 46 + data.getUint16(p + 28, true)
		const extraEnd = nameEnd + data.getUint16(p + 30, true)
		if (flags & 1) throw Object.assign(new Error('Password-protected ZIP file'), { password: true })
		const name = decodeName(directory.subarray(p + 46, nameEnd), flags & 0x800)
		// ZIP64: a number that is too large is in the extra field, in this order
		const large = [data.getUint32(p + 24, true), data.getUint32(p + 20, true), data.getUint32(p + 42, true)]
		for (let e = nameEnd; e + 4 <= extraEnd; e += 4 + data.getUint16(e + 2, true)) {
			if (data.getUint16(e, true) !== 1) continue
			let q = e + 4
			large.forEach((number, index) => {
				if (number !== 0xFFFFFFFF) return
				large[index] = Number(data.getBigUint64(q, true))
				q += 8
			})
		}
		const [, packedSize, start] = large
		p = extraEnd + data.getUint16(p + 32, true)
		if (name.endsWith('/')) continue
		entries.push({ name, read: () => unzip(file, start, packedSize, method) })
	}
	return entries
}

/** Archives made by old programs have names in the code page of that computer; mostly it is UTF-8. */
function decodeName(name, isUtf8) {
	try {
		return new TextDecoder('utf-8', { fatal: !isUtf8 }).decode(name).replaceAll('\\', '/')
	} catch {
		return new TextDecoder('windows-1252').decode(name).replaceAll('\\', '/')
	}
}

async function unzip(file, start, packedSize, method) {
	const header = view(await bytes(file, start, start + 30))
	const from = start + 30 + header.getUint16(26, true) + header.getUint16(28, true)
	const packed = file.slice(from, from + packedSize)
	if (method === 0) return packed
	if (method !== 8) throw new Error('Unknown compression')
	return new Response(packed.stream().pipeThrough(new DecompressionStream('deflate-raw'))).blob()
}

async function readTar(file) {
	const entries = []
	const text = (data) => utf8.decode(data).replace(/\0[^]*$/, '')
	let next = {} // properties of the next file from an extra header
	for (let at = 0; at + 512 <= file.size;) {
		const header = await bytes(file, at, at + 512)
		if (header[0] === 0) break
		let size = next.size ?? parseInt(text(header.subarray(124, 136)), 8)
		if (header[124] & 0x80) size = Number(view(header).getBigUint64(128)) // more than 8 GB
		if (!(size >= 0) || at + 512 + size > file.size) throw new Error('Damaged or incomplete archive')
		const content = file.slice(at + 512, at + 512 + size)
		at += 512 + Math.ceil(size / 512) * 512

		const type = String.fromCharCode(header[156])
		if (type === 'x') {
			next = paxHeader(new Uint8Array(await content.arrayBuffer()))
			continue
		}
		if (type === 'L') {
			next = { name: text(new Uint8Array(await content.arrayBuffer())) }
			continue
		}
		if (type === '0' || type === '\0') {
			const folder = text(header.subarray(345, 500))
			const name = next.name ?? (folder ? folder + '/' : '') + text(header.subarray(0, 100))
			entries.push({ name: name.replace(/^\.\//, ''), read: async () => content })
		}
		next = {}
	}
	return entries
}

/** "<length> <key>=<value>\n"…, the length counts bytes */
function paxHeader(data) {
	const out = {}
	for (let at = 0; at < data.length;) {
		const length = parseInt(utf8.decode(data.subarray(at, at + 20)), 10)
		if (!(length > 0)) break
		const [, key, value] = /^\d+ ([^=]+)=([^]*)\n$/.exec(utf8.decode(data.subarray(at, at + length))) ?? []
		if (key === 'path') out.name = value
		if (key === 'size') out.size = Number(value)
		at += length
	}
	return out
}
