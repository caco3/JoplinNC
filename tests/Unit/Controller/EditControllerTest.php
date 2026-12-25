<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Tests\Unit\Controller;

use OCA\JoplinNC\Controller\EditController;
use OCA\JoplinNC\Db\ItemRepository;
use OCA\JoplinNC\Service\JoplinServerException;
use OCA\JoplinNC\Service\WriteException;
use OCA\JoplinNC\Service\WriteService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use ReflectionMethod;

class EditControllerTest extends ControllerTestCase {
	private const NOTE = 'a0000000000000000000000000000001';
	private const TAG = 'c0000000000000000000000000000003';
	private const FOLDER = 'f0000000000000000000000000000004';

	private WriteService&MockObject $writer;
	private ItemRepository&MockObject $items;
	private LoggerInterface&MockObject $logger;
	private IRequest&MockObject $request;
	/** @var list<string> temporary files of the tests */
	private array $files = [];

	protected function setUp(): void {
		parent::setUp();
		$this->writer = $this->createMock(WriteService::class);
		$this->items = $this->createMock(ItemRepository::class);
		$this->items->method('note')->willReturnCallback(fn ($u, $id) => ['id' => $id, 'title' => 'The note']);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->request = $this->createMock(IRequest::class);
		UploadedFiles::$allowed = [];
	}

	protected function tearDown(): void {
		foreach ($this->files as $file) {
			@unlink($file);
		}
		UploadedFiles::$allowed = [];
		parent::tearDown();
	}

	private function controller(bool $loggedIn = true): EditController {
		return new EditController($this->request, $this->session($loggedIn), $this->writer, $this->items, $this->logger);
	}

	private function assertNoStore(JSONResponse $response): void {
		$this->assertSame('no-store', $response->getHeaders()['Cache-Control'] ?? null);
	}

	// ---------------------------------------------------------------- notes

	public function testCreateANoteReturnsItAndPassesTheValues(): void {
		$this->writer->expects($this->once())->method('createNote')->with(self::USER, [
			'parentId' => self::FOLDER, 'title' => 'Plan', 'body' => 'Text', 'isTodo' => true, 'todoDue' => 1234,
			'tags' => ['work'], 'properties' => ['createdTime' => 5],
		])->willReturn(['id' => self::NOTE, 'conflictId' => '']);
		$response = $this->controller()->createNote(self::FOLDER, 'Plan', 'Text', true, 1234, ['work', ['x']], ['createdTime' => 5, 'author' => ['x']]);
		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['note' => ['id' => self::NOTE, 'title' => 'The note'], 'conflictId' => ''], $response->getData());
		$this->assertNoStore($response);
	}

	public function testCreateANoteWithDefaults(): void {
		$this->writer->expects($this->once())->method('createNote')->with(self::USER, [
			'parentId' => self::FOLDER, 'title' => '', 'body' => '', 'isTodo' => false, 'todoDue' => 0, 'tags' => [], 'properties' => [],
		])->willReturn(['id' => self::NOTE, 'conflictId' => '']);
		$this->controller()->createNote(self::FOLDER);
	}

	public function testUpdateOnlyPassesTheGivenFields(): void {
		$this->writer->expects($this->once())->method('updateNote')
			->with(self::USER, self::NOTE, ['title' => 'New', 'isTodo' => false, 'todoDue' => 0], 777)
			->willReturn(['id' => self::NOTE, 'conflictId' => '']);
		$response = $this->controller()->updateNote(self::NOTE, 777, 'New', null, null, false, null, 0);
		$this->assertSame('The note', $response->getData()['note']['title']);
	}

	public function testUpdateWithoutAnyFieldIsRefused(): void {
		$this->writer->expects($this->never())->method('updateNote');
		$response = $this->controller()->updateNote(self::NOTE, 777);
		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame('Nothing to change.', $response->getData()['error']);
		$this->assertNoStore($response);
	}

	public function testChangingTitleOrBodyNeedsTheVersionTheUserEdited(): void {
		$this->writer->expects($this->never())->method('updateNote');
		foreach ([['title' => 'x'], ['body' => 'x']] as $fields) {
			$response = $this->controller()->updateNote(self::NOTE, null, $fields['title'] ?? null, $fields['body'] ?? null);
			$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
			$this->assertStringContainsString('baseUpdatedTime', $response->getData()['error']);
		}
	}

	public function testOtherChangesNeedNoBaseVersion(): void {
		$this->writer->expects($this->once())->method('updateNote')
			->with(self::USER, self::NOTE, ['todoCompleted' => true], null)
			->willReturn(['id' => self::NOTE, 'conflictId' => '']);
		$this->assertSame(Http::STATUS_OK, $this->controller()->updateNote(self::NOTE, null, null, null, null, null, true)->getStatus());
	}

	public function testAnEmptyTitleOrBodyIsAChangeNotNothing(): void {
		$this->writer->expects($this->once())->method('updateNote')
			->with(self::USER, self::NOTE, ['title' => '', 'body' => ''], 5)
			->willReturn(['id' => self::NOTE, 'conflictId' => '']);
		$this->controller()->updateNote(self::NOTE, 5, '', '');
	}

	public function testAConflictCopyIsReportedWithItsId(): void {
		$this->writer->method('updateNote')->willReturn(['id' => self::NOTE, 'conflictId' => self::TAG]);
		$data = $this->controller()->updateNote(self::NOTE, 5, 'x')->getData();
		$this->assertArrayNotHasKey('changedElsewhere', $data);
		$this->assertSame(self::TAG, $data['conflictId']);
	}

	public function testAChangeThatLeavesNoNoteReturnsNull(): void {
		$this->writer->method('updateNote')->willReturn(['id' => '', 'conflictId' => '']);
		$this->assertNull($this->controller()->trashNote(self::NOTE)->getData()['note']);
	}

	public function testTrashingAMovesTheNoteToTheTrash(): void {
		$this->writer->expects($this->once())->method('updateNote')->with(self::USER, self::NOTE, ['deleted' => true], null)
			->willReturn(['id' => self::NOTE, 'conflictId' => '']);
		$this->assertSame(Http::STATUS_OK, $this->controller()->trashNote(self::NOTE)->getStatus());
	}

	public function testRestoreANote(): void {
		$this->writer->expects($this->once())->method('restoreNote')->with(self::USER, self::NOTE)->willReturn(['id' => self::NOTE, 'conflictId' => '']);
		$this->assertSame('The note', $this->controller()->restoreNote(self::NOTE)->getData()['note']['title']);
	}

	public function testDeleteANoteForGood(): void {
		$this->writer->expects($this->once())->method('deleteNotePermanently')->with(self::USER, self::NOTE);
		$this->assertSame(['id' => self::NOTE], $this->controller()->deleteNote(self::NOTE)->getData());
	}

	// ---------------------------------------------------------------- tags

	public function testAddATagReturnsTheNote(): void {
		$this->writer->expects($this->once())->method('addTag')->with(self::USER, self::NOTE, 'travel');
		$data = $this->controller()->addTag(self::NOTE, 'travel')->getData();
		$this->assertSame(self::NOTE, $data['note']['id']);
	}

	public function testRemoveATag(): void {
		$this->writer->expects($this->once())->method('removeTag')->with(self::USER, self::NOTE, self::TAG);
		$this->assertSame(self::NOTE, $this->controller()->removeTag(self::NOTE, self::TAG)->getData()['note']['id']);
	}

	// ---------------------------------------------------------------- notebooks

	public function testCreateANotebook(): void {
		$this->writer->expects($this->once())->method('createFolder')->with(self::USER, 'Work', self::FOLDER)->willReturn(['id' => 'new', 'title' => 'Work']);
		$this->assertSame(['id' => 'new', 'title' => 'Work'], $this->controller()->createFolder('Work', self::FOLDER)->getData());
	}

	public function testCreateATopLevelNotebook(): void {
		$this->writer->expects($this->once())->method('createFolder')->with(self::USER, 'Work', '')->willReturn(['id' => 'new']);
		$this->controller()->createFolder('Work');
	}

	public function testRenameATrashAndRestoreANotebook(): void {
		$this->writer->expects($this->once())->method('renameFolder')->with(self::USER, self::FOLDER, 'New name');
		$this->writer->expects($this->once())->method('trashFolder')->with(self::USER, self::FOLDER);
		$this->writer->expects($this->once())->method('restoreFolder')->with(self::USER, self::FOLDER);
		$c = $this->controller();
		foreach ([$c->renameFolder(self::FOLDER, 'New name'), $c->trashFolder(self::FOLDER), $c->restoreFolder(self::FOLDER)] as $response) {
			$this->assertSame(['id' => self::FOLDER], $response->getData());
			$this->assertNoStore($response);
		}
	}

	public function testSaveARevision(): void {
		$this->writer->expects($this->once())->method('saveRevision')
			->with(self::USER, self::NOTE, 'parent', '["t"]', '["b"]', 99)
			->willReturn(['id' => 'rev']);
		$this->assertSame(['id' => 'rev'], $this->controller()->saveRevision(self::NOTE, 'parent', '["t"]', '["b"]', 99)->getData());
	}

	public function testSaveARevisionDefaults(): void {
		$this->writer->expects($this->once())->method('saveRevision')->with(self::USER, self::NOTE, '', '[]', '[]', 0)->willReturn([]);
		$this->controller()->saveRevision(self::NOTE);
	}

	// ---------------------------------------------------------------- errors

	public function testARefusedWriteShowsItsMessageAndStatus(): void {
		foreach ([404, 409, 423, 400] as $status) {
			$writer = $this->createMock(WriteService::class);
			$writer->method('deleteNotePermanently')->willThrowException(new WriteException('Refused ' . $status, $status));
			$c = new EditController($this->request, $this->session(), $writer, $this->items, $this->logger);
			$response = $c->deleteNote(self::NOTE);
			$this->assertSame($status, $response->getStatus());
			$this->assertSame(['error' => 'Refused ' . $status], $response->getData());
			$this->assertNoStore($response);
		}
	}

	public function testAWriteException400IsTheDefault(): void {
		$this->writer->method('createFolder')->willThrowException(new WriteException('A notebook needs a name.'));
		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller()->createFolder('')->getStatus());
	}

	public function testAFailingJoplinServerIsABadGatewayAndLogged(): void {
		$this->writer->method('renameFolder')->willThrowException(new JoplinServerException('Cannot reach Joplin Server: timeout'));
		$this->logger->expects($this->once())->method('warning')->with($this->stringContains('timeout'), ['app' => 'joplinnc']);
		$response = $this->controller()->renameFolder(self::FOLDER, 'x');
		$this->assertSame(Http::STATUS_BAD_GATEWAY, $response->getStatus());
		$this->assertStringContainsString('timeout', $response->getData()['error']);
		$this->assertNoStore($response);
	}

	public function testNobodyLoggedInIsUnauthorizedAndNothingIsWritten(): void {
		$this->writer->expects($this->never())->method($this->anything());
		$c = $this->controller(false);
		foreach ([$c->createNote(self::FOLDER), $c->deleteNote(self::NOTE), $c->createFolder('x'), $c->trashNote(self::NOTE)] as $response) {
			$this->assertSame(Http::STATUS_UNAUTHORIZED, $response->getStatus());
		}
	}

	// ---------------------------------------------------------------- upload

	/** @return array<string, mixed> a PHP upload entry for a new temporary file */
	private function upload(string $content = 'FILE', bool $counts = true, int $error = UPLOAD_ERR_OK, ?int $size = null): array {
		$path = tempnam(sys_get_temp_dir(), 'joplinnc-test');
		file_put_contents($path, $content);
		$this->files[] = $path;
		if ($counts) {
			UploadedFiles::$allowed[] = $path;
		}
		return ['name' => 'photo.png', 'type' => 'image/png', 'tmp_name' => $path, 'error' => $error, 'size' => $size ?? strlen($content)];
	}

	public function testUploadStoresTheFileAndReturnsTheResource(): void {
		$this->request->method('getUploadedFile')->with('file')->willReturn($this->upload('PNGDATA'));
		$this->request->method('getParam')->with('title', '')->willReturn('  My photo  ');
		$this->writer->expects($this->once())->method('uploadResource')->with(self::USER, 'photo.png', 'image/png', 'PNGDATA', 'My photo')
			->willReturn(['id' => self::TAG, 'title' => 'My photo']);
		$response = $this->controller()->uploadResource();
		$this->assertSame(['resource' => ['id' => self::TAG, 'title' => 'My photo']], $response->getData());
		$this->assertNoStore($response);
	}

	public function testUploadWithoutATypeSendsAnEmptyOne(): void {
		$file = $this->upload('x');
		unset($file['type']);
		$this->request->method('getUploadedFile')->willReturn($file);
		$this->request->method('getParam')->willReturn('');
		$this->writer->expects($this->once())->method('uploadResource')->with(self::USER, 'photo.png', '', 'x', '')->willReturn([]);
		$this->controller()->uploadResource();
	}

	public function testUploadWithoutAFileIsRefused(): void {
		foreach ([null, false, [], ['error' => UPLOAD_ERR_NO_FILE]] as $file) {
			$request = $this->createMock(IRequest::class);
			$request->method('getUploadedFile')->willReturn($file);
			$c = new EditController($request, $this->session(), $this->writer, $this->items, $this->logger);
			$response = $c->uploadResource();
			$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
			$this->assertSame('The file could not be uploaded.', $response->getData()['error']);
		}
	}

	public function testAnUploadWithAnErrorCodeIsRefused(): void {
		foreach ([UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_PARTIAL, UPLOAD_ERR_CANT_WRITE] as $error) {
			$request = $this->createMock(IRequest::class);
			$request->method('getUploadedFile')->willReturn($this->upload('x', true, $error));
			$c = new EditController($request, $this->session(), $this->writer, $this->items, $this->logger);
			$this->assertSame(Http::STATUS_BAD_REQUEST, $c->uploadResource()->getStatus(), (string)$error);
		}
	}

	public function testAFileThatWasNotUploadedIsRefused(): void {
		// A path sent by the client instead of a file PHP received (e.g. /etc/passwd) must never be read.
		$this->request->method('getUploadedFile')->willReturn($this->upload('secret', false));
		$this->writer->expects($this->never())->method('uploadResource');
		$response = $this->controller()->uploadResource();
		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame('The file could not be uploaded.', $response->getData()['error']);
	}

	public function testAFileOverOneHundredMegabytesIsRefused(): void {
		$this->request->method('getUploadedFile')->willReturn($this->upload('x', true, UPLOAD_ERR_OK, 100 * 1024 * 1024 + 1));
		$this->writer->expects($this->never())->method('uploadResource');
		$response = $this->controller()->uploadResource();
		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertStringContainsString('maximum 100 MB', $response->getData()['error']);
	}

	public function testAFileOfExactlyOneHundredMegabytesIsAccepted(): void {
		$this->request->method('getUploadedFile')->willReturn($this->upload('x', true, UPLOAD_ERR_OK, 100 * 1024 * 1024));
		$this->request->method('getParam')->willReturn('');
		$this->writer->expects($this->once())->method('uploadResource')->willReturn([]);
		$this->assertSame(Http::STATUS_OK, $this->controller()->uploadResource()->getStatus());
	}

	public function testAnUploadWithoutLoginIsUnauthorized(): void {
		$this->request->method('getUploadedFile')->willReturn($this->upload('x'));
		$this->writer->expects($this->never())->method('uploadResource');
		$this->assertSame(Http::STATUS_UNAUTHORIZED, $this->controller(false)->uploadResource()->getStatus());
	}

	public function testAWriteRefusedDuringUploadIsReported(): void {
		$this->request->method('getUploadedFile')->willReturn($this->upload('x'));
		$this->request->method('getParam')->willReturn('');
		$this->writer->method('uploadResource')->willThrowException(new WriteException('Your notes are end-to-end encrypted. Unlock them with your master password first.', 423));
		$response = $this->controller()->uploadResource();
		$this->assertSame(Http::STATUS_LOCKED, $response->getStatus());
	}

	// ---------------------------------------------------------------- routes

	public function testEveryRouteIsForLoggedInUsersAndIdsAreHex(): void {
		$methods = ['createNote', 'updateNote', 'trashNote', 'restoreNote', 'deleteNote', 'addTag', 'removeTag', 'uploadResource',
			'trashFolder', 'restoreFolder', 'createFolder', 'renameFolder', 'saveRevision'];
		foreach ($methods as $name) {
			$method = new ReflectionMethod(EditController::class, $name);
			$this->assertNotEmpty($method->getAttributes(NoAdminRequired::class), $name);
			$route = $method->getAttributes(FrontpageRoute::class)[0]->newInstance();
			$this->assertNotSame('GET', $route->getVerb(), $name . ' changes data: never a GET');
			foreach ($route->getRequirements() ?? [] as $key => $pattern) {
				$this->assertSame('[a-f0-9]{32}', $pattern, "$name/$key");
			}
		}
	}

	// ---------------------------------------------------------------- several notes, tags, trash

	public function testSeveralNotesAreHandedToTheirChange(): void {
		$this->writer->method('forEachNote')->willReturnCallback(function (string $uid, array $ids, callable $change) {
			array_map($change, $ids);
			return ['done' => $ids, 'failed' => []];
		});
		$this->writer->expects($this->exactly(2))->method('updateNote')->willReturnCallback(function ($uid, $id, array $changes, $base) {
			$this->assertContains($changes, [['parentId' => self::FOLDER], ['deleted' => true]]);
			$this->assertNull($base);
			return ['id' => $id, 'conflictId' => ''];
		});
		$this->writer->expects($this->once())->method('restoreNote')->with(self::USER, self::NOTE);
		$this->writer->expects($this->once())->method('deleteNotePermanently')->with(self::USER, self::NOTE);
		$this->writer->expects($this->once())->method('addTag')->with(self::USER, self::NOTE, 'urgent');
		$this->writer->expects($this->once())->method('removeTag')->with(self::USER, self::NOTE, self::TAG);
		$this->writer->expects($this->once())->method('completeTodo')->with(self::USER, self::NOTE, true);
		foreach (['move' => self::FOLDER, 'trash' => '', 'restore' => '', 'delete' => '', 'addTag' => 'urgent', 'removeTag' => self::TAG, 'complete' => '1'] as $action => $value) {
			$response = $this->controller()->changeNotes([self::NOTE], $action, $value);
			$this->assertSame(['done' => [self::NOTE], 'failed' => []], $response->getData());
			$this->assertNoStore($response);
		}
	}

	public function testUnknownActionsAndTooManyNotesAreRefused(): void {
		$this->writer->expects($this->never())->method('forEachNote');
		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller()->changeNotes([self::NOTE], 'explode')->getStatus());
		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller()->changeNotes(array_fill(0, 101, self::NOTE), 'trash')->getStatus());
	}

	public function testTagsNotebooksAndTheTrash(): void {
		$this->writer->expects($this->once())->method('renameTag')->with(self::USER, self::TAG, 'now');
		$this->writer->expects($this->once())->method('deleteTag')->with(self::USER, self::TAG);
		$this->writer->expects($this->once())->method('moveFolder')->with(self::USER, self::FOLDER, '');
		$this->writer->expects($this->once())->method('emptyTrash')->with(self::USER, $this->greaterThan(0), '')->willReturn(['deleted' => 3, 'remaining' => 1]);
		$this->assertSame(['id' => self::TAG], $this->controller()->renameTag(self::TAG, 'now')->getData());
		$this->assertSame(['id' => self::TAG], $this->controller()->deleteTag(self::TAG)->getData());
		$this->assertSame(['id' => self::FOLDER], $this->controller()->moveFolder(self::FOLDER, '')->getData());
		$this->assertSame(['deleted' => 3, 'remaining' => 1], $this->controller()->emptyTrash()->getData());
	}

	public function testABrowserThatCanMergeGetsTheOtherVersion(): void {
		$this->writer->expects($this->once())->method('updateNote')->with(self::USER, self::NOTE, ['body' => 'x'], 5, true)
			->willReturn(['id' => self::NOTE, 'conflictId' => '', 'changedElsewhere' => true]);
		$data = $this->controller()->updateNote(self::NOTE, 5, null, 'x', merge: true)->getData();
		$this->assertTrue($data['changedElsewhere']);
		$this->assertSame('The note', $data['note']['title']);
	}

	public function testImportedNotesAreCreatedWithTheirIds(): void {
		$other = str_repeat('9', 32);
		$this->writer->method('forEachNote')->willReturnCallback(function (string $uid, array $ids, callable $change) {
			array_map($change, $ids);
			return ['done' => $ids, 'failed' => []];
		});
		$created = [];
		$this->writer->method('createNote')->willReturnCallback(function (string $uid, array $values) use (&$created, $other) {
			$created[] = $values;
			if ($values['id'] === $other) {
				throw new WriteException('There is already a note with this id.', Http::STATUS_CONFLICT);
			}
			return ['id' => $values['id'], 'conflictId' => ''];
		});
		$response = $this->controller()->importNotes([
			['id' => self::NOTE, 'parentId' => self::FOLDER, 'title' => 'A', 'body' => 'B', 'isTodo' => true, 'todoDue' => 5, 'tags' => ['x', 7], 'properties' => ['author' => 'Eve', 'bad' => []]],
			['id' => $other, 'parentId' => self::FOLDER, 'title' => ['no text']],
			['title' => 'without an id'],
			'no note',
		]);
		$this->assertSame(['done' => [self::NOTE, $other], 'failed' => []], $response->getData(), 'one that was created by an earlier attempt is no error');
		$this->assertSame([
			['id' => self::NOTE, 'parentId' => self::FOLDER, 'title' => 'A', 'body' => 'B', 'isTodo' => true, 'todoDue' => 5, 'tags' => ['x'], 'properties' => ['author' => 'Eve']],
			['id' => $other, 'parentId' => self::FOLDER, 'title' => '', 'body' => '', 'isTodo' => false, 'todoDue' => 0, 'tags' => [], 'properties' => []],
		], $created);
	}

	public function testOtherErrorsOfAnImportedNoteAreReported(): void {
		$this->writer->method('forEachNote')->willReturnCallback(fn (string $uid, array $ids, callable $change) => $change($ids[0]));
		$this->writer->method('createNote')->willThrowException(new WriteException('Notebook not found.', 404));
		$this->assertSame(404, $this->controller()->importNotes([['id' => self::NOTE]])->getStatus());
		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller()->importNotes(array_fill(0, 101, ['id' => self::NOTE]))->getStatus());
	}
}
