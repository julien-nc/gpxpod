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
use OCP\IInitialStateService;
use OCP\IRequest;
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
		foreach (['testFile1.gpx', 'testFile4.gpx', 'testFile7.gpx'] as $name) {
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

	public function testComparePageGetWithMissingFile(): void {
		$this->createTestFiles(['testFile1.gpx']);

		// one file exists, the other was moved, renamed or deleted
		$_GET = [
			'path1' => 'testFile1.gpx',
			'path2' => 'missing.gpx',
		];

		$resp = $this->comparisonController->comparePageGet();

		$this->assertInstanceOf(TemplateResponse::class, $resp);
		$this->assertEquals(200, $resp->getStatus());
		$this->assertEquals('compare', $resp->getTemplateName());
	}

	public function testComparePageGetWithNoFile(): void {
		// no GET parameter points to an existing file
		$_GET = [
			'path1' => 'missing.gpx',
		];

		$resp = $this->comparisonController->comparePageGet();

		$this->assertInstanceOf(TemplateResponse::class, $resp);
		$this->assertEquals(200, $resp->getStatus());

		// the frontend expects all these keys, even when empty,
		// otherwise it crashes on loadState
		$states = $this->container->get(IInitialStateService::class)->getInitialStates();
		foreach (['gpxpod-names', 'gpxpod-geojsons', 'gpxpod-stats', 'gpxpod-process_errors'] as $key) {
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

		$resp = $this->comparisonController->comparePageGet();

		$this->assertInstanceOf(TemplateResponse::class, $resp);
		$this->assertEquals(200, $resp->getStatus());

		$errors = json_decode(
			$this->container->get(IInitialStateService::class)->getInitialStates()['gpxpod-process_errors'],
			true
		);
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
		$this->comparisonController->comparePageGet();
		$settings = json_decode(
			$this->container->get(IInitialStateService::class)->getInitialStates()['gpxpod-settings'] ?? 'null',
			true
		);
		$this->assertIsArray($settings);
		$this->assertTrue($settings['proxy_osm']);

		$appConfig->setValueString(Application::APP_ID, 'proxy_osm', '0');
		$this->comparisonController->comparePageGet();
		$settings = json_decode(
			$this->container->get(IInitialStateService::class)->getInitialStates()['gpxpod-settings'],
			true
		);
		$this->assertIsArray($settings);
		$this->assertFalse($settings['proxy_osm']);
	}
}
