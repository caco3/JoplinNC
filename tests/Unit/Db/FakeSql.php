<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Tests\Unit\Db;

use OCP\DB\QueryBuilder\ICompositeExpression;
use OCP\DB\QueryBuilder\IQueryFunction;

/** A piece of SQL that the query builder hands around as a composite expression or a function. */
class FakeSql implements ICompositeExpression, IQueryFunction, \Stringable {
	public function __construct(private string $sql) {
	}

	public function addMultiple(array $parts = []): ICompositeExpression {
		return $this;
	}

	public function add($part): ICompositeExpression {
		return $this;
	}

	public function count(): int {
		return 1;
	}

	public function getType(): string {
		return 'AND';
	}

	public function __toString(): string {
		return $this->sql;
	}
}
