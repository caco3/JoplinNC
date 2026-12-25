<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Tests\Unit;

use OCA\JoplinNC\Service\ItemParser;
use OCA\JoplinNC\Service\ItemSerializer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * ItemSerializer must be the exact inverse of ItemParser: Joplin compares what we upload with
 * what it wrote, and every difference would show up as a change in all Joplin apps.
 */
class ItemSerializerTest extends TestCase {
	private ItemParser $parser;
	private ItemSerializer $serializer;

	protected function setUp(): void {
		$this->parser = new ItemParser();
		$this->serializer = new ItemSerializer();
	}

	public static function fixtures(): array {
		$cases = [];
		foreach (glob(__DIR__ . '/../fixtures/items/*.md') as $file) {
			$cases[basename($file)] = [$file];
		}
		return $cases;
	}

	#[DataProvider('fixtures')]
	public function testRoundTripIsByteIdentical(string $file): void {
		$raw = (string)file_get_contents($file);
		$this->assertSame($raw, $this->serializer->serialize($this->parser->parse($raw)));
	}

	/** New items must use the property order of the Joplin apps (taken from the fixtures). */
	public static function newItemTypes(): array {
		return [
			'note' => [ItemParser::TYPE_NOTE, 'note-markdown.md'],
			'folder' => [ItemParser::TYPE_FOLDER, 'folder-root.md'],
			'resource' => [ItemParser::TYPE_RESOURCE, 'resource-image.md'],
			'tag' => [ItemParser::TYPE_TAG, 'tag.md'],
			'note_tag' => [ItemParser::TYPE_NOTE_TAG, 'note-tag.md'],
			'revision' => [ItemParser::TYPE_REVISION, 'revision.md'],
		];
	}

	#[DataProvider('newItemTypes')]
	public function testNewItemsUseJoplinPropertyOrder(int $type, string $fixture): void {
		$expected = $this->parser->parse((string)file_get_contents(__DIR__ . '/../fixtures/items/' . $fixture));
		$item = $this->serializer->newItem($type, ['id' => str_repeat('b', 32), 'title' => 'x']);
		$keys = fn (array $i) => array_values(array_diff(array_keys($i), ['title', 'body']));
		$this->assertSame($keys($expected), $keys($item));
	}

	public function testNewNoteRoundTrip(): void {
		$note = $this->serializer->newItem(ItemParser::TYPE_NOTE, [
			'id' => str_repeat('a', 32), 'parent_id' => str_repeat('1', 32), 'title' => 'Grüezi 👋',
			'body' => "line1\nline2\n\nstatus: not a property", 'author' => "x\ny",
			'created_time' => 1768469400123, 'updated_time' => 1768469400123,
		]);
		$text = $this->serializer->serialize($note);
		$this->assertStringContainsString("\nauthor: x\\ny\n", $text);
		$this->assertStringContainsString("\ncreated_time: 2026-01-15T09:30:00.123Z\n", $text);
		$this->assertStringContainsString("\nlatitude: 0.00000000\n", $text);
		$this->assertStringEndsWith("\ntype_: 1", $text);
		$back = $this->parser->parse($text);
		$this->assertSame('Grüezi 👋', $back['title']);
		$this->assertSame("line1\nline2\n\nstatus: not a property", $back['body']);
		$this->assertSame("x\ny", $back['author']);
		$this->assertSame(1768469400123, $back['created_time']);
		$this->assertSame($text, $this->serializer->serialize($back));
	}

	public function testNoteTagHasNoTitleLine(): void {
		$link = $this->serializer->newItem(ItemParser::TYPE_NOTE_TAG, [
			'id' => str_repeat('e', 32), 'note_id' => str_repeat('a', 32), 'tag_id' => str_repeat('d', 32),
		]);
		$this->assertStringStartsWith('id: ' . str_repeat('e', 32) . "\n", $this->serializer->serialize($link));
	}

	/** Values as JavaScript's Date gives them; -1 is the last millisecond of 1969. */
	public static function times(): array {
		return [
			['1965-03-04T05:06:07.250Z', -152391232750],
			['1969-12-31T23:59:59.999Z', -1],
			['1969-12-31T23:59:59.000Z', -1000],
			['1970-01-01T00:00:00.001Z', 1],
			['2026-12-22T10:11:12.345Z', 1797934272345],
		];
	}

	#[DataProvider('times')]
	public function testTimesBeforeAndAfter1970AreExact(string $text, int $ms): void {
		$this->assertSame($ms, $this->parser->parseTime($text));
		$raw = "Old

id: " . str_repeat('a', 32) . "
user_created_time: $text
type_: 1";
		$this->assertSame($raw, $this->serializer->serialize($this->parser->parse($raw)));
	}
}
