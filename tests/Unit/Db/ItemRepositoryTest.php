<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Tests\Unit\Db;

use OCA\JoplinNC\Db\ItemRepository;
use OCA\JoplinNC\Migration\Version002400Date20261225030000;
use OCA\JoplinNC\Service\E2eeSession;
use OCA\JoplinNC\Service\ItemParser;
use OCP\ISession;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Migration\IOutput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * ItemRepository on an in-memory SQLite (FakeDatabase): what is stored, what the lists, views, filters, counts and
 * searches return, per user, plain and sealed (end-to-end encrypted).
 */
class ItemRepositoryTest extends TestCase {
	private const USER = 'alice';
	private const OTHER = 'bob';

	private FakeDatabase $db;
	private ItemRepository $repo;
	/** @var array<string, mixed> */
	private array $sessionData = [];
	private string $uid = self::USER;
	private int $clock = 1000;

	protected function setUp(): void {
		$this->sessionData = [];
		$this->uid = self::USER;
		$this->clock = 1000;
		$this->build(true);
	}

	private function build(bool $utf8mb4): void {
		$this->db = new FakeDatabase(fn (string $class) => $this->createMock($class), $utf8mb4);
		$this->repo = new ItemRepository($this->db->connection(), $this->session());
	}

	private function session(): E2eeSession {
		$session = $this->createMock(ISession::class);
		$session->method('get')->willReturnCallback(fn ($k) => $this->sessionData[$k] ?? null);
		$session->method('set')->willReturnCallback(function ($k, $v) {
			$this->sessionData[$k] = $v;
		});
		$session->method('remove')->willReturnCallback(function ($k) {
			unset($this->sessionData[$k]);
		});
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturnCallback(fn () => $this->uid);
		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);
		return new E2eeSession($session, $userSession);
	}

	private E2eeSession $e2ee;

	private function unlock(): void {
		$master = str_repeat('11', 32);
		$this->repo = new ItemRepository($this->db->connection(), $e2ee = $this->e2ee = $this->session());
		$e2ee->store(self::USER, ['mk' => $master], 'mk', E2eeSession::deriveDataKey($master, self::USER));
	}

	private function lock(): void {
		$this->e2ee->clear();
	}

	private static function id(int $n): string {
		return str_pad(dechex($n), 32, '0', STR_PAD_LEFT);
	}

	/** Stores a note (default: in notebook 1, not trashed). @param array<string, mixed> $extra */
	private function note(int $n, string $title, string $body = '', array $extra = [], string $user = self::USER, int $e2ee = ItemRepository::PLAIN): string {
		$this->clock += 10;
		$id = self::id($n);
		$this->repo->upsert($user, $extra + [
			'id' => $id, 'type_' => ItemParser::TYPE_NOTE, 'parent_id' => self::id(1), 'title' => $title, 'body' => $body,
			'created_time' => $this->clock, 'updated_time' => $this->clock, 'user_updated_time' => $this->clock,
			'is_todo' => 0, 'todo_completed' => 0, 'todo_due' => 0, 'is_conflict' => 0, 'deleted_time' => 0, 'markup_language' => 1,
		], $e2ee);
		return $id;
	}

	private function folder(int $n, string $title, string $parent = '', array $extra = [], string $user = self::USER): string {
		$id = self::id($n);
		$this->repo->upsert($user, $extra + ['id' => $id, 'type_' => ItemParser::TYPE_FOLDER, 'parent_id' => $parent, 'title' => $title, 'created_time' => 1, 'updated_time' => 1, 'deleted_time' => 0], ItemRepository::PLAIN);
		return $id;
	}

	private function tag(int $n, string $title, int $created = 1): string {
		$id = self::id($n);
		$this->repo->upsert(self::USER, ['id' => $id, 'type_' => ItemParser::TYPE_TAG, 'title' => $title, 'created_time' => $created, 'updated_time' => 1]);
		return $id;
	}

	private function tagNote(int $n, string $noteId, string $tagId): void {
		$this->repo->upsert(self::USER, ['id' => self::id($n), 'type_' => ItemParser::TYPE_NOTE_TAG, 'note_id' => $noteId, 'tag_id' => $tagId, 'created_time' => 1, 'updated_time' => 1]);
	}

	/** @param array<string, mixed> $filter @return list<string> titles in list order */
	private function titles(array $filter = [], string $user = self::USER, int $limit = 1000): array {
		return array_column($this->repo->notes($user, $filter, $limit), 'title');
	}

	// ---------------------------------------------------------------- storing

	public function testANoteIsStoredWithItsColumnsMetaExcerptAndLinks(): void {
		$linked = self::id(77);
		$id = $this->note(5, 'Plan', "# Heading\nSee [other](:/$linked)", ['is_todo' => 1, 'todo_due' => 99, 'author' => 'Eve', 'user_created_time' => 555]);
		$row = $this->repo->find(self::USER, $id);
		$this->assertSame('Plan', $row['title']);
		$this->assertSame(self::id(1), $row['parent_id']);
		$this->assertSame('1', $row['is_todo']);
		$this->assertSame('99', $row['todo_due']);
		$this->assertSame(' ' . $linked . ' ', $row['links']);
		$this->assertSame('Heading See other', $row['excerpt']);
		$meta = json_decode($row['meta'], true);
		$this->assertSame('Eve', $meta['author']);
		$this->assertArrayNotHasKey('title', $meta);
		$this->assertArrayNotHasKey('body', $meta);
		$this->assertSame('0', $row['e2ee']);
	}

	public function testTheCipherTextOfALockedNoteIsNotShown(): void {
		$id = $this->note(5, 'Diary', 'JED01000022cipher', ['is_locked' => 1]);
		$this->assertSame('JED01000022cipher', $this->repo->find(self::USER, $id)['body']);
		$note = $this->repo->note(self::USER, $id);
		$this->assertSame([true, '', 'Diary'], [$note['isLocked'], $note['body'], $note['title']]);
		$this->assertSame('', $this->repo->notes(self::USER, [])[0]['excerpt']);
		$this->assertFalse($this->repo->note(self::USER, $this->note(6, 'Open', 'text'))['isLocked']);
	}

	public function testOtherItemsHaveNoExcerptOrLinks(): void {
		$id = $this->folder(1, 'Work');
		$row = $this->repo->find(self::USER, $id);
		$this->assertNull($row['excerpt']);
		$this->assertNull($row['links']);
	}

	public function testStoringAnItemAgainReplacesIt(): void {
		$this->note(5, 'First', 'one');
		$this->note(5, 'Second', 'two');
		$this->assertCount(1, $this->db->rows());
		$this->assertSame('Second', $this->repo->find(self::USER, self::id(5))['title']);
	}

	public function testTheSameIdOfTwoUsersAreTwoItems(): void {
		$this->note(5, 'Alice', '', [], self::USER);
		$this->note(5, 'Bob', '', [], self::OTHER);
		$this->assertCount(2, $this->db->rows());
		$this->assertSame('Alice', $this->repo->find(self::USER, self::id(5))['title']);
		$this->assertSame('Bob', $this->repo->find(self::OTHER, self::id(5))['title']);
	}

	public function testNotesOthersReadInClearAreMarked(): void {
		$marked = fn (array $props) => $this->repo->note(self::USER, $this->note(5, 'n', 'x', $props))['isSharedInClear'];
		$this->assertSame([true, true, false], [$marked(['is_shared' => 1]), $marked(['share_id' => 's']), $marked(['is_shared' => 0, 'share_id' => ''])]);
	}

	public function testARevisionRemembersItsNote(): void {
		$this->repo->upsert(self::USER, ['id' => self::id(9), 'type_' => ItemParser::TYPE_REVISION, 'item_id' => self::id(5), 'title_diff' => '[]', 'created_time' => 1, 'updated_time' => 1]);
		$this->assertSame(self::id(5), $this->repo->find(self::USER, self::id(9))['note_id']);
	}

	public function testAWriteThatMeetsAConcurrentOneIsRetriedOnce(): void {
		$this->db->failInserts = 1;
		$this->note(5, 'Twice');
		$this->assertCount(1, $this->db->rows(), 'the second attempt worked, nothing is left of the first');
		$this->db->failInserts = 2;
		$this->expectException(\OCP\DB\Exception::class);
		$this->note(6, 'Too often');
	}

	public function testAFailedWriteLeavesTheOldItemInPlace(): void {
		$this->note(5, 'Old');
		$this->db->failInserts = 2;
		try {
			$this->note(5, 'New');
			$this->fail('the second failure must reach the caller');
		} catch (\OCP\DB\Exception) {
		}
		$this->assertSame('Old', $this->repo->find(self::USER, self::id(5))['title'], 'the transaction was rolled back');
	}

	public function testTimesAndDeleting(): void {
		$a = $this->note(5, 'A', '', ['updated_time' => 111]);
		$b = $this->note(6, 'B', '', ['updated_time' => 222]);
		$this->note(7, 'Other user', '', [], self::OTHER);
		$this->assertSame(111, $this->repo->updatedTime(self::USER, $a));
		$this->assertNull($this->repo->updatedTime(self::USER, self::id(99)));
		$this->assertSame([$a => 111, $b => 222], $this->repo->updatedTimes(self::USER));
		$this->repo->delete(self::USER, $a);
		$this->assertNull($this->repo->find(self::USER, $a));
		$this->repo->deleteAll(self::USER);
		$this->assertSame([], $this->repo->updatedTimes(self::USER));
		$this->assertCount(1, $this->db->rows(), "Bob's item stays");
	}

	public function testFourByteCharactersSurviveADatabaseWithoutUtf8mb4(): void {
		$this->build(false);
		$this->note(5, 'Pizza 🍕', 'Mit 🍕 und \u{E000}x');
		$stored = $this->repo->find(self::USER, self::id(5));
		$this->assertStringNotContainsString('🍕', $stored['title']);
		$this->assertSame('Pizza 🍕', $this->repo->note(self::USER, self::id(5))['title']);
		$this->assertSame('Mit 🍕 und \u{E000}x', $this->repo->note(self::USER, self::id(5))['body']);
		$this->assertSame(['Pizza 🍕'], $this->titles(['query' => '🍕']), 'searching with the emoji');
	}

	// ---------------------------------------------------------------- counts and trees

	public function testCountsByTypeIgnoreTheTrash(): void {
		$this->note(5, 'A');
		$this->note(6, 'B', '', ['deleted_time' => 5]);
		$this->folder(1, 'Work');
		$this->tag(20, 'x');
		$this->assertSame([ItemParser::TYPE_NOTE => 1, ItemParser::TYPE_FOLDER => 1, ItemParser::TYPE_TAG => 1], $this->repo->countByType(self::USER));
		$this->assertSame([], $this->repo->countByType(self::OTHER));
	}

	public function testNoteCounts(): void {
		$this->note(5, 'A');
		$this->note(6, 'B');
		$this->note(7, 'Conflict', '', ['is_conflict' => 1]);
		$this->note(8, 'Trashed', '', ['deleted_time' => 5]);
		$this->note(9, 'Other user', '', [], self::OTHER);
		$this->assertSame(['notes' => 2, 'trash' => 1, 'conflicts' => 1], $this->repo->noteCounts(self::USER));
		$this->assertSame(['notes' => 0, 'trash' => 0, 'conflicts' => 0], $this->repo->noteCounts('nobody'));
	}

	public function testFoldersAreSortedNaturallyWithNoteCountsAndIcons(): void {
		$work = $this->folder(1, 'Work', '', ['icon' => json_encode(['emoji' => '💼'])]);
		$this->folder(2, 'folder 10');
		$this->folder(3, 'Folder 2', $work, ['icon' => 'not json']);
		$this->folder(4, 'Trashed', '', ['deleted_time' => 5]);
		$this->note(5, 'A');
		$this->note(6, 'B', '', ['parent_id' => self::id(3)]);
		$this->note(7, 'Gone', '', ['deleted_time' => 5]);
		$this->note(8, 'Conflict', '', ['is_conflict' => 1]);
		$folders = $this->repo->folders(self::USER);
		$this->assertSame(['Folder 2', 'folder 10', 'Work'], array_column($folders, 'title'));
		$byTitle = array_column($folders, null, 'title');
		$this->assertSame(1, $byTitle['Work']['noteCount']);
		$this->assertSame(1, $byTitle['Folder 2']['noteCount']);
		$this->assertSame(0, $byTitle['folder 10']['noteCount']);
		$this->assertSame('💼', $byTitle['Work']['icon']);
		$this->assertSame('', $byTitle['Folder 2']['icon']);
		$this->assertSame($work, $byTitle['Folder 2']['parentId']);
		$this->assertSame('', $byTitle['Work']['parentId']);
	}

	public function testChildrenAndTrashedFolders(): void {
		$work = $this->folder(1, 'Work');
		$sub = $this->folder(2, 'Sub', $work);
		$gone = $this->folder(3, 'Gone', '', ['deleted_time' => 7]);
		$this->folder(4, 'Another gone', '', ['deleted_time' => 8]);
		$note = $this->note(5, 'A', '', ['parent_id' => $work]);
		$trashed = $this->note(6, 'B', '', ['parent_id' => $work, 'deleted_time' => 9]);
		$this->note(7, 'Elsewhere', '', ['parent_id' => self::id(50)]);
		$children = $this->repo->children(self::USER, $work);
		usort($children, fn ($a, $b) => strcmp($a['id'], $b['id']));
		$this->assertSame([
			['id' => $sub, 'type' => ItemParser::TYPE_FOLDER, 'deletedTime' => 0, 'sharedInClear' => false],
			['id' => $note, 'type' => ItemParser::TYPE_NOTE, 'deletedTime' => 0, 'sharedInClear' => false],
			['id' => $trashed, 'type' => ItemParser::TYPE_NOTE, 'deletedTime' => 9, 'sharedInClear' => false],
		], $children);
		$this->assertSame(['Another gone', 'Gone'], array_column($this->repo->trashedFolders(self::USER), 'title'));
		$this->assertSame(7, $this->repo->trashedFolders(self::USER)[1]['deletedTime']);
		$this->assertSame($gone, $this->repo->trashedFolders(self::USER)[1]['id']);
	}

	// ---------------------------------------------------------------- tags

	public function testTagsListOnlyUsedTagsWithTheirNoteCounts(): void {
		$a = $this->note(5, 'A');
		$b = $this->note(6, 'B');
		$trashed = $this->note(7, 'Trashed', '', ['deleted_time' => 5]);
		$travel = $this->tag(20, 'travel');
		$work = $this->tag(21, 'Work');
		$this->tag(22, 'unused');
		$onlyTrashed = $this->tag(23, 'only in trash');
		$this->tagNote(30, $a, $travel);
		$this->tagNote(31, $b, $travel);
		$this->tagNote(32, $a, $work);
		$this->tagNote(33, $trashed, $onlyTrashed);
		$this->assertSame([['id' => $travel, 'title' => 'travel', 'noteCount' => 2], ['id' => $work, 'title' => 'Work', 'noteCount' => 1]], $this->repo->tags(self::USER));
		$this->assertSame(['only in trash', 'travel', 'unused', 'Work'], array_column($this->repo->allTags(self::USER), 'title'));
	}

	public function testATagIsFoundByTitleIgnoringCaseAndSpacesTakingTheOldest(): void {
		$this->tag(20, 'Travel', 50);
		$old = $this->tag(21, 'travel', 10);
		$this->tag(22, 'other');
		$this->assertSame(['id' => $old, 'title' => 'travel'], $this->repo->findTagByTitle(self::USER, '  TRAVEL '));
		$this->assertNull($this->repo->findTagByTitle(self::USER, 'missing'));
		$this->assertNull($this->repo->findTagByTitle(self::OTHER, 'travel'));
	}

	public function testTheLinksOfANoteAndOfATag(): void {
		$a = $this->note(5, 'A');
		$travel = $this->tag(20, 'travel');
		$other = $this->tag(21, 'other');
		$this->tagNote(30, $a, $travel);
		$this->tagNote(31, $a, $other);
		$this->assertEqualsCanonicalizing([self::id(30), self::id(31)], $this->repo->noteTagIds(self::USER, $a));
		$this->assertSame([self::id(30)], $this->repo->noteTagIds(self::USER, $a, $travel));
		$this->assertSame([], $this->repo->noteTagIds(self::USER, self::id(99)));
	}

	// ---------------------------------------------------------------- the note list

	public function testTheListHasNoTrashNoConflictsNoPendingNotesAndOnlyTheUsersOwn(): void {
		$this->note(5, 'Visible');
		$this->note(6, 'Trashed', '', ['deleted_time' => 5]);
		$this->note(7, 'Conflict', '', ['is_conflict' => 1]);
		$this->note(8, 'Pending', '', [], self::USER, ItemRepository::PENDING);
		$this->note(9, "Bob's", '', [], self::OTHER);
		$this->assertSame(['Visible'], $this->titles());
		$this->assertSame(["Bob's"], $this->titles([], self::OTHER));
	}

	public function testTheTrashAndTheConflictsViews(): void {
		$this->note(5, 'Visible');
		$this->note(6, 'Trashed', '', ['deleted_time' => 5]);
		$this->note(7, 'Conflict', '', ['is_conflict' => 1]);
		$this->note(8, 'Trashed conflict', '', ['is_conflict' => 1, 'deleted_time' => 5]);
		$this->assertEqualsCanonicalizing(['Trashed', 'Trashed conflict'], $this->titles(['view' => 'trash']));
		$this->assertSame(['Conflict'], $this->titles(['view' => 'conflicts']));
	}

	public function testNotebookAndTagFilters(): void {
		$a = $this->note(5, 'In one', '', ['parent_id' => self::id(1)]);
		$this->note(6, 'In two', '', ['parent_id' => self::id(2)]);
		$this->note(7, 'In three', '', ['parent_id' => self::id(3)]);
		$travel = $this->tag(20, 'travel');
		$this->tagNote(30, $a, $travel);
		$this->assertSame(['In two'], $this->titles(['folderIds' => [self::id(2)]]));
		$this->assertEqualsCanonicalizing(['In one', 'In three'], $this->titles(['folderIds' => [self::id(1), self::id(3)]]));
		$this->assertSame(['In one'], $this->titles(['tagId' => $travel]));
		$this->assertSame([], $this->titles(['tagId' => self::id(99)]), 'a tag without notes');
		$this->assertSame([], $this->titles(['tagId' => $travel, 'folderIds' => [self::id(2)]]));
	}

	public function testSearchNeedsEveryWordInTheTitleOrTheBody(): void {
		$this->note(5, 'Hiking weekend', 'Two days in the Alps');
		$this->note(6, 'Shopping', 'Bread and a hiking map');
		$this->note(7, 'Alps', 'Skiing');
		$this->assertEqualsCanonicalizing(['Hiking weekend', 'Shopping'], $this->titles(['query' => 'hiking']));
		$this->assertSame(['Hiking weekend'], $this->titles(['query' => 'HIKING alps']), 'case-insensitive, all words, in any field');
		$this->assertSame([], $this->titles(['query' => 'hiking skiing']));
		$this->assertCount(3, $this->titles(['query' => '   ']), 'blank means no search');
	}

	public function testSearchTreatsPercentAndUnderscoreAsPlainCharacters(): void {
		$this->note(5, '100% done', '');
		$this->note(6, 'a_b', '');
		$this->note(7, 'axb', '');
		$this->assertSame(['100% done'], $this->titles(['query' => '100%']));
		$this->assertSame(['a_b'], $this->titles(['query' => 'a_b']));
		$this->assertSame(['100% done'], $this->titles(['query' => '%']), 'not a wildcard for everything');
	}

	public function testTitleHitsComeFirstInASearch(): void {
		$this->note(5, 'Other', 'hut');
		$this->note(6, 'Hut', '');
		$this->assertSame(['Hut', 'Other'], $this->titles(['query' => 'hut']));
		$notes = $this->repo->notes(self::USER, ['query' => 'hut']);
		$this->assertSame([1, 0], array_column($notes, 'titleHits'));
	}

	/** @return array<string, array{string, list<string>}> a search and the notes it finds */
	public static function searches(): array {
		return [
			'title' => ['title:alps', ['Alps']],
			'body' => ['body:alps', ['Hiking']],
			'phrase' => ['"days in the"', ['Hiking']],
			'gap' => ['two*alps', ['Hiking']],
			'without a word' => ['-alps', ['Shopping', 'Old list']],
			'not in the title' => ['alps -title:alps', ['Hiking']],
			'tag' => ['tag:travel', ['Hiking', 'Alps']],
			'two tags' => ['tag:travel tag:work', ['Alps']],
			'tag with a wildcard' => ['tag:tr*', ['Hiking', 'Alps']],
			'any tag' => ['tag:*', ['Hiking', 'Alps']],
			'no tag' => ['-tag:*', ['Shopping', 'Old list']],
			'no such tag' => ['tag:tra', []],
			'notebook with its sub-notebooks' => ['notebook:private', ['Hiking', 'Shopping']],
			'one of two notebooks' => ['notebook:trips notebook:office', ['Hiking', 'Alps', 'Old list']],
			'not in a notebook' => ['-notebook:trips', ['Alps', 'Shopping', 'Old list']],
			'to-dos' => ['type:todo', ['Shopping', 'Old list']],
			'notes' => ['type:note', ['Hiking', 'Alps']],
			'done' => ['iscompleted:1', ['Old list']],
			'open' => ['iscompleted:0', ['Shopping']],
			'due from' => ['due:2026', ['Shopping']],
			'due before' => ['-due:2026', ['Old list']],
			'created from' => ['created:20260601', ['Alps', 'Shopping']],
			'created in a range' => ['created:20260601 -created:20260701', ['Alps']],
			'changed before' => ['-updated:2026', ['Old list']],
			'attachment type' => ['resource:image/*', ['Hiking']],
			'no attachment' => ['-resource:*', ['Alps', 'Shopping', 'Old list']],
			'text in an attachment' => ['boarding', ['Hiking']],
			'all words, one of them in an attachment' => ['boarding two', ['Hiking']],
			'not the text of an attachment' => ['body:boarding', []],
			'source' => ['sourceurl:https://shop.example/*', ['Shopping']],
			'place' => ['latitude:46 longitude:7', ['Alps']],
			'id' => ['id:' . self::id(7), ['Alps']],
			'any' => ['any:1 title:shopping tag:work', ['Alps', 'Shopping']],
			'any, but in the notebook' => ['any:1 notebook:private title:shopping tag:work', ['Shopping']],
			'any with only a notebook' => ['any:1 notebook:office', ['Alps', 'Old list']],
			'not a filter' => ['foo:bar', []],
		];
	}

	#[DataProvider('searches')]
	public function testSearchFilters(string $query, array $expected): void {
		$this->fillForSearching(ItemRepository::PLAIN);
		$this->assertEqualsCanonicalizing($expected, $this->titles(['query' => $query]));
	}

	#[DataProvider('searches')]
	public function testSearchFiltersInSealedNotes(string $query, array $expected): void {
		$this->unlock();
		$this->fillForSearching(ItemRepository::SEALED);
		$this->assertEqualsCanonicalizing($expected, $this->titles(['query' => $query]));
	}

	private function fillForSearching(int $e2ee): void {
		$ms = fn (string $date) => strtotime($date . ' 12:00 UTC') * 1000;
		$put = fn (int $n, int $type, array $item) => $this->repo->upsert(self::USER, $item + ['id' => self::id($n), 'type_' => $type, 'title' => '', 'created_time' => 1, 'updated_time' => 1], $e2ee);
		$put(1, ItemParser::TYPE_FOLDER, ['title' => 'Private', 'parent_id' => '']);
		$put(2, ItemParser::TYPE_FOLDER, ['title' => 'Trips', 'parent_id' => self::id(1)]);
		$put(3, ItemParser::TYPE_FOLDER, ['title' => 'Office', 'parent_id' => '']);
		$put(10, ItemParser::TYPE_TAG, ['title' => 'travel']);
		$put(11, ItemParser::TYPE_TAG, ['title' => 'work']);
		$put(12, ItemParser::TYPE_RESOURCE, ['title' => 'scan.png', 'mime' => 'image/png', 'ocr_text' => 'Boarding pass']);
		$put(13, ItemParser::TYPE_RESOURCE, ['title' => 'other.png', 'mime' => 'image/png', 'ocr_text' => '']);
		$this->note(6, 'Hiking', 'Two days in the Alps ![](:/' . self::id(12) . ')', ['parent_id' => self::id(2), 'user_created_time' => $ms('2026-05-01'), 'user_updated_time' => $ms('2026-05-01')], e2ee: $e2ee);
		$this->note(7, 'Alps', 'Skiing', ['parent_id' => self::id(3), 'user_created_time' => $ms('2026-06-15'), 'user_updated_time' => $ms('2026-06-15'), 'latitude' => '46.50000000', 'longitude' => '8.00000000'], e2ee: $e2ee);
		$this->note(8, 'Shopping', 'Bread', ['is_todo' => 1, 'todo_due' => $ms('2026-08-01'), 'user_created_time' => $ms('2026-07-15'), 'user_updated_time' => $ms('2026-07-15'), 'source_url' => 'https://shop.example/list'], e2ee: $e2ee);
		$this->note(9, 'Old list', '', ['parent_id' => self::id(3), 'is_todo' => 1, 'todo_completed' => 5, 'todo_due' => $ms('2025-08-01'), 'user_created_time' => $ms('2025-07-15'), 'user_updated_time' => $ms('2025-07-15')], e2ee: $e2ee);
		foreach ([[20, 6, 10], [21, 7, 10], [22, 7, 11]] as [$n, $note, $tag]) {
			$put($n, ItemParser::TYPE_NOTE_TAG, ['note_id' => self::id($note), 'tag_id' => self::id($tag)]);
		}
	}

	public function testTheTextOfAttachmentsIsSearchedInOldNotesToo(): void {
		$this->fillForSearching(ItemRepository::PLAIN);
		$this->db->pdo->exec("UPDATE joplinnc_items SET links = ''");
		$this->assertSame([], $this->titles(['query' => 'boarding']));
		(new Version002400Date20261225030000($this->db->connection()))->postSchemaChange($this->createMock(IOutput::class), fn () => null, []);
		$this->assertSame(['Hiking'], $this->titles(['query' => 'boarding']));
	}

	public function testASearchKeepsTheOrderAndTheLimit(): void {
		foreach (range(1, 1200) as $n) {
			$this->note(100 + $n, "Note $n", $n % 2 ? 'odd' : 'even');
		}
		$truncated = null;
		$notes = $this->repo->notes(self::USER, ['query' => 'even'], 3, $truncated);
		$this->assertSame(['Note 1200', 'Note 1198', 'Note 1196'], array_column($notes, 'title'));
		$this->assertTrue($truncated);
		$notes = $this->repo->notes(self::USER, ['query' => 'note', 'desc' => false], 1200, $truncated);
		$this->assertSame(['Note 1', 'Note 1200'], [$notes[0]['title'], $notes[1199]['title']]);
		$this->assertFalse($truncated);
		$this->assertSame(['Note 1', 'Note 3'], $this->titles(['query' => 'odd', 'sort' => 'title'], self::USER, 2));
	}

	public function testCompletedTodosCanBeHiddenAndOpenOnesCanComeFirst(): void {
		$this->note(5, 'Open todo', '', ['is_todo' => 1, 'todo_completed' => 0]);
		$this->note(6, 'Done todo', '', ['is_todo' => 1, 'todo_completed' => 50]);
		$this->note(7, 'Plain note', '');
		$this->assertEqualsCanonicalizing(['Open todo', 'Plain note'], $this->titles(['showCompleted' => false]));
		$this->assertSame(['Plain note', 'Done todo', 'Open todo'], $this->titles());
		$this->assertSame('Open todo', $this->titles(['todosOnTop' => true])[0]);
		$this->assertSame(['Open todo', 'Plain note', 'Done todo'], $this->titles(['todosOnTop' => true]), 'the rest keeps its order');
	}

	public function testSortByTimesTitleAndOrder(): void {
		$this->note(5, 'banana', '', ['created_time' => 300, 'user_updated_time' => 100]);
		$this->note(6, 'Apple 10', '', ['created_time' => 100, 'user_updated_time' => 300]);
		$this->note(7, 'apple 2', '', ['created_time' => 200, 'user_updated_time' => 200]);
		$this->assertSame(['Apple 10', 'apple 2', 'banana'], $this->titles(), 'newest change first by default');
		$this->assertSame(['banana', 'apple 2', 'Apple 10'], $this->titles(['desc' => false]));
		$this->assertSame(['banana', 'apple 2', 'Apple 10'], $this->titles(['sort' => 'created']));
		$this->assertSame(['Apple 10', 'apple 2', 'banana'], $this->titles(['sort' => 'created', 'desc' => false]));
		$this->assertSame(['apple 2', 'Apple 10', 'banana'], $this->titles(['sort' => 'title']), 'natural order, ignoring case');
		$this->assertSame(['banana', 'Apple 10', 'apple 2'], $this->titles(['sort' => 'title', 'desc' => true]));
	}

	public function testTheLimitCutsTheListAndSaysSo(): void {
		foreach (range(5, 9) as $n) {
			$this->note($n, 'Note ' . $n);
		}
		$truncated = null;
		$notes = $this->repo->notes(self::USER, [], 3, $truncated);
		$this->assertSame(['Note 9', 'Note 8', 'Note 7'], array_column($notes, 'title'));
		$this->assertTrue($truncated);
		$this->repo->notes(self::USER, [], 5, $truncated);
		$this->assertFalse($truncated, 'exactly the limit is not too many');
	}

	public function testTheLimitOfATitleSortedListTakesTheFirstTitles(): void {
		foreach (['delta', 'alpha', 'charlie', 'bravo'] as $i => $title) {
			$this->note(5 + $i, $title);
		}
		$truncated = null;
		$notes = $this->repo->notes(self::USER, ['sort' => 'title'], 2, $truncated);
		$this->assertSame(['alpha', 'bravo'], array_column($notes, 'title'));
		$this->assertTrue($truncated);
		$this->assertSame(['delta', 'charlie'], $this->titles(['sort' => 'title', 'desc' => true], self::USER, 2));
	}

	public function testListEntriesCarryTheirTimesAndFlags(): void {
		$this->note(5, 'Task', 'Body text', ['is_todo' => 1, 'todo_due' => 777, 'created_time' => 100, 'updated_time' => 200, 'user_updated_time' => 0, 'user_created_time' => 90]);
		$entry = $this->repo->notes(self::USER, [])[0];
		$this->assertSame(self::id(5), $entry['id']);
		$this->assertSame(self::id(1), $entry['parentId']);
		$this->assertSame('Body text', $entry['excerpt']);
		$this->assertSame(90, $entry['createdTime'], 'the time the user sees, from the properties');
		$this->assertSame(200, $entry['updatedTime'], 'the item time when there is no user time');
		$this->assertTrue($entry['isTodo']);
		$this->assertSame(777, $entry['todoDue']);
		$this->assertFalse($entry['isConflict']);
	}

	public function testNotesStoredBeforeExcerptsExistGetOneWhenListed(): void {
		$id = $this->note(5, 'Old', "A *long* old body\nwith [link](:/" . self::id(8) . ')');
		$this->db->pdo->exec('UPDATE joplinnc_items SET excerpt = NULL, links = NULL');
		$this->assertSame('A long old body with link', $this->repo->notes(self::USER, [])[0]['excerpt']);
		$row = $this->repo->find(self::USER, $id);
		$this->assertSame('A long old body with link', $row['excerpt'], 'stored for the next time');
		$this->assertSame(' ' . self::id(8) . ' ', $row['links']);
	}

	// ---------------------------------------------------------------- one note

	public function testOneNoteWithTagsAttachmentsLinksAndBacklinks(): void {
		$other = $this->note(6, 'Linked note');
		$image = self::id(40);
		$this->repo->upsert(self::USER, ['id' => $image, 'type_' => ItemParser::TYPE_RESOURCE, 'title' => 'photo.png', 'mime' => 'image/png', 'file_extension' => 'png', 'size' => 1234, 'created_time' => 1, 'updated_time' => 55]);
		$id = $this->note(5, 'Main', "![pic](:/$image) and [other](:/$other) and :/" . self::id(99), [
			'updated_time' => 500, 'user_updated_time' => 600, 'latitude' => 1.5, 'longitude' => 2.5, 'source_url' => 'https://example.com',
			'author' => 'Eve', 'conflict_original_id' => self::id(3),
		]);
		$this->note(7, 'Points here', "[main](:/$id)");
		$travel = $this->tag(20, 'travel');
		$this->tagNote(30, $id, $travel);
		$note = $this->repo->note(self::USER, $id);
		$this->assertSame('Main', $note['title']);
		$this->assertSame(500, $note['baseUpdatedTime'], 'the version marker for edits');
		$this->assertSame(600, $note['updatedTime']);
		$this->assertSame('Eve', $note['author']);
		$this->assertSame('https://example.com', $note['sourceUrl']);
		$this->assertSame(self::id(3), $note['conflictOriginalId']);
		$this->assertSame(1.5, $note['latitude']);
		$this->assertSame([['id' => $travel, 'title' => 'travel']], $note['tags']);
		$this->assertSame(['id' => $image, 'title' => 'photo.png', 'mime' => 'image/png', 'fileExtension' => 'png', 'size' => 1234, 'updatedTime' => 55], (array)$note['resources']->{$image});
		$this->assertSame(['id' => $other, 'title' => 'Linked note'], (array)$note['linkedNotes']->{$other});
		$this->assertSame([['id' => self::id(7), 'title' => 'Points here']], $note['backlinks']);
		$this->assertCount(1, (array)$note['resources'], 'an unknown id is no attachment');
	}

	public function testOnlyNotesOfTheUserAreReturned(): void {
		$id = $this->note(5, 'Mine');
		$folder = $this->folder(2, 'A notebook');
		$this->assertNull($this->repo->note(self::OTHER, $id));
		$this->assertNull($this->repo->note(self::USER, $folder), 'a notebook is no note');
		$this->assertNull($this->repo->note(self::USER, self::id(99)));
	}

	public function testBacklinksSkipTheTrashConflictsAndTheNoteItself(): void {
		$id = $this->note(5, 'Target', '[me](:/' . self::id(5) . ')');
		$this->note(6, 'Linking', '[x](:/' . $id . ')', ['user_updated_time' => 100]);
		$this->note(7, 'Newer', '[x](:/' . strtoupper($id) . ')', ['user_updated_time' => 200]);
		$this->note(8, 'Trashed', '[x](:/' . $id . ')', ['deleted_time' => 5]);
		$this->note(9, 'Conflict', '[x](:/' . $id . ')', ['is_conflict' => 1]);
		$this->note(10, 'Elsewhere', '[x](:/' . self::id(99) . ')');
		$this->note(11, 'Bob links', '[x](:/' . $id . ')', [], self::OTHER);
		$this->assertSame(['Newer', 'Linking'], array_column($this->repo->backlinks(self::USER, $id), 'title'));
		$this->assertSame(['Newer', 'Linking'], array_column($this->repo->backlinks(self::USER, strtoupper($id)), 'title'));
	}

	public function testAtMostAHundredBacklinks(): void {
		$id = self::id(5);
		for ($i = 0; $i < 105; $i++) {
			$this->note(1000 + $i, 'Linking ' . $i, "[x](:/$id)");
		}
		$this->assertCount(100, $this->repo->backlinks(self::USER, $id));
	}

	// ---------------------------------------------------------------- history

	public function testRevisionsOfANoteOldestFirst(): void {
		$note = self::id(5);
		$add = function (int $n, int $itemUpdated, int $updated, array $extra = []) use ($note): void {
			$this->repo->upsert(self::USER, $extra + [
				'id' => self::id($n), 'type_' => ItemParser::TYPE_REVISION, 'item_id' => $note, 'item_type' => 1, 'parent_id' => 'p',
				'item_updated_time' => $itemUpdated, 'title_diff' => '[]', 'body_diff' => '[[0,"x"]]', 'metadata_diff' => '{}',
				'created_time' => $updated, 'updated_time' => $updated,
			]);
		};
		$add(30, 300, 3);
		$add(31, 100, 1);
		$add(32, 100, 2, ['encryption_applied' => 1]);
		$add(33, 50, 9, ['item_type' => 2]); // a notebook's revision
		$this->repo->upsert(self::USER, ['id' => self::id(34), 'type_' => ItemParser::TYPE_REVISION, 'item_id' => self::id(6), 'item_type' => 1, 'created_time' => 1, 'updated_time' => 1]);
		$revisions = $this->repo->revisions(self::USER, $note);
		$this->assertSame([self::id(31), self::id(32), self::id(30)], array_column($revisions, 'id'));
		$this->assertSame([false, true, false], array_column($revisions, 'encrypted'));
		$this->assertSame('[[0,"x"]]', $revisions[0]['bodyDiff']);
		$this->assertSame(100, $revisions[0]['itemUpdatedTime']);
		$this->assertSame([], $this->repo->revisions(self::OTHER, $note));
	}

	// ---------------------------------------------------------------- end-to-end encryption

	public function testPendingItemsAreCountedListedAndDeletedByKind(): void {
		$this->note(5, 'Plain');
		$this->note(6, 'Pending 1', '', [], self::USER, ItemRepository::PENDING);
		$this->note(7, 'Pending 2', '', [], self::USER, ItemRepository::PENDING);
		$this->note(8, 'Pending of Bob', '', [], self::OTHER, ItemRepository::PENDING);
		$this->assertSame(2, $this->repo->countPending(self::USER));
		$this->assertSame(2, $this->repo->countPending(self::USER, [ItemParser::TYPE_FOLDER, ItemParser::TYPE_NOTE]));
		$this->assertSame(0, $this->repo->countPending(self::USER, [ItemParser::TYPE_FOLDER]));
		$this->assertSame([self::id(6)], array_column($this->repo->pending(self::USER, 1), 'item_id'));
		$this->assertSame([self::id(6), self::id(7)], array_column($this->repo->pending(self::USER, 10), 'item_id'), 'in the order received');
		$this->repo->deletePlain(self::USER);
		$this->assertNull($this->repo->find(self::USER, self::id(5)));
		$this->assertNotNull($this->repo->find(self::USER, self::id(6)));
		$this->repo->deleteEncrypted(self::USER);
		$this->assertSame(0, $this->repo->countPending(self::USER));
		$this->assertSame(1, $this->repo->countPending(self::OTHER), "Bob's are not touched");
	}

	public function testSealedNotesAreStoredAsCiphertextAndReadBackWhileUnlocked(): void {
		$this->unlock();
		$id = $this->note(5, 'Secret title', 'Secret body with hut', ['author' => 'Eve'], self::USER, ItemRepository::SEALED);
		$row = $this->repo->find(self::USER, $id);
		foreach (['title', 'body', 'meta', 'excerpt', 'links'] as $column) {
			$this->assertTrue(E2eeSession::isSealed((string)$row[$column]), $column . ' is sealed');
		}
		$this->assertStringNotContainsString('Secret', json_encode($this->db->rows()));
		$this->assertTrue($this->repo->hasSealed(self::USER));
		$this->assertSame('Secret title', $this->repo->notes(self::USER, [])[0]['title']);
		$note = $this->repo->note(self::USER, $id);
		$this->assertSame('Secret body with hut', $note['body']);
		$this->assertSame('Eve', $note['author']);
		$this->assertSame('Secret body with hut', $this->repo->notes(self::USER, [])[0]['excerpt']);
	}

	public function testSealedNotesAreSearchedAfterDecryptingThem(): void {
		$this->unlock();
		$this->note(5, 'Ski trip', 'Alps', [], self::USER, ItemRepository::SEALED);
		$this->note(6, 'Shopping', 'bread', [], self::USER, ItemRepository::SEALED);
		$this->assertSame(['Ski trip'], $this->titles(['query' => 'alps']));
		$this->assertSame(['Shopping'], $this->titles(['query' => 'SHOPPING']));
		$this->assertSame([], $this->titles(['query' => 'missing']));
		$this->assertSame(['Ski trip'], $this->titles(['sort' => 'title', 'query' => 'ski']));
	}

	public function testSealedTitlesAreSortedAfterDecryptingThem(): void {
		$this->unlock();
		foreach (['charlie', 'alpha', 'bravo'] as $i => $title) {
			$this->note(5 + $i, $title, '', [], self::USER, ItemRepository::SEALED);
		}
		$this->assertSame(['alpha', 'bravo', 'charlie'], $this->titles(['sort' => 'title']));
	}

	public function testSealedBacklinksAreFoundWhileUnlocked(): void {
		$this->unlock();
		$target = self::id(5);
		$this->note(5, 'Target', '', [], self::USER, ItemRepository::SEALED);
		$this->note(6, 'Links to it', "[t](:/$target)", [], self::USER, ItemRepository::SEALED);
		$this->note(7, 'Does not', 'nothing', [], self::USER, ItemRepository::SEALED);
		$this->assertSame(['Links to it'], array_column($this->repo->backlinks(self::USER, $target), 'title'));
	}

	public function testLockedSealedNotesShowNothing(): void {
		$this->unlock();
		$id = $this->note(5, 'Secret', 'Hidden', [], self::USER, ItemRepository::SEALED);
		$this->lock();
		$note = $this->repo->note(self::USER, $id);
		$this->assertSame('', $note['title']);
		$this->assertSame('', $note['body']);
		$this->assertSame([''], $this->titles());
		$this->assertSame([], $this->titles(['query' => 'secret']), 'a locked search finds nothing');
	}

	public function testDeletingEncryptedItemsForgetsTheSealedState(): void {
		$this->unlock();
		$this->note(5, 'Secret', '', [], self::USER, ItemRepository::SEALED);
		$this->assertTrue($this->repo->hasSealed(self::USER));
		$this->repo->deleteEncrypted(self::USER);
		$this->assertFalse($this->repo->hasSealed(self::USER));
		$this->assertSame([], $this->titles());
	}
}
