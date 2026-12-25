<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Controller;

use OCA\JoplinNC\AppInfo\Application;
use OCA\JoplinNC\Db\ItemRepository;
use OCA\JoplinNC\Service\JoplinServerException;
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
	/** Notes changed with one request; the browser sends more in several. */
	private const MAX_BATCH = 100;
	/** Seconds one request may spend on emptying the trash. */
	private const BATCH_SECONDS = 20;

	public function __construct(
		IRequest $request,
		private IUserSession $userSession,
		private WriteService $writer,
		private ItemRepository $items,
		private LoggerInterface $logger,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/**
	 * @param list<string> $tags titles
	 * @param array<string, mixed> $properties of a note that existed before, e.g. an imported one:
	 *   createdTime, updatedTime, todoCompleted (ms), sourceUrl, author, latitude, longitude, altitude,
	 *   markupLanguage (1: Markdown, 2: HTML)
	 */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/notes')]
	public function createNote(string $parentId, string $title = '', string $body = '', bool $isTodo = false, int $todoDue = 0,
		array $tags = [], array $properties = []): JSONResponse {
		return $this->run(fn (string $uid) => $this->noteResult($uid, $this->writer->createNote($uid, [
			'parentId' => $parentId, 'title' => $title, 'body' => $body, 'isTodo' => $isTodo, 'todoDue' => $todoDue,
			'tags' => array_filter($tags, 'is_string'), 'properties' => array_filter($properties, 'is_scalar'),
		])));
	}

	/**
	 * Creates several notes under one sync lock, for the import. Each one has the parameters of
	 * createNote() and an id chosen by the browser, so that the notes can link to each other. A
	 * note that exists already stays as it is, so a request can be repeated. Answers like changeNotes().
	 * @param list<array<string, mixed>> $notes
	 */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/notes/import')]
	public function importNotes(array $notes): JSONResponse {
		if (count($notes) > self::MAX_BATCH) {
			return $this->error('Too many notes at once.', Http::STATUS_BAD_REQUEST);
		}
		$byId = [];
		foreach ($notes as $note) {
			if (is_array($note) && is_string($note['id'] ?? null)) {
				$text = fn (string $key) => is_scalar($note[$key] ?? null) ? (string)$note[$key] : '';
				$list = fn (string $key) => is_array($note[$key] ?? null) ? $note[$key] : [];
				$byId[$note['id']] = [
					'id' => $note['id'], 'parentId' => $text('parentId'), 'title' => $text('title'), 'body' => $text('body'),
					'isTodo' => (bool)$text('isTodo'), 'todoDue' => (int)$text('todoDue'),
					'tags' => array_filter($list('tags'), 'is_string'), 'properties' => array_filter($list('properties'), 'is_scalar'),
				];
			}
		}
		return $this->run(fn (string $uid) => $this->writer->forEachNote($uid, array_map('strval', array_keys($byId)),
			function (string $id) use ($uid, $byId) {
				try {
					$this->writer->createNote($uid, $byId[$id]);
				} catch (WriteException $e) {
					if ($e->getHttpStatus() !== Http::STATUS_CONFLICT) {
						throw $e;
					}
				}
			}));
	}

	/**
	 * Only the given fields change. $baseUpdatedTime: the note version the user edited
	 * (its "baseUpdatedTime" from GET /api/notes/{id}); needed for title/body changes.
	 * $merge: if the text was changed elsewhere since then, save nothing and answer
	 * "changedElsewhere" with that version, so that the browser can merge (see src/merge.js).
	 */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'PUT', url: '/api/notes/{id}', requirements: ['id' => '[a-f0-9]{32}'])]
	public function updateNote(string $id, ?int $baseUpdatedTime = null, ?string $title = null, ?string $body = null,
		?string $parentId = null, ?bool $isTodo = null, ?bool $todoCompleted = null, ?int $todoDue = null, bool $merge = false): JSONResponse {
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
		return $this->run(fn (string $uid) => $this->noteResult($uid, $this->writer->updateNote($uid, $id, $changes, $baseUpdatedTime, $merge)));
	}

	/**
	 * Changes several notes at once. $value: the notebook to move them to, the title of the tag
	 * to add, the id of the tag to remove, or '1'/'0' for completed/open.
	 * Answers which notes were changed ("done") and why the others were not ("failed").
	 * @param list<string> $ids
	 */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/notes/batch')]
	public function changeNotes(array $ids, string $action, string $value = ''): JSONResponse {
		if (count($ids) > self::MAX_BATCH) {
			return $this->error('Too many notes at once.', Http::STATUS_BAD_REQUEST);
		}
		$ids = array_map(fn ($id) => is_string($id) ? $id : '', $ids);
		return $this->run(function (string $uid) use ($ids, $action, $value) {
			$change = match ($action) {
				'move' => fn (string $id) => $this->writer->updateNote($uid, $id, ['parentId' => $value], null),
				'trash' => fn (string $id) => $this->writer->updateNote($uid, $id, ['deleted' => true], null),
				'restore' => fn (string $id) => $this->writer->restoreNote($uid, $id),
				'delete' => fn (string $id) => $this->writer->deleteNotePermanently($uid, $id),
				'addTag' => fn (string $id) => $this->writer->addTag($uid, $id, $value),
				'removeTag' => fn (string $id) => $this->writer->removeTag($uid, $id, $value),
				'complete' => fn (string $id) => $this->writer->completeTodo($uid, $id, $value === '1'),
				default => throw new WriteException('Nothing to change.'),
			};
			return $this->writer->forEachNote($uid, $ids, $change);
		});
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
			// Not cached here: the cache holds blobs as stored on the sync target (encrypted with
			// E2EE), so the first view fetches it once.
			return ['resource' => $this->writer->uploadResource($uid, (string)$file['name'], (string)($file['type'] ?? ''), $content, $title)];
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
	public function createFolder(string $title, string $parentId = '', string $icon = ''): JSONResponse {
		return $this->run(fn (string $uid) => $this->writer->createFolder($uid, $title, $parentId, $icon));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'PUT', url: '/api/folders/{id}', requirements: ['id' => '[a-f0-9]{32}'])]
	public function renameFolder(string $id, string $title): JSONResponse {
		return $this->run(function (string $uid) use ($id, $title) {
			$this->writer->renameFolder($uid, $id, $title);
			return ['id' => $id];
		});
	}

	/** Moves a notebook into the notebook $parentId, or to the top level (''). */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/folders/{id}/move', requirements: ['id' => '[a-f0-9]{32}'])]
	public function moveFolder(string $id, string $parentId): JSONResponse {
		return $this->run(function (string $uid) use ($id, $parentId) {
			$this->writer->moveFolder($uid, $id, $parentId);
			return ['id' => $id];
		});
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'PUT', url: '/api/tags/{id}', requirements: ['id' => '[a-f0-9]{32}'])]
	public function renameTag(string $id, string $title): JSONResponse {
		return $this->run(function (string $uid) use ($id, $title) {
			$this->writer->renameTag($uid, $id, $title);
			return ['id' => $id];
		});
	}

	/** Deletes a tag; the notes that have it stay. */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'DELETE', url: '/api/tags/{id}', requirements: ['id' => '[a-f0-9]{32}'])]
	public function deleteTag(string $id): JSONResponse {
		return $this->run(function (string $uid) use ($id) {
			$this->writer->deleteTag($uid, $id);
			return ['id' => $id];
		});
	}

	/**
	 * Deletes everything in the trash for good, or only the trashed notebook $folder with what is
	 * in it. Works for a limited time: the browser calls again while "remaining" is not 0.
	 */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/trash/empty')]
	public function emptyTrash(string $folder = ''): JSONResponse {
		return $this->run(fn (string $uid) => $this->writer->emptyTrash($uid, self::BATCH_SECONDS, $folder));
	}

	/** @param array{id: string, conflictId: string} $result */
	private function noteResult(string $uid, array $result): array {
		return [
			'note' => $result['id'] !== '' ? $this->items->note($uid, $result['id']) : null,
			'conflictId' => $result['conflictId'],
		] + (isset($result['changedElsewhere']) ? ['changedElsewhere' => true] : []);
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
