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
	public function __construct(
		IRequest $request,
		private IUserSession $userSession,
		private WriteService $writer,
		private ItemRepository $items,
		private LoggerInterface $logger,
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
		return $this->run(fn (string $uid) => $this->noteResult($uid, $this->writer->updateNote($uid, $id, ['deleted' => false], null)));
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
