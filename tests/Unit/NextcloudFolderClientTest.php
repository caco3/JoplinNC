<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Tests\Unit;

use OCA\JoplinNC\Service\DownloadLimit;
use OCA\JoplinNC\Service\JoplinServerException;
use OCA\JoplinNC\Service\NextcloudFolderClient;
use OCA\JoplinNC\Service\SyncTarget;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The Joplin sync folder in the user's own files, with an in-memory file tree. */
class NextcloudFolderClientTest extends TestCase {
	/** @var array<string, string> path below the sync folder => content */
	private array $files = [];
	/** @var array<string, int> sizes that differ from the content (a huge file) */
	private array $sizes = [];
	/** @var list<string> user folders asked for */
	private array $users = [];

	private function file(string $path): File {
		$file = $this->createMock(File::class);
		$file->method('getName')->willReturn(basename($path));
		$file->method('getContent')->willReturnCallback(fn () => $this->files[$path] ?? throw new NotFoundException());
		$file->method('putContent')->willReturnCallback(function (string $c) use ($path) {
			$this->files[$path] = $c;
		});
		$file->method('delete')->willReturnCallback(function () use ($path) {
			unset($this->files[$path]);
		});
		$file->method('getEtag')->willReturnCallback(fn () => md5($this->files[$path] ?? ''));
		$file->method('getMTime')->willReturn(1_700_000_000);
		$file->method('getSize')->willReturnCallback(fn () => $this->sizes[$path] ?? strlen($this->files[$path] ?? ''));
		return $file;
	}

	private function folder(string $prefix): Folder {
		$folder = $this->createMock(Folder::class);
		$exists = function (string $name) use ($prefix) {
			$path = $prefix . $name;
			foreach (array_keys($this->files) as $p) {
				if ($p === $path || str_starts_with($p, $path . '/')) {
					return true;
				}
			}
			return false;
		};
		$folder->method('nodeExists')->willReturnCallback($exists);
		$folder->method('get')->willReturnCallback(function (string $name) use ($prefix, $exists) {
			$path = $prefix . $name;
			if (isset($this->files[$path])) {
				return $this->file($path);
			}
			if ($exists($name)) {
				return $this->folder($path . '/');
			}
			throw new NotFoundException($path);
		});
		$folder->method('newFolder')->willReturnCallback(fn (string $name) => $this->folder($prefix . $name . '/'));
		$folder->method('newFile')->willReturnCallback(function (string $name, $content) use ($prefix) {
			$this->files[$prefix . $name] = (string)$content;
			return $this->file($prefix . $name);
		});
		$folder->method('getDirectoryListing')->willReturnCallback(function () use ($prefix) {
			$nodes = [];
			foreach (array_keys($this->files) as $p) {
				if (str_starts_with($p, $prefix)) {
					$rest = substr($p, strlen($prefix));
					$nodes[strtok($rest, '/')] = str_contains($rest, '/') ? $this->folder($prefix . strtok($rest, '/') . '/') : $this->file($p);
				}
			}
			return array_values($nodes);
		});
		return $folder;
	}

	private function client(string $path = '/Joplin'): NextcloudFolderClient {
		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('get')->willReturnCallback(function (string $p) {
			if ($p !== '/Joplin') {
				throw new NotFoundException($p);
			}
			return $this->folder('');
		});
		$root = $this->createMock(IRootFolder::class);
		$root->method('getUserFolder')->willReturnCallback(function (string $uid) use ($userFolder) {
			$this->users[] = $uid;
			return $userFolder;
		});
		return new NextcloudFolderClient($root, 'alice', $path);
	}

	public function testReadsInfoItemsAndAttachmentsOfTheOwnFiles(): void {
		$id = str_repeat('a', 32);
		$this->files = ['info.json' => '{"version":3}', "$id.md" => 'Note', ".resource/$id" => 'blob', 'locks/x.json' => '{}'];
		$client = $this->client();

		$this->assertSame(SyncTarget::KIND_FOLDER, $client->kind());
		$this->assertSame(['version' => 3], $client->getInfo());
		$this->assertSame('Note', $client->getItemContent("$id.md"));
		$this->assertSame('blob', $client->getItemContent(".resource/$id"));
		$this->assertNull($client->getItemContent(str_repeat('b', 32) . '.md'));
		$this->assertSame(["$id.md" => 'Note', str_repeat('b', 32) . '.md' => null], $client->getMany(["$id.md", str_repeat('b', 32) . '.md']));
		$this->assertSame(['alice'], array_unique($this->users), 'only the files of the user the sync runs for');
	}

	public function testListingHasFilesWithEtagsButNoFolders(): void {
		$id = str_repeat('a', 32);
		$this->files = ['info.json' => '{}', "$id.md" => 'Note', ".resource/$id" => 'blob'];
		$listing = $this->client()->listRoot();
		$this->assertSame(['info.json', "$id.md"], array_keys($listing));
		$this->assertSame(md5('Note'), $listing["$id.md"]['etag']);
	}

	public function testWritesAndDeletes(): void {
		$id = str_repeat('c', 32);
		$client = $this->client();
		$client->putItemContent("$id.md", 'v1');
		$client->putItemContent("$id.md", 'v2');
		$client->putItemContent(".resource/$id", 'blob');
		$this->assertSame(["$id.md" => 'v2', ".resource/$id" => 'blob'], $this->files);
		$client->deleteItem("$id.md");
		$client->deleteItem("$id.md");
		$this->assertSame([".resource/$id" => 'blob'], $this->files);
		$this->assertSame([], $client->acquireLock(1, 1, 'x'));
	}

	public function testOnlyJoplinItemNamesAreAccepted(): void {
		$client = $this->client();
		foreach (['../secret.txt', '.resource/../../x', 'notes.txt', '.resource/' . str_repeat('a', 32) . '/x'] as $name) {
			try {
				$client->putItemContent($name, 'x');
				$this->fail('accepted ' . $name);
			} catch (JoplinServerException) {
				$this->addToAssertionCount(1);
			}
		}
		$this->assertSame([], $this->files);
	}

	public function testHugeFilesAreNotRead(): void {
		$id = str_repeat('ab', 16);
		$this->files['.resource/' . $id] = 'x';
		$this->sizes['.resource/' . $id] = DownloadLimit::MAX_BYTES + 1;
		$this->expectException(JoplinServerException::class);
		$this->expectExceptionMessage('more than 250 MB');
		$this->client('/Joplin')->getItemContent('.resource/' . $id);
	}

	public function testMissingFolderIsReported(): void {
		$this->expectException(JoplinServerException::class);
		$this->expectExceptionMessage('not found');
		$this->client('/Elsewhere')->listRoot();
	}

	public static function paths(): array {
		return [
			['Joplin', '/Joplin'],
			['/Joplin/', '/Joplin'],
			[' /Notes//Joplin ', '/Notes/Joplin'],
			['\\Notes\\Joplin', '/Notes/Joplin'],
			['/Größe ä', '/Größe ä'],
		];
	}

	#[DataProvider('paths')]
	public function testPathsAreNormalised(string $in, string $out): void {
		$this->assertSame($out, NextcloudFolderClient::normalizePath($in));
	}

	public function testPathsLeavingTheFolderAreRejected(): void {
		foreach (['', '/', '../alice2', '/Joplin/../..', "/a\nb", './x'] as $path) {
			try {
				NextcloudFolderClient::normalizePath($path);
				$this->fail('accepted ' . json_encode($path));
			} catch (\InvalidArgumentException) {
				$this->addToAssertionCount(1);
			}
		}
	}
}
