<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Controller;

use OCA\JoplinNC\AppInfo\Application;
use OCA\JoplinNC\Db\ItemRepository;
use OCA\JoplinNC\Service\ClientFactory;
use OCA\JoplinNC\Service\CredentialStore;
use OCA\JoplinNC\Service\ItemParser;
use OCA\JoplinNC\Service\JoplinServerClient;
use OCA\JoplinNC\Service\JoplinServerException;
use OCA\JoplinNC\Service\ResourceCache;
use OCA\JoplinNC\Service\SyncService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Read-only access to the locally cached Joplin items (phase 1).
 */
class NotesController extends Controller {
	/** Seconds a sync triggered from the browser may run before it returns. */
	private const INTERACTIVE_SYNC_SECONDS = 20;

	public function __construct(
		IRequest $request,
		private IUserSession $userSession,
		private ItemRepository $items,
		private SyncService $sync,
		private CredentialStore $credentials,
		private ClientFactory $clients,
		private ResourceCache $resourceCache,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/state')]
	public function state(): JSONResponse {
		$userId = $this->userId();
		return $this->json($this->stateFor($userId));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/sync')]
	public function runSync(): JSONResponse {
		$userId = $this->userId();
		if (!$this->credentials->isConfigured($userId)) {
			return $this->json(['error' => 'No Joplin Server connection configured.'], Http::STATUS_BAD_REQUEST);
		}
		$result = $this->sync->sync($userId, self::INTERACTIVE_SYNC_SECONDS);
		return $this->json(['result' => $result] + $this->stateFor($userId));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/sync/reset')]
	public function resetSync(): JSONResponse {
		$userId = $this->userId();
		$this->sync->reset($userId);
		return $this->json($this->stateFor($userId));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/folders')]
	public function folders(): JSONResponse {
		$userId = $this->userId();
		return $this->json([
			'folders' => $this->items->folders($userId),
			'tags' => $this->items->tags($userId),
		]);
	}

	/**
	 * @param string $folder notebook id ('' = all notes)
	 * @param bool $sub include sub-notebooks
	 */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/notes')]
	public function notes(string $folder = '', bool $sub = false, string $tag = '', string $q = ''): JSONResponse {
		$userId = $this->userId();
		$folderIds = [];
		if ($folder !== '') {
			$folderIds = $sub ? $this->withSubFolders($userId, $folder) : [$folder];
		}
		return $this->json(['notes' => $this->items->notes($userId, $folderIds, $tag, mb_substr($q, 0, 200))]);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/notes/{id}', requirements: ['id' => '[a-f0-9]{32}'])]
	public function note(string $id): JSONResponse {
		$note = $this->items->note($this->userId(), $id);
		if ($note === null) {
			return $this->json(['error' => 'Note not found'], Http::STATUS_NOT_FOUND);
		}
		return $this->json(['note' => $note]);
	}

	/** Attachment content, fetched from Joplin Server on first use and cached on the server. */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/resources/{id}', requirements: ['id' => '[a-f0-9]{32}'])]
	public function resource(string $id, bool $download = false): Response {
		$userId = $this->userId();
		$row = $this->items->find($userId, $id);
		if ($row === null || (int)$row['item_type'] !== ItemParser::TYPE_RESOURCE) {
			return new JSONResponse(['error' => 'Attachment not found'], Http::STATUS_NOT_FOUND);
		}

		$content = $this->resourceCache->get($userId, $id);
		if ($content === null) {
			try {
				$client = $this->clients->forUser($userId);
				$content = $this->clients->withRetry($userId, $client, fn (JoplinServerClient $c) => $c->getItemContent('.resource/' . $id));
			} catch (JoplinServerException $e) {
				return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_BAD_GATEWAY);
			}
			if ($content === null) {
				return new JSONResponse(['error' => 'Attachment content not found on Joplin Server'], Http::STATUS_NOT_FOUND);
			}
			$this->resourceCache->put($userId, $id, $content);
		}

		$mime = (string)$row['mime'] ?: 'application/octet-stream';
		$name = $this->downloadName($this->items->dec($row['title']), (string)$row['file_extension'], $id);
		// Only show inline what browsers can display safely; everything else is downloaded.
		$inline = !$download && preg_match('#^(image/(png|jpe?g|gif|webp|avif|bmp)|application/pdf|audio/|video/)#', $mime);
		$response = new DataDisplayResponse($content, Http::STATUS_OK, [
			'Content-Type' => $mime,
			'Content-Disposition' => ($inline ? 'inline' : 'attachment') . '; filename="' . addcslashes($name, '"\\') . '"',
			'X-Content-Type-Options' => 'nosniff',
			'Cache-Control' => 'private, no-store',
		]);
		return $response;
	}

	private function stateFor(string $userId): array {
		$counts = $this->items->countByType($userId);
		return [
			'configured' => $this->credentials->isConfigured($userId),
			'sync' => $this->sync->state($userId),
			'counts' => [
				'notes' => $counts[ItemParser::TYPE_NOTE] ?? 0,
				'folders' => $counts[ItemParser::TYPE_FOLDER] ?? 0,
				'tags' => $counts[ItemParser::TYPE_TAG] ?? 0,
				'resources' => $counts[ItemParser::TYPE_RESOURCE] ?? 0,
			],
		];
	}

	/** @return list<string> the notebook and all notebooks below it */
	private function withSubFolders(string $userId, string $folderId): array {
		$children = [];
		foreach ($this->items->folders($userId) as $f) {
			$children[$f['parentId']][] = $f['id'];
		}
		$out = [];
		$queue = [$folderId];
		while ($queue !== [] && count($out) < 10000) {
			$id = array_shift($queue);
			if (in_array($id, $out, true)) {
				continue;
			}
			$out[] = $id;
			foreach ($children[$id] ?? [] as $child) {
				$queue[] = $child;
			}
		}
		return $out;
	}

	private function downloadName(string $title, string $ext, string $id): string {
		$name = trim(preg_replace('/[\x00-\x1f\/\\\\:*?"<>|]+/', '_', $title) ?? '');
		if ($name === '') {
			$name = $id;
		}
		if ($ext !== '' && !str_ends_with(strtolower($name), '.' . strtolower($ext))) {
			$name .= '.' . $ext;
		}
		return $name;
	}

	private function json(array $data, int $status = Http::STATUS_OK): JSONResponse {
		$response = new JSONResponse($data, $status);
		$response->addHeader('Cache-Control', 'no-store');
		return $response;
	}

	private function userId(): string {
		$user = $this->userSession->getUser();
		if ($user === null) {
			throw new \RuntimeException('Not logged in');
		}
		return $user->getUID();
	}
}
