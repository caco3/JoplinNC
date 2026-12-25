<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Tests\Unit\Export;

use OCA\JoplinNC\Export\ExportService;
use OCA\JoplinNC\Service\AttachmentService;
use OCA\JoplinNC\Service\ItemParser;
use OCA\JoplinNC\Service\ItemSerializer;
use OCA\JoplinNC\Service\JoplinServerException;
use OCA\JoplinNC\Tests\Unit\MemoryTarget;
use PHPUnit\Framework\TestCase;

/** What is in an exported archive: on the real ItemRepository, with attachments from memory. */
class ExportServiceTest extends TestCase {
	use MemoryTarget {
		setUp as setUpTarget;
	}

	/** @var array<string, string|null> contents by id; null: the target fails */
	private array $blobs = [];
	private ExportService $export;
	private string $file = '';

	protected function setUp(): void {
		$this->setUpTarget();
		$attachments = $this->createMock(AttachmentService::class);
		$attachments->method('content')->willReturnCallback(function (string $user, array $row, bool $keep) {
			$this->assertFalse($keep, 'an export must not fill the cache');
			$id = $row['item_id'];
			if (array_key_exists($id, $this->blobs) && $this->blobs[$id] === null) {
				throw new JoplinServerException('The server does not answer');
			}
			return $this->blobs[$id] ?? null;
		});
		$this->export = new ExportService($this->items, new ItemSerializer(), $attachments);
	}

	protected function tearDown(): void {
		if ($this->file !== '') {
			unlink($this->file);
		}
	}

	private function resource(int $n, string $title, string $ext, ?string $content, array $props = []): string {
		$id = $this->put(ItemParser::TYPE_RESOURCE, $n, $props + ['title' => $title, 'file_extension' => $ext, 'mime' => 'image/png']);
		$this->blobs[$id] = $content;
		return $id;
	}

	/** @param array{string, 1?: list<string>} $what notebook and notes @return array<string, string> name => content */
	private function archive(string $format, string $folder = '', array $notes = [], array $problems = [], ?callable $before = null): array {
		$selection = $this->export->select(self::USER, $folder, $notes);
		$before !== null && $before();
		$this->file = tempnam(sys_get_temp_dir(), 'joplinnc');
		$bytes = implode('', iterator_to_array($format === 'jex' ? $this->export->jex(self::USER, $selection, $problems) : $this->export->markdown(self::USER, $selection, $problems), false));
		file_put_contents($this->file, $bytes);
		$out = [];
		if ($format === 'jex') {
			for ($at = 0; $bytes[$at] !== "\0"; $at += 512 + (int)ceil($size / 512) * 512) {
				$size = octdec(substr($bytes, $at + 124, 11));
				$out[rtrim(substr($bytes, $at, 100), "\0")] = substr($bytes, $at + 512, $size);
			}
			return $out;
		}
		$zip = new \ZipArchive();
		$this->assertTrue($zip->open($this->file, \ZipArchive::CHECKCONS));
		for ($i = 0; $i < $zip->numFiles; $i++) {
			$out[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
		}
		return $out;
	}

	public function testJexHoldsEverythingAsJoplinSerializesIt(): void {
		$top = $this->folder('f1', 'Top', '', ['icon' => '{"emoji":"📁"}']);
		$sub = $this->folder('f2', 'Sub', $top);
		$image = $this->resource(0xa1, 'photo.png', 'png', 'PNG', ['encryption_blob_encrypted' => 1, 'share_id' => 'abc', 'is_shared' => 1]);
		$bare = $this->resource(0xa2, 'no extension', '', 'BIN');
		$this->resource(0xa3, 'not linked', 'png', 'x');
		$one = $this->note(1, 'One', $sub, ['body' => "![](:/$image) and <img src=\":/$bare\"> [two](:/" . self::id(2) . ')', 'is_todo' => 1, 'todo_due' => 5]);
		$two = $this->note(2, 'Two', $top);
		$tag = $this->tag('c1', 'red');
		$this->tag('c2', 'unused');
		$link = $this->link('d1', $one, $tag);

		$files = $this->archive('jex');
		$this->assertSame([$top . '.md', $sub . '.md', $one . '.md', $two . '.md', $image . '.md', "resources/$image.png", $bare . '.md', "resources/$bare.bin", $link . '.md', $tag . '.md'],
			$this->sorted(array_keys($files), [$top, $sub, $one, $two, $image, $bare, $link, $tag]));
		$this->assertSame('PNG', $files["resources/$image.png"]);
		$parser = new ItemParser();
		$this->assertSame($this->remote[$one . '.md'], $files[$one . '.md']);
		$this->assertSame($this->remote[$top . '.md'], $files[$top . '.md']);
		$resource = $parser->parse($files[$image . '.md']);
		$this->assertSame([0, '', 0], [(int)$resource['encryption_blob_encrypted'], $resource['share_id'], (int)$resource['is_shared']]);
		$this->assertSame('bin', $parser->parse($files[$bare . '.md'])['file_extension']);
	}

	/** Order within a type does not matter. @param list<string> $names @param list<string> $ids */
	private function sorted(array $names, array $ids): array {
		usort($names, function (string $a, string $b) use ($ids) {
			$rank = fn (string $name) => array_search(substr(basename($name), 0, 32), $ids, true) * 2 + (str_contains($name, '/') ? 1 : 0);
			return $rank($a) <=> $rank($b);
		});
		return $names;
	}

	public function testTrashAndConflictsAreLeftOut(): void {
		$top = $this->folder('f1', 'Top');
		$this->note(1, 'Kept', $top);
		$this->note(2, 'Trashed', $top, ['deleted_time' => 5]);
		$this->note(3, 'Conflict', $top, ['is_conflict' => 1]);
		$this->folder('f2', 'Trashed notebook', '', ['deleted_time' => 5]);
		$this->assertSame(['Top/Kept.md'], array_keys($this->archive('md')));
	}

	public function testOneNotebookWithWhatIsInIt(): void {
		$top = $this->folder('f1', 'Top');
		$sub = $this->folder('f2', 'Sub', $top);
		$below = $this->folder('f3', 'Below', $sub);
		$this->note(1, 'Elsewhere', $top);
		$note = $this->note(2, 'Inside', $below);
		$files = $this->archive('jex', $sub);
		$this->assertEqualsCanonicalizing([$sub . '.md', $below . '.md', $note . '.md'], array_keys($files));
		$this->assertSame('', (new ItemParser())->parse($files[$sub . '.md'])['parent_id'], 'at the top in the archive');
		$this->assertSame(['Sub/Below/Inside.md'], array_keys($this->archive('md', $sub)));
	}

	public function testOnlyTheGivenNotes(): void {
		$top = $this->folder('f1', 'Top');
		$one = $this->note(1, 'One', $top);
		$this->note(2, 'Two', $top);
		$this->assertSame([$one . '.md'], array_keys($this->archive('jex', '', [$one, self::id(99)])));
		$this->assertSame(['One.md'], array_keys($this->archive('md', '', [$one])));
	}

	public function testNothingFound(): void {
		$this->folder('f1', 'Top');
		$this->assertSame(['folders' => [], 'notes' => []], $this->export->select(self::USER, self::id('99')));
		$this->assertSame(['folders' => [], 'notes' => []], $this->export->select(self::USER, '', [self::id(99)]));
		$this->assertSame(['folders' => [], 'notes' => []], $this->export->select('bob'));
	}

	public function testMarkdownLinksAreRelativePaths(): void {
		$top = $this->folder('f1', 'Top (1)', '', ['icon' => '{"emoji":"📁"}']);
		$sub = $this->folder('f2', 'Sub', $top);
		$image = $this->resource(0xa1, 'photo.PNG', 'png', 'PNG');
		$same = $this->resource(0xa2, 'photo', 'png', 'other');
		$gone = self::id('99');
		$this->note(1, 'One', $sub, ['body' => "![p](:/$image \"t\") <img src=\":/$same\"> [two](:/" . self::id(2) . "#head) [gone](:/$gone)"]);
		$this->note(2, 'Two two', $top, ['body' => 'x']);
		$this->note(3, 'Page', $top, ['body' => "<img src=\":/$image\">", 'markup_language' => 2]);
		$tag = $this->tag('c1', 'red');
		$blue = $this->tag('c2', 'blue');
		$this->link('d1', self::id(2), $tag);
		$this->link('d2', self::id(2), $blue);

		$files = $this->archive('md');
		ksort($files);
		$this->assertSame(['Top (1)/Page.html', 'Top (1)/Sub/One.md', 'Top (1)/Two two.md', 'Top (1)/_folder.yml', '_resources/photo-1.png', '_resources/photo.png'], array_keys($files));
		$this->assertStringEndsWith("\n---\n\n![p](../../_resources/photo.png \"t\") <img src=\"../../_resources/photo-1.png\"> [two](../../Top%20%281%29/Two%20two.md#head) [gone](:/$gone)", $files['Top (1)/Sub/One.md']);
		$this->assertStringEndsWith('<img src="../_resources/photo.png">', $files['Top (1)/Page.html']);
		$this->assertStringContainsString("tags:\n  - blue\n  - red\n---", $files['Top (1)/Two two.md']);
		$this->assertSame(['PNG', 'other'], [$files['_resources/photo.png'], $files['_resources/photo-1.png']]);
		$this->assertStringContainsString('emoji: 📁', $files['Top (1)/_folder.yml']);
	}

	public function testNotebooksAndFilesOfTheArchiveDoNotMix(): void {
		$this->note(1, '_resources', $this->folder('f1', '_resources'), ['body' => '![](:/' . $this->resource(0xa1, 'a', 'png', 'x') . ')']);
		$this->folder('f2', 'Same');
		$this->note(2, 'x', $this->folder('f3', 'same'));
		$this->assertEqualsCanonicalizing(['_resources-1/_resources.md', '_resources/a.png', 'same-1/x.md'], array_map(fn ($name) => str_replace('same/', 'same-1/', $name), array_keys($this->archive('md'))));
	}

	public function testWhatIsMissingIsListedInTheArchive(): void {
		$top = $this->folder('f1', 'Top');
		$broken = $this->resource(0xa1, 'broken', 'png', null);
		$missing = $this->put(ItemParser::TYPE_RESOURCE, 0xa2, ['title' => 'missing', 'file_extension' => 'png']);
		$this->note(1, 'One', $top, ['body' => "![](:/$broken) ![](:/$missing)"]);
		$this->note(2, 'Locked', $top, ['body' => 'cipher', 'is_locked' => 1, 'extracted_resource_ids' => json_encode([$broken])]);
		foreach (['jex' => 2, 'md' => 3] as $format => $count) {
			$list = $this->archive($format)[ExportService::PROBLEMS];
			$this->assertStringContainsString("Attachment $broken, broken: The server does not answer\n", $list);
			$this->assertStringContainsString("Attachment $missing, missing: not found on the sync target\n", $list);
			$this->assertSame($count, substr_count($list, "\n"), $list);
		}
		$this->assertArrayHasKey(self::id(2) . '.md', $this->archive('jex'), 'a locked note is part of a JEX file as it is');
	}

	public function testKnownProblemsAndWhatDisappearsDuringTheExport(): void {
		$top = $this->folder('f1', 'Top');
		$this->note(1, 'One', $top);
		foreach (['jex' => ['notebook Gone', 'note Two'], 'md' => ['note Top/Gone/Two.md']] as $format => $missing) {
			$gone = $this->folder('f2', 'Gone', $top);
			$note = $this->note(2, 'Two', $gone);
			$files = $this->archive($format, problems: ['Known before'], before: function () use ($gone, $note) {
				$this->items->delete(self::USER, $gone);
				$this->items->delete(self::USER, $note);
			});
			$this->assertSame("Known before\n" . implode('', array_map(fn (string $what) => "Deleted or locked during the export: $what\n", $missing)), $files[ExportService::PROBLEMS]);
			$this->assertCount($format === 'jex' ? 3 : 2, $files);
		}
	}

	public function testNotebooksThatContainEachOther(): void {
		$one = $this->folder('f1', 'One', self::id('f2'));
		$this->folder('f2', 'Two', $one);
		$this->note(1, 'Lost', $one);
		$this->assertCount(1, array_filter(array_keys($this->archive('md')), fn (string $name) => str_ends_with($name, 'Lost.md')));
		$this->assertCount(3, $this->archive('jex'));
	}
}
