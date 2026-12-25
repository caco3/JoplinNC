<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Tests\Unit;

use OCA\JoplinNC\Service\WriteException;
use PHPUnit\Framework\TestCase;

/** Notebooks, tags, the trash and changes of several notes at once. */
class OrganiseTest extends TestCase {
	use MemoryTarget;

	private function assertRefused(int $status, callable $fn, string $text = ''): void {
		$before = $this->remote;
		try {
			$fn();
			$this->fail('expected a WriteException');
		} catch (WriteException $e) {
			$this->assertSame($status, $e->getHttpStatus(), $e->getMessage());
			$this->assertStringContainsString($text, $e->getMessage());
		}
		$this->assertSame($before, $this->remote);
	}

	// ---------------------------------------------------------------- notebooks

	public function testMoveANotebookIntoAnotherOneAndBackToTheTop(): void {
		$work = $this->folder(1, 'Work');
		$plans = $this->folder(2, 'Plans');
		$this->writer->moveFolder(self::USER, $plans, $work);
		$this->assertSame($work, $this->remoteItem($plans)['parent_id']);
		$this->assertSame('Plans', $this->remoteItem($plans)['title']);
		$this->assertGreaterThan(self::BASE, $this->remoteItem($plans)['updated_time']);
		$this->assertSame(self::BASE, $this->remoteItem($plans)['user_updated_time'], 'like Folder.moveToFolder()');
		$this->assertSame($work, $this->items->find(self::USER, $plans)['parent_id']);

		$this->writer->moveFolder(self::USER, $plans, '');
		$this->assertSame('', $this->remoteItem($plans)['parent_id']);
	}

	public function testANotebookIsNotMovedIntoItself(): void {
		$a = $this->folder(1, 'A');
		$b = $this->folder(2, 'B', $a);
		$c = $this->folder(3, 'C', $b);
		$this->assertRefused(400, fn () => $this->writer->moveFolder(self::USER, $a, $a), 'into itself');
		$this->assertRefused(400, fn () => $this->writer->moveFolder(self::USER, $a, $c), 'into itself');
		$this->assertRefused(404, fn () => $this->writer->moveFolder(self::USER, $a, self::id(9)));
	}

	public function testSharedNotebooks(): void {
		$own = $this->folder(1, 'Own');
		$shared = $this->folder(2, 'Shared', '', ['share_id' => 's1']);
		$below = $this->folder(3, 'Below', $shared, ['share_id' => 's1']);
		$this->assertRefused(409, fn () => $this->writer->moveFolder(self::USER, $shared, $own), 'shared notebook');
		$this->writer->moveFolder(self::USER, $below, '');
		$this->assertSame('', $this->remoteItem($below)['share_id'], 'would be taken for a share of its own');

		$before = $this->remote;
		$this->writer->moveFolder(self::USER, $shared, '');
		$this->assertSame($before, $this->remote, 'at the top already: still shared');
	}

	public function testANewNameElsewhereIsKeptWhenMoving(): void {
		$work = $this->folder(1, 'Work');
		$plans = $this->folder(2, 'Plans');
		$this->changeElsewhere($plans, ['title' => 'Ideas']);
		$this->writer->moveFolder(self::USER, $plans, $work);
		$this->assertSame('Ideas', $this->remoteItem($plans)['title']);
	}

	// ---------------------------------------------------------------- tags

	public function testRenameATag(): void {
		$tag = $this->tag(1, 'urgnet');
		$this->writer->renameTag(self::USER, $tag, ' urgent ');
		$this->assertSame('urgent', $this->remoteItem($tag)['title']);
		$this->assertSame(['urgent'], array_column($this->items->allTags(self::USER), 'title'));
		$this->writer->renameTag(self::USER, $tag, 'Urgent');
		$this->assertSame('Urgent', $this->remoteItem($tag)['title'], 'only the case changes');
	}

	public function testATagNeedsANameOfItsOwn(): void {
		$tag = $this->tag(1, 'urgent');
		$this->tag(2, 'Later');
		$this->assertRefused(409, fn () => $this->writer->renameTag(self::USER, $tag, 'later'), 'exists already');
		$this->assertRefused(400, fn () => $this->writer->renameTag(self::USER, $tag, '  '));
	}

	public function testATagDeletedElsewhereIsNotRenamed(): void {
		$tag = $this->tag(1, 'urgent');
		unset($this->remote[$tag . '.md']);
		$this->assertRefused(404, fn () => $this->writer->renameTag(self::USER, $tag, 'now'));
		$this->assertNull($this->items->find(self::USER, $tag));
	}

	public function testDeletingATagKeepsTheNotes(): void {
		$folder = $this->folder(1, 'Work');
		$a = $this->note(2, 'A', $folder);
		$b = $this->note(3, 'B', $folder);
		$tag = $this->tag(4, 'urgent');
		$other = $this->tag(5, 'other');
		$this->link(6, $a, $tag);
		$this->link(7, $b, $tag);
		$kept = $this->link(8, $b, $other);
		$this->writer->deleteTag(self::USER, $tag);
		$this->assertEqualsCanonicalizing([$folder . '.md', $a . '.md', $b . '.md', $other . '.md', $kept . '.md'], array_keys($this->remote));
		$this->assertSame(['other'], array_column($this->items->allTags(self::USER), 'title'));
		$this->assertRefused(404, fn () => $this->writer->deleteTag(self::USER, $a));
	}

	// ---------------------------------------------------------------- trash

	public function testEmptyTheTrash(): void {
		$folder = $this->folder(1, 'Work');
		$kept = $this->note(2, 'Kept', $folder);
		$old = $this->folder(3, 'Old', '', ['deleted_time' => self::BASE]);
		$gone = $this->note(4, 'Gone', $old, ['deleted_time' => self::BASE]);
		$tag = $this->tag(5, 'urgent');
		$this->link(6, $gone, $tag);
		$this->assertSame(['deleted' => 2, 'remaining' => 0], $this->writer->emptyTrash(self::USER, 20));
		$this->assertEqualsCanonicalizing([$folder . '.md', $kept . '.md', $tag . '.md'], array_keys($this->remote));
		$this->assertNull($this->items->find(self::USER, $gone));
		$this->assertSame(['deleted' => 0, 'remaining' => 0], $this->writer->emptyTrash(self::USER, 20));
	}

	/** The cached copies can be older than what another Joplin app did. */
	public function testWhatWasRestoredElsewhereIsKept(): void {
		$old = $this->folder(1, 'Old', '', ['deleted_time' => self::BASE]);
		$note = $this->note(2, 'Restored', $old, ['deleted_time' => self::BASE]);
		$this->changeElsewhere($note, ['deleted_time' => 0]);
		$this->assertSame(['deleted' => 0, 'remaining' => 0], $this->writer->emptyTrash(self::USER, 20));
		$this->assertNotNull($this->remoteItem($note));
		$this->assertNotNull($this->remoteItem($old), 'the notebook of a note that is not in the trash stays');
		$this->assertSame(0, (int)$this->items->find(self::USER, $note)['deleted_time']);
	}

	public function testAFullTrashIsEmptiedInSeveralRounds(): void {
		$folder = $this->folder(1, 'Work');
		foreach (range(2, 5) as $n) {
			$this->note($n, 'Note ' . $n, $folder, ['deleted_time' => self::BASE]);
		}
		$this->assertSame(['deleted' => 1, 'remaining' => 3], $this->writer->emptyTrash(self::USER, -1));
		$this->assertSame(['deleted' => 1, 'remaining' => 2], $this->writer->emptyTrash(self::USER, -1));
		$this->assertSame(['deleted' => 2, 'remaining' => 0], $this->writer->emptyTrash(self::USER, 20));
	}

	public function testDeleteOneNotebookInTheTrash(): void {
		$old = $this->folder(1, 'Old', '', ['deleted_time' => self::BASE]);
		$sub = $this->folder(2, 'Sub', $old, ['deleted_time' => self::BASE]);
		$this->note(3, 'In sub', $sub, ['deleted_time' => self::BASE]);
		$other = $this->note(4, 'Other', self::id(9), ['deleted_time' => self::BASE]);
		$active = $this->folder(5, 'Active');
		$this->assertSame(['deleted' => 3, 'remaining' => 0], $this->writer->emptyTrash(self::USER, 20, $old));
		$this->assertEqualsCanonicalizing([$other . '.md', $active . '.md'], array_keys($this->remote));
		$this->assertSame(['deleted' => 0, 'remaining' => 0], $this->writer->emptyTrash(self::USER, 20, $active), 'not in the trash');
		$this->assertNotNull($this->remoteItem($active));
	}

	// ---------------------------------------------------------------- several notes

	public function testSeveralNotesAreChangedUnderOneLock(): void {
		$from = $this->folder(1, 'From');
		$to = $this->folder(2, 'To');
		$ids = [$this->note(3, 'A', $from), $this->note(4, 'B', $from)];
		$result = $this->writer->forEachNote(self::USER, [...$ids, $ids[0]], fn (string $id) => $this->writer->updateNote(self::USER, $id, ['parentId' => $to], null));
		$this->assertSame(['done' => $ids, 'failed' => []], $result);
		$this->assertSame(['lock', 'put ' . $ids[0] . '.md', 'put ' . $ids[1] . '.md', 'unlock'], $this->calls);
		$this->assertSame([$to, $to], array_map(fn ($id) => $this->remoteItem($id)['parent_id'], $ids));
	}

	public function testANoteThatCannotBeChangedDoesNotStopTheOthers(): void {
		$folder = $this->folder(1, 'Work');
		$a = $this->note(2, 'A', $folder);
		$gone = $this->note(3, 'Gone', $folder);
		$c = $this->note(4, 'C', $folder);
		unset($this->remote[$gone . '.md']);
		$trash = fn (string $id) => $this->writer->updateNote(self::USER, $id, ['deleted' => true], null);
		$result = $this->writer->forEachNote(self::USER, [$a, $gone, 'no id', $c], $trash);
		$this->assertSame([$a, $c], $result['done']);
		$this->assertSame([$gone, 'no id'], array_column($result['failed'], 'id'));
		$this->assertStringContainsString('deleted in another', $result['failed'][0]['error']);
	}

	public function testATargetThatFailsStopsTheChanges(): void {
		$folder = $this->folder(1, 'Work');
		$ids = [$this->note(2, 'A', $folder), $this->note(3, 'B', $folder), $this->note(4, 'C', $folder)];
		$this->broken = $ids[1];
		$result = $this->writer->forEachNote(self::USER, $ids, fn (string $id) => $this->writer->updateNote(self::USER, $id, ['deleted' => true], null));
		$this->assertSame([$ids[0]], $result['done']);
		$this->assertSame([['id' => $ids[1], 'error' => 'The server does not answer']], $result['failed']);
		$this->assertSame('unlock', end($this->calls));
	}

	public function testANewTagForSeveralNotesIsCreatedOnce(): void {
		$folder = $this->folder(1, 'Work');
		$ids = [$this->note(2, 'A', $folder), $this->note(3, 'B', $folder)];
		$this->writer->forEachNote(self::USER, $ids, fn (string $id) => $this->writer->addTag(self::USER, $id, 'urgent'));
		$this->assertSame([['title' => 'urgent', 'noteCount' => 2]], array_map(fn ($t) => ['title' => $t['title'], 'noteCount' => $t['noteCount']], $this->items->tags(self::USER)));
	}

	public function testOnlyToDosAreCompleted(): void {
		$folder = $this->folder(1, 'Work');
		$todo = $this->note(2, 'To-do', $folder, ['is_todo' => 1]);
		$note = $this->note(3, 'Note', $folder);
		foreach ([$todo, $note] as $id) {
			$this->writer->completeTodo(self::USER, $id, true);
		}
		$this->assertGreaterThan(0, (int)$this->remoteItem($todo)['todo_completed']);
		$this->assertSame(0, (int)$this->remoteItem($note)['todo_completed']);
	}

	/** Like Note.moveToFolder(): the way to keep both versions. */
	public function testAConflictCopyMovedToANotebookIsANoteOfItsOwn(): void {
		$folder = $this->folder(1, 'Work');
		$copy = $this->note(2, 'My version', $folder, ['is_conflict' => 1, 'conflict_original_id' => self::id(3)]);
		$this->writer->updateNote(self::USER, $copy, ['parentId' => $folder], null);
		$this->assertSame(0, (int)$this->remoteItem($copy)['is_conflict']);
		$this->assertSame('', $this->remoteItem($copy)['conflict_original_id']);
	}

	// ---------------------------------------------------------------- new notes with properties

	public function testANoteIsCreatedWithTagsAndProperties(): void {
		$folder = $this->folder(1, 'Work');
		$tag = $this->tag(20, 'plan');
		$id = $this->writer->createNote(self::USER, ['parentId' => $folder, 'title' => 'Imported', 'isTodo' => true, 'tags' => ['Plan', 'new', ' new ', ''], 'properties' => [
			'createdTime' => 1000, 'updatedTime' => -2000, 'todoCompleted' => 3000, 'sourceUrl' => "https://example.com/\nid: x", 'author' => 'Eve',
			'latitude' => '46.5', 'longitude' => 7.25, 'altitude' => 'high', 'markupLanguage' => 2,
		]])['id'];
		$note = $this->remoteItem($id);
		$this->assertSame(['1000', '-2000', '3000'], array_map('strval', [$note['user_created_time'], $note['user_updated_time'], $note['todo_completed']]));
		$this->assertGreaterThan(self::BASE, $note['updated_time'], 'the time that decides about syncing is now');
		$this->assertSame(['https://example.com/ id: x', 'Eve', '46.50000000', '7.25000000', '0.0000'], [$note['source_url'], $note['author'], $note['latitude'], $note['longitude'], $note['altitude']]);
		$this->assertSame(2, (int)$note['markup_language']);
		$tags = $this->items->note(self::USER, $id)['tags'];
		$this->assertSame(['new', 'plan'], array_column($tags, 'title'));
		$this->assertContains($tag, array_column($tags, 'id'), 'the existing tag is used');
		$this->assertSame(1, count(array_keys($this->calls, 'lock')));
	}

	public function testOnlyATodoIsCompleted(): void {
		$id = $this->writer->createNote(self::USER, ['parentId' => $this->folder(1, 'Work'), 'properties' => ['todoCompleted' => 3000]])['id'];
		$this->assertSame(0, (int)$this->remoteItem($id)['todo_completed']);
		$this->assertSame(1, (int)$this->remoteItem($id)['markup_language']);
	}

	// ---------------------------------------------------------------- import

	public function testANoteWithAChosenIdNeverReplacesAnother(): void {
		$folder = $this->folder(1, 'Work');
		$id = self::id('abc');
		$this->assertSame($id, $this->writer->createNote(self::USER, ['id' => $id, 'parentId' => $folder, 'title' => 'New'])['id']);
		$this->assertSame('New', $this->remoteItem($id)['title']);

		$onlyRemote = $this->note(2, 'Not synced yet', $folder);
		$this->items->delete(self::USER, $onlyRemote);
		foreach ([$id, $onlyRemote] as $existing) {
			$before = $this->remote;
			try {
				$this->writer->createNote(self::USER, ['id' => $existing, 'parentId' => $folder, 'title' => 'Other', 'tags' => ['x']]);
				$this->fail('expected an error');
			} catch (WriteException $e) {
				$this->assertSame(409, $e->getHttpStatus());
			}
			$this->assertSame($before, $this->remote);
		}
	}

	public function testAChosenIdMustBeAnId(): void {
		$this->expectException(WriteException::class);
		$this->writer->createNote(self::USER, ['id' => '../x', 'parentId' => $this->folder(1, 'Work'), 'title' => 'New']);
	}

	public function testAnImportedNotebookKeepsItsIcon(): void {
		$icon = '{"type":1,"emoji":"📁","name":"","dataUrl":""}';
		$id = $this->writer->createFolder(self::USER, 'Work', '', $icon)['id'];
		$this->assertSame($icon, $this->remoteItem($id)['icon']);
		$this->assertSame('📁', $this->items->folders(self::USER)[0]['icon']);
		$this->assertSame('', $this->remoteItem($this->writer->createFolder(self::USER, 'Other', '', "x\nid: 1")['id'])['icon']);
	}
}
