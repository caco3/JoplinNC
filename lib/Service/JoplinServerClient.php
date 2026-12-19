<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Service;

use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;

/**
 * Minimal client for the Joplin Server HTTP API, modelled on Joplin's own
 * JoplinServerApi.ts and file-api-driver-joplinServer.ts.
 *
 * All sync items live at the root: "api/items/root:/<name>:", e.g.
 * "api/items/root:/info.json:/content". The root itself is "root::".
 */
class JoplinServerClient implements SyncTarget {
	/** Joplin clients require server 2.6+ for the current lock API. */
	private const MIN_SERVER_VERSION = '2.6.0';
	private const TIMEOUT = 30;

	private string $baseUrl;
	private string $sessionId = '';

	public function __construct(
		private IClientService $clientService,
		string $baseUrl,
		private string $appVersion,
	) {
		$this->baseUrl = rtrim($baseUrl, '/');
	}

	public function kind(): string {
		return self::KIND_JOPLIN_SERVER;
	}

	public function getSessionId(): string {
		return $this->sessionId;
	}

	public function setSessionId(string $sessionId): void {
		$this->sessionId = $sessionId;
	}

	/** @return array{status: string, message: string} */
	public function ping(): array {
		return $this->requestJson('GET', 'api/ping', authenticated: false);
	}

	/**
	 * Logs in and keeps the session id for later requests.
	 * @return string the session id
	 */
	public function login(string $email, #[\SensitiveParameter] string $password): string {
		$session = $this->requestJson('POST', 'api/sessions', body: [
			'email' => $email,
			'password' => $password,
			'platform' => 'nextcloud',
			'type' => 'joplinnc',
			'version' => $this->appVersion,
		], authenticated: false);
		if (!isset($session['id']) || !is_string($session['id'])) {
			throw new JoplinServerException('Joplin Server did not return a session.');
		}
		$this->sessionId = $session['id'];
		return $this->sessionId;
	}

	/**
	 * Sync target metadata (sync version, encryption, minimum app version).
	 * Returns null if the sync target has never been initialised by a client.
	 */
	public function getInfo(): ?array {
		$raw = $this->getItemContent('info.json');
		if ($raw === null) {
			return null;
		}
		$info = json_decode($raw, true);
		if (!is_array($info)) {
			throw new JoplinServerException('info.json on Joplin Server is not valid JSON.');
		}
		return $info;
	}

	/**
	 * One page of changes since $cursor (null = from the beginning).
	 * @return array{items: list<array<string, mixed>>, cursor: string, has_more: bool}
	 */
	public function delta(?string $cursor): array {
		$query = $cursor !== null && $cursor !== '' ? ['cursor' => $cursor] : [];
		$result = $this->requestJson('GET', 'api/items/root::/delta', query: $query);
		return [
			'items' => is_array($result['items'] ?? null) ? $result['items'] : [],
			'cursor' => (string)($result['cursor'] ?? ''),
			'has_more' => (bool)($result['has_more'] ?? false),
		];
	}

	/** Raw content of a sync item, or null if it does not exist. */
	public function getItemContent(string $name): ?string {
		$response = $this->request('GET', 'api/items/root:/' . $this->encodeName($name) . ':/content');
		if ($response->getStatusCode() === 404) {
			return null;
		}
		$this->throwOnError($response);
		return $this->bodyAsString($response);
	}

	/** Creates or replaces a sync item (PUT …/content, like Joplin's FileApiDriverJoplinServer.put). */
	public function putItemContent(string $name, string $content): void {
		$response = $this->request('PUT', 'api/items/root:/' . $this->encodeName($name) . ':/content', rawBody: $content);
		$this->throwOnError($response);
	}

	/** Deletes a sync item; other clients see it as deleted in their next delta. */
	public function deleteItem(string $name): void {
		$response = $this->request('DELETE', 'api/items/root:/' . $this->encodeName($name) . ':');
		if ($response->getStatusCode() !== 404) {
			$this->throwOnError($response);
		}
	}

	/**
	 * Acquires (or refreshes) a lock, like Joplin's LockHandler.
	 * Sync locks can be held by several clients at once; they only exclude exclusive locks
	 * (taken by clients while they upgrade the sync target).
	 * @param int $type 1 = sync, 2 = exclusive
	 * @param int $clientType 1 = desktop, 2 = mobile, 3 = cli
	 */
	public function acquireLock(int $type, int $clientType, string $clientId): array {
		return $this->requestJson('POST', 'api/locks', ['type' => $type, 'clientType' => $clientType, 'clientId' => $clientId]);
	}

	public function releaseLock(int $type, int $clientType, string $clientId): void {
		$response = $this->request('DELETE', 'api/locks/' . $type . '_' . $clientType . '_' . rawurlencode($clientId));
		if ($response->getStatusCode() !== 404) {
			$this->throwOnError($response);
		}
	}

	private function encodeName(string $name): string {
		return implode('/', array_map('rawurlencode', explode('/', $name)));
	}

	/**
	 * @param array<string, mixed>|null $body JSON body
	 * @param array<string, string> $query
	 * @return array<string, mixed>
	 */
	private function requestJson(string $method, string $path, ?array $body = null, array $query = [], bool $authenticated = true): array {
		$response = $this->request($method, $path, $body, $query, $authenticated);
		$this->throwOnError($response);
		$data = json_decode($this->bodyAsString($response), true);
		if (!is_array($data)) {
			throw new JoplinServerException('Unexpected answer from Joplin Server (not JSON). Is the URL correct?', $response->getStatusCode());
		}
		return $data;
	}

	/**
	 * @param array<string, mixed>|null $body
	 * @param array<string, string> $query
	 */
	private function request(string $method, string $path, ?array $body = null, array $query = [], bool $authenticated = true, ?string $rawBody = null): IResponse {
		$headers = ['X-API-MIN-VERSION' => self::MIN_SERVER_VERSION];
		if ($authenticated) {
			if ($this->sessionId === '') {
				throw new JoplinServerException('Not logged in to Joplin Server.');
			}
			$headers['X-API-AUTH'] = $this->sessionId;
		}
		$options = [
			'headers' => $headers,
			'timeout' => self::TIMEOUT,
			'http_errors' => false,
			// Guzzle drops Authorization on a redirect to another host, but not X-API-AUTH; and a
			// 307 would send the login (with the password) along.
			'allow_redirects' => false,
		] + DownloadLimit::guzzleOptions();
		if ($body !== null) {
			$options['body'] = json_encode($body, JSON_THROW_ON_ERROR);
			$options['headers']['Content-Type'] = 'application/json';
		} elseif ($rawBody !== null) {
			$options['body'] = $rawBody;
			$options['headers']['Content-Type'] = 'application/octet-stream';
		}
		$url = $this->baseUrl . '/' . $path;
		if ($query !== []) {
			$url .= '?' . http_build_query($query);
		}

		try {
			$client = $this->clientService->newClient();
			return match ($method) {
				'GET' => $client->get($url, $options),
				'POST' => $client->post($url, $options),
				'PUT' => $client->put($url, $options),
				'DELETE' => $client->delete($url, $options),
				default => throw new \InvalidArgumentException('Unsupported method ' . $method),
			};
		} catch (\InvalidArgumentException $e) {
			throw $e;
		} catch (\Throwable $e) {
			throw new JoplinServerException('Cannot reach Joplin Server: ' . $e->getMessage());
		}
	}

	private function throwOnError(IResponse $response): void {
		$status = $response->getStatusCode();
		if ($status >= 200 && $status < 300) {
			return;
		}
		if ($status >= 300 && $status < 400) {
			throw new JoplinServerException('Joplin Server redirects to ' . WebDavClient::redirectTarget($response) . ': please enter that address.', $status);
		}
		$message = 'Joplin Server answered with HTTP ' . $status;
		$code = '';
		$data = json_decode($this->bodyAsString($response), true);
		if (is_array($data)) {
			if (isset($data['error']) && is_string($data['error'])) {
				$message .= ': ' . $data['error'];
			}
			if (isset($data['code']) && is_string($data['code'])) {
				$code = $data['code'];
			}
		}
		throw new JoplinServerException($message, $status, $code);
	}

	private function bodyAsString(IResponse $response): string {
		$body = $response->getBody();
		return is_resource($body) ? (string)stream_get_contents($body) : (string)$body;
	}
}
