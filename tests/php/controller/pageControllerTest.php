<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2015 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GpxPod\Controller;

use OC\Share20\ShareAttributes;
use OCA\GpxPod\AppInfo\Application;
use OCA\GpxPod\Db\Directory;
use OCA\GpxPod\Db\DirectoryMapper;
use OCA\GpxPod\Db\TileServerMapper;
use OCA\GpxPod\Db\Track;
use OCA\GpxPod\Db\TrackMapper;
use OCA\GpxPod\Service\ConversionService;
use OCA\GpxPod\Service\KmlConversionService;
use OCA\GpxPod\Service\MapService;
use OCA\GpxPod\Service\ProcessService;
use OCA\GpxPod\Service\SrtmGeotiffElevationService;
use OCA\GpxPod\Service\ToolsService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Template\PublicTemplateResponse;
use OCP\AppFramework\IAppContainer;
use OCP\AppFramework\Services\IInitialState;
use OCP\Config\IUserConfig;
use OCP\Constants;
use OCP\Files\IRootFolder;
use OCP\IAppConfig;
use OCP\ICacheFactory;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IInitialStateService;
use OCP\IL10N;
use OCP\IRequest;
use OCP\ISession;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\Security\ICrypto;
use OCP\Share\IManager;
use OCP\Share\IShare;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;
use Test\TestCase;

#[Group('DB')]
class PageControllerTest extends TestCase {

	private IRequest $request;

	private IAppContainer $container;
	private Application $app;

	private PageController $pageController;
	private UtilsController $utilsController;

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		$app = new Application();
		$c = $app->getContainer();

		$userManager = $c->get(IUserManager::class);
		// clear test users
		$user = $userManager->get('test');
		if ($user !== null) {
			$user->delete();
		}
		$user = $userManager->get('test2');
		if ($user !== null) {
			$user->delete();
		}
		$user = $userManager->get('test3');
		if ($user !== null) {
			$user->delete();
		}

		// CREATE DUMMY USERS
		$u1 = $userManager->createUser('test', 'T0T0T0');
		$u1->setEMailAddress('toto@toto.net');
		$u2 = $userManager->createUser('test2', 'T0T0T0');
		$u3 = $userManager->createUser('test3', 'T0T0T0');
		$groupManager = $c->get(IGroupManager::class);
		$groupManager->createGroup('group1test');
		$groupManager->get('group1test')->addUser($u1);
		$groupManager->createGroup('group2test');
		$groupManager->get('group2test')->addUser($u2);
	}

	protected function setUp(): void {
		$this->app = new Application();
		$this->container = $this->app->getContainer();
		$c = $this->container;
		$this->request = $c->get(IRequest::class);

		$this->pageController = new PageController(
			Application::APP_ID,
			$this->request,
			$c->get(LoggerInterface::class),
			$c->get(IUserConfig::class),
			$c->get(IAppConfig::class),
			$c->get(IInitialState::class),
			$c->get(IRootFolder::class),
			$c->get(ProcessService::class),
			$c->get(ConversionService::class),
			$c->get(ToolsService::class),
			$c->get(SrtmGeotiffElevationService::class),
			$c->get(MapService::class),
			$c->get(DirectoryMapper::class),
			$c->get(TrackMapper::class),
			$c->get(TileServerMapper::class),
			$c->get(IManager::class),
			$c->get(IL10N::class),
			$c->get(IURLGenerator::class),
			$c->get(KmlConversionService::class),
			$c->get(ICacheFactory::class),
			$c->get(ISession::class),
			'test'
		);

		$this->utilsController = new UtilsController(
			Application::APP_ID,
			$this->request,
			$c->get(IUserConfig::class),
			$c->get(IAppConfig::class),
			$c->get(ICrypto::class),
			$c->get(IDBConnection::class),
			$c->get(TileServerMapper::class),
			$c->get(ToolsService::class),
			'test'
		);
	}

	/*
	public static function tearDownAfterClass(): void {
		$app = new Application();
		$c = $app->getContainer();
		$userManager = $c->get(IUserManager::class);
		$user = $userManager->get('test');
		$user->delete();
		$user = $userManager->get('test2');
		$user->delete();
		$user = $userManager->get('test3');
		$user->delete();
		$groupManager = $c->get(IGroupManager::class);
		$groupManager->get('group1test')->delete();
		$groupManager->get('group2test')->delete();
	}
	*/

	protected function tearDown(): void {
		// in case there was a failure and something was not deleted
	}

	private function setupSingleTrackTest(array $filesToCreate): array {
		$resp = $this->utilsController->cleanDB();
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 1);

		$userFolder = $this->container->get(IRootFolder::class)->getUserFolder('test');

		// Delete ALL existing directories first
		$allDirs = $this->pageController->getDirectories('test');
		foreach ($allDirs as $dir) {
			$this->pageController->deleteDirectory($dir['id']);
		}

		// Delete ALL files in root folder
		$children = $userFolder->getDirectoryListing();
		foreach ($children as $child) {
			$child->delete();
		}

		// Create fresh test files
		foreach ($filesToCreate as $file) {
			$content = file_get_contents('tests/tracks/' . $file);
			$userFolder->newFile($file)->putContent($content);
		}

		$resp = $this->pageController->addDirectory('/');
		$status = $resp->getStatus();
		$this->assertEquals(200, $status);

		$allDirs = $this->pageController->getDirectories('test');
		$dirsByPath = [];
		foreach ($allDirs as $dir) {
			$dirsByPath[$dir['path']] = $dir;
		}

		return $dirsByPath;
	}

	public function testUtils() {
		// SET OPTIONS
		$resp = $this->utilsController->saveOptionValue('mapStyle', 'streets');
		$data = $resp->getData();
		$this->assertEquals(1, $data['done']);

		// GET OPTIONS
		$resp = $this->utilsController->getOptionsValues();
		$data = $resp->getData();
		$values = $data['values'];
		$this->assertEquals($values['mapStyle'], 'streets');

		// unknown keys are rejected
		$resp = $this->utilsController->saveOptionValue('lala', 'lolo');
		$data = $resp->getData();
		$this->assertEquals(0, $data['done']);
		$resp = $this->utilsController->getOptionsValues();
		$values = $resp->getData()['values'];
		$this->assertArrayNotHasKey('lala', $values);
	}

	public function testPage() {
		// CLEAR OPTIONS
		$userConfig = $this->container->get(IUserConfig::class);
		foreach ($userConfig->getKeys('test', Application::APP_ID) as $key) {
			$userConfig->deleteUserConfig('test', Application::APP_ID, $key);
		}

		// clear DB
		$resp = $this->utilsController->cleanDB();
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 1);

		// create files
		$userFolder = $this->container->get(IRootFolder::class)->getUserFolder('test');
		$content1 = file_get_contents('tests/tracks/testFile1.gpx');
		$userFolder->newFile('testFile1.gpx')->putContent($content1);
		$content2 = file_get_contents('tests/tracks/testFile2.gpx');
		$userFolder->newFile('testFile2.gpx')->putContent($content2);
		$content3 = file_get_contents('tests/tracks/testFile3Route.gpx');
		$userFolder->newFile('testFile3Route.gpx')->putContent($content3);
		$content4 = file_get_contents('tests/tracks/testFile4MissingData.gpx');
		$userFolder->newFile('testFile4MissingData.gpx')->putContent($content4);
		$content5 = file_get_contents('tests/tracks/testFile5RouteMissingData.gpx');
		$userFolder->newFile('testFile5RouteMissingData.gpx')->putContent($content5);
		$content6 = file_get_contents('tests/tracks/testFile6Error.gpx');
		$userFolder->newFile('testFile6Error.gpx')->putContent($content6);
		$content7 = file_get_contents('tests/tracks/testFile7Empty.gpx');
		$userFolder->newFile('testFile7Empty.gpx')->putContent($content7);

		$contentPic1 = file_get_contents('tests/pictures/nc.jpg');
		$userFolder->newFile('nc.jpg')->putContent($contentPic1);
		$userFolder->newFile('nc2.jpg')->putContent($contentPic1);
		$contentPic2 = file_get_contents('tests/pictures/nut.jpg');
		$userFolder->newFile('nut.jpg')->putContent($contentPic2);
		$userFolder->newFile('nut2.jpg')->putContent($contentPic2);

		$userFolder->newFolder('subdir');
		$subfolder = $userFolder->get('subdir');
		$subfolder->newFile('subTestFile1.gpx')->putContent($content1);
		$subfolder->newFile('subTestFile2.gpx')->putContent($content2);

		$subfolder->newFile('nc.jpg')->putContent($contentPic1);
		$subfolder->newFile('nut.jpg')->putContent($contentPic2);
		$subfolder->newFile('nc2.jpg')->putContent($contentPic1);
		$subfolder->newFile('nut2.jpg')->putContent($contentPic2);

		$userFolder->newFolder('convertion');
		$convertFolder = $userFolder->get('convertion');
		// TODO remove this line
		//		$convertFolder->newFile('subTestFile1.gpx')->putContent($content1);
		$contentKml = file_get_contents('tests/tracks/testKml.kml');
		$convertFolder->newFile('testKml.kml')->putContent($contentKml);

		$contentIgc = file_get_contents('tests/tracks/testIgc.igc');
		$convertFolder->newFile('testIgc.igc')->putContent($contentIgc);

		$contentTcx = file_get_contents('tests/tracks/testTcx.tcx');
		$convertFolder->newFile('testTcx.tcx')->putContent($contentTcx);

		$contentFit = file_get_contents('tests/tracks/testFit.fit');
		$convertFolder->newFile('testFit.fit')->putContent($contentFit);

		$allDirs = $this->pageController->getDirectories('test');
		/** @var Directory[] $dirsByPath */
		$dirsByPath = [];
		foreach ($allDirs as $dir) {
			//			echo 'set $dirsByPath["' . $dir['path'] . '"]' . "\n";
			$dirsByPath[$dir['path']] = $dir;
		}

		if (isset($dirsByPath['/'])) {
			$resp = $this->pageController->deleteDirectory($dirsByPath['/']['id']);
			$status = $resp->getStatus();
			$this->assertEquals(200, $status);
		}
		// add top dir if needed
		$resp = $this->pageController->addDirectory('/');
		$status = $resp->getStatus();
		$this->assertEquals(200, $status, (string)$resp->getData());

		// add dir which is already there
		$resp = $this->pageController->addDirectory('/');
		$status = $resp->getStatus();
		$this->assertEquals(400, $status);

		// add dir which does not exist
		$resp = $this->pageController->addDirectory('/doesNotExist');
		$status = $resp->getStatus();
		$this->assertEquals(400, $status);

		if (isset($dirsByPath['/subdir'])) {
			$resp = $this->pageController->deleteDirectory($dirsByPath['/subdir']['id']);
			$status = $resp->getStatus();
			$this->assertEquals(200, $status);
		}
		// add sub dir
		$resp = $this->pageController->addDirectory('/subdir');
		$status = $resp->getStatus();
		$this->assertEquals(200, $status);

		$allDirs = $this->pageController->getDirectories('test');
		/** @var Directory[] $dirsByPath */
		$dirsByPath = [];
		foreach ($allDirs as $dir) {
			//			echo 'set $dirsByPath["' . $dir['path'] . '"]' . "\n";
			$dirsByPath[$dir['path']] = $dir;
		}

		$resp = $this->pageController->deleteDirectory($dirsByPath['/']['id']);
		$resp = $this->pageController->deleteDirectory($dirsByPath['/subdir']['id']);

		// test add recursive
		$resp = $this->pageController->addDirectoryRecursive('/');
		$status = $resp->getStatus();
		$this->assertEquals(200, $status);
		$resp = $this->pageController->addDirectoryRecursive('/doesNotExist');
		$status = $resp->getStatus();
		$this->assertEquals(400, $status);

		$allDirs = $this->pageController->getDirectories('test');
		$dirsByPath = [];
		foreach ($allDirs as $dir) {
			$dirsByPath[$dir['path']] = $dir;
		}
		$this->assertTrue(isset($dirsByPath['/subdir'], $dirsByPath['/']));

		// ============== get markers =========================
		$resp = $this->pageController->getTrackMarkersJson(-1, '/doesNotExist', false);
		$data = $resp->getData();
		$status = $resp->getStatus();
		$this->assertEquals(Http::STATUS_NOT_FOUND, $status);

		$resp = $this->pageController->getTrackMarkersJson($dirsByPath['/']['id'], '/', false);
		$data = $resp->getData();
		$status = $resp->getStatus();
		$this->assertEquals(200, $status);
		$tracks = $data['tracks'];
		$this->assertEquals(5, count($tracks));

		foreach ($tracks as $id => $track) {
			if ($track['name'] === 'testFile2.gpx') {
				// total distance
				$this->assertEquals(28034, (int)$track['total_distance']);
			}
			if ($track['name'] === 'testFile1.gpx') {
				// total distance
				$this->assertEquals(30878, (int)$track['total_distance']);
				// marker NSEW
				$this->assertEquals(72.8588831518, $track['north']);
				$this->assertEquals(2.8588831518, $track['south']);
				$this->assertEquals(70.1049597245, $track['east']);
				$this->assertEquals(0.1049597245, $track['west']);
			}
		}

		$resp = $this->pageController->getTrackMarkersJson($dirsByPath['/subdir']['id'], '/subdir', false);
		$data = $resp->getData();
		$status = $resp->getStatus();
		$this->assertEquals(200, $status);
		/** @var Track[] $tracks */
		$tracks = $data['tracks'];
		$this->assertEquals(2, count($tracks));

		foreach ($tracks as $id => $track) {
			if ($track['name'] === 'subTestFile2.gpx') {
				$this->assertEquals(28034, (int)$track['total_distance']);
			}
			if ($track['name'] === 'subTestFile1.gpx') {
				$this->assertEquals(30878, (int)$track['total_distance']);
			}
		}

		// test clean db from absent files
		$userFolder->get('/subdir/subTestFile2.gpx')->delete();
		$userFolder->get('/nut2.jpg')->delete();
		$userFolder->get('/nc2.jpg')->delete();
		$userFolder->get('/subdir/nut2.jpg')->delete();
		$userFolder->get('/subdir/nc2.jpg')->delete();

		$resp = $this->pageController->getTrackMarkersJson($dirsByPath['/subdir']['id'], '/subdir', false);
		$data = $resp->getData();
		$status = $resp->getStatus();
		$this->assertEquals(200, $status);
		$tracks = $data['tracks'];
		$this->assertEquals(1, count($tracks));

		// touch files to process them again
		$userFolder->get('/testFile1.gpx')->touch();
		$userFolder->get('/nc.jpg')->touch();
		$userFolder->get('/nut.jpg')->touch();

		// // recursive
		// $resp = $this->pageController->getTrackMarkersJson($dirsByPath['/']['id'], '/', false);
		// $data = $resp->getData();
		// $status = $resp->getStatus();
		// $this->assertEquals(200, $status);
		// $tracks = $data['tracks'];
		// $this->assertEquals(10, count($tracks));
		// $pics = json_decode($data['pictures'], true);
		// $this->assertEquals(2, count($pics));

		// TODO check that conversion gives probable results

		$allDirs = $this->pageController->getDirectories('test');
		$dirsByPath = [];
		foreach ($allDirs as $dir) {
			$dirsByPath[$dir['path']] = $dir;
		}
		$resp = $this->pageController->getTrackMarkersJson($dirsByPath['/convertion']['id'], '/convertion', false);

		$this->assertTrue($userFolder->nodeExists('/convertion/testKml.gpx'));
		$this->assertTrue($userFolder->nodeExists('/convertion/testIgc.gpx'));
		$this->assertTrue($userFolder->nodeExists('/convertion/testTcx.gpx'));
		$this->assertTrue($userFolder->nodeExists('/convertion/testFit.gpx'));

		// not recursive
		$resp = $this->pageController->getTrackMarkersJson($dirsByPath['/']['id'], '/', false);
		$data = $resp->getData();
		$status = $resp->getStatus();
		$this->assertEquals(200, $status);
		$tracks = $data['tracks'];
		$this->assertEquals(5, count($tracks));
		$pics = $data['pictures'];
		// TODO check why that fails
		//		$this->assertEquals(1, count($pics));

		// test index
		$resp = $this->pageController->index();
		$status = $resp->getStatus();
		$this->assertEquals(200, $status);

		// test fallback conversion
		$resp = $this->utilsController->cleanDB();
		$userFolder->get('/convertion/testKml.gpx')->delete();
		$userFolder->get('/convertion/testIgc.gpx')->delete();
		$userFolder->get('/convertion/testTcx.gpx')->delete();
		$userFolder->get('/convertion/testFit.gpx')->delete();
		$oldPath = \getenv('PATH');
		putenv('PATH=""');

		$resp = $this->pageController->addDirectory('/convertion');
		$addedId = $resp->getData();
		$resp = $this->pageController->getTrackMarkersJson($addedId, '/convertion', false);
		$data = $resp->getData();
		$status = $resp->getStatus();
		$this->assertEquals(200, $status);
		$tracks = $data['tracks'];
		$tracksByPath = [];
		foreach ($tracks as $track) {
			$tracksByPath[$track['trackpath']] = $track;
		}
		$this->assertEquals(4, count($tracks));
		$pics = $data['pictures'];
		$this->assertEquals(0, count($pics));

		// TODO check that conversion gives probable results

		$this->assertTrue($userFolder->nodeExists('/convertion/testKml.gpx'));
		$this->assertTrue($userFolder->nodeExists('/convertion/testIgc.gpx'));
		$this->assertTrue($userFolder->nodeExists('/convertion/testTcx.gpx'));
		$this->assertTrue($userFolder->nodeExists('/convertion/testFit.gpx'));

		putenv('PATH="' . $oldPath . '"');

		// // delete tracks
		// $this->assertEquals(true, $userfolder->nodeExists('/testFile1.gpx'));
		// $resp = $this->pageController->deleteTracks(['/testFile1.gpx', '/doesNotExist.gpx']);
		// $status = $resp->getStatus();
		// $this->assertEquals(200, $status);
		// $data = $resp->getData();
		// $this->assertEquals('/testFile1.gpx', $data['deleted']);
		// $this->assertEquals('/doesNotExist.gpx', $data['notdeleted']);
		// $this->assertEquals(false, $userfolder->nodeExists('/testFile1.gpx'));

		// delete directories
		$resp = $this->pageController->deleteDirectory($dirsByPath['/']['id']);
		$resp = $this->pageController->deleteDirectory($dirsByPath['/']['id']);
	}

	public function testGetGeojson() {
		$dirsByPath = $this->setupSingleTrackTest(['testFile1.gpx']);

		$resp = $this->pageController->getTrackMarkersJson($dirsByPath['/']['id'], '/', false);
		$data = $resp->getData();
		$status = $resp->getStatus();
		$this->assertEquals(200, $status);
		$tracks = $data['tracks'];
		$this->assertEquals(1, count($tracks));

		$trackIds = array_keys($tracks);
		$trackId = $trackIds[0];

		$resp = $this->pageController->getGeojson($trackId);
		$status = $resp->getStatus();
		$this->assertEquals(200, $status);
		$data = $resp->getData();
		$this->assertArrayHasKey('geojson', $data);
		$this->assertArrayHasKey('extensions', $data);

		$resp = $this->pageController->getGeojson(99999);
		$status = $resp->getStatus();
		$this->assertEquals(400, $status);

		$resp = $this->pageController->deleteDirectory($dirsByPath['/']['id']);
	}

	public function testUpdateTrack() {
		$dirsByPath = $this->setupSingleTrackTest(['testFile1.gpx']);

		$resp = $this->pageController->getTrackMarkersJson($dirsByPath['/']['id'], '/', false);
		$tracks = $resp->getData()['tracks'];
		$trackIds = array_keys($tracks);
		$trackId = $trackIds[0];

		$resp = $this->pageController->updateTrack($trackId, true, '#ff0000', 1);
		$status = $resp->getStatus();
		$this->assertEquals(200, $status);
		$data = $resp->getData();
		$dataArray = is_array($data) ? $data : $data->jsonSerialize();
		$this->assertEquals('#ff0000', $dataArray['color']);

		$resp = $this->pageController->updateTrack($trackId, false);
		$status = $resp->getStatus();
		$this->assertEquals(200, $status);

		// invalid colors are rejected and not stored
		$resp = $this->pageController->updateTrack($trackId, null, 'red"><img');
		$status = $resp->getStatus();
		$this->assertEquals(400, $status);
		$dbTrack = $this->container->get(TrackMapper::class)->getTrackOfUser($trackId, 'test');
		$this->assertEquals('#ff0000', $dbTrack->getColor());

		$resp = $this->pageController->updateTrack(99999, true);
		$status = $resp->getStatus();
		$this->assertEquals(400, $status);

		$resp = $this->pageController->deleteDirectory($dirsByPath['/']['id']);
	}

	public function testDeleteTrack() {
		$dirsByPath = $this->setupSingleTrackTest(['testFile1.gpx']);

		$resp = $this->pageController->getTrackMarkersJson($dirsByPath['/']['id'], '/', false);
		$tracks = $resp->getData()['tracks'];
		$trackIds = array_keys($tracks);
		$trackId = $trackIds[0];

		$resp = $this->pageController->deleteTrack($trackId);
		$status = $resp->getStatus();
		$this->assertEquals(200, $status);
		$data = $resp->getData();
		$this->assertTrue($data['success']);

		$resp = $this->pageController->getTrackMarkersJson($dirsByPath['/']['id'], '/', false);
		$tracks = $resp->getData()['tracks'];
		$this->assertEquals(0, count($tracks));

		$resp = $this->pageController->deleteDirectory($dirsByPath['/']['id']);
	}

	public function testDeleteTracks() {
		$dirsByPath = $this->setupSingleTrackTest(['testFile1.gpx', 'testFile2.gpx']);

		$resp = $this->pageController->getTrackMarkersJson($dirsByPath['/']['id'], '/', false);
		$tracks = $resp->getData()['tracks'];
		$trackIds = array_keys($tracks);
		$this->assertEquals(2, count($trackIds));

		$resp = $this->pageController->deleteTracks($trackIds);
		$status = $resp->getStatus();
		$this->assertEquals(200, $status);
		$data = $resp->getData();
		$this->assertEquals(2, count($data['deleted']));

		$resp = $this->pageController->getTrackMarkersJson($dirsByPath['/']['id'], '/', false);
		$tracks = $resp->getData()['tracks'];
		$this->assertEquals(0, count($tracks));

		$resp = $this->pageController->deleteDirectory($dirsByPath['/']['id']);
	}

	public function testUpdateDirectory() {
		$dirsByPath = $this->setupSingleTrackTest(['testFile1.gpx']);
		$dirId = $dirsByPath['/']['id'];

		$resp = $this->pageController->updateDirectory($dirId, true, 1, false, true);
		$status = $resp->getStatus();
		$this->assertEquals(200, $status);

		$resp = $this->pageController->updateDirectory($dirId, false);
		$status = $resp->getStatus();
		$this->assertEquals(200, $status);

		$resp = $this->pageController->updateDirectory($dirId, null, 5);
		$status = $resp->getStatus();
		$this->assertEquals(200, $status);

		$resp = $this->pageController->deleteDirectory($dirId);
	}

	public function testUpdateDirectoryTracks() {
		$dirsByPath = $this->setupSingleTrackTest(['testFile1.gpx', 'testFile2.gpx']);
		$dirId = $dirsByPath['/']['id'];

		$resp = $this->pageController->getTrackMarkersJson($dirId, '/', false);
		$tracks = $resp->getData()['tracks'];
		$this->assertEquals(2, count($tracks));

		$resp = $this->pageController->updateDirectoryTracks($dirId, false);
		$status = $resp->getStatus();
		$this->assertEquals(200, $status);

		$resp = $this->pageController->updateDirectoryTracks($dirId, true);
		$status = $resp->getStatus();
		$this->assertEquals(200, $status);

		$resp = $this->pageController->deleteDirectory($dirId);
	}

	public function testCutTrack() {
		$dirsByPath = $this->setupSingleTrackTest(['testFile1.gpx']);

		$resp = $this->pageController->getTrackMarkersJson($dirsByPath['/']['id'], '/', false);
		$tracks = $resp->getData()['tracks'];
		$trackIds = array_keys($tracks);
		$trackId = $trackIds[0];

		$resp = $this->pageController->cutTrack($trackId, 5);
		$status = $resp->getStatus();
		$this->assertEquals(200, $status);
		$data = $resp->getData();
		$this->assertArrayHasKey('id', $data);

		$resp = $this->pageController->cutTrack($trackId, null, 10);
		$status = $resp->getStatus();
		$this->assertEquals(200, $status);

		$resp = $this->pageController->cutTrack($trackId);
		$status = $resp->getStatus();
		$this->assertEquals(400, $status);

		$resp = $this->pageController->cutTrack(99999, 5);
		$status = $resp->getStatus();
		$this->assertEquals(400, $status);

		$resp = $this->pageController->deleteDirectory($dirsByPath['/']['id']);
	}

	public function testProcessTrackElevations() {
		$dirsByPath = $this->setupSingleTrackTest(['testFile2.gpx']);

		$resp = $this->pageController->getTrackMarkersJson($dirsByPath['/']['id'], '/', false);
		$tracks = $resp->getData()['tracks'];
		$trackIds = array_keys($tracks);
		$trackId = $trackIds[0];

		$resp = $this->pageController->processTrackElevations($trackId);
		$status = $resp->getStatus();
		$this->assertEquals(200, $status);

		$resp = $this->pageController->processTrackElevations(99999);
		$status = $resp->getStatus();
		$this->assertEquals(400, $status);

		$resp = $this->pageController->deleteDirectory($dirsByPath['/']['id']);
	}

	public function testGetKml() {
		$dirsByPath = $this->setupSingleTrackTest(['testFile1.gpx']);

		$resp = $this->pageController->getKml($dirsByPath['/']['id']);
		$status = $resp->getStatus();
		$this->assertEquals(200, $status);
		$this->assertEquals('application/vnd.google-earth.kml+xml', $resp->getHeaders()['Content-Type']);

		$resp = $this->pageController->getKml(99999);
		$status = $resp->getStatus();
		$this->assertEquals(404, $status);

		$resp = $this->pageController->deleteDirectory($dirsByPath['/']['id']);
	}

	public function testGetKmz() {
		$dirsByPath = $this->setupSingleTrackTest(['testFile1.gpx']);

		$resp = $this->pageController->getKmz($dirsByPath['/']['id']);
		$status = $resp->getStatus();
		$this->assertEquals(200, $status);
		$this->assertEquals('application/vnd.google-earth.kmz', $resp->getHeaders()['Content-Type']);

		$resp = $this->pageController->getKmz(99999);
		$status = $resp->getStatus();
		$this->assertEquals(404, $status);

		$resp = $this->pageController->deleteDirectory($dirsByPath['/']['id']);
	}

	private function getProvidedGpxpodState(): ?array {
		$service = $this->container->get(IInitialStateService::class);
		if (method_exists($service, 'getInitialStatesJson')) {
			$states = json_decode($service->getInitialStatesJson(), true);
			return $states['gpxpod']['gpxpod-state'] ?? null;
		}
		// stable34 and stable35 only expose the old per-key API of raw JSON strings
		return json_decode($service->getInitialStates()['gpxpod-gpxpod-state'] ?? 'null', true);
	}

	public function testPublicPageInitialState(): void {
		$resp = $this->utilsController->cleanDB();
		$this->assertEquals(1, $resp->getData()['done']);

		$userFolder = $this->container->get(IRootFolder::class)->getUserFolder('test');
		$userFolder->newFolder('sharedir');
		$content = file_get_contents('tests/tracks/testFile1.gpx');
		$userFolder->newFile('sharedir/testFile1.gpx')->putContent($content);

		$resp = $this->pageController->addDirectory('/sharedir');
		$this->assertEquals(200, $resp->getStatus(), (string)$resp->getData());

		$shareManager = $this->container->get(IManager::class);
		$node = $userFolder->get('sharedir');
		$share = $shareManager->newShare();
		$share->setShareType(IShare::TYPE_LINK);
		$share->setSharedBy('test');
		$share->setNode($node);
		$share->setPermissions(Constants::PERMISSION_READ);
		$share = $shareManager->createShare($share);

		$resp = $this->pageController->publicIndex($share->getToken());
		$this->assertEquals(200, $resp->getStatus());
		$this->assertInstanceOf(PublicTemplateResponse::class, $resp);
		$this->assertEquals(1, $resp->getActionCount());
		$this->assertStringContainsString('/s/' . $share->getToken() . '/download/', $resp->getPrimaryAction()->getLink());

		$state = $this->getProvidedGpxpodState();
		$this->assertIsArray($state);
		$this->assertArrayHasKey('shareToken', $state);
		$this->assertEquals($share->getToken(), $state['shareToken']);
		$this->assertEquals('/sharedir', $state['shareRootPath']);
		$this->assertTrue($state['shareDownloadAllowed']);

		// share without download permission
		$attributes = new ShareAttributes();
		$attributes->setAttribute('permissions', 'download', false);
		$share->setAttributes($attributes);
		$shareManager->updateShare($share);

		$resp = $this->pageController->publicIndex($share->getToken());
		$this->assertEquals(200, $resp->getStatus());
		$this->assertInstanceOf(PublicTemplateResponse::class, $resp);
		// download not allowed: no download header action
		$this->assertEquals(0, $resp->getActionCount());

		$state = $this->getProvidedGpxpodState();
		$this->assertIsArray($state);
		$this->assertFalse($state['shareDownloadAllowed']);

		$shareManager->deleteShare($share);
		$userFolder->get('sharedir')->delete();
	}

	public function testPublicDirectoryTrackGeojsonDoesNotLeakSiblingDirectory(): void {
		$resp = $this->utilsController->cleanDB();
		$this->assertEquals(1, $resp->getData()['done']);

		$userFolder = $this->container->get(IRootFolder::class)->getUserFolder('test');
		$children = $userFolder->getDirectoryListing();
		foreach ($children as $child) {
			$child->delete();
		}

		$content = file_get_contents('tests/tracks/testFile1.gpx');
		$userFolder->newFolder('sharedir');
		$userFolder->newFile('sharedir/testFile1.gpx')->putContent($content);
		// sibling folder never shared, name starting with the shared folder name
		$userFolder->newFolder('sharedir_secret');
		$userFolder->newFile('sharedir_secret/testFile1.gpx')->putContent($content);

		$resp = $this->pageController->addDirectory('/sharedir');
		$this->assertEquals(200, $resp->getStatus(), (string)$resp->getData());
		$resp = $this->pageController->addDirectory('/sharedir_secret');
		$this->assertEquals(200, $resp->getStatus(), (string)$resp->getData());

		$allDirs = $this->pageController->getDirectories('test');
		$dirsByPath = [];
		foreach ($allDirs as $dir) {
			$dirsByPath[$dir['path']] = $dir;
		}

		$publicTrackId = null;
		$secretTrackId = null;
		foreach (['/sharedir' => 'public', '/sharedir_secret' => 'secret'] as $path => $which) {
			$resp = $this->pageController->getTrackMarkersJson($dirsByPath[$path]['id'], $path, false);
			$this->assertEquals(200, $resp->getStatus());
			$tracks = $resp->getData()['tracks'];
			$this->assertCount(1, $tracks, 'tracks of ' . $path);
			$trackId = array_keys($tracks)[0];
			if ($which === 'public') {
				$publicTrackId = $trackId;
			} else {
				$secretTrackId = $trackId;
			}
		}

		$shareManager = $this->container->get(IManager::class);
		$node = $userFolder->get('sharedir');
		$share = $shareManager->newShare();
		$share->setShareType(IShare::TYPE_LINK);
		$share->setSharedBy('test');
		$share->setNode($node);
		$share->setPermissions(Constants::PERMISSION_READ);
		$share = $shareManager->createShare($share);

		// control: track inside the shared folder is served
		$resp = $this->pageController->getPublicDirectoryTrackGeojson($share->getToken(), $publicTrackId);
		$this->assertEquals(200, $resp->getStatus(), json_encode($resp->getData()));
		$this->assertArrayHasKey('geojson', $resp->getData());

		// track of the never-shared sibling folder must not be served
		$resp = $this->pageController->getPublicDirectoryTrackGeojson($share->getToken(), $secretTrackId);
		$this->assertEquals(Http::STATUS_NOT_FOUND, $resp->getStatus(), json_encode($resp->getData()));

		$shareManager->deleteShare($share);
		$this->pageController->deleteDirectory($dirsByPath['/sharedir']['id']);
		$this->pageController->deleteDirectory($dirsByPath['/sharedir_secret']['id']);
		$userFolder->get('sharedir')->delete();
		$userFolder->get('sharedir_secret')->delete();
	}

	public function testPublicPasswordProtectedShare(): void {
		$resp = $this->utilsController->cleanDB();
		$this->assertEquals(1, $resp->getData()['done']);

		$userFolder = $this->container->get(IRootFolder::class)->getUserFolder('test');
		$children = $userFolder->getDirectoryListing();
		foreach ($children as $child) {
			$child->delete();
		}
		$content = file_get_contents('tests/tracks/testFile1.gpx');
		$userFolder->newFolder('pwsharedir');
		$userFolder->newFile('pwsharedir/testFile1.gpx')->putContent($content);

		$this->assertEquals(200, $this->pageController->addDirectory('/pwsharedir')->getStatus());
		$dirsByPath = [];
		foreach ($this->pageController->getDirectories('test') as $dir) {
			$dirsByPath[$dir['path']] = $dir;
		}
		$resp = $this->pageController->getTrackMarkersJson($dirsByPath['/pwsharedir']['id'], '/pwsharedir', false);
		$trackId = array_keys($resp->getData()['tracks'])[0];

		$shareManager = $this->container->get(IManager::class);
		$node = $userFolder->get('pwsharedir');
		$share = $shareManager->newShare();
		$share->setShareType(IShare::TYPE_LINK);
		$share->setSharedBy('test');
		$share->setNode($node);
		$share->setPermissions(Constants::PERMISSION_READ);
		$share->setPassword('topsecret');
		$share = $shareManager->createShare($share);
		$token = $share->getToken();

		// without password: the password form is shown, the share content is not
		$resp = $this->pageController->publicIndex($token);
		$this->assertEquals(200, $resp->getStatus());
		$this->assertEquals('sharePassword', $resp->getTemplateName());

		// without the session flag, the geojson is not served
		$resp = $this->pageController->getPublicDirectoryTrackGeojson($token, $trackId);
		$this->assertEquals(Http::STATUS_NOT_FOUND, $resp->getStatus());

		// wrong password: form again, with throttling
		$resp = $this->pageController->publicIndex($token, 'wrong');
		$this->assertEquals(200, $resp->getStatus());
		$this->assertEquals('sharePassword', $resp->getTemplateName());

		// correct password: the page is served and the session remembers it
		$resp = $this->pageController->publicIndex($token, 'topsecret');
		$this->assertEquals(200, $resp->getStatus());
		$this->assertEquals('newMain', $resp->getTemplateName());
		$state = $this->getProvidedGpxpodState();
		$this->assertIsArray($state);
		$this->assertEquals($token, $state['shareToken']);
		// the password must not be embedded in the page
		$this->assertArrayNotHasKey('sharePassword', $state);

		// the geojson is now served through the session, no password parameter
		$resp = $this->pageController->getPublicDirectoryTrackGeojson($token, $trackId);
		$this->assertEquals(200, $resp->getStatus(), json_encode($resp->getData()));
		$this->assertArrayHasKey('geojson', $resp->getData());

		// reloading the page without password still works thanks to the session
		$resp = $this->pageController->publicIndex($token);
		$this->assertEquals('newMain', $resp->getTemplateName());

		$shareManager->deleteShare($share);
		$this->pageController->deleteDirectory($dirsByPath['/pwsharedir']['id']);
		$userFolder->get('pwsharedir')->delete();
	}
}
