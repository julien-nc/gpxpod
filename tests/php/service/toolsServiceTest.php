<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GpxPod\Service;

use OCP\Config\IUserConfig;
use OCP\Security\ICrypto;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

#[AllowMockObjectsWithoutExpectations]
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

	public function testTimeToFloatSecondsKeepsMilliseconds(): void {
		$time = new \DateTime('2026-09-09T12:57:23.504+00:00');

		$this->assertEqualsWithDelta(
			strtotime('2026-09-09T12:57:23+00:00') + 0.504,
			ToolsService::timeToFloatSeconds($time),
			0.000001
		);
	}

	public function testTimeToFloatSecondsWithoutFractionalPart(): void {
		$time = new \DateTime('2026-09-09T12:57:23+00:00');

		$this->assertSame((float)strtotime('2026-09-09T12:57:23+00:00'), ToolsService::timeToFloatSeconds($time));
	}
}
