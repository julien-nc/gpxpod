<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GpxPod\Controller;

use OCA\GpxPod\AppInfo\Application;
use OCA\GpxPod\Db\TileServerMapper;
use OCA\GpxPod\Service\MapService;
use OCA\GpxPod\Service\ProcessService;
use OCA\GpxPod\Service\ToolsService;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\IAppContainer;
use OCP\AppFramework\Services\IInitialState;
use OCP\Config\IUserConfig;
use OCP\Files\IRootFolder;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IInitialStateService;
use OCP\IRequest;
use OCP\IRequestId;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\Group;
use Test\TestCase;

#[Group('DB')]
class ComparisonControllerTest extends TestCase {

	private IRequest $request;

	private IAppContainer $container;

	private Application $app;

	private ComparisonController $comparisonController;

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		$app = new Application();
		$c = $app->getContainer();

		$userManager = $c->get(IUserManager::class);
		// clear test user
		$user = $userManager->get('test');
		if ($user !== null) {
			$user->delete();
		}
		$userManager->createUser('test', 'T0T0T0');
	}

	protected function setUp(): void {
		$this->app = new Application();
		$this->container = $this->app->getContainer();
		$c = $this->container;
		$this->request = $c->get(IRequest::class);

		$this->comparisonController = new ComparisonController(
			Application::APP_ID,
			$this->request,
			$c->get(IInitialState::class),
			$c->get(IRootFolder::class),
			$c->get(MapService::class),
			$c->get(IUserConfig::class),
			$c->get(IAppConfig::class),
			$c->get(TileServerMapper::class),
			$c->get(ProcessService::class),
			$c->get(ToolsService::class),
			'test'
		);
	}

	protected function tearDown(): void {
		$_GET = [];
		$userFolder = $this->container->get(IRootFolder::class)->getUserFolder('test');
		foreach (['testFile1.gpx', 'testFile2.gpx', 'testFile4MissingData.gpx', 'testFile7Empty.gpx', 'testFile9SinglePoint.gpx'] as $name) {
			if ($userFolder->nodeExists($name)) {
				$userFolder->get($name)->delete();
			}
		}
	}

	private function createTestFiles(array $sourceNames): void {
		$userFolder = $this->container->get(IRootFolder::class)->getUserFolder('test');
		foreach ($sourceNames as $sourceName) {
			$content = file_get_contents('tests/tracks/' . $sourceName);
			$userFolder->newFile($sourceName)->putContent($content);
		}
	}

	/**
	 * The controller reads the request parameters from the request object,
	 * which snapshots $_GET at construct time, so build a request with the
	 * current superglobal before comparing.
	 */
	private function comparePageGetWithCurrentRequest(): TemplateResponse {
		$c = $this->container;
		$request = new \OC\AppFramework\Http\Request(
			['get' => $_GET, 'method' => 'GET'],
			$this->createMock(IRequestId::class),
			$this->createMock(IConfig::class),
		);
		$this->comparisonController = new ComparisonController(
			Application::APP_ID,
			$request,
			$c->get(IInitialState::class),
			$c->get(IRootFolder::class),
			$c->get(MapService::class),
			$c->get(IUserConfig::class),
			$c->get(IAppConfig::class),
			$c->get(TileServerMapper::class),
			$c->get(ProcessService::class),
			$c->get(ToolsService::class),
			'test'
		);
		return $this->comparisonController->comparePageGet();
	}

	public function testComparePageGetWithMissingFile(): void {
		$this->createTestFiles(['testFile1.gpx']);

		// one file exists, the other was moved, renamed or deleted
		$_GET = [
			'path1' => 'testFile1.gpx',
			'path2' => 'missing.gpx',
		];

		$resp = $this->comparePageGetWithCurrentRequest();

		$this->assertInstanceOf(TemplateResponse::class, $resp);
		$this->assertEquals(200, $resp->getStatus());
		$this->assertEquals('compare', $resp->getTemplateName());
	}

	public function testComparePageGetWithNoFile(): void {
		// no GET parameter points to an existing file
		$_GET = [
			'path1' => 'missing.gpx',
		];

		$resp = $this->comparePageGetWithCurrentRequest();

		$this->assertInstanceOf(TemplateResponse::class, $resp);
		$this->assertEquals(200, $resp->getStatus());

		// the frontend expects all these keys, even when empty,
		// otherwise it crashes on loadState
		$states = $this->getStates();
		foreach (['names', 'geojsons', 'stats', 'process_errors'] as $key) {
			$this->assertArrayHasKey($key, $states, $key . ' should be provided');
		}
	}

	public function testComparePageProvidesProcessErrors(): void {
		$this->createTestFiles(['testFile1.gpx', 'testFile7Empty.gpx']);

		// testFile7Empty.gpx has no track: the pair cannot be compared
		$_GET = [
			'path1' => 'testFile1.gpx',
			'path2' => 'testFile7Empty.gpx',
		];

		$resp = $this->comparePageGetWithCurrentRequest();

		$this->assertInstanceOf(TemplateResponse::class, $resp);
		$this->assertEquals(200, $resp->getStatus());

		$errors = $this->getStates()['process_errors'] ?? null;
		$this->assertIsArray($errors);
		$this->assertNotEmpty($errors);
	}

	public function testComparePageProvidesProxyOsmSetting(): void {
		$this->createTestFiles(['testFile1.gpx']);
		$appConfig = $this->container->get(IAppConfig::class);

		$_GET = [
			'path1' => 'testFile1.gpx',
		];

		$appConfig->setValueString(Application::APP_ID, 'proxy_osm', '1');
		$this->comparePageGetWithCurrentRequest();
		$settings = $this->getStates()['settings'] ?? null;
		$this->assertIsArray($settings);
		$this->assertTrue($settings['proxy_osm']);

		$appConfig->setValueString(Application::APP_ID, 'proxy_osm', '0');
		$this->comparePageGetWithCurrentRequest();
		$settings = $this->getStates()['settings'];
		$this->assertIsArray($settings);
		$this->assertFalse($settings['proxy_osm']);
	}

	private function getStates(): array {
		$service = $this->container->get(IInitialStateService::class);
		if (method_exists($service, 'getInitialStatesJson')) {
			return json_decode($service->getInitialStatesJson(), true)['gpxpod'] ?? [];
		}
		// stable34 and stable35 only expose the old per-key API of raw JSON strings
		$states = [];
		foreach ($service->getInitialStates() as $key => $value) {
			if (str_starts_with($key, 'gpxpod-')) {
				$states[substr($key, strlen('gpxpod-'))] = json_decode($value, true);
			}
		}
		return $states;
	}

	private function getDecodedState(string $key): mixed {
		return $this->getStates()[$key] ?? null;
	}

	public function testComparePageWithTracksWithoutTime(): void {
		$this->createTestFiles(['testFile4MissingData.gpx', 'testFile9SinglePoint.gpx']);

		// points without <time> (or a single valid point) make the pair
		// impossible to compare: the page must not crash and must explain why
		$_GET = [
			'path1' => 'testFile4MissingData.gpx',
			'path2' => 'testFile9SinglePoint.gpx',
		];

		$resp = $this->comparePageGetWithCurrentRequest();

		$this->assertInstanceOf(TemplateResponse::class, $resp);
		$this->assertEquals(200, $resp->getStatus());

		$errors = $this->getDecodedState('process_errors');
		$this->assertIsArray($errors);
		$this->assertCount(1, $errors);
		$this->assertStringContainsString('testFile4MissingData.gpx', $errors[0]);
		$this->assertStringContainsStringIgnoringCase('not enough valid track points', $errors[0]);

		// no comparison result is produced for the pair
		$geojsons = $this->getDecodedState('geojsons');
		$this->assertIsArray($geojsons);
		$this->assertSame([], $geojsons['testFile4MissingData.gpx']);
		$this->assertSame([], $geojsons['testFile9SinglePoint.gpx']);
	}

	public function testComparePageWithSinglePointTrackAgainstGoodTrack(): void {
		$this->createTestFiles(['testFile1.gpx', 'testFile9SinglePoint.gpx']);

		// a single valid point is not enough to compare
		$_GET = [
			'path1' => 'testFile1.gpx',
			'path2' => 'testFile9SinglePoint.gpx',
		];

		$resp = $this->comparePageGetWithCurrentRequest();

		$this->assertInstanceOf(TemplateResponse::class, $resp);
		$this->assertEquals(200, $resp->getStatus());

		$errors = $this->getDecodedState('process_errors');
		$this->assertIsArray($errors);
		$this->assertCount(1, $errors);
		$this->assertStringContainsString('testFile9SinglePoint.gpx', $errors[0]);
		$this->assertStringContainsStringIgnoringCase('not enough valid track points', $errors[0]);
	}

	public function testComparePageWithGoodTracksAndTrackWithoutTime(): void {
		$this->createTestFiles(['testFile1.gpx', 'testFile2.gpx', 'testFile4MissingData.gpx']);

		// the good tracks are still compared against each other,
		// the track without time only generates an error
		$_GET = [
			'path1' => 'testFile1.gpx',
			'path2' => 'testFile2.gpx',
			'path3' => 'testFile4MissingData.gpx',
		];

		$resp = $this->comparePageGetWithCurrentRequest();

		$this->assertInstanceOf(TemplateResponse::class, $resp);
		$this->assertEquals(200, $resp->getStatus());

		$errors = $this->getDecodedState('process_errors');
		$this->assertIsArray($errors);
		$this->assertNotEmpty($errors);
		$this->assertStringContainsString('testFile4MissingData.gpx', $errors[0]);

		// no feature with null properties or empty coordinates
		// may be provided to the frontend, it crashes on those
		$geojsons = $this->getDecodedState('geojsons');
		$this->assertIsArray($geojsons);
		$this->assertArrayHasKey('testFile1.gpx', $geojsons);
		$this->assertArrayHasKey('testFile2.gpx', $geojsons);
		$this->assertSame([], $geojsons['testFile4MissingData.gpx']);
		$this->assertCount(3, $geojsons);
		$goodPairs = [
			'testFile1.gpx' => 'testFile2.gpx',
			'testFile2.gpx' => 'testFile1.gpx',
		];
		foreach ($goodPairs as $name => $other) {
			$pairs = $geojsons[$name];
			$this->assertCount(1, $pairs, 'only the comparison with the other good track is provided');
			$this->assertArrayHasKey($other, $pairs);
			$fc = $pairs[$other];
			$this->assertIsArray($fc);
			$this->assertArrayHasKey('features', $fc);
			foreach ($fc['features'] as $feature) {
				$this->assertNotNull($feature['properties']);
				$this->assertNotEmpty($feature['geometry']['coordinates']);
			}
		}
	}
}
