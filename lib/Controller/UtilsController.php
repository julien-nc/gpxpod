<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2015 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GpxPod\Controller;

use OCA\GpxPod\AppInfo\Application;
use OCA\GpxPod\Db\TileServerMapper;
use OCA\GpxPod\Service\ToolsService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\PasswordConfirmationRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\Config\IUserConfig;
use OCP\DB\Exception;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Exceptions\AppConfigTypeConflictException;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\IRequest;
use OCP\Security\ICrypto;

class UtilsController extends Controller {

	/**
	 * User settings that may be written by saveOptionValue(s): the keys and
	 * values are loaded back on every page load, so they must be bounded
	 * and from the known set.
	 */
	private const ALLOWED_USER_SETTINGS = [
		'maptiler_api_key',
		// map and app state
		'mapStyle', 'fontScale', 'terrainExaggeration',
		'centerLng', 'centerLat', 'zoom', 'pitch', 'bearing',
		'selected_directory_id', 'compact_mode',
		// map controls and appearance
		'arrows_scale_factor', 'arrows_spacing',
		'direction_arrows', 'line_border', 'line_opacity', 'line_width',
		'tooltip_opacity', 'global_track_colorization',
		'show_marker_cluster', 'show_mouse_position_control', 'show_picture_cluster',
		'distance_unit',
		'use_globe', 'use_sky', 'use_terrain',
		// charts and navigation
		'chart_hover_show_detailed_popup', 'chart_zoom_shift_required',
		'chart_x_axis', 'chart_datasets', 'chart_y_scale', 'follow_chart_hover',
		'nav_show_hovered_dir_bounds', 'nav_tracks_filter_map_bounds',
		// legacy keys read server-side
		'igctrack', 'showpicsonlyfold', 'showshared', 'showmounted',
	];

	private const MAX_SETTING_LENGTH = 4096;

	public function __construct(
		$appName,
		IRequest $request,
		private IUserConfig $userConfig,
		private IAppConfig $appConfig,
		private ICrypto $crypto,
		private IDBConnection $db,
		private TileServerMapper $tileServerMapper,
		private ToolsService $toolsService,
		private ?string $userId,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Set admin config values
	 *
	 * @param array $values
	 * @return DataResponse
	 * @throws AppConfigTypeConflictException
	 */
	public function setAdminConfig(array $values): DataResponse {
		foreach ($values as $key => $value) {
			if (in_array($key, ['maptiler_api_key'], true)) {
				return new DataResponse([], Http::STATUS_BAD_REQUEST);
			}
			$this->appConfig->setValueString(Application::APP_ID, $key, strval($value), lazy: true);
		}
		return new DataResponse('');
	}

	/**
	 * Set sensitive admin config values
	 *
	 * @param array $values
	 * @return DataResponse
	 * @throws AppConfigTypeConflictException
	 */
	#[PasswordConfirmationRequired]
	public function setSensitiveAdminConfig(array $values): DataResponse {
		foreach ($values as $key => $value) {
			if ($key === 'maptiler_api_key') {
				$this->appConfig->setValueString(Application::APP_ID, $key, $value, lazy: true, sensitive: true);
			} else {
				$this->appConfig->setValueString(Application::APP_ID, $key, strval($value), lazy: true);
			}
		}
		return new DataResponse('');
	}

	/**
	 * Save options values to the DB for current user
	 */
	#[NoAdminRequired]
	public function saveOptionValue($key, $value): DataResponse {
		$saved = $this->saveUserSetting((string)$key, $value);
		return new DataResponse([
			'done' => $saved,
		]);
	}

	/**
	 * Save options values to the DB for current user
	 */
	#[NoAdminRequired]
	public function saveOptionValues(array $values): DataResponse {
		$saved = 0;
		foreach ($values as $key => $value) {
			if ($this->saveUserSetting((string)$key, $value)) {
				$saved++;
			}
		}

		return new DataResponse([
			'done' => $saved,
		]);
	}

	/**
	 * Store one user setting after validating its key and value.
	 * The MapTiler API key is stored encrypted.
	 */
	private function saveUserSetting(string $key, $value): bool {
		if (!in_array($key, self::ALLOWED_USER_SETTINGS, true)
			|| !is_scalar($value)
			|| mb_strlen(strval($value)) > self::MAX_SETTING_LENGTH) {
			return false;
		}
		$value = strval($value);
		if ($key === 'maptiler_api_key' && $value !== '') {
			$encryptedValue = $this->crypto->encrypt($value);
			$this->userConfig->setValueString($this->userId, Application::APP_ID, $key, $encryptedValue, lazy: true);
		} else {
			$this->userConfig->setValueString($this->userId, Application::APP_ID, $key, $value, lazy: true);
		}
		return true;
	}

	/**
	 * get options values to the DB for current user
	 */
	#[NoAdminRequired]
	public function getOptionsValues(): DataResponse {
		$ov = [];
		$keys = $this->userConfig->getKeys($this->userId, Application::APP_ID);
		foreach ($keys as $key) {
			$value = $this->userConfig->getValueString($this->userId, Application::APP_ID, $key, lazy: true);
			if ($key === 'maptiler_api_key' && $value !== '') {
				$ov[$key] = $this->toolsService->decryptUserValue($value);
			} else {
				$ov[$key] = $value;
			}
		}

		return new DataResponse([
			'values' => $ov,
		]);
	}

	/**
	 * Delete user options
	 */
	#[NoAdminRequired]
	public function deleteOptionsValues(): DataResponse {
		$keys = $this->userConfig->getKeys($this->userId, Application::APP_ID);
		foreach ($keys as $key) {
			$this->userConfig->deleteUserConfig($this->userId, Application::APP_ID, $key);
		}

		return new DataResponse([
			'done' => 1,
		]);
	}

	/**
	 * @param int $type
	 * @param string $name
	 * @param string $url
	 * @param string|null $attribution
	 * @param int|null $min_zoom
	 * @param int|null $max_zoom
	 * @return DataResponse
	 */
	#[NoAdminRequired]
	public function addTileServer(int $type, string $name, string $url, ?string $attribution = null,
		?int $min_zoom = null, ?int $max_zoom = null): DataResponse {
		try {
			$tileServer = $this->tileServerMapper->createTileServer($this->userId, $type, $name, $url, $attribution, $min_zoom, $max_zoom);
			return new DataResponse($tileServer);
		} catch (\OCP\DB\Exception $e) {
			return new DataResponse($e->getMessage(), Http::STATUS_BAD_REQUEST);
		}
	}

	/**
	 * @param int $id
	 * @param int $type
	 * @param string $name
	 * @param string $url
	 * @param string|null $attribution
	 * @param int|null $min_zoom
	 * @param int|null $max_zoom
	 * @return DataResponse
	 * @throws DoesNotExistException
	 * @throws MultipleObjectsReturnedException
	 */
	#[NoAdminRequired]
	public function updateTileServer(
		int $id, int $type, string $name, string $url,
		?string $attribution = null, ?int $min_zoom = null, ?int $max_zoom = null,
	): DataResponse {
		try {
			$updatedTs = $this->tileServerMapper->updateTileServer($id, $this->userId, $type, $name, $url, $attribution, $min_zoom, $max_zoom);
			return new DataResponse($updatedTs);
		} catch (\OCP\DB\Exception $e) {
			return new DataResponse($e->getMessage(), Http::STATUS_BAD_REQUEST);
		}
	}

	/**
	 * @param int $id
	 * @return DataResponse
	 */
	#[NoAdminRequired]
	public function deleteTileServer(int $id): DataResponse {
		try {
			$this->tileServerMapper->deleteTileserver($id, $this->userId);
			return new DataResponse(1);
		} catch (\OCP\DB\Exception $e) {
			return new DataResponse($e->getMessage(), Http::STATUS_BAD_REQUEST);
		}
	}

	/**
	 * @param int $type
	 * @param string $name
	 * @param string $url
	 * @param string|null $attribution
	 * @param int|null $min_zoom
	 * @param int|null $max_zoom
	 * @return DataResponse
	 */
	public function adminAddTileServer(int $type, string $name, string $url, ?string $attribution = null,
		?int $min_zoom = null, ?int $max_zoom = null): DataResponse {
		try {
			$tileServer = $this->tileServerMapper->createTileServer(null, $type, $name, $url, $attribution, $min_zoom, $max_zoom);
			return new DataResponse($tileServer);
		} catch (\OCP\DB\Exception $e) {
			return new DataResponse($e->getMessage(), Http::STATUS_BAD_REQUEST);
		}
	}

	/**
	 * @param int $id
	 * @param int $type
	 * @param string $name
	 * @param string $url
	 * @param string|null $attribution
	 * @param int|null $min_zoom
	 * @param int|null $max_zoom
	 * @return DataResponse
	 * @throws DoesNotExistException
	 * @throws MultipleObjectsReturnedException
	 */
	public function adminUpdateTileServer(
		int $id, int $type, string $name, string $url,
		?string $attribution = null, ?int $min_zoom = null, ?int $max_zoom = null,
	): DataResponse {
		try {
			$updatedTs = $this->tileServerMapper->updateTileServer($id, null, $type, $name, $url, $attribution, $min_zoom, $max_zoom);
			return new DataResponse($updatedTs);
		} catch (\OCP\DB\Exception $e) {
			return new DataResponse($e->getMessage(), Http::STATUS_BAD_REQUEST);
		}
	}

	/**
	 * @param int $id
	 * @return DataResponse
	 */
	public function adminDeleteTileServer(int $id): DataResponse {
		try {
			$this->tileServerMapper->deleteTileserver($id, null);
			return new DataResponse(1);
		} catch (\OCP\DB\Exception $e) {
			return new DataResponse($e->getMessage(), Http::STATUS_BAD_REQUEST);
		}
	}

	/**
	 * Add one tile server to the DB for current user
	 *
	 * @param string $servername
	 * @param string $serverurl
	 * @param string $type
	 * @param string|null $token
	 * @param string|null $layers
	 * @param string|null $version
	 * @param string|null $tformat
	 * @param string|null $opacity
	 * @param bool|null $transparent
	 * @param int|null $minzoom
	 * @param int|null $maxzoom
	 * @param string|null $attribution
	 * @return DataResponse
	 * @throws Exception
	 */
	#[NoAdminRequired]
	public function oldAddTileServer(string $servername, string $serverurl, string $type, ?string $token = null,
		?string $layers = null, ?string $version = null, ?string $tformat = null,
		?string $opacity = null, ?bool $transparent = null,
		?int $minzoom = null, ?int $maxzoom = null, ?string $attribution = null): DataResponse {
		// first we check it does not already exist
		// is the project shared with the user ?
		$qb = $this->db->getQueryBuilder();
		$qb->select('servername')
			->from('gpxpod_tile_servers')
			->where($qb->expr()->eq('user', $qb->createNamedParameter($this->userId, IQueryBuilder::PARAM_STR)))
			->andWhere($qb->expr()->eq('servername', $qb->createNamedParameter($servername, IQueryBuilder::PARAM_STR)))
			->andWhere($qb->expr()->eq('type', $qb->createNamedParameter($type, IQueryBuilder::PARAM_STR)));
		$req = $qb->executeQuery();
		$ts = null;
		while ($row = $req->fetch()) {
			$ts = $row['servername'];
			break;
		}
		$req->closeCursor();

		// then if not, we insert it
		if ($ts === null) {
			$qb = $this->db->getQueryBuilder();
			$values = [
				'user' => $qb->createNamedParameter($this->userId),
				'type' => $qb->createNamedParameter($type),
				'servername' => $qb->createNamedParameter($servername),
				'url' => $qb->createNamedParameter($serverurl),
			];
			if ($transparent !== null) {
				$values['transparent'] = $qb->createNamedParameter($transparent ? 'true' : 'false');
			}
			$optionalColumns = [
				'token' => ['value' => $token, 'type' => IQueryBuilder::PARAM_STR],
				'layers' => ['value' => $layers, 'type' => IQueryBuilder::PARAM_STR],
				'version' => ['value' => $version, 'type' => IQueryBuilder::PARAM_STR],
				'format' => ['value' => $tformat, 'type' => IQueryBuilder::PARAM_STR],
				'opacity' => ['value' => $opacity, 'type' => IQueryBuilder::PARAM_STR],
				'minzoom' => ['value' => $minzoom, 'type' => IQueryBuilder::PARAM_INT],
				'maxzoom' => ['value' => $maxzoom, 'type' => IQueryBuilder::PARAM_INT],
				'attribution' => ['value' => $attribution, 'type' => IQueryBuilder::PARAM_STR],
			];
			foreach ($optionalColumns as $key => $column) {
				if ($column['value'] !== null) {
					$values[$key] = $qb->createNamedParameter($column['value'], $column['type']);
				}
			}
			$qb->insert('gpxpod_tile_servers')
				->values($values);
			$qb->executeStatement();

			$ok = 1;
		} else {
			$ok = 0;
		}

		return new DataResponse([
			'done' => $ok,
		]);
	}

	/**
	 * Delete one tile server entry from DB for current user
	 */
	#[NoAdminRequired]
	public function oldDeleteTileServer(string $servername, string $type): DataResponse {
		$qb = $this->db->getQueryBuilder();
		$qb->delete('gpxpod_tile_servers')
			->where($qb->expr()->eq('user', $qb->createNamedParameter($this->userId, IQueryBuilder::PARAM_STR)))
			->andWhere($qb->expr()->eq('servername', $qb->createNamedParameter($servername, IQueryBuilder::PARAM_STR)))
			->andWhere($qb->expr()->eq('type', $qb->createNamedParameter($type, IQueryBuilder::PARAM_STR)));
		$qb->executeStatement();

		return new DataResponse([
			'done' => 1,
		]);
	}

	/**
	 * Empty track DB for current user
	 */
	#[NoAdminRequired]
	public function cleanDb(): DataResponse {
		$userId = $this->userId;

		$qb = $this->db->getQueryBuilder();
		$qb->delete('gpxpod_tracks')
			->where(
				$qb->expr()->eq('user', $qb->createNamedParameter($userId, IQueryBuilder::PARAM_STR))
			);
		$qb->executeStatement();

		$qb = $this->db->getQueryBuilder();
		$qb->delete('gpxpod_directories')
			->where(
				$qb->expr()->eq('user', $qb->createNamedParameter($userId, IQueryBuilder::PARAM_STR))
			);
		$qb->executeStatement();

		$qb = $this->db->getQueryBuilder();
		$qb->delete('gpxpod_pictures')
			->where(
				$qb->expr()->eq('user', $qb->createNamedParameter($userId, IQueryBuilder::PARAM_STR))
			);
		$qb->executeStatement();

		return new DataResponse([
			'done' => 1,
		]);
	}
}
