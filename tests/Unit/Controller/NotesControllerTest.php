<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Tests\Unit\Controller;

use OCA\JoplinNC\Controller\NotesController;
use OCA\JoplinNC\Db\ItemRepository;
use OCA\JoplinNC\Service\AttachmentService;
use OCA\JoplinNC\Service\ClientFactory;
use OCA\JoplinNC\Service\CredentialStore;
use OCA\JoplinNC\Service\E2eeService;
use OCA\JoplinNC\Service\ItemParser;
use OCA\JoplinNC\Service\JoplinCryptoException;
use OCA\JoplinNC\Service\JoplinServerException;
use OCA\JoplinNC\Service\ResourceCache;
use OCA\JoplinNC\Service\SyncService;
use OCA\JoplinNC\Service\SyncTarget;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\Config\IUserConfig;
use OCP\IDateTimeZone;
use OCP\IRequest;
use OCP\Security\ICrypto;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use ReflectionMethod;

class NotesControllerTest extends ControllerTestCase {
	private const NOTE = 'a0000000000000000000000000000001';
	private const RES = 'b0000000000000000000000000000002';

	/** @var array<string, string> the user's settings */
	private array $config = [];
	/** @var array<string, array<string, mixed>> */
	private array $rows = [];
	/** @var array<string, string> cached attachments */
	private array $cache = [];
	/** @var array<string, mixed> the filter the repository was asked for, and the limit */
	private array $asked = [];
	private bool $truncated = false;
	/** @var mixed the 'limit' request parameter */
	private mixed $limitParam = null;

	private ItemRepository&MockObject $items;
	private SyncService&MockObject $sync;
	private E2eeService&MockObject $e2ee;
	private ClientFactory&MockObject $clients;
	private ResourceCache&MockObject $resourceCache;
	private SyncTarget&MockObject $target;
	private CredentialStore $credentials;
	private IUserConfig $userConfig;

	protected function setUp(): void {
		parent::setUp();
		$this->config = [];
		$this->rows = [];
		$this->cache = [];
		$this->asked = [];
		$this->truncated = false;
		$this->limitParam = null;

		$this->userConfig = $this->createMock(IUserConfig::class);
		$this->userConfig->method('getValueString')->willReturnCallback(fn ($u, $a, $key, $d = '') => $this->config[$key] ?? $d);
		$this->userConfig->method('setValueString')->willReturnCallback(function ($u, $a, $key, $value) {
			$this->config[$key] = $value;
			return true;
		});
		$crypto = $this->createMock(ICrypto::class);
		$crypto->method('encrypt')->willReturnCallback(fn (string $v) => 'enc:' . $v);
		$crypto->method('decrypt')->willReturnCallback(fn (string $v) => substr($v, 4));
		$this->credentials = new CredentialStore($this->userConfig, $crypto);

		$this->items = $this->createMock(ItemRepository::class);
		$this->items->method('field')->willReturnCallback(fn (array $row, string $column) => (string)($row[$column] ?? ''));
		$this->items->method('meta')->willReturnCallback(fn (array $row) => json_decode((string)($row['meta'] ?? '{}'), true));
		$this->items->method('find')->willReturnCallback(fn ($u, $id) => $this->rows[$id] ?? null);
		$this->sync = $this->createMock(SyncService::class);
		$this->sync->method('state')->willReturn(['lastSync' => 5, 'lastSuccess' => 4, 'error' => '', 'initialized' => true]);
		$this->e2ee = $this->createMock(E2eeService::class);
		$this->e2ee->method('status')->willReturn(['enabled' => false, 'unlocked' => false, 'pending' => 0]);
		$this->target = $this->createMock(SyncTarget::class);
		$this->clients = $this->createMock(ClientFactory::class);
		$this->clients->method('forUser')->willReturn($this->target);
		$this->clients->method('withRetry')->willReturnCallback(fn ($u, $client, callable $fn) => $fn($client));
		$this->resourceCache = $this->createMock(ResourceCache::class);
		$this->resourceCache->method('get')->willReturnCallback(fn ($u, $id) => $this->cache[$id] ?? null);
		$this->resourceCache->method('put')->willReturnCallback(function ($u, $id, $content) {
			$this->cache[$id] = $content;
		});
	}

	private function controller(): NotesController {
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(fn (string $key, $default = null) => $key === 'limit' && $this->limitParam !== null ? $this->limitParam : $default);
		return new NotesController($request, $this->session(), $this->items, $this->sync, $this->credentials, new AttachmentService($this->clients, $this->resourceCache, $this->items, $this->e2ee), $this->userConfig, $this->e2ee, $this->timeZone());
	}

	private function timeZone(): IDateTimeZone {
		$timeZone = $this->createMock(IDateTimeZone::class);
		$timeZone->method('getTimeZone')->willReturn(new \DateTimeZone('Asia/Tokyo'));
		return $timeZone;
	}

	private function assertNoStore(JSONResponse $response): void {
		$this->assertSame('no-store', $response->getHeaders()['Cache-Control'] ?? null);
	}

	// ---------------------------------------------------------------- state and settings

	public function testStateSummarisesTheLocalCopy(): void {
		$this->credentials->save(self::USER, 'https://joplin.example.com', 'alice@example.com', 'secret');
		$this->items->method('countByType')->willReturn([ItemParser::TYPE_FOLDER => 3, ItemParser::TYPE_TAG => 2, ItemParser::TYPE_RESOURCE => 7]);
		$this->items->method('noteCounts')->willReturn(['notes' => 40, 'trash' => 4, 'conflicts' => 1]);
		$response = $this->controller()->state();
		$data = $response->getData();
		$this->assertTrue($data['configured']);
		$this->assertSame(['notes' => 40, 'trash' => 4, 'conflicts' => 1, 'folders' => 3, 'tags' => 2, 'resources' => 7], $data['counts']);
		$this->assertSame(['enabled' => false, 'unlocked' => false, 'pending' => 0], $data['e2ee']);
		$this->assertSame(4, $data['sync']['lastSuccess']);
		$this->assertNoStore($response);
	}

	public function testStateWithAnEmptyStore(): void {
		$this->items->method('countByType')->willReturn([]);
		$this->items->method('noteCounts')->willReturn(['notes' => 0, 'trash' => 0, 'conflicts' => 0]);
		$data = $this->controller()->state()->getData();
		$this->assertFalse($data['configured']);
		$this->assertSame(['sort' => 'updated', 'order' => '', 'showCompleted' => true, 'todosOnTop' => true, 'reminders' => false], $data['settings']);
		$this->assertSame(0, $data['counts']['folders']);
	}

	public function testSettingsAreStoredAndMergedWithTheStoredOnes(): void {
		$c = $this->controller();
		$c->saveSettings(['sort' => 'title', 'showCompleted' => false]);
		$response = $c->saveSettings(['order' => 'desc']);
		$this->assertSame(['sort' => 'title', 'order' => 'desc', 'showCompleted' => false, 'todosOnTop' => true, 'reminders' => false], $response->getData()['settings']);
		$this->assertSame($response->getData()['settings'], json_decode($this->config['settings'], true));
		$this->assertNoStore($response);
	}

	public function testInvalidSettingsFallBackToTheDefaultsAndUnknownOnesAreIgnored(): void {
		$response = $this->controller()->saveSettings(['sort' => 'random', 'order' => 'sideways', 'todosOnTop' => 0, 'evil' => 'x', 'showCompleted' => 'yes']);
		$this->assertSame(['sort' => 'updated', 'order' => '', 'showCompleted' => true, 'todosOnTop' => false, 'reminders' => false], $response->getData()['settings']);
		$this->assertArrayNotHasKey('evil', json_decode($this->config['settings'], true));
	}

	public function testCorruptStoredSettingsAreReplacedByDefaults(): void {
		$this->config['settings'] = 'not json';
		$this->items->method('countByType')->willReturn([]);
		$this->items->method('noteCounts')->willReturn(['notes' => 0, 'trash' => 0, 'conflicts' => 0]);
		$this->assertSame('updated', $this->controller()->state()->getData()['settings']['sort']);
	}

	// ---------------------------------------------------------------- sync

	public function testSyncNeedsAConnection(): void {
		$this->sync->expects($this->never())->method('sync');
		$response = $this->controller()->runSync();
		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
	}

	public function testSyncRunsForAtMostTwentySecondsAndReturnsTheState(): void {
		$this->credentials->save(self::USER, 'https://joplin.example.com', 'alice@example.com', 'secret');
		$this->items->method('countByType')->willReturn([]);
		$this->items->method('noteCounts')->willReturn(['notes' => 1, 'trash' => 0, 'conflicts' => 0]);
		$this->sync->expects($this->once())->method('sync')->with(self::USER, 20)->willReturn(['done' => true, 'changed' => 3, 'error' => '', 'busy' => false]);
		$response = $this->controller()->runSync();
		$data = $response->getData();
		$this->assertSame(['done' => true, 'changed' => 3, 'error' => '', 'busy' => false], $data['result']);
		$this->assertSame(1, $data['counts']['notes']);
		$this->assertNoStore($response);
	}

	public function testResetSyncClearsTheSyncState(): void {
		$this->items->method('countByType')->willReturn([]);
		$this->items->method('noteCounts')->willReturn(['notes' => 0, 'trash' => 0, 'conflicts' => 0]);
		$this->sync->expects($this->once())->method('reset')->with(self::USER);
		$this->assertArrayHasKey('sync', $this->controller()->resetSync()->getData());
	}

	// ---------------------------------------------------------------- lists

	public function testFoldersReturnsAllFourLists(): void {
		$this->items->method('folders')->willReturn([['id' => 'f1', 'parentId' => '', 'title' => 'Work']]);
		$this->items->method('tags')->willReturn([['id' => 't1', 'title' => 'x']]);
		$this->items->method('allTags')->willReturn([['id' => 't1', 'title' => 'x'], ['id' => 't2', 'title' => 'y']]);
		$this->items->method('trashedFolders')->willReturn([['id' => 'f9']]);
		$response = $this->controller()->folders();
		$this->assertSame(['folders', 'tags', 'allTags', 'trashedFolders'], array_keys($response->getData()));
		$this->assertCount(2, $response->getData()['allTags']);
		$this->assertNoStore($response);
	}

	/** Lets the repository report what it was asked for. */
	private function listing(): void {
		$this->items->method('notes')->willReturnCallback(function (string $userId, array $filter, int $limit = 1000, ?bool &$truncated = null) {
			$this->asked = ['user' => $userId, 'filter' => $filter, 'limit' => $limit];
			$truncated = $this->truncated;
			return [['id' => self::NOTE, 'title' => 'A note']];
		});
	}

	public function testDefaultListing(): void {
		$this->listing();
		$response = $this->controller()->notes();
		$this->assertSame(['notes' => [['id' => self::NOTE, 'title' => 'A note']], 'truncated' => false, 'words' => []], $response->getData());
		$this->assertTrue($this->asked['filter']['search']->isEmpty());
		unset($this->asked['filter']['search']);
		$this->assertSame([
			'folderIds' => [], 'tagId' => '', 'view' => 'notes', 'sort' => 'updated',
			'showCompleted' => true, 'todosOnTop' => false,
		], $this->asked['filter']);
		$this->assertSame(1000, $this->asked['limit']);
		$this->assertSame(self::USER, $this->asked['user']);
		$this->assertNoStore($response);
	}

	public function testTheTruncatedFlagIsPassedOn(): void {
		$this->listing();
		$this->truncated = true;
		$this->assertTrue($this->controller()->notes()->getData()['truncated']);
	}

	public function testNotebookTagQueryAndOptions(): void {
		$this->listing();
		$this->controller()->notes(folder: 'f1', tag: 't1', q: 'hut', view: 'trash', sort: 'title', order: 'desc', completed: false, todosOnTop: true);
		$this->assertSame(['f1'], $this->asked['filter']['folderIds']);
		$this->assertSame('t1', $this->asked['filter']['tagId']);
		$this->assertSame(['hut'], $this->asked['filter']['search']->words());
		$this->assertSame('trash', $this->asked['filter']['view']);
		$this->assertSame('title', $this->asked['filter']['sort']);
		$this->assertTrue($this->asked['filter']['desc']);
		$this->assertFalse($this->asked['filter']['showCompleted']);
		$this->assertTrue($this->asked['filter']['todosOnTop']);
	}

	public function testAscendingAndDefaultOrder(): void {
		$this->listing();
		$this->controller()->notes(order: 'asc');
		$this->assertFalse($this->asked['filter']['desc']);
		$this->controller()->notes(order: 'sideways');
		$this->assertArrayNotHasKey('desc', $this->asked['filter'], 'the default of the sort field');
	}

	public function testUnknownViewAndSortFallBack(): void {
		$this->listing();
		$this->controller()->notes(view: 'secret', sort: 'id; DROP TABLE');
		$this->assertSame('notes', $this->asked['filter']['view']);
		$this->assertSame('updated', $this->asked['filter']['sort']);
	}

	public function testTheSearchTextIsCutAtFiveHundredCharacters(): void {
		$this->listing();
		$this->controller()->notes(q: str_repeat('ä', 600));
		$this->assertSame(500, mb_strlen($this->asked['filter']['search']->words()[0]));
	}

	public function testSearchFiltersUseTheTimeZoneOfTheUserAndReturnTheWordsToMark(): void {
		$this->listing();
		$words = $this->controller()->notes(q: 'created:20261224 title:hut "a b" -no')->getData()['words'];
		$this->assertSame(['hut', 'a b'], $words);
		$this->assertSame(strtotime('2026-12-23 15:00 UTC') * 1000, $this->asked['filter']['search']->terms[0]['value'], 'midnight in Tokyo');
	}

	public function testSearchingForCompletedTodosFindsThemAlsoWhenTheyAreHidden(): void {
		$this->listing();
		$this->controller()->notes(q: 'hut', completed: false);
		$this->assertFalse($this->asked['filter']['showCompleted']);
		$this->controller()->notes(q: 'iscompleted:1', completed: false);
		$this->assertTrue($this->asked['filter']['showCompleted']);
	}

	public static function limits(): array {
		return [
			'none' => [null, 1000],
			'small' => ['50', 50],
			'more' => ['3000', 3000],
			'too many' => ['50000', 20000],
			'zero' => ['0', 1],
			'negative' => ['-3', 1],
			'text' => ['lots', 1],
		];
	}

	#[DataProvider('limits')]
	public function testTheLimitStaysInRange(mixed $param, int $expected): void {
		$this->listing();
		$this->limitParam = $param;
		$this->controller()->notes();
		$this->assertSame($expected, $this->asked['limit']);
	}

	public function testSubNotebooksAreIncludedAtAnyDepthAndCyclesAreHarmless(): void {
		$this->listing();
		$this->items->method('folders')->willReturn([
			['id' => 'root', 'parentId' => ''],
			['id' => 'a', 'parentId' => 'root'],
			['id' => 'b', 'parentId' => 'a'],
			['id' => 'c', 'parentId' => 'b'],
			['id' => 'other', 'parentId' => ''],
			['id' => 'loop1', 'parentId' => 'loop2'],
			['id' => 'loop2', 'parentId' => 'loop1'],
		]);
		$this->controller()->notes(folder: 'root', sub: true);
		$this->assertSame(['root', 'a', 'b', 'c'], $this->asked['filter']['folderIds']);
		$this->controller()->notes(folder: 'loop1', sub: true);
		$this->assertSame(['loop1', 'loop2'], $this->asked['filter']['folderIds']);
		$this->controller()->notes(folder: 'root', sub: false);
		$this->assertSame(['root'], $this->asked['filter']['folderIds']);
	}

	// ---------------------------------------------------------------- one note

	public function testANoteIsReturnedOrNotFound(): void {
		$this->items->method('note')->willReturnCallback(fn ($u, $id) => $id === self::NOTE ? ['id' => $id, 'title' => 'Hello'] : null);
		$found = $this->controller()->note(self::NOTE);
		$this->assertSame(['note' => ['id' => self::NOTE, 'title' => 'Hello']], $found->getData());
		$this->assertNoStore($found);
		$missing = $this->controller()->note('c0000000000000000000000000000003');
		$this->assertSame(Http::STATUS_NOT_FOUND, $missing->getStatus());
	}

	public function testRevisionsOfANote(): void {
		$this->items->method('revisions')->with(self::USER, self::NOTE)->willReturn([['id' => 'r1'], ['id' => 'r2']]);
		$response = $this->controller()->revisions(self::NOTE);
		$this->assertSame(['revisions' => [['id' => 'r1'], ['id' => 'r2']]], $response->getData());
		$this->assertNoStore($response);
	}

	public function testIdsInTheRoutesAreHexOnly(): void {
		foreach (['note', 'revisions', 'resource'] as $method) {
			$route = null;
			foreach ((new ReflectionMethod(NotesController::class, $method))->getAttributes(\OCP\AppFramework\Http\Attribute\FrontpageRoute::class) as $attribute) {
				$route = $attribute->newInstance();
			}
			$this->assertSame(['id' => '[a-f0-9]{32}'], $route->getRequirements(), $method);
		}
	}

	// ---------------------------------------------------------------- attachments

	/** @param array<string, mixed> $extra */
	private function resource(string $mime = 'image/png', string $title = 'photo', string $ext = 'png', array $extra = []): void {
		$this->rows[self::RES] = $extra + ['item_id' => self::RES, 'item_type' => ItemParser::TYPE_RESOURCE, 'mime' => $mime, 'title' => $title, 'file_extension' => $ext, 'meta' => '{}'];
	}

	private function fetch(bool $download = false): DataDisplayResponse|JSONResponse {
		return $this->controller()->resource(self::RES, $download);
	}

	public function testUnknownOrNonResourceItemsAreNotFound(): void {
		$this->assertSame(Http::STATUS_NOT_FOUND, $this->fetch()->getStatus());
		$this->resource(extra: ['item_type' => ItemParser::TYPE_NOTE]);
		$response = $this->fetch();
		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		$this->assertSame('Attachment not found', $response->getData()['error']);
	}

	public function testACachedImageIsShownInline(): void {
		$this->resource();
		$this->cache[self::RES] = 'PNGDATA';
		$this->target->expects($this->never())->method('getItemContent');
		$response = $this->fetch();
		$this->assertInstanceOf(DataDisplayResponse::class, $response);
		$this->assertSame('PNGDATA', $response->getData());
		$headers = $response->getHeaders();
		$this->assertSame('image/png', $headers['Content-Type']);
		$this->assertSame('nosniff', $headers['X-Content-Type-Options']);
		$this->assertSame('private, no-store', $headers['Cache-Control']);
		$this->assertStringStartsWith('inline; filename="photo.png"', $headers['Content-Disposition']);
	}

	public function testDownloadForcesAnAttachment(): void {
		$this->resource();
		$this->cache[self::RES] = 'x';
		$this->assertStringStartsWith('attachment;', $this->fetch(true)->getHeaders()['Content-Disposition']);
	}

	public static function mimeTypes(): array {
		return [
			'png' => ['image/png', 'image/png', true],
			'jpeg' => ['image/jpeg', 'image/jpeg', true],
			'pdf' => ['application/pdf', 'application/pdf', true],
			'audio' => ['audio/mpeg', 'audio/mpeg', true],
			'video' => ['video/mp4', 'video/mp4', true],
			'svg keeps its type for <img> but is downloaded' => ['image/svg+xml', 'image/svg+xml', false],
			'html is never served as html' => ['text/html', 'application/octet-stream', false],
			'javascript' => ['application/javascript', 'application/octet-stream', false],
			'xml' => ['application/xml', 'application/octet-stream', false],
			'with parameters' => ['text/html; charset=utf-8', 'application/octet-stream', false],
			'header injection' => ["image/png\r\nX-Evil: 1", 'application/octet-stream', false],
			'empty' => ['', 'application/octet-stream', false],
		];
	}

	#[DataProvider('mimeTypes')]
	public function testOnlySafeTypesAreShownInline(string $mime, string $sent, bool $inline): void {
		$this->resource($mime);
		$this->cache[self::RES] = 'x';
		$headers = $this->fetch()->getHeaders();
		$this->assertSame($sent, $headers['Content-Type']);
		$this->assertSame($inline ? 'inline' : 'attachment', strtok($headers['Content-Disposition'], ';'));
	}

	public static function names(): array {
		return [
			'plain' => ['photo', 'png', 'photo.png', 'photo.png'],
			'extension already there' => ['Photo.PNG', 'png', 'Photo.PNG', 'Photo.PNG'],
			'no title' => ['', 'png', self::RES . '.png', self::RES . '.png'],
			'path and quotes' => ['../etc/pass"wd', 'txt', '.._etc_pass_wd.txt', '.._etc_pass_wd.txt'],
			'bad extension is dropped' => ['doc', 'p/ng', 'doc', 'doc'],
			'long extension is dropped' => ['doc', 'abcdefghijk', 'doc', 'doc'],
			'umlaut (one _ per byte in the ASCII fallback)' => ['Übung', 'pdf', 'Übung.pdf', '__bung.pdf'],
			'control characters' => ["a\r\nb\x00c", 'png', 'a_b_c.png', 'a_b_c.png'],
		];
	}

	#[DataProvider('names')]
	public function testTheDownloadNameIsSafe(string $title, string $ext, string $name, string $asciiName): void {
		$this->resource('application/pdf', $title, $ext);
		$this->cache[self::RES] = 'x';
		$disposition = $this->fetch()->getHeaders()['Content-Disposition'];
		$this->assertStringContainsString('filename="' . $asciiName . '"', $disposition);
		$this->assertStringContainsString("filename*=UTF-8''" . rawurlencode($name), $disposition);
		$this->assertDoesNotMatchRegularExpression('/[\r\n]/', $disposition);
	}

	public function testTheExtensionFromTheMetadataIsUsedWithoutAColumnValue(): void {
		$this->resource('image/png', 'scan', '', ['meta' => json_encode(['file_extension' => 'jpg'])]);
		$this->cache[self::RES] = 'x';
		$this->assertStringContainsString('filename="scan.jpg"', $this->fetch()->getHeaders()['Content-Disposition']);
	}

	public function testAMissingAttachmentIsFetchedFromTheTargetAndCached(): void {
		$this->resource();
		$this->target->expects($this->once())->method('getItemContent')->with('.resource/' . self::RES)->willReturn('FROM-TARGET');
		$response = $this->fetch();
		$this->assertSame('FROM-TARGET', $response->getData());
		$this->assertSame('FROM-TARGET', $this->cache[self::RES], 'kept for the next request');
	}

	public function testAnAttachmentThatIsNotOnTheTargetIsNotFoundAndNotCached(): void {
		$this->resource();
		$this->target->method('getItemContent')->willReturn(null);
		$response = $this->fetch();
		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		$this->assertStringContainsString('not found on Joplin Server', $response->getData()['error']);
		$this->assertSame([], $this->cache);
	}

	public function testATargetThatCannotBeReachedIsABadGateway(): void {
		$this->resource();
		$this->target->method('getItemContent')->willThrowException(new JoplinServerException('Cannot reach Joplin Server: timeout'));
		$response = $this->fetch();
		$this->assertSame(Http::STATUS_BAD_GATEWAY, $response->getStatus());
		$this->assertStringContainsString('timeout', $response->getData()['error']);
	}

	public function testAnEncryptedAttachmentIsDecrypted(): void {
		$this->resource('image/png', 'photo', 'png', ['meta' => json_encode(['encryption_blob_encrypted' => 1])]);
		$this->cache[self::RES] = 'CIPHERTEXT';
		$this->e2ee->expects($this->once())->method('decryptFile')->with(self::USER, 'CIPHERTEXT')->willReturn('PLAIN');
		$this->assertSame('PLAIN', $this->fetch()->getData());
		$this->assertSame('CIPHERTEXT', $this->cache[self::RES], 'the cache keeps the encrypted blob');
	}

	public function testAnEncryptedAttachmentWhileLockedIsLocked(): void {
		$this->resource('image/png', 'photo', 'png', ['meta' => json_encode(['encryption_blob_encrypted' => 1])]);
		$this->cache[self::RES] = 'CIPHERTEXT';
		$this->e2ee->method('decryptFile')->willThrowException(new JoplinCryptoException('Locked', 'locked'));
		$response = $this->fetch();
		$this->assertSame(Http::STATUS_LOCKED, $response->getStatus());
		$this->assertStringContainsString('Unlock your notes first', $response->getData()['error']);
	}

	// ---------------------------------------------------------------- protection

	public function testEveryRouteIsForLoggedInUsersAndOnlyTheAttachmentSkipsCsrf(): void {
		$names = ['state', 'saveSettings', 'runSync', 'resetSync', 'folders', 'notes', 'note', 'revisions', 'resource'];
		foreach ($names as $name) {
			$attributes = array_map(fn ($a) => $a->getName(), (new ReflectionMethod(NotesController::class, $name))->getAttributes());
			$this->assertContains(\OCP\AppFramework\Http\Attribute\NoAdminRequired::class, $attributes, $name);
			$this->assertSame($name === 'resource', in_array(\OCP\AppFramework\Http\Attribute\NoCSRFRequired::class, $attributes, true), $name);
		}
	}

	public function testNotLoggedInIsAnError(): void {
		$c = new NotesController($this->createMock(IRequest::class), $this->session(false), $this->items, $this->sync, $this->credentials, new AttachmentService($this->clients, $this->resourceCache, $this->items, $this->e2ee), $this->userConfig, $this->e2ee, $this->timeZone());
		$this->expectException(\RuntimeException::class);
		$c->folders();
	}
}
