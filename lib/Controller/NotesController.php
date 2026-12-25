<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Controller;

use OCA\JoplinNC\AppInfo\Application;
use OCA\JoplinNC\Db\ItemRepository;
use OCA\JoplinNC\Service\ClientFactory;
use OCA\JoplinNC\Service\CredentialStore;
use OCA\JoplinNC\Service\E2eeService;
use OCA\JoplinNC\Service\JoplinCryptoException;
use OCA\JoplinNC\Service\ItemParser;
use OCA\JoplinNC\Service\SyncTarget;
use OCA\JoplinNC\Service\JoplinServerException;
use OCA\JoplinNC\Service\ResourceCache;
use OCA\JoplinNC\Service\SearchQuery;
use OCA\JoplinNC\Service\SyncService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\Config\IUserConfig;
use OCP\IDateTimeZone;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Read-only access to the locally cached Joplin items.
 */
class NotesController extends Controller {
	/** List settings and their defaults; stored per user on the server, not in the browser. */
	private const SETTINGS = [
		'sort' => 'updated',
		'order' => '',
		'showCompleted' => true,
		'todosOnTop' => true,
		'reminders' => false,
	];

	/** The longest note list a browser can ask for. */
	private const MAX_NOTES = 20000;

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
		private IUserConfig $userConfig,
		private E2eeService $e2ee,
		private IDateTimeZone $timeZone,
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
	#[FrontpageRoute(verb: 'POST', url: '/api/settings')]
	public function saveSettings(array $settings = []): JSONResponse {
		$userId = $this->userId();
		$clean = $this->settingsFor($userId);
		foreach (self::SETTINGS as $key => $default) {
			if (!array_key_exists($key, $settings)) {
				continue;
			}
			$value = $settings[$key];
			$clean[$key] = match ($key) {
				'sort' => in_array($value, ['updated', 'created', 'title'], true) ? $value : $default,
				'order' => in_array($value, ['', 'asc', 'desc'], true) ? $value : $default,
				default => (bool)$value,
			};
		}
		$this->userConfig->setValueString($userId, Application::APP_ID, 'settings', json_encode($clean), true);
		return $this->json(['settings' => $clean]);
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
			'allTags' => $this->items->allTags($userId),
			'trashedFolders' => $this->items->trashedFolders($userId),
		]);
	}

	/**
	 * @param string $folder notebook id ('' = all notes)
	 * @param bool $sub include sub-notebooks
	 * @param string $q words and search filters, see SearchQuery
	 * @param string $view 'notes', 'trash' or 'conflicts'
	 * @param string $sort 'updated', 'created' or 'title'
	 * @param string $order 'asc', 'desc' or '' for the default of the sort field
	 */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/notes')]
	public function notes(string $folder = '', bool $sub = false, string $tag = '', string $q = '',
		string $view = 'notes', string $sort = 'updated', string $order = '',
		bool $completed = true, bool $todosOnTop = false): JSONResponse {
		$userId = $this->userId();
		$folderIds = [];
		if ($folder !== '') {
			$folderIds = $sub ? $this->withSubFolders($userId, $folder) : [$folder];
		}
		$search = SearchQuery::parse(mb_substr($q, 0, 500), new \DateTimeImmutable('now', $this->timeZone->getTimeZone()));
		$filter = [
			'folderIds' => $folderIds,
			'tagId' => $tag,
			'search' => $search,
			'view' => in_array($view, ['notes', 'trash', 'conflicts'], true) ? $view : 'notes',
			'sort' => in_array($sort, ['updated', 'created', 'title'], true) ? $sort : 'updated',
			'showCompleted' => $completed || $search->has('iscompleted'),
			'todosOnTop' => $todosOnTop,
		];
		if ($order === 'asc' || $order === 'desc') {
			$filter['desc'] = $order === 'desc';
		}
		$limit = max(1, min(self::MAX_NOTES, (int)$this->request->getParam('limit', 1000)));
		$notes = $this->items->notes($userId, $filter, $limit, $truncated);
		return $this->json(['notes' => $notes, 'truncated' => $truncated, 'words' => $search->words()]);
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

	/** Revisions (history) of a note, oldest first. The versions are rebuilt in the browser. */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/notes/{id}/revisions', requirements: ['id' => '[a-f0-9]{32}'])]
	public function revisions(string $id): JSONResponse {
		return $this->json(['revisions' => $this->items->revisions($this->userId(), $id)]);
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
				$content = $this->clients->withRetry($userId, $client, fn (SyncTarget $c) => $c->getItemContent('.resource/' . $id));
			} catch (JoplinServerException $e) {
				return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_BAD_GATEWAY);
			}
			if ($content === null) {
				return new JSONResponse(['error' => 'Attachment content not found on Joplin Server'], Http::STATUS_NOT_FOUND);
			}
			$this->resourceCache->put($userId, $id, $content);
		}

		$meta = $this->items->meta($row);
		if (!empty($meta['encryption_blob_encrypted'])) {
			// The cache keeps the blob as stored on the sync target, i.e. encrypted.
			try {
				$content = $this->e2ee->decryptFile($userId, $content);
			} catch (JoplinCryptoException $e) {
				return new JSONResponse(['error' => 'This attachment is encrypted. Unlock your notes first.'], Http::STATUS_LOCKED);
			}
		}
		$mime = $this->items->field($row, 'mime') ?: 'application/octet-stream';
		$name = $this->downloadName($this->items->field($row, 'title'), (string)$row['file_extension'] ?: (string)($meta['file_extension'] ?? ''), $id);
		// Only show inline what browsers can display safely; everything else is downloaded.
		// The type comes from the synced item, i.e. from whoever can write to the sync target.
		$inline = !$download && preg_match('#^(image/(png|jpe?g|gif|webp|avif|bmp)|application/pdf|audio/[a-z0-9.+-]+|video/[a-z0-9.+-]+)$#D', $mime);
		// Media keep their type (an SVG diagram needs it to show in <img>, where it cannot run scripts);
		// anything else is sent as octet-stream: with nosniff, no page can load it as script or style.
		$media = preg_match('#^((image|audio|video)/[a-z0-9.+-]+|application/pdf)$#D', $mime);
		$response = new DataDisplayResponse($content, Http::STATUS_OK, [
			'Content-Type' => $media ? $mime : 'application/octet-stream',
			'X-Content-Type-Options' => 'nosniff',
			'Cache-Control' => 'private, no-store',
		]);
		// After the constructor: it sets "inline; filename=""" itself, over a header passed to it.
		// $name has no control characters: PHP drops a header with a line break, and without this one
		// the browser would show any file inline.
		$response->addHeader('Content-Disposition', ($inline ? 'inline' : 'attachment') . '; filename="'
			. addcslashes(preg_replace('/[^\x20-\x7e]/', '_', $name), '"\\') . '"; filename*=UTF-8\'\'' . rawurlencode($name));
		return $response;
	}

	private function stateFor(string $userId): array {
		$counts = $this->items->countByType($userId);
		$notes = $this->items->noteCounts($userId);
		return [
			'configured' => $this->credentials->isConfigured($userId),
			'e2ee' => $this->e2ee->status($userId),
			'sync' => $this->sync->state($userId),
			'settings' => $this->settingsFor($userId),
			'counts' => [
				'notes' => $notes['notes'],
				'trash' => $notes['trash'],
				'conflicts' => $notes['conflicts'],
				'folders' => $counts[ItemParser::TYPE_FOLDER] ?? 0,
				'tags' => $counts[ItemParser::TYPE_TAG] ?? 0,
				'resources' => $counts[ItemParser::TYPE_RESOURCE] ?? 0,
			],
		];
	}

	private function settingsFor(string $userId): array {
		$stored = json_decode($this->userConfig->getValueString($userId, Application::APP_ID, 'settings', '', true), true);
		return array_merge(self::SETTINGS, array_intersect_key(is_array($stored) ? $stored : [], self::SETTINGS));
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
		$name = trim(preg_replace('/[\x00-\x1f\x7f\/\\\\:*?"<>|]+/u', '_', $title) ?? '');
		if ($name === '') {
			$name = $id;
		}
		// The extension comes from the sync target like the title: only letters and digits.
		if (!preg_match('/^[A-Za-z0-9]{1,10}$/D', $ext)) {
			$ext = '';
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
