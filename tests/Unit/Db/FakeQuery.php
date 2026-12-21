<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Tests\Unit\Db;

use OCP\DB\QueryBuilder\IQueryBuilder;
use PDO;
use PDOStatement;

/** The SQL being built by one query builder of FakeDatabase. */
class FakeQuery {
	private string $kind = 'select';
	private string $table = '';
	/** @var list<string> */
	private array $columns = [];
	private string $from = '';
	/** @var list<string> */
	private array $joins = [];
	/** @var list<string> */
	private array $where = [];
	/** @var list<string> */
	private array $groupBy = [];
	/** @var list<string> */
	private array $orderBy = [];
	private ?int $limit = null;
	/** @var array<string, string> column => placeholder */
	private array $values = [];
	/** @var array<string, array{0: mixed, 1: int}> placeholder => [value, PDO type] */
	private array $params = [];
	/** @var array<string, array<int, string>> placeholder of an array => value placeholders */
	private array $arrays = [];
	private int $n = 0;

	public function __construct(private FakeDatabase $db) {
	}

	public function select(string ...$columns): void {
		$this->kind = 'select';
		$this->columns = array_merge($this->columns, $columns);
	}

	public function selectAlias(string $column, string $alias): void {
		$this->columns[] = "$column AS $alias";
	}

	public function from(string $table, ?string $alias = null): void {
		$this->from = $alias === null ? $table : "$table $alias";
	}

	public function innerJoin(string $from, string $table, string $alias, string $condition): void {
		$this->joins[] = "INNER JOIN $table $alias ON $condition";
	}

	public function where(string ...$conditions): void {
		$this->where = $conditions;
	}

	public function andWhere(string ...$conditions): void {
		$this->where = array_merge($this->where, $conditions);
	}

	public function groupBy(string ...$columns): void {
		$this->groupBy = $columns;
	}

	public function orderBy(string $column, ?string $direction = null): void {
		$this->orderBy = [$column . ' ' . ($direction ?? 'ASC')];
	}

	public function setMaxResults(?int $limit): void {
		$this->limit = $limit;
	}

	public function insert(string $table): void {
		$this->kind = 'insert';
		$this->table = $table;
	}

	public function setValue(string $column, string $placeholder): void {
		$this->values[$column] = $placeholder;
	}

	public function update(string $table): void {
		$this->kind = 'update';
		$this->table = $table;
	}

	public function set(string $column, string $placeholder): void {
		$this->values[$column] = $placeholder;
	}

	public function delete(string $table): void {
		$this->kind = 'delete';
		$this->table = $table;
	}

	/** @return string the placeholder for a value */
	public function parameter(mixed $value, mixed $type): string {
		$name = ':p' . ++$this->n;
		if (is_array($value)) {
			$this->arrays[$name] = [];
			foreach (array_values($value) as $i => $item) {
				$this->arrays[$name][$i] = $this->parameter($item, $type === IQueryBuilder::PARAM_INT_ARRAY ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR);
			}
			return $name;
		}
		$isInt = $type === IQueryBuilder::PARAM_INT;
		$this->params[$name] = [$isInt ? (int)$value : $value, $isInt ? PDO::PARAM_INT : PDO::PARAM_STR];
		return $name;
	}

	public function in(string $column, string $placeholder): string {
		$items = $this->arrays[$placeholder] ?? [$placeholder];
		return $items === [] ? '1 = 0' : "$column IN (" . implode(', ', $items) . ')';
	}

	public function query(): PDOStatement {
		$sql = 'SELECT ' . implode(', ', $this->columns) . ' FROM ' . $this->from;
		foreach ($this->joins as $join) {
			$sql .= ' ' . $join;
		}
		if ($this->where !== []) {
			$sql .= ' WHERE ' . implode(' AND ', $this->where);
		}
		if ($this->groupBy !== []) {
			$sql .= ' GROUP BY ' . implode(', ', $this->groupBy);
		}
		if ($this->orderBy !== []) {
			$sql .= ' ORDER BY ' . implode(', ', $this->orderBy);
		}
		if ($this->limit !== null) {
			$sql .= ' LIMIT ' . $this->limit;
		}
		return $this->db->run($sql, $this->params);
	}

	public function statement(): int {
		$where = $this->where === [] ? '' : ' WHERE ' . implode(' AND ', $this->where);
		switch ($this->kind) {
			case 'insert':
				if ($this->db->insertFails()) {
					throw $this->db->uniqueViolation();
				}
				$sql = 'INSERT INTO ' . $this->table . ' (' . implode(', ', array_keys($this->values)) . ') VALUES (' . implode(', ', $this->values) . ')';
				break;
			case 'update':
				$sets = [];
				foreach ($this->values as $column => $placeholder) {
					$sets[] = "$column = $placeholder";
				}
				$sql = 'UPDATE ' . $this->table . ' SET ' . implode(', ', $sets) . $where;
				break;
			case 'delete':
				$sql = 'DELETE FROM ' . $this->table . $where;
				break;
			default:
				throw new \LogicException('Not a statement: ' . $this->kind);
		}
		return $this->db->run($sql, $this->params)->rowCount();
	}
}
