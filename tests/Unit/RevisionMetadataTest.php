<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Tests\Unit;

use OCA\JoplinNC\Service\ItemParser;
use OCA\JoplinNC\Service\RevisionMetadata;
use PHPUnit\Framework\TestCase;

class RevisionMetadataTest extends TestCase {
	private function rev(string $id, string $parentId, string $md): array {
		return ['id' => $id, 'parentId' => $parentId, 'metadataDiff' => $md, 'encrypted' => false];
	}

	public function testNoteMetadataLikeJoplin(): void {
		$note = (new ItemParser())->parse((string)file_get_contents(__DIR__ . '/../fixtures/items/note-todo.md'));
		$md = RevisionMetadata::ofNote($note);
		foreach (['title', 'body', 'type_', 'created_time', 'updated_time', 'is_conflict', 'encryption_applied', 'user_data'] as $key) {
			$this->assertArrayNotHasKey($key, $md);
		}
		$this->assertSame($note['parent_id'], $md['parent_id']);
		$this->assertSame(1, $md['is_todo']);
		$this->assertSame(47.3769, $md['latitude']);
		$this->assertSame(1768470000000, $md['order']);
	}

	public function testUserTimesEqualToItemTimesAreLeftOut(): void {
		$md = RevisionMetadata::ofNote(['id' => 'x', 'created_time' => 5, 'updated_time' => 9,
			'user_created_time' => 5, 'user_updated_time' => 7]);
		$this->assertArrayNotHasKey('user_created_time', $md);
		$this->assertSame(7, $md['user_updated_time']);
	}

	public function testDiffAndApply(): void {
		$old = ['a' => 1, 'b' => 'x', 'c' => 0.5];
		$new = ['a' => 1, 'b' => 'y', 'd' => 'neu'];
		$patch = RevisionMetadata::diff($old, $new);
		$this->assertSame('{"new":{"b":"y","d":"neu"},"deleted":["c"]}', $patch);
		$this->assertSame(['a' => 1, 'b' => 'y', 'd' => 'neu'], RevisionMetadata::apply($old, $patch));
		$this->assertTrue(RevisionMetadata::isEmpty(RevisionMetadata::diff($new, $new)));
		$this->assertSame('{"new":{},"deleted":[]}', RevisionMetadata::diff([], []));
	}

	public function testApplyIgnoresLineBreaksLikeJoplin(): void {
		$this->assertSame(['k' => 'v'], RevisionMetadata::apply([], "{\"new\":{\"k\":\n\"v\"},\"deleted\":[]}"));
	}

	public function testMergedFollowsTheParentChainOnly(): void {
		$revs = [
			$this->rev('r1', '', '{"new":{"is_todo":0,"author":"a"},"deleted":[]}'),
			$this->rev('x1', '', '{"new":{"author":"other branch"},"deleted":[]}'),
			$this->rev('r2', 'r1', '{"new":{"is_todo":1},"deleted":["author"]}'),
		];
		$this->assertSame(['is_todo' => 1], RevisionMetadata::merged($revs, 'r2'));
		$this->assertSame(['is_todo' => 0, 'author' => 'a'], RevisionMetadata::merged($revs, 'r1'));
	}

	public function testMergedRefusesEncryptedRevisions(): void {
		$revs = [['id' => 'r1', 'parentId' => '', 'metadataDiff' => '', 'encrypted' => true]];
		$this->expectException(\InvalidArgumentException::class);
		RevisionMetadata::merged($revs, 'r1');
	}

	public function testTextPatchKeepsJoplinFormat(): void {
		$patch = '[{"diffs":[[0,"a"],[1,"Grüezi 👋 / x"]],"start1":0,"start2":0,"length1":1,"length2":14}]';
		$this->assertSame($patch, RevisionMetadata::textPatch($patch));
		$this->assertSame('[]', RevisionMetadata::textPatch('[]'));
	}

	public static function badPatches(): array {
		return [['{}'], ['"x"'], ['[1]'], ['[{"diffs":[[2,"x"]]}]'], ['[{"diffs":[[1,5]]}]'], ['[{"nodiffs":1}]'], ['not json']];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('badPatches')]
	public function testTextPatchRejectsGarbage(string $patch): void {
		$this->expectException(\Throwable::class);
		RevisionMetadata::textPatch($patch);
	}
}
