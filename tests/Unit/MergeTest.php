<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Tests\Unit;

use PHPUnit\Framework\TestCase;

/** Saving a note that was changed elsewhere, from a browser that can merge the two versions. */
class MergeTest extends TestCase {
	use MemoryTarget;

	private string $note;

	private function changed(array $elsewhere): void {
		$this->note = $this->note(5, 'Plan', $this->folder(1, 'Work'), ['body' => "a\nb"]);
		$this->changeElsewhere($this->note, $elsewhere);
		$this->calls = [];
	}

	private function save(array $changes, int $base = self::BASE, bool $merge = true): array {
		return $this->writer->updateNote(self::USER, $this->note, $changes, $base, $merge);
	}

	public function testNothingIsSavedAndTheOtherVersionIsStored(): void {
		$this->changed(['body' => "a\nB"]);
		$before = $this->remote;
		$this->assertSame(['id' => $this->note, 'conflictId' => '', 'changedElsewhere' => true], $this->save(['body' => "A\nb"]));
		$this->assertSame($before, $this->remote);
		$this->assertSame(['lock', 'unlock'], $this->calls);
		$note = $this->items->note(self::USER, $this->note);
		$this->assertSame("a\nB", $note['body']);
		$this->assertSame(self::BASE + 5000, $note['baseUpdatedTime']);

		$this->assertSame(['id' => $this->note, 'conflictId' => ''], $this->save(['body' => "A\nB"], $note['baseUpdatedTime']));
		$this->assertSame("A\nB", $this->remoteItem($this->note)['body']);
		$this->assertCount(2, $this->remote, 'no conflict copy');
	}

	public function testWithoutMergingItIsAConflictCopy(): void {
		$this->changed(['body' => "a\nB"]);
		$result = $this->save(['body' => "A\nb"], merge: false);
		$this->assertArrayNotHasKey('changedElsewhere', $result);
		$this->assertSame("A\nb", $this->remoteItem($result['conflictId'])['body']);
		$this->assertSame("a\nB", $this->remoteItem($this->note)['body']);
	}

	public function testANoteMovedToTheTrashElsewhereIsNotMerged(): void {
		$this->changed(['deleted_time' => self::BASE + 4000]);
		$this->assertNotSame('', $this->save(['body' => "A\nb"])['conflictId'], 'the text would disappear in the trash');
	}

	public function testChangesOfOtherPropertiesNeedNoMerge(): void {
		$this->changed(['body' => "a\nB"]);
		$this->assertSame(['id' => $this->note, 'conflictId' => ''], $this->save(['isTodo' => true]));
		$this->assertSame(1, (int)$this->remoteItem($this->note)['is_todo']);
		$this->assertSame("a\nB", $this->remoteItem($this->note)['body']);
	}
}
