<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GpxPod\Service;

use OCP\Config\IUserConfig;
use OCP\Security\ICrypto;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class ToolsServiceTest extends TestCase {

	private ICrypto $crypto;
	private IUserConfig|MockObject $userConfig;
	private ToolsService $toolsService;

	protected function setUp(): void {
		parent::setUp();
		$this->crypto = \OC::$server->get(ICrypto::class);
		$this->userConfig = $this->createMock(IUserConfig::class);
		$this->toolsService = new ToolsService($this->crypto, $this->userConfig);
	}

	public function testDecryptUserValueReturnsOriginalValue(): void {
		$clearValue = 'my maptiler api key';
		$encrypted = $this->crypto->encrypt($clearValue);

		$this->assertSame($clearValue, $this->toolsService->decryptUserValue($encrypted));
	}

	public function testDecryptUserValueFallsBackToRawValue(): void {
		$clearValue = 'clear text value stored by an older app version';

		$this->assertSame($clearValue, $this->toolsService->decryptUserValue($clearValue));
	}

	public function testDecryptUserValueFallsBackOnGarbage(): void {
		$garbage = 'not-valid-ciphertext';

		$this->assertSame($garbage, $this->toolsService->decryptUserValue($garbage));
	}

	public function testGetEncryptedUserValueWithoutUser(): void {
		$this->assertSame('', $this->toolsService->getEncryptedUserValue(null, 'maptiler_api_key'));
	}

	public function testGetEncryptedUserValueWithEmptyStoredValue(): void {
		$this->userConfig->method('getValueString')
			->willReturn('');

		$this->assertSame('', $this->toolsService->getEncryptedUserValue('user', 'maptiler_api_key'));
	}

	public function testGetEncryptedUserValueDecryptsStoredValue(): void {
		$clearValue = 'my maptiler api key';
		$this->userConfig->method('getValueString')
			->willReturn($this->crypto->encrypt($clearValue));

		$this->assertSame($clearValue, $this->toolsService->getEncryptedUserValue('user', 'maptiler_api_key'));
	}

	public function testGetEncryptedUserValueFallsBackToClearStoredValue(): void {
		$clearValue = 'clear text value stored by an older app version';
		$this->userConfig->method('getValueString')
			->willReturn($clearValue);

		$this->assertSame($clearValue, $this->toolsService->getEncryptedUserValue('user', 'maptiler_api_key'));
	}
}
