<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Tests\Unit\Controller;

use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use PHPUnit\Framework\TestCase;

/** Helpers shared by the controller tests. */
abstract class ControllerTestCase extends TestCase {
	protected const USER = 'alice';

	protected TestServer $server;

	protected function setUp(): void {
		// What OCP's Response::getHeaders() and Util::addScript() ask the server for.
		$this->server = new TestServer();
		$request = $this->createMock(IRequest::class);
		$request->method('getId')->willReturn('test-request');
		$language = $this->createMock(IFactory::class);
		$language->method('findLanguage')->willReturn('en');
		$this->server->set(IRequest::class, $request);
		$this->server->set(IUserSession::class, $this->session());
		$this->server->set(IFactory::class, $language);
		\OC::$server = $this->server;
	}

	protected function tearDown(): void {
		\OC::$server = null;
	}

	protected function request(): IRequest {
		return $this->createMock(IRequest::class);
	}

	/** A session of the user alice, or of nobody. */
	protected function session(bool $loggedIn = true): IUserSession {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn(self::USER);
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($loggedIn ? $user : null);
		return $session;
	}
}
