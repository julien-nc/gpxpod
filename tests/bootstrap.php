<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2015 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

require_once __DIR__ . '/../../../tests/bootstrap.php';

use OCP\App\IAppManager;
use OCP\Server;

// the app class is not autoloadable before the app is loaded (it may live outside
// apps/), so the app id cannot be taken from Application::APP_ID here
$appId = 'gpxpod';
Server::get(IAppManager::class)->loadApp($appId);
OC_Hook::clear();
