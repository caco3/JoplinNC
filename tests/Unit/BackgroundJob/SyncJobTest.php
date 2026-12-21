<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Tests\Unit\BackgroundJob;

use OCA\JoplinNC\BackgroundJob\SyncJob;
use OCA\JoplinNC\Service\AppSettings;
use OCA\JoplinNC\Service\SyncService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Config\IUserConfig;
use OCP\IAppConfig;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class SyncJobTest extends TestCase {
	private SyncService&MockObject $sync;
	private IUserConfig&MockObject $userConfig;
	private LoggerInterface&MockObject $logger;

	protected function setUp(): void {
		$this->sync = $this->createMock(SyncService::class);
		$this->userConfig = $this->createMock(IUserConfig::class);
		$this->logger = $this->createMock(LoggerInterface::class);
	}

	private function job(int $configuredMinutes = 5): SyncJob {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueInt')->willReturn($configuredMinutes);
		return new SyncJob(
			$this->createMock(ITimeFactory::class),
			$this->sync,
			$this->userConfig,
			$this->logger,
			new AppSettings($appConfig),
		);
	}

	private function runJob(SyncJob $job): void {
		(new \ReflectionMethod($job, 'run'))->invoke($job, null);
	}

	/** @param array<mixed, mixed> $users */
	private function usersWithUrls(array $users): void {
		$this->userConfig->method('getValuesByUsers')->with('joplinnc', 'server_url')->willReturn($users);
	}

	private static function ok(): array {
		return ['error' => ''];
	}

	public function testIntervalComesFromTheAdminSettingInSeconds(): void {
		$this->assertSame(10 * 60, $this->job(10)->getInterval());
	}

	public function testIntervalIsClampedToTheAllowedRange(): void {
		$this->assertSame(AppSettings::MIN_SYNC_INTERVAL * 60, $this->job(0)->getInterval());
		$this->assertSame(AppSettings::MAX_SYNC_INTERVAL * 60, $this->job(100000)->getInterval());
	}

	public function testJobIsTimeSensitive(): void {
		$this->assertTrue($this->job()->isTimeSensitive());
	}

	public function testSyncsEveryConfiguredUserWithATimeBudget(): void {
		$this->usersWithUrls(['alice' => 'https://a.example', 'bob' => 'https://b.example']);
		$seen = [];
		$this->sync->method('sync')->willReturnCallback(function (string $user, $max) use (&$seen) {
			$seen[] = [$user, $max];
			return self::ok();
		});
		$this->runJob($this->job());
		$this->assertSame([['alice', 240.0], ['bob', 240.0]], $seen);
	}

	public function testUsersWithoutAServerAreSkipped(): void {
		$this->usersWithUrls(['alice' => '', 'bob' => null, 'carol' => 5, 'dave' => 'https://d.example']);
		$this->sync->expects($this->once())->method('sync')->with('dave', $this->anything())->willReturn(self::ok());
		$this->runJob($this->job());
	}

	public function testNumericUserIdsAreSyncedAsStrings(): void {
		// PHP turns numeric array keys into ints.
		$this->usersWithUrls([123 => 'https://a.example']);
		$this->sync->expects($this->once())->method('sync')->with('123', $this->anything())->willReturn(self::ok());
		$this->runJob($this->job());
	}

	public function testNothingToDoWithoutUsers(): void {
		$this->usersWithUrls([]);
		$this->sync->expects($this->never())->method('sync');
		$this->runJob($this->job());
	}

	public function testAnExceptionDoesNotStopTheOtherUsers(): void {
		$this->usersWithUrls(['alice' => 'https://a.example', 'bob' => 'https://b.example']);
		$seen = [];
		$this->sync->method('sync')->willReturnCallback(function (string $user) use (&$seen) {
			$seen[] = $user;
			if ($user === 'alice') {
				throw new \RuntimeException('database gone');
			}
			return self::ok();
		});
		$this->logger->expects($this->once())->method('error')
			->with($this->stringContains('alice'), $this->callback(fn (array $c) => $c['exception'] instanceof \RuntimeException));
		$this->runJob($this->job());
		$this->assertSame(['alice', 'bob'], $seen);
	}

	public function testASyncErrorIsLoggedAsInfoAndTheLoopContinues(): void {
		$this->usersWithUrls(['alice' => 'https://a.example', 'bob' => 'https://b.example']);
		$this->sync->expects($this->exactly(2))->method('sync')
			->willReturnOnConsecutiveCalls(['error' => 'Login failed'], self::ok());
		$this->logger->expects($this->once())->method('info')->with($this->stringContains('Login failed'));
		$this->logger->expects($this->never())->method('error');
		$this->runJob($this->job());
	}

	public function testSuccessfulSyncsAreNotLogged(): void {
		$this->usersWithUrls(['alice' => 'https://a.example']);
		$this->sync->method('sync')->willReturn(self::ok());
		$this->logger->expects($this->never())->method($this->anything());
		$this->runJob($this->job());
	}
}
