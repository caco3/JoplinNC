<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Service;

use GuzzleHttp\Cookie\CookieJar;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;

/**
 * Joplin's WebDAV / Nextcloud sync target (Joplin's FileApiDriverWebDav): sync items are plain files
 * in one folder. There is no delta API: changes are found by listing the folder (PROPFIND, depth 1)
 * and comparing ETags with the previous listing.
 */
class WebDavClient implements FolderTarget {
	private const TIMEOUT = 30;

	private string $baseUrl;
	private string $basePath;
	/**
	 * Session cookies of the WebDAV server for the requests of one sync. Nextcloud checks the
	 * password (a slow hash) on every request without a session; with the cookie it does not.
	 */
	private CookieJar $cookies;

	public function __construct(
		private IClientService $clientService,
		string $baseUrl,
		private string $username,
		#[\SensitiveParameter] private string $password,
	) {
		$this->baseUrl = rtrim($baseUrl, '/');
		$this->basePath = rtrim((string)(parse_url($this->baseUrl, PHP_URL_PATH) ?? ''), '/');
		$this->cookies = new CookieJar();
	}

	public function kind(): string {
		return self::KIND_WEBDAV;
	}

	public function getInfo(): ?array {
		$raw = $this->getItemContent('info.json');
		if ($raw === null) {
			return null;
		}
		$info = json_decode($raw, true);
		if (!is_array($info)) {
			throw new JoplinServerException('info.json in the sync folder is not valid JSON.');
		}
		return $info;
	}

	public function getItemContent(string $name): ?string {
		$response = $this->request('GET', $name);
		if ($response->getStatusCode() === 404) {
			return null;
		}
		$this->throwOnError($response);
		return $this->body($response);
	}

	/**
	 * Downloads several items, $parallel at a time. Default 1: Nextcloud serialises requests of one
	 * session anyway (session lock), and sequential requests with the session cookie were fastest.
	 * @param list<string> $names
	 * @return array<string, ?string> name => content (null if missing)
	 * @throws JoplinServerException
	 */
	public function getMany(array $names, int $parallel = 1): array {
		$result = [];
		foreach (array_chunk($names, $parallel) as $chunk) {
			$promises = [];
			$client = $this->clientService->newClient();
			foreach ($chunk as $name) {
				$promises[$name] = $client->getAsync($this->url($name), $this->options());
			}
			foreach ($promises as $name => $promise) {
				try {
					$response = $promise->wait();
				} catch (\Throwable $e) {
					throw new JoplinServerException('Cannot reach the WebDAV server: ' . $e->getMessage());
				}
				// wait() gives the raw PSR-7 response, not Nextcloud's IResponse wrapper.
				$status = $response->getStatusCode();
				if ($status === 404) {
					$result[$name] = null;
					continue;
				}
				if ($status < 200 || $status >= 300) {
					throw new JoplinServerException('The WebDAV server answered with HTTP ' . $status . '.', $status);
				}
				$result[$name] = (string)$response->getBody();
			}
		}
		return $result;
	}

	public function putItemContent(string $name, string $content): void {
		$response = $this->request('PUT', $name, $content);
		if ($response->getStatusCode() === 409 && str_contains($name, '/')) {
			// Parent folder (e.g. .resource/) missing: create it, then retry once.
			$this->mkcol(substr($name, 0, (int)strrpos($name, '/')));
			$response = $this->request('PUT', $name, $content);
		}
		$this->throwOnError($response);
	}

	public function deleteItem(string $name): void {
		$response = $this->request('DELETE', $name);
		if ($response->getStatusCode() !== 404) {
			$this->throwOnError($response);
		}
	}

	public function acquireLock(int $type, int $clientType, string $clientId): array {
		return [];
	}

	public function releaseLock(int $type, int $clientType, string $clientId): void {
	}

	/**
	 * Files directly in the sync folder.
	 * @return array<string, array{etag: string, modified: int}> name => version
	 * @throws JoplinServerException
	 */
	public function listRoot(): array {
		$body = '<?xml version="1.0" encoding="utf-8"?>'
			. '<d:propfind xmlns:d="DAV:"><d:prop><d:getetag/><d:getlastmodified/><d:resourcetype/></d:prop></d:propfind>';
		$response = $this->request('PROPFIND', '', $body, ['Depth' => '1', 'Content-Type' => 'application/xml; charset=utf-8']);
		$this->throwOnError($response);
		return self::parseListing($this->body($response), $this->basePath);
	}

	/**
	 * Parses a PROPFIND (depth 1) answer.
	 * @param string $basePath URL path of the listed folder, without trailing slash
	 * @return array<string, array{etag: string, modified: int}> file name => version; folders are left out
	 * @throws JoplinServerException
	 */
	public static function parseListing(string $xml, string $basePath): array {
		$dom = new \DOMDocument();
		if ($xml === '' || !@$dom->loadXML($xml, LIBXML_NONET)) {
			throw new JoplinServerException('The WebDAV server sent an invalid folder listing.');
		}
		$xpath = new \DOMXPath($dom);
		$xpath->registerNamespace('d', 'DAV:');
		$files = [];
		foreach ($xpath->query('/d:multistatus/d:response') as $response) {
			$href = trim((string)$xpath->evaluate('string(d:href)', $response));
			$path = rawurldecode((string)(parse_url($href, PHP_URL_PATH) ?? $href));
			$path = rtrim($path, '/');
			if ($path === rtrim(rawurldecode($basePath), '/') || $path === '') {
				continue; // the folder itself
			}
			if ($xpath->query('d:propstat/d:prop/d:resourcetype/d:collection', $response)->length > 0) {
				continue; // .resource/, locks/, temp/
			}
			$name = basename($path);
			$etag = trim((string)$xpath->evaluate('string(d:propstat/d:prop/d:getetag)', $response), '"');
			// Drop the weekday: strtotime() would move the date to that weekday if it does not match.
			$date = preg_replace('/^[A-Za-z]+,\s*/', '', trim((string)$xpath->evaluate('string(d:propstat/d:prop/d:getlastmodified)', $response)));
			$modified = strtotime((string)$date) ?: 0;
			$files[$name] = ['etag' => $etag !== '' ? $etag : (string)$modified, 'modified' => $modified];
		}
		return $files;
	}

	private function mkcol(string $dir): void {
		$response = $this->request('MKCOL', $dir . '/');
		if (!in_array($response->getStatusCode(), [201, 405], true)) {
			$this->throwOnError($response);
		}
	}

	/** @param array<string, string> $headers */
	private function url(string $name): string {
		return $this->baseUrl . '/' . implode('/', array_map('rawurlencode', explode('/', $name)));
	}

	/** @param array<string, string> $headers */
	private function options(array $headers = []): array {
		return [
			'auth' => [$this->username, $this->password],
			'cookies' => $this->cookies,
			'headers' => $headers,
			'timeout' => self::TIMEOUT,
			'http_errors' => false,
			// A redirect to another host would take the password along (and a 307 the request body).
			'allow_redirects' => false,
		] + DownloadLimit::guzzleOptions();
	}

	private function request(string $method, string $name, ?string $body = null, array $headers = []): IResponse {
		$options = $this->options($headers);
		if ($body !== null) {
			$options['body'] = $body;
		}
		try {
			return $this->clientService->newClient()->request($method, $this->url($name), $options);
		} catch (\Throwable $e) {
			throw new JoplinServerException('Cannot reach the WebDAV server: ' . $e->getMessage());
		}
	}

	private function throwOnError(IResponse $response): void {
		$status = $response->getStatusCode();
		if ($status >= 200 && $status < 300) {
			return;
		}
		$message = match ($status) {
			401 => 'The WebDAV server rejected the user name or password.',
			403 => 'The WebDAV server refused access to the sync folder.',
			404 => 'The sync folder was not found on the WebDAV server. Is the URL correct?',
			507 => 'The WebDAV server is out of space.',
			301, 302, 303, 307, 308 => 'The WebDAV server redirects to ' . self::redirectTarget($response) . ': please enter that address.',
			default => 'The WebDAV server answered with HTTP ' . $status . '.',
		};
		throw new JoplinServerException($message, $status);
	}

	/** Scheme, host and path of a redirect (no query or credentials), for the error message. */
	public static function redirectTarget(IResponse $response): string {
		$parts = parse_url((string)$response->getHeader('Location'));
		if (!is_array($parts) || !isset($parts['host'])) {
			return 'another address';
		}
		return ($parts['scheme'] ?? 'https') . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '') . ($parts['path'] ?? '');
	}

	private function body(IResponse $response): string {
		$body = $response->getBody();
		return is_resource($body) ? (string)stream_get_contents($body) : (string)$body;
	}
}
