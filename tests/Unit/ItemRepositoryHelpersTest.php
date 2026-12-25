<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Tests\Unit;

use OCA\JoplinNC\Db\ItemRepository;
use PHPUnit\Framework\TestCase;

/** The values stored next to a note body: its links (for backlinks) and its excerpt (for the note list). */
class ItemRepositoryHelpersTest extends TestCase {
	private const A = 'a0000000000000000000000000000001';
	private const B = 'b0000000000000000000000000000002';

	public function testLinksFindsJoplinLinkForms(): void {
		$body = 'See [one](:/' . self::A . '), [anchor](:/' . strtoupper(self::B) . '#part) and [again](:/' . self::A . ' "Title").';
		$this->assertSame(' ' . self::A . ' ' . self::B . ' ', ItemRepository::links($body));
	}

	public function testLinksIgnoresIdsThatAreNotLinks(): void {
		$this->assertSame('', ItemRepository::links('The id ' . self::A . ' in text, or :/' . self::B . ' without brackets.'));
		$this->assertSame('', ItemRepository::links(''));
	}

	public function testLinksIncludeAttachments(): void {
		$this->assertSame(' ' . self::A . ' ', ItemRepository::links('![image](:/' . self::A . ')'));
	}

	public function testLinksInHtml(): void {
		$body = '<img src=":/' . self::A . '" width="300"/> <a class="x" href=\':/' . strtoupper(self::B) . '#part\'>x</a> <img data-src=":/' . str_repeat('c', 32) . '">';
		$this->assertSame(' ' . self::A . ' ' . self::B . ' ', ItemRepository::links($body));
	}

	public function testExcerptIsPlainText(): void {
		$body = "# Heading\n\nSome **bold** text with a [link](https://example.com) &amp; <b>HTML</b>.\n\n- item";
		$this->assertSame('Heading Some bold text with a link & HTML . item', ItemRepository::excerpt($body));
	}

	public function testExcerptIsShortened(): void {
		$this->assertSame(140, mb_strlen(ItemRepository::excerpt(str_repeat('ä', 500))));
	}
}
