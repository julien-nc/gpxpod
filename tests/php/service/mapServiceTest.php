<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GpxPod\Service;

use Exception;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IAppConfig;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IL10N;
use OCP\IURLGenerator;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class MapServiceTest extends TestCase {
	private IClient&MockObject $client;
	private MapService $mapService;

	protected function setUp(): void {
		parent::setUp();
		$this->client = $this->createMock(IClient::class);
		$clientService = $this->createMock(IClientService::class);
		$clientService->method('newClient')->willReturn($this->client);
		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cache = $this->createMock(ICache::class);
		$cacheFactory->method('createDistributed')->willReturn($cache);
		$this->mapService = new MapService(
			$clientService,
			$this->createMock(LoggerInterface::class),
			$this->createMock(IURLGenerator::class),
			$this->createMock(IL10N::class),
			$this->createMock(IAppConfig::class),
			$cacheFactory,
		);
	}

	private function mockResponse(string $body, string $contentType): void {
		$response = $this->createMock(IResponse::class);
		$response->method('getBody')->willReturn($body);
		$response->method('getHeader')->with('content-type')->willReturn($contentType);
		$this->client->method('get')->willReturn($response);
	}

	public function testRasterTileValidSubdomainIsUsed(): void {
		$urls = [];
		$this->client->expects(self::exactly(3))
			->method('get')
			->willReturnCallback(function (string $url) use (&$urls) {
				$urls[] = $url;
				$response = $this->createMock(IResponse::class);
				$response->method('getBody')->willReturn('data');
				$response->method('getHeader')->with('content-type')->willReturn('image/png');
				return $response;
			});
		foreach (['a', 'b', 'c'] as $s) {
			$this->mapService->getRasterTile('ocm', 1, 1, 1, $s);
		}
		foreach ($urls as $url) {
			self::assertMatchesRegularExpression('#^https://[abc]\.tile\.thunderforest\.com/#', $url);
		}
	}

	public function testRasterTileHostInjectionIsIgnored(): void {
		$this->mockResponse('data', 'image/png');
		$urls = [];
		$this->client->expects(self::exactly(2))
			->method('get')
			->willReturnCallback(function (string $url) use (&$urls) {
				$urls[] = $url;
				$response = $this->createMock(IResponse::class);
				$response->method('getBody')->willReturn('data');
				$response->method('getHeader')->with('content-type')->willReturn('image/png');
				return $response;
			});
		$this->mapService->getRasterTile('ocm', 1, 1, 1, 'example.com/x%23');
		$this->mapService->getRasterTile('ocm', 1, 1, 1, 'localhost:8099');
		foreach ($urls as $url) {
			self::assertStringStartsWith('https://', $url);
			self::assertDoesNotMatchRegularExpression('#^https://(example\.com|localhost)#', $url);
			self::assertMatchesRegularExpression('#^https://[abc]\.tile\.thunderforest\.com/#', $url);
		}
	}

	public function testRasterTileNonImageContentTypeIsRejected(): void {
		$this->mockResponse('<html></html>', 'text/html; charset=utf-8');
		$this->expectException(Exception::class);
		$this->mapService->getRasterTile('osm', 1, 1, 1);
	}
}
