<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Tests\Unit;

use OCA\JoplinNC\Db\ItemRepository;
use OCA\JoplinNC\Notification\Notifier;
use OCA\JoplinNC\Service\E2eeSession;
use OCA\JoplinNC\Service\ItemParser;
use OCA\JoplinNC\Service\ItemSerializer;
use OCA\JoplinNC\Service\ReminderService;
use OCA\JoplinNC\Tests\Unit\Db\FakeDatabase;
use OCP\Config\IUserConfig;
use OCP\IL10N;
use OCP\ISession;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use OCP\Notification\AlreadyProcessedException;
use OCP\Notification\IManager;
use OCP\Notification\INotification;
use OCP\Notification\UnknownNotificationException;
use PHPUnit\Framework\TestCase;

/** Notifications for due to-dos: which ones are sent, once each, and what they say. */
class ReminderTest extends TestCase {
	private const USER = 'alice';
	private const NOW = 1_800_000_000_000;
	private const MINUTE = 60_000;

	private ItemRepository $items;
	/** @var array<string, string> */
	private array $config = [];
	/** @var list<array<string, mixed>> */
	private array $sent = [];
	private ReminderService $reminders;
	private bool $broken = false;

	protected function setUp(): void {
		$db = new FakeDatabase(fn (string $class) => $this->createMock($class));
		$this->items = new ItemRepository($db->connection(), new E2eeSession($this->createMock(ISession::class), $this->createMock(IUserSession::class)));
		$config = $this->createMock(IUserConfig::class);
		$config->method('getValueString')->willReturnCallback(fn (string $user, string $app, string $key, string $default = '') => $this->config["$user/$key"] ?? $default);
		$config->method('setValueString')->willReturnCallback(function (string $user, string $app, string $key, string $value) {
			$this->config["$user/$key"] = $value;
			return true;
		});
		$config->method('deleteUserConfig')->willReturnCallback(function (string $user, string $app, string $key) {
			unset($this->config["$user/$key"]);
		});
		$manager = $this->createMock(IManager::class);
		$manager->method('createNotification')->willReturnCallback(function () {
			$data = [];
			return $this->notification($data);
		});
		$manager->method('notify')->willReturnCallback(function (INotification $notification) {
			if ($this->broken) {
				throw new \RuntimeException('database gone');
			}
			$this->sent[] = ['user' => $notification->getUser(), 'id' => $notification->getObjectId(), 'time' => $notification->getDateTime()->getTimestamp()] + $notification->getSubjectParameters();
		});
		$this->reminders = new ReminderService($this->items, $config, $manager);
	}

	/** A notification that remembers what was set. @param array<string, mixed> $data */
	private function notification(array $data): INotification {
		$mock = $this->createMock(INotification::class);
		foreach (['App', 'User', 'DateTime', 'ParsedSubject', 'Link', 'Icon'] as $name) {
			$mock->method('set' . $name)->willReturnCallback(function ($value) use (&$data, $name, $mock) {
				$data[$name] = $value;
				return $mock;
			});
			$mock->method('get' . $name)->willReturnCallback(function () use (&$data, $name) {
				return $data[$name] ?? '';
			});
		}
		$mock->method('setObject')->willReturnCallback(function (string $type, string $id) use (&$data, $mock) {
			$data['id'] = $id;
			return $mock;
		});
		$mock->method('setSubject')->willReturnCallback(function (string $subject, array $parameters) use (&$data, $mock) {
			$data['subject'] = $subject;
			$data['parameters'] = $parameters;
			return $mock;
		});
		$mock->method('getObjectId')->willReturnCallback(function () use (&$data) {
			return $data['id'];
		});
		$mock->method('getSubject')->willReturnCallback(function () use (&$data) {
			return $data['subject'];
		});
		$mock->method('getSubjectParameters')->willReturnCallback(function () use (&$data) {
			return $data['parameters'];
		});
		return $mock;
	}

	private static function id(int $n): string {
		return str_pad((string)$n, 32, '0', STR_PAD_LEFT);
	}

	/** @param array<string, mixed> $props */
	private function todo(int $n, int $due, array $props = [], string $user = self::USER, int $e2ee = ItemRepository::PLAIN): string {
		$this->items->upsert($user, (new ItemSerializer())->newItem(ItemParser::TYPE_NOTE, $props + [
			'id' => self::id($n), 'title' => 'To-do ' . $n, 'body' => '', 'is_todo' => 1, 'todo_due' => $due,
		]), $e2ee);
		return self::id($n);
	}

	private function turnOn(int $since = self::NOW - 5 * self::MINUTE): void {
		$this->config['alice/settings'] = '{"reminders":true}';
		$this->reminders->remind(self::USER, $since);
	}

	private function sentIds(): array {
		return array_column($this->sent, 'id');
	}

	public function testNothingIsSentUnlessTurnedOn(): void {
		$this->todo(1, self::NOW - self::MINUTE);
		foreach (['', '{}', '{"reminders":false}', 'broken'] as $settings) {
			$this->config['alice/settings'] = $settings;
			$this->reminders->remind(self::USER, self::NOW - 5 * self::MINUTE);
			$this->reminders->remind(self::USER, self::NOW);
		}
		$this->assertSame([], $this->sent);
		$this->assertArrayNotHasKey('alice/reminded_until', $this->config);
	}

	public function testATodoIsReportedOnceWhenItBecomesDue(): void {
		$id = $this->todo(1, self::NOW);
		$this->turnOn();
		$this->reminders->remind(self::USER, self::NOW - 1);
		$this->assertSame([], $this->sent);
		$this->reminders->remind(self::USER, self::NOW);
		$this->reminders->remind(self::USER, self::NOW + self::MINUTE);
		$this->assertSame([['user' => 'alice', 'id' => $id, 'time' => intdiv(self::NOW, 1000), 'due' => self::NOW]], $this->sent);
	}

	public function testTurningOnReportsNothingThatWasDueBefore(): void {
		$this->todo(1, self::NOW - self::MINUTE);
		$this->turnOn(self::NOW);
		$this->reminders->remind(self::USER, self::NOW + self::MINUTE);
		$this->assertSame([], $this->sent);
	}

	public function testTurningOffAndOnAgainStartsAnew(): void {
		$this->turnOn(self::NOW - 10 * self::MINUTE);
		$this->config['alice/settings'] = '{"reminders":false}';
		$this->reminders->remind(self::USER, self::NOW - 9 * self::MINUTE);
		$this->assertArrayNotHasKey('alice/reminded_until', $this->config);
		$this->todo(1, self::NOW - 5 * self::MINUTE);
		$this->turnOn(self::NOW);
		$this->reminders->remind(self::USER, self::NOW + self::MINUTE);
		$this->assertSame([], $this->sent);
	}

	public function testOnlyOpenTodosOfThatUser(): void {
		$due = self::NOW - self::MINUTE;
		$this->todo(1, $due, ['todo_completed' => self::NOW - 2 * self::MINUTE]);
		$this->todo(2, $due, ['deleted_time' => self::NOW - 2 * self::MINUTE]);
		$this->todo(3, $due, ['is_conflict' => 1]);
		$this->todo(4, $due, ['is_todo' => 0]);
		$this->todo(5, 0);
		$this->todo(6, $due, [], 'bob');
		$id = $this->todo(7, $due);
		$this->turnOn();
		$this->reminders->remind(self::USER, self::NOW);
		$this->assertSame([$id], $this->sentIds());
	}

	public function testAfterABreakTheOldestAreLeftOutAndTheNumberIsLimited(): void {
		$day = 24 * 60 * self::MINUTE;
		$this->turnOn(self::NOW - 30 * $day);
		$this->todo(1, self::NOW - 8 * $day);
		for ($n = 2; $n < 40; $n++) {
			$this->todo($n, self::NOW - 6 * $day + $n);
		}
		$this->reminders->remind(self::USER, self::NOW);
		$this->assertSame(array_map(self::id(...), range(2, 21)), $this->sentIds());

		$this->reminders->remind(self::USER, self::NOW + self::MINUTE);
		$this->reminders->remind(self::USER, self::NOW + 2 * self::MINUTE);
		$this->assertSame(array_map(self::id(...), range(2, 39)), $this->sentIds(), 'the others with the next runs, each once');
	}

	public function testManyTodosDueAtOnce(): void {
		foreach (range(1, 15) as $n) {
			$this->todo($n, self::NOW - self::MINUTE);
		}
		foreach (range(16, 30) as $n) {
			$this->todo($n, self::NOW);
		}
		$this->turnOn();
		$this->reminders->remind(self::USER, self::NOW);
		$this->assertCount(15, $this->sent, 'those due at the same time stay together');
		$this->reminders->remind(self::USER, self::NOW);
		$this->reminders->remind(self::USER, self::NOW + self::MINUTE);
		$this->assertEqualsCanonicalizing(array_map(self::id(...), range(1, 30)), $this->sentIds());
	}

	public function testAFailureIsNotRepeatedForever(): void {
		$this->todo(1, self::NOW - self::MINUTE);
		$this->turnOn();
		$this->broken = true;
		try {
			$this->reminders->remind(self::USER, self::NOW);
			$this->fail('expected an exception');
		} catch (\RuntimeException) {
		}
		$this->broken = false;
		$this->reminders->remind(self::USER, self::NOW + self::MINUTE);
		$this->assertSame([], $this->sent);
	}

	private function notifier(?ItemRepository $items = null): Notifier {
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(fn (string $text, $parameters = []) => vsprintf($text, $parameters));
		$factory = $this->createMock(IFactory::class);
		$factory->method('get')->willReturn($l10n);
		$url = $this->createMock(IURLGenerator::class);
		$url->method('linkToRouteAbsolute')->willReturn('https://cloud.example/apps/joplinnc/');
		$url->method('imagePath')->willReturnCallback(fn (string $app, string $file) => "/apps/$app/img/$file");
		$url->method('getAbsoluteURL')->willReturnCallback(fn (string $path) => 'https://cloud.example' . $path);
		return new Notifier($factory, $url, $items ?? $this->items);
	}

	private function reminder(string $id, int $due = self::NOW): INotification {
		return $this->notification(['App' => 'joplinnc', 'User' => self::USER, 'subject' => 'due', 'parameters' => ['due' => $due], 'id' => $id]);
	}

	public function testTheTextHasTheCurrentTitleAndALink(): void {
		$id = $this->todo(1, self::NOW, ['title' => 'Call 100% of them']);
		$shown = $this->notifier()->prepare($this->reminder($id), 'en');
		$this->assertSame('Due: Call 100% of them', $shown->getParsedSubject());
		$this->assertSame('https://cloud.example/apps/joplinnc/#/all/note/' . $id, $shown->getLink());
		$this->assertSame('https://cloud.example/apps/joplinnc/img/app-dark.svg', $shown->getIcon());
		$this->assertFileExists(__DIR__ . '/../../img/app-dark.svg');
	}

	public function testATodoWithoutTitle(): void {
		$this->assertSame('A to-do is due', $this->notifier()->prepare($this->reminder($this->todo(1, self::NOW, ['title' => ' '])), 'en')->getParsedSubject());
	}

	public function testTheTitleOfALockedEncryptedNoteIsNotShown(): void {
		$items = $this->createMock(ItemRepository::class);
		$items->method('find')->willReturn(['item_id' => self::id(1), 'is_todo' => 1, 'todo_completed' => 0, 'deleted_time' => 0, 'todo_due' => self::NOW, 'e2ee' => ItemRepository::SEALED, 'title' => 'sealed']);
		$items->method('field')->willReturn('');
		$this->assertSame('A to-do is due', $this->notifier($items)->prepare($this->reminder(self::id(1)), 'en')->getParsedSubject());
	}

	/** Such an item is stored without its properties until the notes are unlocked. */
	public function testAReminderStaysWhenTheNoteWasChangedElsewhereAndIsStillEncrypted(): void {
		$id = $this->todo(1, 0, ['title' => '', 'is_todo' => 0], e2ee: ItemRepository::PENDING);
		$this->assertSame('A to-do is due', $this->notifier()->prepare($this->reminder($id), 'en')->getParsedSubject());
	}

	/** @return array<string, array{array<string, mixed>|null}> */
	public static function settled(): array {
		return [
			'completed' => [['todo_completed' => 5]],
			'in the trash' => [['deleted_time' => 5]],
			'another due date' => [['todo_due' => self::NOW + 1]],
			'no to-do any more' => [['is_todo' => 0]],
			'gone' => [null],
		];
	}

	/** @param array<string, mixed>|null $props */
	#[\PHPUnit\Framework\Attributes\DataProvider('settled')]
	public function testSettledRemindersDisappear(?array $props): void {
		if ($props !== null) {
			$this->todo(1, self::NOW, $props);
		}
		$this->expectException(AlreadyProcessedException::class);
		$this->notifier()->prepare($this->reminder(self::id(1)), 'en');
	}

	public function testOtherNotificationsAreLeftAlone(): void {
		$other = $this->notification(['App' => 'files', 'User' => self::USER, 'subject' => 'due', 'parameters' => [], 'id' => '1']);
		$this->expectException(UnknownNotificationException::class);
		$this->notifier()->prepare($other, 'en');
	}
}
