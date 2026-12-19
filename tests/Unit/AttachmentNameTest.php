<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Tests\Unit;

use OCA\JoplinNC\Controller\NotesController;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** File names of served attachments: title and extension come from the sync target. */
class AttachmentNameTest extends TestCase {
	private function downloadName(string $title, string $ext): string {
		$controller = (new \ReflectionClass(NotesController::class))->newInstanceWithoutConstructor();
		return (new \ReflectionMethod(NotesController::class, 'downloadName'))->invoke($controller, $title, $ext, str_repeat('a', 32));
	}

	public static function names(): array {
		return [
			'plain' => ['Holiday', 'png', 'Holiday.png'],
			'extension already there' => ['photo.PNG', 'png', 'photo.PNG'],
			'umlauts kept' => ['Grüezi', 'pdf', 'Grüezi.pdf'],
			'path and control characters' => ["../a\r\nb\x7f", 'txt', '.._a_b_.txt'],
			// A line break would make PHP drop the Content-Disposition header: the file would show inline.
			'extension with a line break' => ['diagram', "svg\nx", 'diagram'],
			'extension with a quote' => ['diagram', 'svg"', 'diagram'],
			'empty title' => ['', 'png', str_repeat('a', 32) . '.png'],
		];
	}

	#[DataProvider('names')]
	public function testNamesAreSafeForTheHeader(string $title, string $ext, string $expected): void {
		$this->assertSame($expected, $this->downloadName($title, $ext));
	}
}
