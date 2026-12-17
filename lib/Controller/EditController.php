<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Controller;

use OCA\JoplinNC\AppInfo\Application;
use OCA\JoplinNC\Db\ItemRepository;
use OCA\JoplinNC\Service\JoplinServerException;
use OCA\JoplinNC\Service\ResourceCache;
use OCA\JoplinNC\Service\WriteException;
use OCA\JoplinNC\Service\WriteService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * Changes to notes and notebooks; every change is written to Joplin Server right away.
 */
class EditController extends Controller {
	private const MAX_ATTACHMENT_BYTES = 100 * 1024 * 1024;

	public function __construct(
		IRequest $request,
		private IUserSession $userSession,
		private WriteService $writer,
		private ItemRepository $items,
		private LoggerInterface $logger,
		private ResourceCache $resourceCache,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/notes')]
	public function createNote(string $parentId, string $title = '', string $body = '', bool $isTodo = false, int $todoDue = 0): JSONResponse {
		return $this->run(fn (string $uid) => $this->noteResult($uid, $this->writer->createNote($uid, [
			'parentId' => $parentId, 'title' => $title, 'body' => $body, 'isTodo' => $isTodo, 'todoDue' => $todoDue,
		])));
	}

	/**
	 * Only the given fields change. $baseUpdatedTime: the note version the user edited
	 * (its "baseUpdatedTime" from GET /api/notes/{id}); needed for title/body changes.
	 */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'PUT', url: '/api/notes/{id}', requirements: ['id' => '[a-f0-9]{32}'])]
	public function updateNote(string $id, ?int $baseUpdatedTime = null, ?string $title = null, ?string $body = null,
		?string $parentId = null, ?bool $isTodo = null, ?bool $todoCompleted = null, ?int $todoDue = null): JSONResponse {
		$changes = array_filter([
			'title' => $title, 'body' => $body, 'parentId' => $parentId, 'isTodo' => $isTodo,
			'todoCompleted' => $todoCompleted, 'todoDue' => $todoDue,
		], fn ($v) => $v !== null);
		if ($changes === []) {
			return $this->error('Nothing to change.', Http::STATUS_BAD_REQUEST);
		}
		if (($title !== null || $body !== null) && $baseUpdatedTime === null) {
			return $this->error('baseUpdatedTime is required when changing title or body.', Http::STATUS_BAD_REQUEST);
		}
		return $this->run(fn (string $uid) => $this->noteResult($uid, $this->writer->updateNote($uid, $id, $changes, $baseUpdatedTime)));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/notes/{id}/trash', requirements: ['id' => '[a-f0-9]{32}'])]
	public function trashNote(string $id): JSONResponse {
		return $this->run(fn (string $uid) => $this->noteResult($uid, $this->writer->updateNote($uid, $id, ['deleted' => true], null)));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/notes/{id}/restore', requirements: ['id' => '[a-f0-9]{32}'])]
	public function restoreNote(string $id): JSONResponse {
		return $this->run(fn (string $uid) => $this->noteResult($uid, $this->writer->restoreNote($uid, $id)));
	}

	/** Deletes a note in the trash for good. */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'DELETE', url: '/api/notes/{id}', requirements: ['id' => '[a-f0-9]{32}'])]
	public function deleteNote(string $id): JSONResponse {
		return $this->run(function (string $uid) use ($id) {
			$this->writer->deleteNotePermanently($uid, $id);
			return ['id' => $id];
		});
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/notes/{id}/tags', requirements: ['id' => '[a-f0-9]{32}'])]
	public function addTag(string $id, string $title): JSONResponse {
		return $this->run(function (string $uid) use ($id, $title) {
			$this->writer->addTag($uid, $id, $title);
			return ['note' => $this->items->note($uid, $id)];
		});
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'DELETE', url: '/api/notes/{id}/tags/{tagId}', requirements: ['id' => '[a-f0-9]{32}', 'tagId' => '[a-f0-9]{32}'])]
	public function removeTag(string $id, string $tagId): JSONResponse {
		return $this->run(function (string $uid) use ($id, $tagId) {
			$this->writer->removeTag($uid, $id, $tagId);
			return ['note' => $this->items->note($uid, $id)];
		});
	}

	/** Uploads an attachment (multipart field "file"); the editor then links it with :/id. */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/resources')]
	public function uploadResource(): JSONResponse {
		$file = $this->request->getUploadedFile('file');
		if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string)$file['tmp_name'])) {
			return $this->error('The file could not be uploaded.', Http::STATUS_BAD_REQUEST);
		}
		if ((int)$file['size'] > self::MAX_ATTACHMENT_BYTES) {
			return $this->error('The file is too large (maximum 100 MB).', Http::STATUS_BAD_REQUEST);
		}
		$content = (string)file_get_contents((string)$file['tmp_name']);
		return $this->run(function (string $uid) use ($file, $content) {
			$title = trim((string)$this->request->getParam('title', ''));
			$resource = $this->writer->uploadResource($uid, (string)$file['name'], (string)($file['type'] ?? ''), $content, $title);
			$this->resourceCache->put($uid, $resource['id'], $content);
			return ['resource' => $resource];
		});
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/folders/{id}/trash', requirements: ['id' => '[a-f0-9]{32}'])]
	public function trashFolder(string $id): JSONResponse {
		return $this->run(function (string $uid) use ($id) {
			$this->writer->trashFolder($uid, $id);
			return ['id' => $id];
		});
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/folders/{id}/restore', requirements: ['id' => '[a-f0-9]{32}'])]
	public function restoreFolder(string $id): JSONResponse {
		return $this->run(function (string $uid) use ($id) {
			$this->writer->restoreFolder($uid, $id);
			return ['id' => $id];
		});
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/folders')]
	public function createFolder(string $title, string $parentId = ''): JSONResponse {
		return $this->run(fn (string $uid) => $this->writer->createFolder($uid, $title, $parentId));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'PUT', url: '/api/folders/{id}', requirements: ['id' => '[a-f0-9]{32}'])]
	public function renameFolder(string $id, string $title): JSONResponse {
		return $this->run(function (string $uid) use ($id, $title) {
			$this->writer->renameFolder($uid, $id, $title);
			return ['id' => $id];
		});
	}

	/** @param array{id: string, conflictId: string} $result */
	private function noteResult(string $uid, array $result): array {
		return [
			'note' => $result['id'] !== '' ? $this->items->note($uid, $result['id']) : null,
			'conflictId' => $result['conflictId'],
		];
	}

	/** Saves the current version of a note to its history; see WriteService::saveRevision(). */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/notes/{id}/revisions', requirements: ['id' => '[a-f0-9]{32}'])]
	public function saveRevision(string $id, string $parentId = '', string $titleDiff = '[]', string $bodyDiff = '[]',
		int $baseUpdatedTime = 0): JSONResponse {
		return $this->run(fn (string $uid) => $this->writer->saveRevision($uid, $id, $parentId, $titleDiff, $bodyDiff, $baseUpdatedTime));
	}

	private function run(callable $fn): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return $this->error('Not logged in', Http::STATUS_UNAUTHORIZED);
		}
		try {
			$response = new JSONResponse($fn($user->getUID()));
		} catch (WriteException $e) {
			return $this->error($e->getMessage(), $e->getHttpStatus());
		} catch (JoplinServerException $e) {
			$this->logger->warning('JoplinNC: write to Joplin Server failed: ' . $e->getMessage(), ['app' => Application::APP_ID]);
			return $this->error($e->getMessage(), Http::STATUS_BAD_GATEWAY);
		}
		$response->addHeader('Cache-Control', 'no-store');
		return $response;
	}

	private function error(string $message, int $status): JSONResponse {
		$response = new JSONResponse(['error' => $message], $status);
		$response->addHeader('Cache-Control', 'no-store');
		return $response;
	}
}
