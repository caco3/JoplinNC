<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Tests\Unit\Controller;

use OCA\JoplinNC\Controller\E2eeController;
use OCA\JoplinNC\Service\E2eeService;
use OCA\JoplinNC\Service\JoplinCryptoException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;

class E2eeControllerTest extends ControllerTestCase {
	private const STATUS = ['enabled' => true, 'unlocked' => true, 'pending' => 0];

	private function controller(E2eeService $e2ee): E2eeController {
		return new E2eeController($this->request(), $this->session(), $e2ee);
	}

	private function service(): E2eeService {
		$e2ee = $this->createMock(E2eeService::class);
		$e2ee->method('status')->with(self::USER)->willReturn(self::STATUS);
		return $e2ee;
	}

	private function assertNoStore(JSONResponse $response): void {
		$this->assertSame('no-store', $response->getHeaders()['Cache-Control'] ?? null);
	}

	public function testUnlockDecryptsAFirstPartAndReturnsTheStatus(): void {
		$e2ee = $this->service();
		$e2ee->expects($this->once())->method('unlock')->with(self::USER, 'master');
		$e2ee->expects($this->once())->method('processPending')->with(self::USER, 20.0);
		$response = $this->controller($e2ee)->unlock('master');
		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['e2ee' => self::STATUS], $response->getData());
		$this->assertNoStore($response);
	}

	public function testWrongPasswordIsForbiddenAndThrottled(): void {
		$e2ee = $this->service();
		$e2ee->method('unlock')->willThrowException(new JoplinCryptoException('Wrong password', 'wrongPassword'));
		$e2ee->expects($this->never())->method('processPending');
		$response = $this->controller($e2ee)->unlock('nope');
		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
		$this->assertSame(['error' => 'Wrong password', 'reason' => 'wrongPassword'], $response->getData());
		$this->assertTrue($response->isThrottled(), 'brute-force protection counts wrong passwords');
		$this->assertNoStore($response);
	}

	public function testOtherUnlockErrorsAreAConflictAndNotThrottled(): void {
		$e2ee = $this->service();
		$e2ee->method('unlock')->willThrowException(new JoplinCryptoException('No master key yet', 'noMasterKey'));
		$response = $this->controller($e2ee)->unlock('x');
		$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus());
		$this->assertSame('noMasterKey', $response->getData()['reason']);
		$this->assertFalse($response->isThrottled());
	}

	public function testLockForgetsTheKeys(): void {
		$e2ee = $this->service();
		$e2ee->expects($this->once())->method('lock');
		$response = $this->controller($e2ee)->lock();
		$this->assertSame(['e2ee' => self::STATUS], $response->getData());
		$this->assertNoStore($response);
	}

	public function testDecryptWorksOnTheNextPart(): void {
		$e2ee = $this->service();
		$e2ee->expects($this->once())->method('processPending')->with(self::USER, 20.0);
		$response = $this->controller($e2ee)->decrypt();
		$this->assertSame(['e2ee' => self::STATUS], $response->getData());
		$this->assertNoStore($response);
	}
}
