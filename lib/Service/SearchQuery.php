<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Service;

/**
 * A search as typed by the user: words and the filters of the Joplin apps (Joplin's filterParser.ts), like
 * `tag:work -title:draft created:year-1`. What is no valid filter is searched as text, never an error.
 * Unlike in Joplin, words are found inside other words too, so a `*` is only needed in the middle of a word.
 */
class SearchQuery {
	private const TEXT = ['title', 'body'];
	private const PATTERN = ['tag', 'notebook', 'resource', 'sourceurl', 'id'];
	private const DATE = ['created', 'updated', 'due'];
	private const NUMBER = ['latitude', 'longitude', 'altitude'];

	/** A note needs to match only one of the terms (`any:1`) instead of all of them. */
	public bool $any = false;

	/**
	 * What to look for. name is `text` (title, body or text in an attachment) or the name of a filter;
	 * value is a pattern with `*` (text, tag, notebook, resource, sourceurl, id), milliseconds (dates),
	 * a number (coordinates) or a bool (type: is it a to-do; iscompleted).
	 *
	 * @var list<array{name: string, value: string|int|float|bool, negated: bool}>
	 */
	public array $terms = [];

	/** @param ?\DateTimeImmutable $now the current time in the user's time zone, in which dates are meant */
	public static function parse(string $query, ?\DateTimeImmutable $now = null): self {
		$self = new self();
		$query = trim($query);
		if (str_starts_with($query, '/"')) {
			$query = substr($query, 1); // Joplin's "basic search", which is what every search is here
		}
		// [-][filter:]"a phrase" or [-][filter:]word; a quote that is not closed yet reaches to the end.
		preg_match_all('/((?:-(?=[^\s-]))?)(?:([a-z]+):)?(?:"([^"]*)(?:"|$)|(\S+))/iu', $query, $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
		foreach ($matches as $m) {
			$name = strtolower($m[2] ?? '');
			$value = $m[3] ?? $m[4];
			if ($name === 'any' && in_array($value, ['0', '1'], true)) {
				$self->any = $value === '1';
				continue;
			}
			$parsed = $self->value($name, $value, $now ?? new \DateTimeImmutable());
			if ($parsed === null || ($m[1] !== '' && in_array($name, ['type', 'iscompleted'], true))) {
				// No filter: the text as typed, also the "-" of a word that is nothing else.
				$plain = ($m[2] === null ? '' : $m[2] . ':') . $value;
				$self->add('text', trim($plain, '*'), $m[1] !== '');
			} else {
				$self->add($name, $parsed, $m[1] !== '');
			}
		}
		return $self;
	}

	/** The value of a filter, or null if this is not a valid filter. */
	private function value(string $name, string $value, \DateTimeImmutable $now): string|int|float|bool|null {
		return match (true) {
			$value === '' => null,
			in_array($name, self::TEXT, true) => trim($value, '*'),
			in_array($name, self::PATTERN, true) => $value,
			in_array($name, self::DATE, true) => self::time(strtolower($value), $now),
			in_array($name, self::NUMBER, true) => is_numeric($value) ? (float)$value : null,
			$name === 'type' => ['note' => false, 'todo' => true][strtolower($value)] ?? null,
			$name === 'iscompleted' => ['0' => false, '1' => true][$value] ?? null,
			default => null,
		};
	}

	private function add(string $name, string|int|float|bool $value, bool $negated): void {
		if ($value !== '') {
			$this->terms[] = ['name' => $name, 'value' => $value, 'negated' => $negated];
		}
	}

	/** 20261224, 202612, 2026, or the start of a day, week, month or year before or after now: day-1, month+2. */
	private static function time(string $value, \DateTimeImmutable $now): ?int {
		if (preg_match('/^(\d{4})(\d{2})?(\d{2})?$/', $value, $m)) {
			[$month, $day] = [(int)($m[2] ?? 1), (int)($m[3] ?? 1)];
			return checkdate($month, $day, (int)$m[1]) ? $now->setDate((int)$m[1], $month, $day)->setTime(0, 0)->getTimestamp() * 1000 : null;
		}
		if (!preg_match('/^(day|week|month|year)([+-]\d{1,5})$/', $value, $m)) {
			return null;
		}
		$start = $now->modify(['day' => 'today', 'week' => 'monday this week', 'month' => 'first day of this month', 'year' => 'first day of january this year'][$m[1]])->setTime(0, 0);
		return $start->modify($m[2] . ' ' . $m[1])->getTimestamp() * 1000;
	}

	public function isEmpty(): bool {
		return $this->terms === [];
	}

	public function has(string $name): bool {
		return in_array($name, array_column($this->terms, 'name'), true);
	}

	/** @return list<string> the words and phrases that notes are searched for, e.g. to mark them in a note */
	public function words(): array {
		$words = [];
		foreach ($this->terms as $term) {
			if (!$term['negated'] && in_array($term['name'], ['text', ...self::TEXT], true)) {
				$words = array_merge($words, array_filter(explode('*', (string)$term['value']), fn ($w) => trim($w) !== ''));
			}
		}
		return array_values(array_unique($words));
	}

	/** Whether a pattern is found in the text ($whole: is the whole text), ignoring case. */
	public static function matches(string $pattern, string $text, bool $whole = false): bool {
		if (!$whole && !str_contains($pattern, '*')) {
			return mb_stripos($text, $pattern) !== false;
		}
		$regex = implode('.*', array_map(fn ($part) => preg_quote($part, '/'), explode('*', $pattern)));
		return preg_match($whole ? "/^$regex$/isuD" : "/$regex/isu", $text) === 1;
	}
}
