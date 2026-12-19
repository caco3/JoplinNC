<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Tests\Unit;

use OCA\JoplinNC\BackgroundJob\SyncJob;
use OCA\JoplinNC\Controller\AdminController;
use OCA\JoplinNC\Listener\UserDeletedListener;
use OCA\JoplinNC\Migration\Uninstall;
use OCA\JoplinNC\Service\AppSettings;
use OCA\JoplinNC\Service\SyncService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Config\IUserConfig;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\IAppData;
use OCP\Files\SimpleFS\ISimpleFolder;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\IRequest;
use OCP\IUser;
use OCP\Migration\IOutput;
use OCP\User\Events\UserDeletedEvent;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/** Background sync, admin settings, uninstalling and deleted users. */
class AppLifecycleTest extends TestCase {
	private function settings(int $interval = 5): AppSettings {
		$settings = $this->createMock(AppSettings::class);
		$settings->method('syncInterval')->willReturn($interval);
		return $settings;
	}

	private function runJob(SyncJob $job): void {
		(new \ReflectionMethod($job, 'run'))->invoke($job, null);
	}

	public function testBackgroundJobSyncsEveryConnectedUserAndSurvivesFailures(): void {
		$config = $this->createMock(IUserConfig::class);
		$config->method('getValuesByUsers')->willReturn(['alice' => 'https://a.example', 'bob' => '', 'carol' => 'https://c.example', 'dave' => 'https://d.example']);
		$synced = [];
		$sync = $this->createMock(SyncService::class);
		$sync->method('sync')->willReturnCallback(function (string $user, ?float $max) use (&$synced) {
			$synced[] = [$user, $max];
			if ($user === 'carol') {
				throw new \RuntimeException('broken data');
			}
			return ['done' => true, 'changed' => 0, 'error' => $user === 'dave' ? 'offline' : '', 'busy' => false];
		});
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('error')->with($this->stringContains('carol'));
		$logger->expects($this->once())->method('info')->with($this->stringContains('offline'));

		$job = new SyncJob($this->createMock(ITimeFactory::class), $sync, $config, $logger, $this->settings(15));
		$this->runJob($job);

		$this->assertSame([['alice', 240.0], ['carol', 240.0], ['dave', 240.0]], $synced);
		$this->assertSame(15 * 60, $job->getInterval());
	}

	public function testAdminSettingsAreValidated(): void {
		$settings = $this->createMock(AppSettings::class);
		$settings->method('toArray')->willReturn(['drawioUrl' => 'https://embed.diagrams.net/', 'syncInterval' => 10]);
		$settings->expects($this->once())->method('setSyncInterval')->with(10);
		$settings->method('setDrawioUrl')->willReturnCallback(function (string $url) {
			if (!str_starts_with($url, 'https://')) {
				throw new \InvalidArgumentException('The draw.io address must start with https://');
			}
		});
		$controller = new AdminController($this->createMock(IRequest::class), $settings);

		$ok = $controller->save('https://embed.diagrams.net/', 10);
		$this->assertSame(200, $ok->getStatus());
		$this->assertSame(10, $ok->getData()['settings']['syncInterval']);

		$bad = $controller->save('http://insecure.example/');
		$this->assertSame(400, $bad->getStatus());
		$this->assertStringContainsString('https://', $bad->getData()['error']);
	}

	public function testUninstallDeletesEverythingStoredLocally(): void {
		$qb = $this->createMock(IQueryBuilder::class);
		$qb->expects($this->once())->method('delete')->with('joplinnc_items')->willReturnSelf();
		$qb->expects($this->once())->method('executeStatement')->willReturn(3);
		$db = $this->createMock(IDBConnection::class);
		$db->method('tableExists')->willReturn(true);
		$db->method('getQueryBuilder')->willReturn($qb);
		$folders = [$this->createMock(ISimpleFolder::class), $this->createMock(ISimpleFolder::class)];
		foreach ($folders as $folder) {
			$folder->expects($this->once())->method('delete');
		}
		$appData = $this->createMock(IAppData::class);
		$appData->method('getDirectoryListing')->willReturn($folders);
		$userConfig = $this->createMock(IUserConfig::class);
		$userConfig->expects($this->once())->method('deleteApp')->with('joplinnc');
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->expects($this->once())->method('deleteApp')->with('joplinnc');

		$step = new Uninstall($db, $userConfig, $appConfig, $appData);
		$step->run($this->createMock(IOutput::class));
		$this->assertNotSame('', $step->getName());
	}

	public function testUninstallWithoutTable(): void {
		$db = $this->createMock(IDBConnection::class);
		$db->method('tableExists')->willReturn(false);
		$db->expects($this->never())->method('getQueryBuilder');
		$appData = $this->createMock(IAppData::class);
		$appData->method('getDirectoryListing')->willReturn([]);
		(new Uninstall($db, $this->createMock(IUserConfig::class), $this->createMock(IAppConfig::class), $appData))->run($this->createMock(IOutput::class));
		$this->addToAssertionCount(1);
	}

	public function testDeletedUserLosesTheLocalCopy(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$sync = $this->createMock(SyncService::class);
		$sync->expects($this->once())->method('reset')->with('alice');
		(new UserDeletedListener($sync))->handle(new UserDeletedEvent($user));
	}
}
