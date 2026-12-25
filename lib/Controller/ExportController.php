<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Controller;

use OCA\JoplinNC\AppInfo\Application;
use OCA\JoplinNC\Db\ItemRepository;
use OCA\JoplinNC\Export\ExportService;
use OCA\JoplinNC\Service\E2eeService;
use OCA\JoplinNC\Service\ItemParser;
use OCA\JoplinNC\Service\SyncService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Http\StreamTraversableResponse;
use OCP\IRequest;
use OCP\IUserSession;

/** Sends notes as an archive. */
class ExportController extends Controller {
	public function __construct(
		IRequest $request,
		private IUserSession $userSession,
		private ExportService $export,
		private E2eeService $e2ee,
		private SyncService $sync,
		private ItemRepository $items,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/**
	 * @param string $format "jex" or "md"
	 * @param string $folder id of a notebook to export with everything in it; empty: all of them
	 * @param list<string> $notes export only these notes
	 */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/export')]
	public function export(string $format, string $folder = '', array $notes = []): Response {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return $this->error('Not logged in', Http::STATUS_UNAUTHORIZED);
		}
		if (!in_array($format, ['jex', 'md'], true)) {
			return $this->error('Unknown format.', Http::STATUS_BAD_REQUEST);
		}
		$userId = $user->getUID();
		// What is missing here would be missing in the file, without anybody noticing.
		$e2ee = $this->e2ee->status($userId);
		if (!$e2ee['unlocked'] && ($e2ee['enabled'] || $e2ee['pending'] > 0)) {
			return $this->error('Some notes are still encrypted. Unlock your notes first.', Http::STATUS_LOCKED);
		}
		if (!$this->sync->state($userId)['initialized']) {
			return $this->error('Your notes have not been read completely yet. Wait until the sync is done.', Http::STATUS_CONFLICT);
		}
		if (function_exists('set_time_limit')) {
			set_time_limit(0);
		}
		$problems = [];
		if ($e2ee['pending'] > 0) {
			$this->e2ee->processPending($userId);
			$left = $this->items->countPending($userId, [ItemParser::TYPE_NOTE, ItemParser::TYPE_FOLDER, ItemParser::TYPE_RESOURCE, ItemParser::TYPE_TAG, ItemParser::TYPE_NOTE_TAG]);
			if ($left > 0) {
				$problems[] = "Items that cannot be decrypted with your master password: $left";
			}
		}
		if (($refused = $this->sync->countRejected($userId)) > 0) {
			$problems[] = "Items that the Nextcloud database refused, see the Nextcloud log: $refused";
		}
		$selection = $this->export->select($userId, $folder, array_values(array_filter($notes, 'is_string')));
		if ($selection['folders'] === [] && $selection['notes'] === []) {
			return $this->error('There is nothing to export.', Http::STATUS_NOT_FOUND);
		}
		$archive = $format === 'jex' ? $this->export->jex($userId, $selection, $problems) : $this->export->markdown($userId, $selection, $problems);
		return new StreamTraversableResponse($archive, Http::STATUS_OK, [
			'Content-Type' => $format === 'jex' ? 'application/x-tar' : 'application/zip',
			'Content-Disposition' => 'attachment; filename="joplin-export.' . ($format === 'jex' ? 'jex' : 'zip') . '"',
			'X-Content-Type-Options' => 'nosniff',
			'X-Accel-Buffering' => 'no', // nginx: send it on as it comes
			'Cache-Control' => 'private, no-store',
		]);
	}

	private function error(string $message, int $status): JSONResponse {
		$response = new JSONResponse(['error' => $message], $status);
		$response->addHeader('Cache-Control', 'no-store');
		return $response;
	}
}
