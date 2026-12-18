<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Tests\Unit;

use OCA\JoplinNC\Service\ItemParser;
use PHPUnit\Framework\TestCase;

class ItemParserTest extends TestCase {
	private ItemParser $parser;

	protected function setUp(): void {
		$this->parser = new ItemParser();
	}

	private function fixture(string $name): array {
		return $this->parser->parse((string)file_get_contents(__DIR__ . '/../fixtures/items/' . $name));
	}

	public function testNoteTitleBodyAndProperties(): void {
		$note = $this->fixture('note-markdown.md');
		$this->assertSame(1, $note['type_']);
		$this->assertSame('a0000000000000000000000000000001', $note['id']);
		$this->assertSame('Shopping list für Zürich 🛒', $note['title']);
		$this->assertStringStartsWith("# Groceries\n\n- [ ] Brot", $note['body']);
		// A body line that looks like a property stays in the body.
		$this->assertStringContainsString("\nstatus: this line looks like a property\n", $note['body']);
		$this->assertStringEndsWith('![photo](:/c0000000000000000000000000000001)', $note['body']);
		$this->assertArrayNotHasKey('status', $note);
		$this->assertSame('11111111111111111111111111111111', $note['parent_id']);
	}

	public function testTimesBecomeMilliseconds(): void {
		$note = $this->fixture('note-markdown.md');
		$this->assertSame(1768469400000, $note['created_time']);
		$this->assertSame(1768560312345, $note['updated_time']);
		$this->assertSame(0, $this->parser->parseTime(''));
		$this->assertSame(1768469400000, $this->parser->parseTime('1768469400000'));
	}

	public function testNoteWithoutBody(): void {
		$note = $this->fixture('note-no-body.md');
		$this->assertSame('Empty note', $note['title']);
		$this->assertSame('', $note['body']);
	}

	public function testTodoFields(): void {
		$todo = $this->fixture('note-todo.md');
		$this->assertSame('1', $todo['is_todo']);
		$this->assertSame('1768471200000', $todo['todo_due']);
		$this->assertSame('https://example.com/page?x=1&y=2', $todo['source_url']);
	}

	public function testEscapedPropertiesAreUnescaped(): void {
		$note = $this->fixture('note-escapes.md');
		$this->assertSame("Line one\nline two", $note['author']);
		$this->assertSame('{"key":"a\nb"}', $note['application_data']);
	}

	public function testItemsWithoutTitle(): void {
		$link = $this->fixture('note-tag.md');
		$this->assertSame(6, $link['type_']);
		$this->assertSame('', $link['title']);
		$this->assertSame('d0000000000000000000000000000001', $link['tag_id']);
		$revision = $this->fixture('revision.md');
		$this->assertSame(13, $revision['type_']);
		$this->assertArrayNotHasKey('body', $revision);
	}

	public function testFolderAndResource(): void {
		$folder = $this->fixture('folder-child.md');
		$this->assertSame('Projects 2026', $folder['title']);
		$this->assertSame('{"emoji":"📁","name":"folder","type":1}', $folder['icon']);
		$resource = $this->fixture('resource-image.md');
		$this->assertSame('image/png', $resource['mime']);
		$this->assertSame("First line\nSecond line", $resource['ocr_text']);
	}

	/** Properties of a file with \r\n line endings are read as usual (they are trimmed, like in Joplin). */
	public function testWindowsLineEndingsInProperties(): void {
		$raw = (string)file_get_contents(__DIR__ . '/../fixtures/items/note-no-body.md');
		$lf = $this->parser->parse($raw);
		$crlf = $this->parser->parse(str_replace("\n", "\r\n", $raw));
		unset($lf['title'], $lf['body'], $crlf['title'], $crlf['body']);
		$this->assertSame($lf, $crlf);
	}

	/** Like BaseItem.unserialize(): a body keeps its \r\n, so an edit does not rewrite its line endings. */
	public function testWindowsLineEndingsInBodyAreKept(): void {
		$raw = "Title\n\nLine one\r\nLine two\r\n\nid: a0000000000000000000000000000001\nparent_id: \ntype_: 1";
		$item = $this->parser->parse($raw);
		$this->assertSame("Line one\r\nLine two\r", $item['body']);
		$this->assertSame('Title', $item['title']);
		$this->assertSame($raw, (new \OCA\JoplinNC\Service\ItemSerializer())->serialize($item));
	}

	public function testRejectsMalformedItems(): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->parser->parse("Title\n\nid: 123\ntype_: 1");
	}

	public function testRejectsItemWithoutType(): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->parser->parse("Title\n\nid: a0000000000000000000000000000001");
	}

	public function testRevisionDiffsAreJsonStrings(): void {
		$rev = $this->parser->parse((string)file_get_contents(__DIR__ . '/../fixtures/items/revision.md'));
		$this->assertSame(13, $rev['type_']);
		$this->assertSame('[{"diffs":[[1,"Shopping list"]],"start1":0,"start2":0,"length1":0,"length2":13}]', $rev['title_diff']);
		$this->assertSame('[{"diffs":[[1,"# Groceries\\n\\n- [ ] Brot 🍞"]],"start1":0,"start2":0,"length1":0,"length2":26}]', $rev['body_diff']);
		$this->assertSame('{"new":{"is_todo":0},"deleted":[]}', $rev['metadata_diff']);
	}

	public function testRevisionDiffMustBeAJsonString(): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->parser->parse("id: " . str_repeat('f', 32) . "\ntitle_diff: [{\"diffs\":[]}]\ntype_: 13");
	}
}
