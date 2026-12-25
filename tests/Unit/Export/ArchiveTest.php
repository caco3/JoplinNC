<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Tests\Unit\Export;

use OCA\JoplinNC\Export\MarkdownFile;
use OCA\JoplinNC\Export\TarWriter;
use OCA\JoplinNC\Export\ZipWriter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The two archive writers, read back with PHP's own readers, and the Markdown files in them. */
class ArchiveTest extends TestCase {
	private const TIME = 1_700_000_000;

	private string $file = '';

	protected function tearDown(): void {
		if ($this->file !== '') {
			unlink($this->file);
		}
	}

	private function store(string $bytes, string $extension): string {
		$this->file = tempnam(sys_get_temp_dir(), 'joplinnc');
		rename($this->file, $this->file . $extension);
		$this->file .= $extension;
		file_put_contents($this->file, $bytes);
		return $this->file;
	}

	/** @return array<string, string> */
	private static function files(): array {
		return ['empty.md' => '', 'a.md' => 'x', str_repeat('a', 32) . '.md' => str_repeat("Zeile äöü 👋\n", 5000), 'resources/block.bin' => random_bytes(512), 'resources/b.png' => random_bytes(3000)];
	}

	public function testTar(): void {
		$files = self::files();
		$tar = new TarWriter();
		$bytes = '';
		foreach ($files as $name => $content) {
			$bytes .= implode('', $tar->file($name, $content, self::TIME));
		}
		$bytes .= $tar->end();
		$this->assertSame(0, strlen($bytes) % 512);
		$read = new \PharData($this->store($bytes, '.tar'));
		$this->assertCount(count($files), iterator_to_array(new \RecursiveIteratorIterator($read)));
		foreach ($files as $name => $content) {
			$this->assertSame($content, $read[$name]->getContent(), $name);
			$this->assertSame(self::TIME, $read[$name]->getMTime());
		}
	}

	public function testZip(): void {
		$zip = new ZipWriter();
		$files = self::files() + ['Küche/Rezepte 👋.md' => 'Salz'];
		$bytes = '';
		foreach ($files as $name => $content) {
			$bytes .= implode('', $zip->file($name, $content, self::TIME, !str_ends_with($name, '.png')));
		}
		$bytes .= $zip->end();
		$read = new \ZipArchive();
		$this->assertTrue($read->open($this->store($bytes, '.zip'), \ZipArchive::CHECKCONS));
		$this->assertSame(count($files), $read->numFiles);
		foreach ($files as $name => $content) {
			$this->assertSame($content, $read->getFromName($name), $name);
		}
		$this->assertSame(\ZipArchive::CM_STORE, $read->statName('resources/b.png')['comp_method']);
		$this->assertLessThan(5000, $read->statName(str_repeat('a', 32) . '.md')['comp_size']);
	}

	public function testZipWithMoreFilesThanTheOldFormatAllows(): void {
		$zip = new ZipWriter();
		$bytes = '';
		for ($i = 0; $i < 66000; $i++) {
			$bytes .= implode('', $zip->file("n$i", 'x', self::TIME, false));
		}
		$read = new \ZipArchive();
		$this->assertTrue($read->open($this->store($bytes . $zip->end(), '.zip')));
		$this->assertSame(66000, $read->numFiles);
		$this->assertSame('x', $read->getFromName('n65999'));
	}

	/** @return array<string, array{string, string}> */
	public static function names(): array {
		return [
			'plain' => ['Einkauf äöü 👋', 'Einkauf äöü 👋.md'],
			'path' => ['../a/b\\c', '_._a_b_c.md'],
			'hidden file' => ['.NET tips', '_NET tips.md'],
			'characters of other systems and of links' => ['a:b*c?d"e<f>g|h#i%j[k]', 'a_b_c_d_e_f_g_h_i_j_k_.md'],
			'empty' => ['', 'Untitled.md'],
			'only dots and spaces' => [' .. ', 'Untitled.md'],
			'reserved on Windows' => ['con', '_con.md'],
			'long' => [str_repeat('ä', 80), str_repeat('ä', 50) . '.md'],
			'control characters' => ["a\nb\x00", 'a_b_.md'],
		];
	}

	#[DataProvider('names')]
	public function testFileNames(string $title, string $name): void {
		$taken = [];
		$this->assertSame($name, MarkdownFile::name($title, '.md', $taken));
	}

	public function testFileNamesAreUniqueAlsoWithoutCase(): void {
		$taken = [];
		$this->assertSame(['Note.md', 'note-1.md', 'NOTE-2.md', 'note.html'],
			[MarkdownFile::name('Note', '.md', $taken), MarkdownFile::name('note', '.md', $taken), MarkdownFile::name('NOTE', '.md', $taken), MarkdownFile::name('note', '.html', $taken)]);
	}

	public function testFrontMatter(): void {
		$note = [
			'title' => 'Milk: 2 litres', 'body' => "# Text\n", 'user_updated_time' => 1_700_000_000_999, 'user_created_time' => -1000,
			'source_url' => 'https://example.com/a?b=c', 'author' => 'Eve', 'latitude' => '46.50000000', 'longitude' => '-7.00000000', 'altitude' => '0.0000',
			'is_todo' => 1, 'todo_completed' => 5, 'todo_due' => 1_700_000_000_000,
		];
		$this->assertSame(<<<'MD'
			---
			title: "Milk: 2 litres"
			updated: 2023-11-14 22:13:20Z
			created: 1969-12-31 23:59:59Z
			source: "https://example.com/a?b=c"
			author: Eve
			latitude: 46.50000000
			longitude: -7.00000000
			altitude: 0.0000
			completed?: yes
			due: 2023-11-14 22:13:20Z
			tags:
			  - "2027"
			  - "- dash"
			  - shopping list
			---

			# Text

			MD, MarkdownFile::content($note, ['2027', '- dash', 'shopping list']));
	}

	public function testFrontMatterOfAPlainNoteHasNoEmptyValues(): void {
		$this->assertSame("---\ntitle: Über uns\n---\n\n", MarkdownFile::content(['title' => 'Über uns', 'latitude' => '0.00000000'], []));
	}

	public function testUnclearTextIsQuoted(): void {
		foreach (['yes', 'NULL', '1.5', '2026-12-24', 'a: b', 'a #b', '"quoted"', "it's", '- x', '[x]', 'end ', '{x', '👋', "tab\t", '*a', '@b'] as $title) {
			$this->assertStringContainsString('title: ' . json_encode($title, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n", MarkdownFile::content(['title' => $title], []));
		}
		foreach (['Hello world', 'a/b (c), d.', 'https://example.com/x', '3 eggs'] as $title) {
			$this->assertStringContainsString("title: $title\n", MarkdownFile::content(['title' => $title], []));
		}
	}
}
