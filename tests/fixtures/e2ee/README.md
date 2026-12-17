# End-to-end encryption test vectors

Invented test data, encrypted by Joplin CLI 3.7.1 with the master password `Geheim-Test-1`
(KeyV1 master key, StringV1 items, FileV1 attachment), plus SJCL vectors made with Joplin's
bundled sjcl and Joplin's parameters (`sjcl-vectors.json`).

- `info.json`: sync target info with the master key
- `folder.md`, `tag.md`: encrypted items
- `note-two-chunks.md`: a note of 99537 UTF-16 code units (two blocks) with an emoji on the block boundary
- `resource.crypted`: an encrypted 120278-byte PNG (two blocks); `resource.sha256` is the hash of the original
