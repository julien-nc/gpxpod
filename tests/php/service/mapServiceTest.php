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

	private function expectNoRequest(): void {
		$this->client->expects(self::never())->method('get');
	}

	public function testMapTilerSegmentInjectionIsRejected(): void {
		$this->expectNoRequest();
		$cases = [
			'style version' => fn () => $this->mapService->getMapTilerStyle('streets-v2/%2e%2e/tiles'),
			'style query injection' => fn () => $this->mapService->getMapTilerStyle('streets-v2%3Fkey%3Dabc'),
			'font stack' => fn () => $this->mapService->getMapTilerFont('Noto%20Sans%2F..%2Fetc', '0-255'),
			'resource name' => fn () => $this->mapService->getMapTilerResource('logo.svg/%2e%2e/maps'),
			'tile extension' => fn () => $this->mapService->getMapTilerTile('satellite-v2', 1, 1, 1, 'php'),
			'sprite size' => fn () => $this->mapService->getMapTilerSpriteImage('streets-v2', '@evil', 'json'),
			'openfreemap style' => fn () => $this->mapService->getOpenFreeMapStyle('liberty/%2e%2e'),
			'openfreemap path' => fn () => $this->mapService->getOpenFreeMapResource('%2e%2e%2Fetc%2Fpasswd'),
		];
		foreach ($cases as $name => $call) {
			try {
				$call();
				self::fail('Expected an exception for ' . $name);
			} catch (Exception) {
				// expected: no request must have been issued
			}
		}
	}

	public function testMapTilerValidParametersAreAccepted(): void {
		$this->mockResponse('{"layers":[]}', 'application/json');
		$style = $this->mapService->getMapTilerStyle('streets-v2', 'valid_key-1');
		self::assertIsArray($style);
	}

	public function testMapTilerInvalidKeyIsDropped(): void {
		$urls = [];
		$this->client->expects(self::once())
			->method('get')
			->willReturnCallback(function (string $url) use (&$urls) {
				$urls[] = $url;
				$response = $this->createMock(IResponse::class);
				$response->method('getBody')->willReturn('{"layers":[]}');
				$response->method('getHeader')->with('content-type')->willReturn('application/json');
				return $response;
			});
		$this->mapService->getMapTilerStyle('streets-v2', 'not#-a-valid-key?x=');
		self::assertSame(['https://api.maptiler.com/maps/streets-v2/style.json'], $urls);
	}

	public function testMapTilerMissingKeyFallsBackToTheAdminKey(): void {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturn('admin-key');
		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('createDistributed')->willReturn($this->createMock(ICache::class));
		$this->mapService = new MapService(
			$this->createMock(IClientService::class),
			$this->createMock(LoggerInterface::class),
			$this->createMock(IURLGenerator::class),
			$this->createMock(IL10N::class),
			$appConfig,
			$cacheFactory,
		);
		$this->client = $this->createMock(IClient::class);
		$clientService = $this->createMock(IClientService::class);
		$clientService->method('newClient')->willReturn($this->client);
		$property = new \ReflectionProperty(MapService::class, 'client');
		$property->setAccessible(true);
		$property->setValue($this->mapService, $this->client);
		$urls = [];
		$this->client->expects(self::once())
			->method('get')
			->willReturnCallback(function (string $url) use (&$urls) {
				$urls[] = $url;
				$response = $this->createMock(IResponse::class);
				$response->method('getBody')->willReturn('{"layers":[]}');
				$response->method('getHeader')->with('content-type')->willReturn('application/json');
				return $response;
			});
		// no key at all: the admin key is applied server-side, it must not leak
		$this->mapService->getMapTilerStyle('streets-v2', null);
		self::assertSame(['https://api.maptiler.com/maps/streets-v2/style.json?key=admin-key'], $urls);
	}

	public function testOpenFreeMapResourceBuildsTheExpectedUrl(): void {
		$this->mockResponse('binary-data', 'application/octet-stream');
		$result = $this->mapService->getOpenFreeMapResource('fonts/Noto Sans Regular/0-255.pbf');
		self::assertSame('binary-data', $result['body']);
		self::assertSame('application/octet-stream', $result['content-type']);
	}
}
