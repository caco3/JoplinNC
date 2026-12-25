<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Tests\Unit;

use OCA\JoplinNC\Service\ItemParser;
use OCA\JoplinNC\Service\WriteException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Saving notes that others read too, on an encrypted Joplin Server (Joplin's itemCanBeEncrypted()). */
class E2eeSharedNotesTest extends TestCase {
	use E2eeTarget;

	public function testANoteOfAnEncryptedShareKeepsTheKeyOfTheShare(): void {
		$id = $this->putNote('a', 'old', ['share_id' => 'share1'], self::SHARE_KEY);
		$this->writer()->updateNote(self::USER, $id, ['body' => 'new'], self::BASE);
		$this->assertSame('new', $this->readWith(self::SHARE_KEY, $id)['body'] ?? null);
		$this->assertNull($this->readWith(self::KEY, $id));
	}

	public function testOwnNotesUseTheActiveKeyAlsoAfterAKeyChange(): void {
		$id = $this->putNote('a', 'old', [], self::SHARE_KEY);
		$this->writer()->updateNote(self::USER, $id, ['body' => 'new'], self::BASE);
		$this->assertSame('new', $this->readWith(self::KEY, $id)['body'] ?? null);
	}

	public static function sharedInClear(): array {
		return ['published' => [['is_shared' => 1]], 'share without encryption' => [['share_id' => 'share1']]];
	}

	#[DataProvider('sharedInClear')]
	public function testNotesOthersReadWithoutAKeyAreLeftAlone(array $props): void {
		$id = $this->putNote('a', 'for everyone', $props, '');
		$before = $this->remote;
		foreach ([['body' => 'new'], ['isTodo' => true], ['deleted' => true]] as $changes) {
			try {
				$this->writer()->updateNote(self::USER, $id, $changes, self::BASE);
				$this->fail('expected a WriteException');
			} catch (WriteException $e) {
				$this->assertSame(409, $e->getHttpStatus());
			}
		}
		$this->assertSame($before, $this->remote);
	}

	/** Half a notebook in the trash is worse than none, and trying again would stop at the same note. */
	public function testANotebookWithSuchANoteStaysAsItIs(): void {
		$private = $this->putNote('a', 'private');
		$published = $this->putNote('b', 'for everyone', ['is_shared' => 1], '');
		$outer = NoteText::id('c');
		$inner = NoteText::id('d');
		$this->rows = [$outer => ['item_id' => $outer, 'item_type' => ItemParser::TYPE_FOLDER, 'parent_id' => '', 'deleted_time' => 0]];
		foreach (['trashFolder' => 0, 'restoreFolder' => self::BASE] as $change => $deleted) {
			$child = fn (string $id, int $type, bool $clear = false) => ['id' => $id, 'type' => $type, 'deletedTime' => $deleted, 'sharedInClear' => $clear];
			$this->children = [
				$outer => [$child($private, ItemParser::TYPE_NOTE), $child($inner, ItemParser::TYPE_FOLDER)],
				$inner => [$child($published, ItemParser::TYPE_NOTE, true), $child($outer, ItemParser::TYPE_FOLDER)],
			];
			$before = $this->remote;
			try {
				$this->writer()->$change(self::USER, $outer);
				$this->fail('expected a WriteException');
			} catch (WriteException $e) {
				$this->assertSame(409, $e->getHttpStatus());
				$this->assertStringContainsString('in this notebook', $e->getMessage());
			}
			$this->assertSame($before, $this->remote);
		}
	}

	#[DataProvider('sharedInClear')]
	public function testWithoutEncryptionTheyAreChangedAsUsual(array $props): void {
		$this->info['e2ee']['value'] = false;
		$id = $this->putNote('a', 'for everyone', $props, '');
		$this->writer()->updateNote(self::USER, $id, ['body' => 'new'], self::BASE);
		$this->assertSame('new', $this->readWith('', $id)['body']);
	}

	/** Not shared, but in clear on the target (written before encryption was turned on). */
	public function testOtherPlainNotesAreEncrypted(): void {
		$id = $this->putNote('a', 'private', [], '');
		$this->writer()->updateNote(self::USER, $id, ['body' => 'private 2'], self::BASE);
		$this->assertStringNotContainsString('private', $this->remote[$id . '.md']);
	}
}
