<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Tests\Unit;

use OCA\JoplinNC\Middleware\TranslateErrorsMiddleware;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;

class TranslateErrorsMiddlewareTest extends TestCase {
	private function middleware(): TranslateErrorsMiddleware {
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(fn (string $text) => ['Wrong master password.' => 'Falsches Master-Passwort.'][$text] ?? $text);
		return new TranslateErrorsMiddleware($l10n);
	}

	public function testErrorsAtAnyDepthAreTranslated(): void {
		$response = new JSONResponse([
			'error' => 'Wrong master password.',
			'result' => ['done' => false, 'error' => 'Wrong master password.'],
			'sync' => ['error' => ''],
			'note' => ['title' => 'Wrong master password.'],
		], 403);
		$out = $this->middleware()->afterController($this->createMock(Controller::class), 'unlock', $response);
		$this->assertSame([
			'error' => 'Falsches Master-Passwort.',
			'result' => ['done' => false, 'error' => 'Falsches Master-Passwort.'],
			'sync' => ['error' => ''],
			'note' => ['title' => 'Wrong master password.'],
		], $out->getData(), 'only "error" values, never note content');
		$this->assertSame(403, $out->getStatus());
	}

	public function testUnknownMessagesAndOtherResponsesStay(): void {
		$json = new JSONResponse(['error' => 'Joplin Server answered with HTTP 502.']);
		$this->assertSame('Joplin Server answered with HTTP 502.', $this->middleware()->afterController(null, 'x', $json)->getData()['error']);
		// A server's answer with % is not taken for a format string.
		$l10n = $this->createMock(IL10N::class);
		$l10n->expects($this->never())->method('t');
		$odd = new JSONResponse(['error' => 'Cannot reach Joplin Server: 100% %s %n']);
		$this->assertSame('Cannot reach Joplin Server: 100% %s %n', (new TranslateErrorsMiddleware($l10n))->afterController(null, 'x', $odd)->getData()['error']);
		$raw = new DataDisplayResponse('error');
		$this->assertSame($raw, $this->middleware()->afterController(null, 'x', $raw));
	}
}
