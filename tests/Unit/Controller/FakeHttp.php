<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Tests\Unit\Controller;

use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use PHPUnit\Framework\Assert;

/**
 * A scripted HTTP client: the route callback gets (method, url, options) and answers with [status, body]
 * or throws. Every request is recorded in $requests.
 */
class FakeHttp {
	/** @var list<array{method: string, url: string, options: array<string, mixed>}> */
	public array $requests = [];

	/**
	 * @param callable(class-string): object $mock the test's createMock()
	 * @param callable(string, string, array<string, mixed>): array{0: int, 1: string} $route
	 */
	public function __construct(private $mock, private $route) {
	}

	public function service(): IClientService {
		$client = ($this->mock)(IClient::class);
		foreach (['get', 'post', 'put', 'delete', 'head', 'options'] as $method) {
			$client->method($method)->willReturnCallback(fn (string $url, array $options = []) => $this->answer(strtoupper($method), $url, $options));
		}
		$client->method('request')->willReturnCallback(fn (string $method, string $url, array $options = []) => $this->answer($method, $url, $options));
		$service = ($this->mock)(IClientService::class);
		$service->method('newClient')->willReturn($client);
		return $service;
	}

	/** @param array<string, mixed> $options */
	private function answer(string $method, string $url, array $options): IResponse {
		$this->requests[] = ['method' => $method, 'url' => $url, 'options' => $options];
		[$status, $body] = ($this->route)($method, $url, $options);
		$response = ($this->mock)(IResponse::class);
		$response->method('getStatusCode')->willReturn($status);
		$response->method('getBody')->willReturn($body);
		$response->method('getHeader')->willReturn('');
		return $response;
	}

	/** Requests to URLs containing $part. @return list<array{method: string, url: string, options: array<string, mixed>}> */
	public function to(string $part): array {
		return array_values(array_filter($this->requests, fn (array $r) => str_contains($r['url'], $part)));
	}

	public function assertNoRequests(): void {
		Assert::assertSame([], $this->requests);
	}
}
