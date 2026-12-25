<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Tests\Unit\Controller;

use OCA\JoplinNC\Controller\ExportController;
use OCA\JoplinNC\Db\ItemRepository;
use OCA\JoplinNC\Export\ExportService;
use OCA\JoplinNC\Service\E2eeService;
use OCA\JoplinNC\Service\SyncService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\IOutput;
use OCP\AppFramework\Http\StreamTraversableResponse;

class ExportControllerTest extends ControllerTestCase {
	private array $e2ee = ['enabled' => false, 'unlocked' => false, 'pending' => 0];
	private array $selection = ['folders' => [], 'notes' => ['n1' => []]];
	private array $asked = [];
	private bool $initialized = true;
	private int $left = 0; // still encrypted after another attempt
	private int $rejected = 0;
	private array $problems = [];

	private function export(string $format = 'jex', string $folder = '', array $notes = [], bool $loggedIn = true): Http\Response {
		$export = $this->createMock(ExportService::class);
		$export->method('select')->willReturnCallback(function (string $user, string $folder, array $notes) {
			$this->asked = [$user, $folder, $notes];
			return $this->selection;
		});
		foreach (['jex' => 'tar', 'markdown' => 'zip'] as $method => $content) {
			$export->method($method)->willReturnCallback(function (string $user, array $selection, array $problems) use ($content) {
				$this->problems = $problems;
				return (fn () => yield from [$content, ' file'])();
			});
		}
		$e2ee = $this->createMock(E2eeService::class);
		$e2ee->method('status')->willReturn($this->e2ee);
		$e2ee->expects($this->exactly($this->e2ee['unlocked'] && $this->e2ee['pending'] > 0 && $this->initialized ? 1 : 0))->method('processPending');
		$sync = $this->createMock(SyncService::class);
		$sync->method('state')->willReturn(['initialized' => $this->initialized]);
		$sync->method('countRejected')->willReturn($this->rejected);
		$items = $this->createMock(ItemRepository::class);
		$items->method('countPending')->willReturnCallback(function (string $user, array $types) {
			$this->assertNotContains(13, $types, 'revisions are not exported');
			return $this->left;
		});
		return (new ExportController($this->request(), $this->session($loggedIn), $export, $e2ee, $sync, $items))->export($format, $folder, $notes);
	}

	public function testTheArchiveIsStreamed(): void {
		foreach (['jex' => ['tar file', 'application/x-tar', 'joplin-export.jex'], 'md' => ['zip file', 'application/zip', 'joplin-export.zip']] as $format => [$content, $type, $name]) {
			$response = $this->export($format, 'f1', ['n1', 5, ['x']]);
			$this->assertInstanceOf(StreamTraversableResponse::class, $response);
			$sent = '';
			$output = $this->createMock(IOutput::class);
			$output->method('setOutput')->willReturnCallback(function (string $data) use (&$sent) {
				$sent .= $data;
			});
			$response->callback($output);
			$this->assertSame($content, $sent);
			$this->assertSame($type, $response->getHeaders()['Content-Type']);
			$this->assertStringContainsString('attachment; filename="' . $name . '"', $response->getHeaders()['Content-Disposition']);
			$this->assertStringContainsString('no-store', $response->getHeaders()['Cache-Control']);
			$this->assertSame(['alice', 'f1', ['n1']], $this->asked);
		}
	}

	public function testNothingIsExportedWhileNotesAreLocked(): void {
		foreach ([['enabled' => true, 'unlocked' => false, 'pending' => 0], ['enabled' => false, 'unlocked' => false, 'pending' => 3]] as $this->e2ee) {
			$response = $this->export();
			$this->assertSame(Http::STATUS_LOCKED, $response->getStatus());
			$this->assertSame('no-store', $response->getHeaders()['Cache-Control']);
		}
		$this->assertSame([], $this->asked);
		$this->e2ee = ['enabled' => true, 'unlocked' => true, 'pending' => 0];
		$this->assertSame(Http::STATUS_OK, $this->export()->getStatus());
	}

	public function testNothingIsExportedBeforeEverythingWasRead(): void {
		$this->initialized = false;
		$this->assertSame(Http::STATUS_CONFLICT, $this->export()->getStatus());
		$this->assertSame([], $this->asked);
	}

	public function testWhatIsKnownToBeMissingIsPassedOn(): void {
		$this->e2ee = ['enabled' => true, 'unlocked' => true, 'pending' => 3];
		foreach (['jex', 'md'] as $format) {
			[$this->left, $this->rejected] = [0, 0];
			$this->assertSame(Http::STATUS_OK, $this->export($format)->getStatus());
			$this->assertSame([], $this->problems, 'all decrypted now');
			[$this->left, $this->rejected] = [2, 1];
			$this->assertSame(Http::STATUS_OK, $this->export($format)->getStatus(), 'one damaged item does not block the export');
			$this->assertCount(2, $this->problems);
			$this->assertStringEndsWith(': 2', $this->problems[0]);
			$this->assertStringEndsWith(': 1', $this->problems[1]);
		}
	}

	public function testErrors(): void {
		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->export('exe')->getStatus());
		$this->assertSame(Http::STATUS_UNAUTHORIZED, $this->export(loggedIn: false)->getStatus());
		$this->selection = ['folders' => [], 'notes' => []];
		$this->assertSame(Http::STATUS_NOT_FOUND, $this->export()->getStatus());
	}

	public function testTheRouteIsForUsersAndNeedsTheToken(): void {
		$method = new \ReflectionMethod(ExportController::class, 'export');
		$this->assertNotEmpty($method->getAttributes(NoAdminRequired::class));
		$this->assertEmpty($method->getAttributes(NoCSRFRequired::class));
	}
}
