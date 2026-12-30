<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GpxPod\Listener;

use OCA\GpxPod\AppInfo\Application;
use OCA\GpxPod\Db\DirectoryMapper;
use OCA\GpxPod\Db\PictureMapper;
use OCA\GpxPod\Db\TileServerMapper;
use OCA\GpxPod\Db\TrackMapper;
use OCP\Config\IUserConfig;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\Group;
use Test\TestCase;

#[Group('DB')]
class UserDeletedListenerTest extends TestCase {

	private IUserManager $userManager;

	private DirectoryMapper $directoryMapper;
	private TrackMapper $trackMapper;
	private PictureMapper $pictureMapper;
	private TileServerMapper $tileServerMapper;
	private IUserConfig $userConfig;

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		$app = new Application();
		$c = $app->getContainer();
		$userManager = $c->get(IUserManager::class);
		$user = $userManager->get('todelete');
		if ($user !== null) {
			$user->delete();
		}
		$userManager->createUser('todelete', 'T0T0T0');
	}

	protected function setUp(): void {
		parent::setUp();
		$app = new Application();
		$c = $app->getContainer();
		$this->userManager = $c->get(IUserManager::class);
		$this->directoryMapper = $c->get(DirectoryMapper::class);
		$this->trackMapper = $c->get(TrackMapper::class);
		$this->pictureMapper = $c->get(PictureMapper::class);
		$this->tileServerMapper = $c->get(TileServerMapper::class);
		$this->userConfig = $c->get(IUserConfig::class);
	}

	public function testUserDeletionRemovesAppData(): void {
		$this->userManager->get('todelete')->delete();
		$this->userManager->createUser('todelete', 'T0T0T0');

		$directory = $this->directoryMapper->createDirectory('/test', 'todelete');
		$directoryId = $directory->getId();
		$this->trackMapper->createTrack('/test/test.gpx', 'todelete', $directoryId, 'hash', '{}');
		$qb = \OCP\Server::get(\OCP\IDBConnection::class)->getQueryBuilder();
		$qb->insert('gpxpod_pictures')
			->values([
				'user' => $qb->createNamedParameter('todelete'),
				'path' => $qb->createNamedParameter('/test/pic.jpg'),
				'contenthash' => $qb->createNamedParameter('hash'),
				'lat' => $qb->createNamedParameter('1.2'),
				'lon' => $qb->createNamedParameter('3.4'),
				'date_taken' => $qb->createNamedParameter(0),
				'direction' => $qb->createNamedParameter(0),
				'directory_id' => $qb->createNamedParameter($directoryId),
			]);
		$qb->executeStatement();
		$this->tileServerMapper->createTileServer('todelete', 0, 'name', 'https://tile.example/t.png', null);
		$this->userConfig->setValueString('todelete', Application::APP_ID, 'mapStyle', 'streets');

		$this->assertCount(1, $this->directoryMapper->getDirectoriesOfUser('todelete'));
		$this->assertCount(1, $this->trackMapper->getTracksOfUser('todelete'));
		$this->assertCount(1, $this->tileServerMapper->getTileServersOfUser('todelete'));
		$this->assertContains('mapStyle', $this->userConfig->getKeys('todelete', Application::APP_ID));

		// deleting the user must remove all app data of that user
		$this->userManager->get('todelete')->delete();

		$this->assertCount(0, $this->directoryMapper->getDirectoriesOfUser('todelete'));
		$this->assertCount(0, $this->trackMapper->getTracksOfUser('todelete'));
		$this->assertCount(0, $this->tileServerMapper->getTileServersOfUser('todelete'));
		$qb = \OCP\Server::get(\OCP\IDBConnection::class)->getQueryBuilder();
		$qb->select('id')
			->from('gpxpod_pictures')
			->where($qb->expr()->eq('user', $qb->createNamedParameter('todelete')));
		$result = $qb->executeQuery();
		$this->assertCount(0, $result->fetchAll());
		$result->closeCursor();
		$this->assertNotContains('mapStyle', $this->userConfig->getKeys('todelete', Application::APP_ID));
	}
}
