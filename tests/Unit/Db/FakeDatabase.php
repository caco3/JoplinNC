<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Tests\Unit\Db;

use OCP\DB\Exception as DbException;
use OCP\DB\IResult;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IFunctionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use PDO;
use PDOStatement;

/**
 * Nextcloud's database layer on an in-memory SQLite: just the part of IDBConnection and IQueryBuilder that
 * ItemRepository uses, and the joplinnc_items table as the migrations create it. Values come back as strings
 * (like from MySQL and PostgreSQL). SQLite differs from them in details: LIKE is case-insensitive for ASCII only.
 */
class FakeDatabase {
	public PDO $pdo;
	/** Makes the next N inserts fail like a unique index violation (a concurrent write). */
	public int $failInserts = 0;
	/** @var list<string> */
	public array $statements = [];

	/** @var callable(class-string): object */
	private $mock;
	private int $beginnings = 0;

	/** @param callable(class-string): object $mock the test's createMock() */
	public function __construct(callable $mock, private bool $utf8mb4 = true) {
		$this->mock = $mock;
		$this->pdo = new PDO('sqlite::memory:');
		$this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$this->pdo->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, true);
		$this->pdo->exec('CREATE TABLE joplinnc_items (
			id INTEGER PRIMARY KEY AUTOINCREMENT,
			user_id TEXT NOT NULL, item_id TEXT NOT NULL, item_type INTEGER NOT NULL DEFAULT 0,
			parent_id TEXT DEFAULT \'\', title TEXT, body TEXT,
			created_time INTEGER NOT NULL DEFAULT 0, updated_time INTEGER NOT NULL DEFAULT 0,
			user_updated_time INTEGER NOT NULL DEFAULT 0, deleted_time INTEGER NOT NULL DEFAULT 0,
			is_todo INTEGER NOT NULL DEFAULT 0, todo_completed INTEGER NOT NULL DEFAULT 0, todo_due INTEGER NOT NULL DEFAULT 0,
			is_conflict INTEGER NOT NULL DEFAULT 0, markup_language INTEGER NOT NULL DEFAULT 1, sort_order INTEGER NOT NULL DEFAULT 0,
			mime TEXT DEFAULT \'\', file_extension TEXT DEFAULT \'\', size INTEGER NOT NULL DEFAULT 0,
			note_id TEXT DEFAULT \'\', tag_id TEXT DEFAULT \'\', meta TEXT, e2ee INTEGER NOT NULL DEFAULT 0,
			excerpt TEXT, links TEXT)');
		$this->pdo->exec('CREATE UNIQUE INDEX joplinnc_items_uid_iid ON joplinnc_items (user_id, item_id)');
	}

	public function connection(): IDBConnection {
		$db = ($this->mock)(IDBConnection::class);
		$db->method('supports4ByteText')->willReturn($this->utf8mb4);
		$db->method('escapeLikeParameter')->willReturnCallback(fn (string $p) => addcslashes($p, '\\_%'));
		$db->method('getQueryBuilder')->willReturnCallback(fn () => $this->builder());
		$db->method('beginTransaction')->willReturnCallback(function () {
			if ($this->beginnings++ === 0) {
				$this->pdo->beginTransaction();
			}
		});
		$db->method('commit')->willReturnCallback(function () {
			if (--$this->beginnings === 0) {
				$this->pdo->commit();
			}
		});
		$db->method('rollBack')->willReturnCallback(function () {
			if (--$this->beginnings === 0 && $this->pdo->inTransaction()) {
				$this->pdo->rollBack();
			}
		});
		return $db;
	}

	/** @return list<array<string, mixed>> every row, for checks of what is stored */
	public function rows(string $where = '1=1'): array {
		return $this->pdo->query("SELECT * FROM joplinnc_items WHERE $where ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
	}

	public function run(string $sql, array $params): PDOStatement {
		$this->statements[] = $sql;
		$statement = $this->pdo->prepare($sql);
		foreach ($params as $name => [$value, $type]) {
			$statement->bindValue($name, $value, $type);
		}
		$statement->execute();
		return $statement;
	}

	public function insertFails(): bool {
		if ($this->failInserts > 0) {
			$this->failInserts--;
			return true;
		}
		return false;
	}

	private function builder(): IQueryBuilder {
		$state = new FakeQuery($this);
		$qb = ($this->mock)(IQueryBuilder::class);
		foreach (['select', 'selectAlias', 'from', 'innerJoin', 'where', 'andWhere', 'orderBy', 'groupBy', 'setMaxResults', 'insert', 'setValue',
			'update', 'set', 'delete'] as $method) {
			$qb->method($method)->willReturnCallback(function (...$args) use ($state, $method, $qb) {
				$state->$method(...array_map(fn ($a) => $a instanceof \Stringable ? (string)$a : $a, $args));
				return $qb;
			});
		}
		$qb->method('createNamedParameter')->willReturnCallback(fn ($value, $type = IQueryBuilder::PARAM_STR) => $state->parameter($value, $type));
		$qb->method('executeQuery')->willReturnCallback(fn () => $this->result($state->query()));
		$qb->method('executeStatement')->willReturnCallback(fn () => $state->statement());

		$expr = ($this->mock)(IExpressionBuilder::class);
		$expr->method('eq')->willReturnCallback(fn ($a, $b) => "$a = $b");
		$expr->method('neq')->willReturnCallback(fn ($a, $b) => "$a <> $b");
		$expr->method('gt')->willReturnCallback(fn ($a, $b) => "$a > $b");
		$expr->method('lte')->willReturnCallback(fn ($a, $b) => "$a <= $b");
		$expr->method('isNull')->willReturnCallback(fn ($a) => "$a IS NULL");
		$expr->method('like')->willReturnCallback(fn ($a, $b) => "$a LIKE $b ESCAPE '\\'");
		$expr->method('notLike')->willReturnCallback(fn ($a, $b) => "$a NOT LIKE $b ESCAPE '\\'");
		$expr->method('iLike')->willReturnCallback(fn ($a, $b) => "LOWER($a) LIKE LOWER($b) ESCAPE '\\'");
		$expr->method('in')->willReturnCallback(fn ($a, $b) => $state->in($a, $b));
		$expr->method('orX')->willReturnCallback(fn (...$parts) => new FakeSql('(' . implode(' OR ', array_map('strval', $parts)) . ')'));
		$expr->method('andX')->willReturnCallback(fn (...$parts) => new FakeSql('(' . implode(' AND ', array_map('strval', $parts)) . ')'));
		$qb->method('expr')->willReturn($expr);

		$func = ($this->mock)(IFunctionBuilder::class);
		$func->method('count')->willReturnCallback(fn ($column = '*') => new FakeSql("COUNT($column)"));
		$qb->method('func')->willReturn($func);
		return $qb;
	}

	private function result(PDOStatement $statement): IResult {
		$result = ($this->mock)(IResult::class);
		$result->method('fetch')->willReturnCallback(fn () => $statement->fetch(PDO::FETCH_ASSOC));
		$result->method('fetchOne')->willReturnCallback(fn () => $statement->fetchColumn());
		$result->method('fetchAll')->willReturnCallback(fn () => $statement->fetchAll(PDO::FETCH_ASSOC));
		$result->method('closeCursor')->willReturn(true);
		return $result;
	}

	public function uniqueViolation(): DbException {
		return new class('UNIQUE constraint failed') extends DbException {
			public function getReason(): ?int {
				return DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION;
			}
		};
	}
}
