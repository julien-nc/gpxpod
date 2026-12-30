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
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\User\Events\UserDeletedEvent;

/**
 * @implements IEventListener<UserDeletedEvent>
 */
class UserDeletedListener implements IEventListener {

	public function __construct(
		private TrackMapper $trackMapper,
		private DirectoryMapper $directoryMapper,
		private PictureMapper $pictureMapper,
		private TileServerMapper $tileServerMapper,
		private IUserConfig $userConfig,
	) {
	}

	public function handle(Event $event): void {
		if (!$event instanceof UserDeletedEvent) {
			return;
		}
		$userId = $event->getUser()->getUID();
		foreach ([$this->trackMapper, $this->directoryMapper, $this->pictureMapper, $this->tileServerMapper] as $mapper) {
			$mapper->deleteAllOfUser($userId);
		}
		foreach ($this->userConfig->getKeys($userId, Application::APP_ID) as $key) {
			$this->userConfig->deleteUserConfig($userId, Application::APP_ID, $key);
		}
	}
}
