<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Tests\Unit;

use OCA\JoplinNC\Service\SearchQuery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Parsing a search with the filters of the Joplin apps. */
class SearchQueryTest extends TestCase {
	/** Friday, 25 December 2026, 15:00 in Berlin. */
	private static function parse(string $query): SearchQuery {
		return SearchQuery::parse($query, new \DateTimeImmutable('2026-12-25 15:00', new \DateTimeZone('Europe/Berlin')));
	}

	/** @return list<string> each term as "[-]name=value" */
	private static function terms(string $query): array {
		return array_map(fn ($term) => ($term['negated'] ? '-' : '') . $term['name'] . '=' . json_encode($term['value'], JSON_UNESCAPED_SLASHES), self::parse($query)->terms);
	}

	/** @return array<string, array{string, list<string>}> */
	public static function queries(): array {
		return [
			'words' => ['foo  bar', ['text="foo"', 'text="bar"']],
			'nothing' => ['  ', []],
			'phrase' => ['"foo bar" baz', ['text="foo bar"', 'text="baz"']],
			'a quote that is still open' => ['tag:"my tag', ['tag="my tag"']],
			'negated' => ['-foo -"a b" -tag:work', ['-text="foo"', '-text="a b"', '-tag="work"']],
			'title and body' => ['title:"hello world" -body:x', ['title="hello world"', '-body="x"']],
			'filter names ignore case' => ['Tag:Work TYPE:todo', ['tag="Work"', 'type=true']],
			'to-dos' => ['type:todo iscompleted:0', ['type=true', 'iscompleted=false']],
			'place' => ['latitude:-3.5 altitude:100', ['latitude=-3.5', 'altitude=100.0']],
			'colons in a value' => ['sourceurl:https://a.example/*', ['sourceurl="https://a.example/*"']],
			'unknown filter' => ['http://x.example foo:bar', ['text="http://x.example"', 'text="foo:bar"']],
			'invalid values' => ['due:soon type:x iscompleted:2 latitude:north', ['text="due:soon"', 'text="type:x"', 'text="iscompleted:2"', 'text="latitude:north"']],
			'cannot be negated' => ['-type:todo', ['-text="type:todo"']],
			'dashes' => ['- -- --help c-3', ['text="-"', 'text="--"', 'text="--help"', 'text="c-3"']],
			'wildcards at the ends of text' => ['*swim* * a*b', ['text="swim"', 'text="a*b"']],
			'basic search of Joplin' => ['/"- [ ]"', ['text="- [ ]"']],
		];
	}

	#[DataProvider('queries')]
	public function testQueries(string $query, array $terms): void {
		$this->assertSame(str_replace('100.0', '100', $terms), str_replace('100.0', '100', self::terms($query)));
	}

	/** @return array<string, array{string, string}> */
	public static function dates(): array {
		return [
			'day' => ['20261224', '2026-12-24 00:00'],
			'month' => ['202602', '2026-02-01 00:00'],
			'year' => ['2025', '2025-01-01 00:00'],
			'today' => ['day-0', '2026-12-25 00:00'],
			'yesterday' => ['day-1', '2026-12-24 00:00'],
			'tomorrow' => ['day+1', '2026-12-26 00:00'],
			'this week' => ['week-0', '2026-12-21 00:00'],
			'two months ago' => ['month-2', '2026-10-01 00:00'],
			'last year' => ['YEAR-1', '2025-01-01 00:00'],
			'daylight saving time' => ['20260701', '2026-07-01 00:00'],
		];
	}

	#[DataProvider('dates')]
	public function testDatesAreMeantInTheTimeZoneOfTheUser(string $value, string $expected): void {
		$term = self::parse('created:' . $value)->terms[0];
		$this->assertSame('created', $term['name']);
		$this->assertSame((new \DateTimeImmutable($expected, new \DateTimeZone('Europe/Berlin')))->getTimestamp() * 1000, $term['value']);
	}

	public function testDatesThatDoNotExistAreText(): void {
		$this->assertSame(['text="created:20261340"', 'text="created:day"', 'text="due:20260231"'], self::terms('created:20261340 created:day due:20260231'));
	}

	public function testAny(): void {
		$this->assertTrue(self::parse('any:1 a b')->any);
		$this->assertCount(2, self::parse('any:1 a b')->terms);
		$this->assertFalse(self::parse('any:0 a')->any);
		$this->assertTrue(self::parse('any:1')->isEmpty());
	}

	public function testWordsToMarkInANote(): void {
		$this->assertSame(['foo', 'a b', 'x', 'y', 'z'], self::parse('foo "a b" title:x y*z -no tag:work -title:not foo')->words());
	}

	public function testMatching(): void {
		$this->assertTrue(SearchQuery::matches('ÜBER', 'Darüber hinaus'));
		$this->assertTrue(SearchQuery::matches('a*c', "A\nb\nC"));
		$this->assertFalse(SearchQuery::matches('a.c', 'abc'));
		$this->assertTrue(SearchQuery::matches('work*', 'Workshop', true));
		$this->assertFalse(SearchQuery::matches('work', 'Workshop', true));
		$this->assertFalse(SearchQuery::matches('work', "work\n", true));
	}
}
