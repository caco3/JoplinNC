<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Tests\Unit\BackgroundJob;

use OCA\JoplinNC\BackgroundJob\ReminderJob;
use OCA\JoplinNC\Service\ReminderService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Config\IUserConfig;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ReminderJobTest extends TestCase {
	public function testEveryConnectedUserIsRemindedAndOneFailureDoesNotStopTheOthers(): void {
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(1_800_000_000);
		$config = $this->createMock(IUserConfig::class);
		$config->method('getValuesByUsers')->with('joplinnc', 'server_url')->willReturn(['alice' => 'https://a.example', 'bob' => '', 123 => '/Joplin']);
		$seen = [];
		$reminders = $this->createMock(ReminderService::class);
		$reminders->method('remind')->willReturnCallback(function (string $user, int $now) use (&$seen) {
			$seen[] = [$user, $now];
			if ($user === 'alice') {
				throw new \RuntimeException('database gone');
			}
		});
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('error')->with($this->stringContains('alice'));
		$job = new ReminderJob($time, $reminders, $config, $logger);
		$this->assertTrue($job->isTimeSensitive());
		(new \ReflectionMethod($job, 'run'))->invoke($job, null);
		$this->assertSame([['alice', 1_800_000_000_000], ['123', 1_800_000_000_000]], $seen);
	}
}
