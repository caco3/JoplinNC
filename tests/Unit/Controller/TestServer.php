<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Tests\Unit\Controller;

use Psr\Container\ContainerInterface;

/** A tiny stand-in for Nextcloud's service container (\OC::$server). */
class TestServer implements ContainerInterface {
	/** @var array<string, object> */
	private array $services = [];

	public function set(string $id, object $service): void {
		$this->services[$id] = $service;
	}

	public function get(string $id): object {
		return $this->services[$id] ?? throw new class("No test service for $id") extends \RuntimeException implements \Psr\Container\NotFoundExceptionInterface {
		};
	}

	public function has(string $id): bool {
		return isset($this->services[$id]);
	}
}
