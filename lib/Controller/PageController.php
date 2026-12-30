<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2015 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GpxPod\Controller;

use Exception;
use OC\User\NoUserException;
use OCA\GpxPod\AppInfo\Application;
use OCA\GpxPod\Db\Directory;
use OCA\GpxPod\Db\DirectoryMapper;
use OCA\GpxPod\Db\TileServerMapper;
use OCA\GpxPod\Db\TrackMapper;
use OCA\GpxPod\Service\ConversionService;
use OCA\GpxPod\Service\KmlConversionService;
use OCA\GpxPod\Service\MapService;
use OCA\GpxPod\Service\ProcessService;
use OCA\GpxPod\Service\SrtmGeotiffElevationService;
use OCA\GpxPod\Service\ToolsService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\BruteForceProtection;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\ContentSecurityPolicy;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Http\Template\PublicTemplateResponse;
use OCP\AppFramework\Http\Template\SimpleMenuAction;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\Config\IUserConfig;
use OCP\Exceptions\AppConfigTypeConflictException;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\GenericFileException;
use OCP\Files\InvalidPathException;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\IAppConfig;
use OCP\ICacheFactory;
use OCP\IL10N;
use OCP\IRequest;
use OCP\ISession;
use OCP\IURLGenerator;
use OCP\Lock\LockedException;
use OCP\Share\Exceptions\ShareNotFound;
use OCP\Share\IManager;
use OCP\Share\IShare;
use phpGPX\phpGPX;
use Psr\Log\LoggerInterface;
use Throwable;

require_once __DIR__ . '/../../vendor/autoload.php';

class PageController extends Controller {

	private array $upperExtensions;

	/**
	 * Session key prefix marking a visitor as authenticated for a
	 * password-protected share, the value is the share id.
	 */
	private const SHARE_PASSWORD_SESSION_KEY = 'gpxpod_public_share_auth_';

	public function __construct(
		$appName,
		IRequest $request,
		private LoggerInterface $logger,
		private IUserConfig $userConfig,
		private IAppConfig $appConfig,
		private IInitialState $initialStateService,
		private IRootFolder $root,
		private ProcessService $processService,
		private ConversionService $conversionService,
		private ToolsService $toolsService,
		private SrtmGeotiffElevationService $elevationService,
		private MapService $mapService,
		private DirectoryMapper $directoryMapper,
		private TrackMapper $trackMapper,
		private TileServerMapper $tileServerMapper,
		private IManager $shareManager,
		private IL10N $l10n,
		private IURLGenerator $urlGenerator,
		private KmlConversionService $kmlConversionService,
		private ICacheFactory $cacheFactory,
		private ISession $session,
		private ?string $userId,
	) {
		parent::__construct($appName, $request);
		$this->upperExtensions = array_map('strtoupper', array_keys(ConversionService::fileExtToGpsbabelFormat));
	}

	/**
	 * @return TemplateResponse
	 * @throws \OCP\DB\Exception
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function index(): TemplateResponse {
		$this->cleanDbFromAbsentFiles($this->userId, null);
		$alldirs = $this->getDirectories($this->userId);

		// personal settings
		$settings = [];
		$keys = $this->userConfig->getKeys($this->userId, Application::APP_ID);
		foreach ($keys as $key) {
			$value = $this->userConfig->getValueString($this->userId, Application::APP_ID, $key, lazy: true);
			$settings[$key] = $value;
		}

		$adminMaptilerApiKey = $this->appConfig->getValueString(Application::APP_ID, 'maptiler_api_key', lazy: true);
		$maptilerApiKey = $this->toolsService->getEncryptedUserValue($this->userId, 'maptiler_api_key') ?: $adminMaptilerApiKey;
		$settings['maptiler_api_key'] = $maptilerApiKey;

		// the terrain tile server URL may contain credentials:
		// only expose it to the client when it is not proxied through Nextcloud
		$adminProxyOsm = $this->appConfig->getValueString(Application::APP_ID, 'proxy_osm', '1', lazy: true) === '1';
		$terrainTileServer = $this->appConfig->getValueString(Application::APP_ID, 'terrain_tile_server', lazy: true);
		if ($adminProxyOsm) {
			$settings['terrain_tile_server_proxied'] = $terrainTileServer !== '';
		} else {
			$settings['terrain_tile_server'] = $terrainTileServer;
		}

		$settings['proxy_osm'] = $adminProxyOsm;

		$settings = $this->getDefaultSettings($settings);

		$dirObj = [];
		foreach ($alldirs as $dir) {
			$dirObj[$dir['id']] = [
				'id' => $dir['id'],
				'path' => $dir['path'],
				'isOpen' => $dir['isOpen'],
				'sortOrder' => $dir['sortOrder'],
				'sortAscending' => $dir['sortAscending'],
				'displayRecursive' => $dir['displayRecursive'],
				'tracks' => [],
				'pictures' => [],
				'loading' => false,
			];
		}

		$userTileServers = $this->tileServerMapper->getTileServersOfUser($this->userId);
		$adminTileServers = $this->tileServerMapper->getTileServersOfUser(null);
		$extraTileServers = array_merge($userTileServers, $adminTileServers);
		$settings['extra_tile_servers'] = $extraTileServers;

		$state = [
			'directories' => empty($dirObj) ? new \stdClass() : $dirObj,
			'settings' => $settings,
		];
		$this->initialStateService->provideInitialState(
			'gpxpod-state',
			$state
		);

		$response = new TemplateResponse(Application::APP_ID, 'newMain');
		$csp = new ContentSecurityPolicy();
		$this->mapService->addPageCsp($csp, $extraTileServers);
		$response->setContentSecurityPolicy($csp);
		return $response;
	}

	/**
	 * @param string $shareToken
	 * @param string $password
	 * @param string|null $embedded
	 * @return Response
	 * @throws NotFoundException
	 * @throws \OCP\DB\Exception
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[PublicPage]
	public function publicPasswordIndex(string $shareToken, string $password, ?string $embedded = null): Response {
		return $this->publicIndex($shareToken, $password, null, $embedded);
	}

	/**
	 * @param string $shareToken
	 * @param string|null $password
	 * @param string|null $path
	 * @param string|null $embedded
	 * @return Response
	 * @throws DoesNotExistException
	 * @throws LockedException
	 * @throws MultipleObjectsReturnedException
	 * @throws NoUserException
	 * @throws NotFoundException
	 * @throws NotPermittedException
	 * @throws \OCP\DB\Exception
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[PublicPage]
	#[BruteForceProtection(action: 'gpxpodPublicIndex')]
	public function publicIndex(string $shareToken, ?string $password = null, ?string $path = null, ?string $embedded = null): Response {
		// check if share exists
		try {
			$share = $this->shareManager->getShareByToken($shareToken);
		} catch (ShareNotFound $e) {
			$response = new TemplateResponse(
				'',
				'error',
				[
					'errors' => [
						['error' => $this->l10n->t('Share not found')],
					],
				],
				TemplateResponse::RENDER_AS_ERROR
			);
			$response->setStatus(Http::STATUS_NOT_FOUND);
			$response->throttle(['share_not_found' => $shareToken]);
			return $response;
		}
		// check if share is password protected
		$sharePassword = $share->getPassword();
		$sessionAuthenticated = $this->session->get(self::SHARE_PASSWORD_SESSION_KEY . $shareToken) === $share->getId();
		if ($sharePassword && !$sessionAuthenticated) {
			$correctPassword = $password !== null && $this->shareManager->checkPassword($share, $password);
			if (!$correctPassword) {
				// wrong or missing password: return password form template response
				$embedSuffix = $embedded === '1' ? '?embedded=1' : '';
				$params = [
					'action' => $this->urlGenerator->linkToRouteAbsolute('gpxpod.page.publicIndex', ['shareToken' => $shareToken]) . $embedSuffix,
				];
				// if a password was given, it is incorrect
				$wrongPassword = $password !== null;
				if ($wrongPassword) {
					$params['wrong'] = true;
				}
				$response = new PublicTemplateResponse(Application::APP_ID, 'sharePassword', $params);
				$response->setHeaderTitle($this->l10n->t('GpxPod public access'));
				$response->setFooterVisible(false);
				$csp = new ContentSecurityPolicy();
				$csp->addAllowedFrameAncestorDomain('*');
				$response->setContentSecurityPolicy($csp);
				if ($wrongPassword) {
					$response->throttle(['invalid_share_password' => $shareToken]);
				}
				return $response;
			}
			// the password is correct: remember it in the session so the
			// following data requests are authenticated without carrying
			// the password in URLs
			$this->session->set(self::SHARE_PASSWORD_SESSION_KEY . $shareToken, $share->getId());
		}

		// if not: return real public index with initial state
		return $this->getPublicTemplate($share, $path, $embedded === '1');
	}

	/**
	 * Path of a node relative to the user folder, like paths are stored in the DB.
	 * getInternalPath() cannot be used as it is relative to the underlying
	 * storage root, not to the user folder (external mounts, group folders,
	 * files shared to the user).
	 * @param string $userId
	 * @param Node $node
	 * @return string
	 * @throws NoUserException
	 */
	private function getUserRelativePath(string $userId, Node $node): string {
		$userFolderPath = $this->root->getUserFolder($userId)->getPath();
		$relativePath = str_replace($userFolderPath, '', $node->getPath());
		$relativePath = str_replace('//', '/', $relativePath);
		return $relativePath === '' ? '/' : $relativePath;
	}

	/**
	 * Resolve a node of a share in the user folder of the user who shared it.
	 * IShare::getNode() returns the node in the share owner's view, while DB
	 * paths are stored relative to the folder of the user who opened the files
	 * in gpxpod (the share initiator).
	 * @param IShare $share
	 * @param Node $node
	 * @return Node
	 * @throws NotFoundException when the share initiator has no access to the node
	 */
	private function getSharedByViewNode(IShare $share, Node $node): Node {
		$sharedBy = $share->getSharedBy();
		$nodes = $this->root->getUserFolder($sharedBy)->getById($node->getId());
		if (empty($nodes)) {
			throw new NotFoundException('Node not accessible by ' . $sharedBy);
		}
		return $nodes[0];
	}

	/**
	 * @param IShare $share
	 * @param string|null $password
	 * @param string|null $path
	 * @param bool $embeded
	 * @return TemplateResponse
	 * @throws LockedException
	 * @throws MultipleObjectsReturnedException
	 * @throws NoUserException
	 * @throws NotFoundException
	 * @throws NotPermittedException
	 * @throws \OCP\DB\Exception
	 * @throws AppConfigTypeConflictException
	 */
	private function getPublicTemplate(IShare $share, ?string $path, bool $embeded = false): TemplateResponse {
		// the public page presents the data of the user who created the link,
		// so their settings and tile servers apply
		$sharedBy = $share->getSharedBy();
		$adminMaptilerApiKey = $this->appConfig->getValueString(Application::APP_ID, 'maptiler_api_key', lazy: true);
		$maptilerApiKey = $this->toolsService->getEncryptedUserValue($sharedBy, 'maptiler_api_key') ?: $adminMaptilerApiKey;
		$settings = [
			'show_mouse_position_control' => '1',
			'global_track_colorization' => '0',
			'show_marker_cluster' => '0',
		];
		// the terrain tile server URL may contain credentials:
		// only expose it to the client when it is not proxied through Nextcloud
		$terrainTileServer = $this->appConfig->getValueString(Application::APP_ID, 'terrain_tile_server', lazy: true);
		if ($this->mapService->isProxyEnabled()) {
			// tile requests go through the server: the MapTiler key must not
			// reach anonymous visitors of public pages, the proxy applies it server-side
			$settings['terrain_tile_server_proxied'] = $terrainTileServer !== '';
		} else {
			// the browser talks to MapTiler directly: the key is required
			$settings['maptiler_api_key'] = $maptilerApiKey;
			$settings['terrain_tile_server'] = $terrainTileServer;
		}
		$settings = $this->getDefaultSettings($settings);

		$userTileServers = $this->tileServerMapper->getTileServersOfUser($sharedBy);
		$adminTileServers = $this->tileServerMapper->getTileServersOfUser(null);
		$extraTileServers = array_merge($userTileServers, $adminTileServers);
		$settings['extra_tile_servers'] = $extraTileServers;

		$state = [
			'shareToken' => $share->getToken(),
			'directories' => [],
			'settings' => $settings,
		];

		$attributes = $share->getAttributes();
		$state['shareDownloadAllowed'] = ($attributes?->getAttribute('permissions', 'download') !== false)
			&& !$share->getHideDownload();
		$state['shareRootPath'] = null;

		try {
			$shareNode = $this->getSharedByViewNode($share, $share->getNode());
		} catch (NotFoundException $e) {
			return $this->getDoesNotExistErrorPage();
		}
		if ($shareNode instanceof File) {
			$state['shareTargetType'] = 'file';
			try {
				$state['directories'] = [
					$share->getToken() => [
						'id' => $share->getToken(),
						'path' => $this->l10n->t('Public link'),
						'isOpen' => true,
						'sortOrder' => 0,
						'sortAscending' => true,
						'displayRecursive' => false,
						'tracks' => [
							'0' => $this->getPublicTrack($share, $shareNode),
						],
						'pictures' => [],
						'loading' => false,
					],
				];
			} catch (DoesNotExistException $e) {
				return $this->getDoesNotExistErrorPage();
			}
			$targetNode = $shareNode;
		} elseif ($shareNode instanceof Folder) {
			$state['shareRootPath'] = $this->getUserRelativePath($sharedBy, $shareNode);
			if ($path === null) {
				$state['shareTargetType'] = 'folder';

				// pictures
				$directoryPath = $this->getUserRelativePath($sharedBy, $shareNode);
				$dbDir = $this->directoryMapper->getDirectoryOfUserByPath($directoryPath, $sharedBy);
				$picturesArray = $this->processService->getGeoPicsFromFolder($sharedBy, $directoryPath, $dbDir->getId(), false);
				$picturesArray = array_map(static function (array $pic) {
					unset($pic['directory_id']);
					$pic['path'] = '/' . basename($pic['path']);
					return $pic;
				}, $picturesArray);

				try {
					$state['directories'] = [
						$share->getToken() => [
							'id' => $share->getToken(),
							'path' => $shareNode->getName(),
							'isOpen' => true,
							'sortOrder' => 0,
							'sortAscending' => true,
							'displayRecursive' => false,
							'tracks' => $this->getPublicDirectoryTracks($share, $shareNode),
							'pictures' => $picturesArray,
							'loading' => false,
						],
					];
				} catch (DoesNotExistException $e) {
					return $this->getDoesNotExistErrorPage();
				}
				$targetNode = $shareNode;
			} else {
				if ($shareNode->nodeExists($path)) {
					$targetNode = $shareNode->get($path);
					if ($targetNode instanceof File) {
						$state['shareTargetType'] = 'file';
						try {
							$state['directories'] = [
								$share->getToken() => [
									'id' => $share->getToken(),
									'path' => $this->l10n->t('Public link'),
									'isOpen' => true,
									'sortOrder' => 0,
									'sortAscending' => true,
									'displayRecursive' => false,
									'tracks' => [
										'0' => $this->getPublicTrack($share, $targetNode),
									],
									'pictures' => [],
									'loading' => false,
								],
							];
						} catch (DoesNotExistException $e) {
							return $this->getDoesNotExistErrorPage();
						}
					} elseif ($targetNode instanceof Folder) {
						$state['shareTargetType'] = 'folder';
						try {
							$state['directories'] = [
								$share->getToken() => [
									'id' => $share->getToken(),
									'path' => $shareNode->getName() . '/' . ltrim($path, '/'),
									'isOpen' => true,
									'sortOrder' => 0,
									'sortAscending' => true,
									'displayRecursive' => false,
									'tracks' => $this->getPublicDirectoryTracks($share, $targetNode),
									'pictures' => [],
									'loading' => false,
								],
							];
						} catch (DoesNotExistException $e) {
							return $this->getDoesNotExistErrorPage();
						}
					}
				} else {
					$response = new TemplateResponse(
						'',
						'error',
						[
							'errors' => [
								['error' => $this->l10n->t('Path not found in share')],
							],
						],
						TemplateResponse::RENDER_AS_ERROR
					);
					$response->setStatus(Http::STATUS_NOT_FOUND);
					$response->throttle(['path_not_found' => $path, 'share_token' => $share->getToken()]);
					return $response;
				}
			}
		}

		$this->initialStateService->provideInitialState('gpxpod-state', $state);

		if ($embeded) {
			$response = new TemplateResponse(Application::APP_ID, 'newMain', [], TemplateResponse::RENDER_AS_BASE);
		} else {
			$response = new PublicTemplateResponse(Application::APP_ID, 'newMain');
			$response->setHeaderTitle($targetNode->getName());
			$response->setHeaderDetails(
				$targetNode instanceof File
					? $this->l10n->t('GpxPod public file share')
					: $this->l10n->t('GpxPod public directory share')
			);
			$response->setFooterVisible(false);

			// same download button as native public share pages
			if ($share->canDownload() && !$share->getHideDownload()) {
				$params = [
					'token' => $share->getToken(),
					'filename' => $targetNode->getName(),
				];
				// target inside the share, e.g. subfolder or file within a shared directory
				$relativePath = substr($targetNode->getInternalPath(), strlen($shareNode->getInternalPath()));
				if ($relativePath !== '') {
					$params['path'] = $relativePath;
				}
				$response->setHeaderActions([
					new SimpleMenuAction(
						'download',
						$this->l10n->t('Download'),
						'icon-download',
						$this->urlGenerator->linkToRouteAbsolute('files_sharing.sharecontroller.downloadShare', $params),
						0,
						(string)$targetNode->getSize(),
					),
				]);
			}
		}
		$csp = new ContentSecurityPolicy();
		$this->mapService->addPageCsp($csp, $extraTileServers);
		$csp->addAllowedFrameAncestorDomain('*');
		$response->setContentSecurityPolicy($csp);
		return $response;
	}

	/**
	 * @return TemplateResponse
	 */
	private function getDoesNotExistErrorPage(): TemplateResponse {
		$response = new TemplateResponse(
			'',
			'error',
			[
				'errors' => [
					['error' => $this->l10n->t('Track or directory has never been accessed by its owner')],
				],
			],
			TemplateResponse::RENDER_AS_ERROR
		);
		$response->setStatus(Http::STATUS_NOT_FOUND);
		//		$response->throttle(['path_not_found' => $path, 'share_token' => $share->getToken()]);
		return $response;
	}

	/**
	 * @param IShare $share
	 * @param Folder $sharedDir
	 * @return array
	 * @throws DoesNotExistException
	 * @throws MultipleObjectsReturnedException
	 * @throws NoUserException
	 * @throws NotFoundException
	 * @throws NotPermittedException
	 * @throws \OCP\DB\Exception
	 */
	private function getPublicDirectoryTracks(IShare $share, Folder $sharedDir): array {
		$sharedBy = $share->getSharedBy();
		$directoryPath = $this->getUserRelativePath($sharedBy, $sharedDir);
		//		try {
		$dbDir = $this->directoryMapper->getDirectoryOfUserByPath($directoryPath, $sharedBy);
		//		} catch (\OCP\DB\Exception | DoesNotExistException $e) {
		//			TODO handle this error
		//		}
		$this->processService->processGpxFiles($sharedBy, $dbDir->getId(), true, true, false);

		$dbTracks = $this->trackMapper->getDirectoryTracksOfUser($sharedBy, $dbDir->getId());

		$jsonTracks = array_map(static function (\OCA\GpxPod\Db\Track $track) use ($share) {
			$jsonTrack = $track->jsonSerialize();
			$jsonTrack['geojson'] = null;
			$jsonTrack['onTop'] = false;
			$jsonTrack['loading'] = false;
			$jsonTrack['directoryId'] = $share->getToken();
			$jsonTrack['trackpath'] = basename($jsonTrack['trackpath']);
			$jsonTrack['color'] = $jsonTrack['color'] ?? '#0693e3';
			$decodedMarker = json_decode($jsonTrack['marker'], true);
			foreach (Application::MARKER_FIELDS as $k => $v) {
				$jsonTrack[$k] = $decodedMarker[$k];
			}
			unset($jsonTrack['marker']);
			return $jsonTrack;
		}, $dbTracks);

		$tracksById = [];
		foreach ($jsonTracks as $jsonTrack) {
			$tracksById[$jsonTrack['id']] = $jsonTrack;
		}

		return $tracksById;
	}

	/**
	 * @param string $shareToken
	 * @param int $trackId
	 * @param string|null $password
	 * @return DataResponse
	 * @throws LockedException
	 * @throws MultipleObjectsReturnedException
	 * @throws NoUserException
	 * @throws NotFoundException
	 * @throws NotPermittedException
	 * @throws \OCP\DB\Exception
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[PublicPage]
	#[BruteForceProtection(action: 'gpxpodPublicIndex')]
	public function getPublicDirectoryTrackGeojson(string $shareToken, int $trackId): DataResponse {
		// check if share exists
		try {
			$share = $this->shareManager->getShareByToken($shareToken);
		} catch (ShareNotFound $e) {
			$response = new DataResponse('', Http::STATUS_NOT_FOUND);
			$response->throttle(['share_not_found' => $shareToken]);
			return $response;
		}
		// the password was validated when the share page was opened and is
		// remembered in the session: no password must travel in URLs
		$sharePassword = $share->getPassword();
		if ($sharePassword
			&& $this->session->get(self::SHARE_PASSWORD_SESSION_KEY . $shareToken) !== $share->getId()) {
			return new DataResponse('p', Http::STATUS_NOT_FOUND);
		}

		$sharedBy = $share->getSharedBy();

		try {
			$dbTrack = $this->trackMapper->getTrackOfUser($trackId, $sharedBy);
		} catch (DoesNotExistException $e) {
			return new DataResponse('t', Http::STATUS_NOT_FOUND);
		}

		$dirId = $dbTrack->getDirectoryId();

		try {
			$dbDir = $this->directoryMapper->getDirectoryOfUser($dirId, $sharedBy);
		} catch (DoesNotExistException $e) {
			return new DataResponse('d', Http::STATUS_NOT_FOUND);
		}

		try {
			$sharedNode = $this->getSharedByViewNode($share, $share->getNode());
		} catch (NotFoundException $e) {
			return new DataResponse('s', Http::STATUS_NOT_FOUND);
		}
		$sharedPath = $this->getUserRelativePath($sharedBy, $sharedNode);
		if ($sharedNode instanceof File) {
			// the shared file must be the requested track
			if ($dbTrack->getTrackpath() !== $sharedPath) {
				return new DataResponse('s', Http::STATUS_NOT_FOUND);
			}
		} else {
			// 2 ways it's correct:
			// - the dir pointed by the share is the track dir
			// - the dir pointed by the share is a parent of the track dir
			$sharedPathPrefix = rtrim($sharedPath, '/') . '/';
			if ($dbDir->getPath() !== $sharedPath && !str_starts_with($dbDir->getPath(), $sharedPathPrefix)) {
				return new DataResponse('s', Http::STATUS_NOT_FOUND);
			}
		}

		$userFolder = $this->root->getUserFolder($sharedBy);
		$cleanPath = str_replace(['../', '..\\'], '', $dbTrack->getTrackpath());
		if ($userFolder->nodeExists($cleanPath)) {
			$file = $userFolder->get($cleanPath);
			if ($file instanceof File) {
				if (preg_match('/\.gpx$/i', $file->getName()) === 1) {
					$geojsonArray = $this->conversionService->gpxToGeojson($file->getContent());
					$result = [
						'geojson' => $geojsonArray,
						'extensions' => $this->conversionService->getGeojsonPointsExtensionCount($geojsonArray),
					];
					return new DataResponse($result);
				}
			}
		}

		return new DataResponse('e', Http::STATUS_BAD_REQUEST);
	}

	/**
	 * @param IShare $share
	 * @param File $trackFile
	 * @return array
	 * @throws DoesNotExistException
	 * @throws LockedException
	 * @throws MultipleObjectsReturnedException
	 * @throws NotPermittedException
	 * @throws \OCP\DB\Exception
	 */
	private function getPublicTrack(IShare $share, File $trackFile): array {
		$sharedBy = $share->getSharedBy();
		$trackPath = $this->getUserRelativePath($sharedBy, $trackFile);
		//		try {
		$tracks = $this->trackMapper->getTracksOfUserByPath($sharedBy, $trackPath);
		//		} catch (DoesNotExistException $e) {
		//			 TODO process the parent directory (problem, we now pass dirId to processService->processGpxFiles())
		//		}
		if (empty($tracks)) {
			throw new DoesNotExistException('');
		}
		$track = $tracks[0];
		$jsonTrack = $track->jsonSerialize();
		$jsonTrack['id'] = 0;
		$jsonTrack['isEnabled'] = true;

		$geojsonArray = $this->conversionService->gpxToGeojson($trackFile->getContent());
		$jsonTrack['geojson'] = $geojsonArray;
		$jsonTrack['extensions'] = $this->conversionService->getGeojsonPointsExtensionCount($geojsonArray);

		$jsonTrack['onTop'] = false;
		$jsonTrack['loading'] = false;
		$jsonTrack['colorExtensionCriteria'] = '';
		$jsonTrack['colorExtensionCriteriaType'] = '';
		$jsonTrack['directoryId'] = $share->getToken();
		$jsonTrack['trackpath'] = basename($jsonTrack['trackpath']);
		$jsonTrack['color'] = $jsonTrack['color'] ?? '#0693e3';
		$decodedMarker = json_decode($jsonTrack['marker'], true);
		foreach (Application::MARKER_FIELDS as $k => $v) {
			$jsonTrack[$k] = $decodedMarker[$k];
		}
		unset($jsonTrack['marker']);
		return $jsonTrack;
	}

	/**
	 * @param array $settings
	 * @return array
	 */
	private function getDefaultSettings(array $settings): array {
		$settings['app_version'] = $this->appConfig->getValueString(Application::APP_ID, 'installed_version');
		// for vue reactive props, initialize missing ones that have an immediate effect on the map
		if (!isset($settings['chart_hover_show_detailed_popup'])) {
			$settings['chart_hover_show_detailed_popup'] = '0';
		}
		if (!isset($settings['follow_chart_hover'])) {
			$settings['follow_chart_hover'] = '1';
		}
		if (!isset($settings['global_track_colorization'])) {
			$settings['global_track_colorization'] = '0';
		}
		if (!isset($settings['show_marker_cluster'])) {
			$settings['show_marker_cluster'] = '1';
		}
		if (!isset($settings['show_picture_cluster'])) {
			$settings['show_picture_cluster'] = '1';
		}
		if (!isset($settings['chart_x_axis'])) {
			$settings['chart_x_axis'] = 'time';
		}
		if (!isset($settings['chart_datasets'])) {
			$settings['chart_datasets'] = '';
		}
		if (!isset($settings['chart_zoom_shift_required'])) {
			$settings['chart_zoom_shift_required'] = '1';
		}
		if (!isset($settings['chart_y_scale'])) {
			$settings['chart_y_scale'] = 'none';
		}
		if (!isset($settings['nav_tracks_filter_map_bounds'])) {
			$settings['nav_tracks_filter_map_bounds'] = '';
		}
		if (!isset($settings['nav_show_hovered_dir_bounds'])) {
			$settings['nav_show_hovered_dir_bounds'] = '';
		}
		if (!isset($settings['show_mouse_position_control'])) {
			$settings['show_mouse_position_control'] = '';
		}
		if (!isset($settings['use_terrain'])) {
			$settings['use_terrain'] = '';
		}
		if (!isset($settings['use_globe'])) {
			$settings['use_globe'] = '';
		}
		if (!isset($settings['use_sky'])) {
			$settings['use_sky'] = '1';
		}
		if (!isset($settings['compact_mode'])) {
			$settings['compact_mode'] = '0';
		}
		if (!isset($settings['selected_directory_id'])) {
			$settings['selected_directory_id'] = '';
		}
		if (!isset($settings['mapStyle'])) {
			$settings['mapStyle'] = 'streets';
		}
		if (!isset($settings['fontScale'])) {
			$settings['fontScale'] = 100;
		}
		if (!isset($settings['line_border'])) {
			$settings['line_border'] = '1';
		}
		if (!isset($settings['direction_arrows'])) {
			$settings['direction_arrows'] = '0';
		}
		if (!isset($settings['line_opacity'])) {
			$settings['line_opacity'] = '1';
		}
		if (!isset($settings['tooltip_opacity'])) {
			$settings['tooltip_opacity'] = '0.6';
		}
		if (!isset($settings['line_width'])) {
			$settings['line_width'] = '5';
		}
		if (!isset($settings['arrows_scale_factor'])) {
			$settings['arrows_scale_factor'] = '1';
		}
		if (!isset($settings['arrows_spacing'])) {
			$settings['arrows_spacing'] = '200';
		}
		if (!isset($settings['terrainExaggeration'])) {
			$settings['terrainExaggeration'] = 2.5;
		} else {
			$settings['terrainExaggeration'] = (float)$settings['terrainExaggeration'];
		}
		return $settings;
	}

	/**
	 * @param int $id
	 * @param bool $isOpen
	 * @param int|null $sortOrder
	 * @param bool|null $sortAscending
	 * @param bool|null $displayRecursive
	 * @return DataResponse
	 * @throws \OCP\DB\Exception
	 */
	#[NoAdminRequired]
	public function updateDirectory(
		int $id, ?bool $isOpen = null, ?int $sortOrder = null,
		?bool $sortAscending = null, ?bool $displayRecursive = null,
	): DataResponse {
		$this->directoryMapper->updateDirectory($id, $this->userId, null, $isOpen, $sortOrder, $sortAscending, $displayRecursive);
		return new DataResponse();
	}

	/**
	 * @param int $id
	 * @param bool|null $isEnabled
	 * @param string|null $color
	 * @param int|null $colorCriteria
	 * @param int|null $directoryId
	 * @return DataResponse
	 * @throws DoesNotExistException
	 * @throws MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 */
	#[NoAdminRequired]
	public function updateTrack(
		int $id, ?bool $isEnabled = null, ?string $color = null, ?int $colorCriteria = null, ?int $directoryId = null,
	): DataResponse {
		if ($color !== null && preg_match('/^#[0-9a-fA-F]{3,8}$/', $color) !== 1) {
			return new DataResponse('Invalid color', Http::STATUS_BAD_REQUEST);
		}
		try {
			$track = $this->trackMapper->getTrackOfUser($id, $this->userId);
		} catch (DoesNotExistException $e) {
			return new DataResponse('Track not found', Http::STATUS_BAD_REQUEST);
		}
		$newTrackPath = null;
		if ($directoryId !== null) {
			$newTrackPath = $this->processService->getNewTrackPath($track->getTrackpath(), $directoryId, $this->userId);
		}
		$updatedTrack = $this->trackMapper->updateTrack(
			$id, $this->userId, null, null, $isEnabled, $color, $colorCriteria, $directoryId, $newTrackPath
		);

		// if we move the file before the database update query, the query is not effective...
		if ($directoryId !== null && $newTrackPath !== null) {
			$this->processService->moveTrack($this->userId, $track->getTrackpath(), $newTrackPath);
		}
		return new DataResponse($updatedTrack);
	}

	/**
	 * @param int $id
	 * @param float|null $before
	 * @param float|null $after
	 * @return DataResponse
	 */
	#[NoAdminRequired]
	public function cutTrack(int $id, ?float $before = null, ?float $after = null): DataResponse {
		if ($before === null && $after === null) {
			return new DataResponse('before_after_undefined', Http::STATUS_BAD_REQUEST);
		}
		try {
			$track = $this->trackMapper->getTrackOfUser($id, $this->userId);
		} catch (DoesNotExistException $e) {
			return new DataResponse('Track not found', Http::STATUS_BAD_REQUEST);
		}
		$track = $this->processService->cutTrack($id, $this->userId, $before, $after);
		$jsonTrack = $track->jsonSerialize();
		$jsonTrack['extensions'] = null;
		$jsonTrack['geojson'] = null;
		$jsonTrack['onTop'] = false;
		$jsonTrack['loading'] = false;
		$jsonTrack['color'] = $jsonTrack['color'] ?? '#0693e3';
		$decodedMarker = json_decode($jsonTrack['marker'], true);
		foreach (Application::MARKER_FIELDS as $k => $v) {
			$jsonTrack[$k] = $decodedMarker[$k];
		}
		unset($jsonTrack['marker']);
		return new DataResponse($jsonTrack);
	}

	/**
	 * @param int $id
	 * @param bool|null $isEnabled
	 * @return DataResponse
	 */
	#[NoAdminRequired]
	public function updateDirectoryTracks(int $id, ?bool $isEnabled = null): DataResponse {
		return new DataResponse($this->trackMapper->updateDirectoryTracks($id, $this->userId, $isEnabled));
	}

	/**
	 * no CSRF because this can be called from the files app
	 *
	 * @param string $path
	 * @param bool $displayRecursive
	 * @return DataResponse
	 * @throws NoUserException
	 * @throws NotFoundException
	 * @throws NotPermittedException
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function addDirectory(string $path, bool $displayRecursive = false): DataResponse {
		if ($displayRecursive) {
			return $this->addDirectoryRecursive($path);
		}
		$userFolder = $this->root->getUserFolder($this->userId);

		$cleanPath = str_replace(['../', '..\\'], '', $path);
		if ($userFolder->nodeExists($cleanPath)) {
			try {
				$dir = $this->directoryMapper->createDirectory($cleanPath, $this->userId, false);
				$addedId = $dir->getId();
			} catch (\OCP\DB\Exception $e) {
				return new DataResponse('Impossible to insert. ' . $e->getMessage(), Http::STATUS_BAD_REQUEST);
			}
			return new DataResponse($addedId);
		} else {
			return new DataResponse($cleanPath . ' does not exist', Http::STATUS_BAD_REQUEST);
		}
	}

	/**
	 * @param string $path
	 * @return DataResponse
	 * @throws NoUserException
	 * @throws NotFoundException
	 * @throws NotPermittedException
	 */
	#[NoAdminRequired]
	public function addDirectoryRecursive(string $path): DataResponse {
		$userFolder = $this->root->getUserFolder($this->userId);
		$userFolderPath = $userFolder->getPath();

		$cleanPath = str_replace(['../', '..\\'], '', $path);
		if ($userFolder->nodeExists($cleanPath)) {
			$folder = $userFolder->get($cleanPath);
			if (!$folder instanceof Folder) {
				return new DataResponse($cleanPath . ' is not a directory', Http::STATUS_BAD_REQUEST);
			}

			// DIRS array population
			$optionValues = $this->processService->getSharedMountedOptionValue($this->userId);
			$sharedAllowed = $optionValues['sharedAllowed'];
			$mountedAllowed = $optionValues['mountedAllowed'];
			$showPicsOnlyFolders = $this->userConfig->getValueString($this->userId, Application::APP_ID, 'showpicsonlyfold', 'true', lazy: true);
			$searchJpg = ($showPicsOnlyFolders === 'true');
			$extensions = array_keys(ConversionService::fileExtToGpsbabelFormat);
			if ($searchJpg) {
				$extensions = array_merge($extensions, ['.jpg']);
			}
			$files = $this->processService->searchFilesWithExt($folder, $sharedAllowed, $mountedAllowed, $extensions);
			$allDirs = [];
			foreach ($files as $file) {
				if ($file instanceof File
					// name extension is supported
					&& (
						in_array('.' . pathinfo($file->getName(), PATHINFO_EXTENSION), array_keys(ConversionService::fileExtToGpsbabelFormat))
						|| in_array('.' . pathinfo($file->getName(), PATHINFO_EXTENSION), $this->upperExtensions)
					)
				) {
					$rel_dir = str_replace($userFolderPath, '', dirname($file->getPath()));
					$rel_dir = str_replace('//', '/', $rel_dir);
					if ($rel_dir === '') {
						$rel_dir = '/';
					}
					if (!in_array($rel_dir, $allDirs)) {
						$allDirs[] = $rel_dir;
					}
				}
			}

			// add each directory
			$addedDirs = [];
			foreach ($allDirs as $path) {
				try {
					$insertedDir = $this->directoryMapper->createDirectory($path, $this->userId, false);
					$addedDirs[] = $insertedDir->jsonSerialize();
				} catch (\OCP\DB\Exception $e) {
					// ignore this dir
				}
			}
			return new DataResponse($addedDirs);
		} else {
			return new DataResponse($cleanPath . ' does not exist', Http::STATUS_BAD_REQUEST);
		}
	}

	/**
	 * @param int $id
	 * @return DataResponse
	 * @throws MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 */
	#[NoAdminRequired]
	public function deleteDirectory(int $id): DataResponse {
		try {
			$dir = $this->directoryMapper->getDirectoryOfUser($id, $this->userId);
		} catch (DoesNotExistException $e) {
			return new DataResponse('Directory not found', Http::STATUS_BAD_REQUEST);
		}
		$this->directoryMapper->delete($dir);
		$this->trackMapper->deleteDirectoryTracksForUser($this->userId, $id);
		return new DataResponse('');
	}

	/**
	 * @param string $userId
	 * @return array
	 * @throws \OCP\DB\Exception
	 */
	#[NoAdminRequired]
	public function getDirectories(string $userId): array {
		return array_map(static function (Directory $directory) {
			return $directory->jsonSerialize();
		}, $this->directoryMapper->getDirectoriesOfUser($userId));
	}

	/**
	 * @param int $id
	 * @return DataResponse
	 * @throws LockedException
	 * @throws MultipleObjectsReturnedException
	 * @throws NoUserException
	 * @throws NotFoundException
	 * @throws NotPermittedException
	 * @throws \OCP\DB\Exception
	 */
	#[NoAdminRequired]
	public function getGeojson(int $id): DataResponse {
		try {
			$dbTrack = $this->trackMapper->getTrackOfUser($id, $this->userId);
		} catch (DoesNotExistException $e) {
			return new DataResponse('Track not found', Http::STATUS_BAD_REQUEST);
		}

		$path = $dbTrack->getTrackpath();
		$userFolder = $this->root->getUserFolder($this->userId);

		$cleanPath = str_replace(['../', '..\\'], '', $path);
		if ($userFolder->nodeExists($cleanPath)) {
			$file = $userFolder->get($cleanPath);
			if ($file instanceof File) {
				if (str_ends_with($file->getName(), '.GPX') || str_ends_with($file->getName(), '.gpx')) {
					$cache = $this->cacheFactory->createDistributed(Application::APP_ID);
					$geojsonCacheKey = ProcessService::getGeojsonCacheKey($file, $this->userId);
					$cachedResult = $cache->get($geojsonCacheKey);
					if ($cachedResult !== null) {
						return new DataResponse($cachedResult);
					}
					$geojsonArray = $this->conversionService->gpxToGeojson($file->getContent());
					$result = [
						'geojson' => $geojsonArray,
						'extensions' => $this->conversionService->getGeojsonPointsExtensionCount($geojsonArray),
					];
					$cache->set($geojsonCacheKey, $result);
					return new DataResponse($result);
				}
			}
		}

		return new DataResponse('', Http::STATUS_BAD_REQUEST);
	}

	/**
	 * @param int $id
	 * @return DataResponse
	 * @throws GenericFileException
	 * @throws LockedException
	 * @throws MultipleObjectsReturnedException
	 * @throws NoUserException
	 * @throws NotFoundException
	 * @throws NotPermittedException
	 * @throws \OCP\DB\Exception
	 */
	#[NoAdminRequired]
	public function processTrackElevations(int $id): DataResponse {
		try {
			$dbTrack = $this->trackMapper->getTrackOfUser($id, $this->userId);
		} catch (DoesNotExistException $e) {
			return new DataResponse('Track not found', Http::STATUS_BAD_REQUEST);
		}

		$path = $dbTrack->getTrackpath();
		$userFolder = $this->root->getUserFolder($this->userId);

		$cleanPath = str_replace(['../', '..\\'], '', $path);
		if ($userFolder->nodeExists($cleanPath)) {
			$file = $userFolder->get($cleanPath);
			if ($file instanceof File) {
				if (str_ends_with($file->getName(), '.GPX') || str_ends_with($file->getName(), '.gpx')) {
					$gpxContent = $this->toolsService->remove_utf8_bom($file->getContent());
					$gpxContent = $this->toolsService->sanitizeGpxContent($gpxContent);
					try {
						$gpxContent = $this->conversionService->sanitizeGpxExtensions($gpxContent);
					} catch (Exception|Throwable $e) {
						$this->logger->warning('Error in sanitizeGpxExtensions', ['app' => Application::APP_ID, 'exception' => $e]);
					}
					$gpx = new phpGPX();
					$gpxFile = $gpx->parse($gpxContent);
					try {
						$correctedGpxFile = $this->elevationService->correctElevations($gpxFile);
					} catch (Exception $e) {
						$this->logger->warning('Error in elevation correction', ['app' => Application::APP_ID, 'exception' => $e]);
						return new DataResponse('Elevation correction error: ' . $e->getMessage(), Http::STATUS_BAD_REQUEST);
					}
					// save to dir
					$dirId = $dbTrack->getDirectoryId();
					try {
						$dbDir = $this->directoryMapper->getDirectoryOfUser($dirId, $this->userId);
					} catch (DoesNotExistException $e) {
						return new DataResponse('Directory not found', Http::STATUS_BAD_REQUEST);
					}
					/** @var Folder $targetDirectory */
					$targetDirectory = $userFolder->get($dbDir->getPath());
					if (str_ends_with($file->getName(), '.GPX')) {
						$newName = preg_replace('/\.GPX$/', '_corrected.GPX', $file->getName());
					} else {
						$newName = preg_replace('/\.gpx$/', '_corrected.gpx', $file->getName());
					}
					if ($targetDirectory->nodeExists($newName)) {
						/** @var File $targetFile */
						$targetFile = $targetDirectory->get($newName);
						$targetFile->putContent($correctedGpxFile->toXML()->saveXML());
					} else {
						$targetDirectory->newFile($newName, $correctedGpxFile->toXML()->saveXML());
					}
					return new DataResponse('');
				}
			}
		}

		return new DataResponse('Track not found', Http::STATUS_BAD_REQUEST);
	}

	/**
	 * Ajax markers json retrieval from DB
	 *
	 * First convert kml, tcx... files if necessary.
	 * Then copy files to a temporary directory (decrypt them if necessary).
	 * Then correct elevations if it was asked.
	 * Then process the files to produce marker content.
	 * Then INSERT or UPDATE the database with processed data.
	 * Then get the markers for all gpx files in the target folder
	 * Then clean useless database entries (for files that no longer exist)
	 *
	 * @param int $id
	 * @param string $directoryPath
	 * @param bool $processAll
	 * @return DataResponse
	 * @throws DoesNotExistException
	 * @throws InvalidPathException
	 * @throws MultipleObjectsReturnedException
	 * @throws NoUserException
	 * @throws NotFoundException
	 * @throws NotPermittedException
	 * @throws \OCP\DB\Exception
	 */
	#[NoAdminRequired]
	public function getTrackMarkersJson(int $id, string $directoryPath, bool $processAll = false): DataResponse {
		try {
			$dbDir = $this->directoryMapper->getDirectoryOfUser($id, $this->userId);
		} catch (\OCP\DB\Exception|DoesNotExistException $e) {
			return new DataResponse(['error' => 'No such directory'], Http::STATUS_NOT_FOUND);
		}

		if ($dbDir->getPath() !== $directoryPath) {
			return new DataResponse(['error' => 'No such directory'], Http::STATUS_NOT_FOUND);
		}
		$userFolder = $this->root->getUserFolder($this->userId);

		try {
			$dbDir = $this->directoryMapper->getDirectoryOfUserByPath($directoryPath, $this->userId);
		} catch (\OCP\DB\Exception|DoesNotExistException $e) {
			return new DataResponse(['error' => 'No such directory'], Http::STATUS_NOT_FOUND);
		}
		if (!$userFolder->nodeExists($directoryPath)) {
			return new DataResponse(['error' => 'No such directory'], Http::STATUS_NOT_FOUND);
		}
		$folder = $userFolder->get($directoryPath);
		if (!$folder instanceof Folder) {
			return new DataResponse(['error' => 'This directory is not a directory'], Http::STATUS_BAD_REQUEST);
		}

		$displayRecursive = $dbDir->getDisplayRecursive() === 1;
		$optionValues = $this->processService->getSharedMountedOptionValue($this->userId);
		$sharedAllowed = $optionValues['sharedAllowed'];
		$mountedAllowed = $optionValues['mountedAllowed'];

		// Convert KML to GPX
		// only if we want to display a folder AND it exists AND we want
		// to compute AND we find GPSBABEL AND file was not already converted

		if ($directoryPath === '/') {
			$directoryPath = '';
		}

		$filesByExtension = [];
		foreach (ConversionService::fileExtToGpsbabelFormat as $ext => $gpsbabel_fmt) {
			$filesByExtension[$ext] = [];
		}

		if ($displayRecursive) {
			$extensions = array_keys(ConversionService::fileExtToGpsbabelFormat);
			$dir = $userFolder->get($directoryPath);
			if (!$dir instanceof Folder) {
				throw new \Exception('This path is not a directory');
			}
			$files = $this->processService->searchFilesWithExt($dir, $sharedAllowed, $mountedAllowed, $extensions);
			foreach ($files as $file) {
				$fileext = '.' . strtolower(pathinfo($file->getName(), PATHINFO_EXTENSION));
				if ($sharedAllowed || !$file->isShared()) {
					$filesByExtension[$fileext][] = $file;
				}
			}
		} else {
			foreach ($folder->getDirectoryListing() as $ff) {
				if ($ff instanceof File) {
					$ffext = '.' . strtolower(pathinfo($ff->getName(), PATHINFO_EXTENSION));
					if (in_array($ffext, array_keys(ConversionService::fileExtToGpsbabelFormat))) {
						// if shared files are allowed or it is not shared
						if ($sharedAllowed || !$ff->isShared()) {
							$filesByExtension[$ffext][] = $ff;
						}
					}
				}
			}
		}

		$this->conversionService->convertFiles($userFolder, $directoryPath, $this->userId, $filesByExtension);

		// PROCESS gpx files and fill DB
		$this->processService->processGpxFiles($this->userId, $dbDir->getId(), $sharedAllowed, $mountedAllowed, $processAll, $displayRecursive);

		// build tracks array
		$dbTracks = $this->trackMapper->getDirectoryTracksOfUser($this->userId, $dbDir->getId());

		$that = $this;
		$filteredTracks = array_filter($dbTracks, static function (\OCA\GpxPod\Db\Track $dbTrack) use ($userFolder, $sharedAllowed, $that) {
			if ($userFolder->nodeExists($dbTrack->getTrackpath())) {
				$file = $userFolder->get($dbTrack->getTrackpath());
				return $file instanceof File && ($sharedAllowed || !$file->isShared());
			}
			// CLEANUP DB for non-existing files
			$that->trackMapper->delete($dbTrack);
			return false;
		});

		$jsonTracks = array_map(static function (\OCA\GpxPod\Db\Track $track) {
			$jsonTrack = $track->jsonSerialize();
			$jsonTrack['extensions'] = null;
			$jsonTrack['geojson'] = null;
			$jsonTrack['onTop'] = false;
			$jsonTrack['loading'] = false;
			$jsonTrack['color'] = $jsonTrack['color'] ?? '#0693e3';
			$decodedMarker = json_decode($jsonTrack['marker'], true);
			foreach (Application::MARKER_FIELDS as $k => $v) {
				$jsonTrack[$k] = $decodedMarker[$k];
			}
			unset($jsonTrack['marker']);
			return $jsonTrack;
		}, $filteredTracks);

		$tracksById = [];
		foreach ($jsonTracks as $jsonTrack) {
			$tracksById[$jsonTrack['id']] = $jsonTrack;
		}

		$picturesArray = $this->processService->getGeoPicsFromFolder($this->userId, $directoryPath, $id, false);

		return new DataResponse([
			'tracks' => $tracksById,
			'pictures' => $picturesArray,
		]);
	}

	/**
	 * delete from DB all entries referring to absent files
	 * optional parameter : folder to clean
	 */
	private function cleanDbFromAbsentFiles(string $userId, ?int $directoryId = null) {
		$userFolder = $this->root->getUserFolder($userId);

		/** @var \OCA\GpxPod\Db\Track[] $dbDirTracks */
		$dbDirTracks = $directoryId === null
			? $this->trackMapper->getTracksOfUser($userId)
			: $this->trackMapper->getDirectoryTracksOfUser($userId, $directoryId);
		foreach ($dbDirTracks as $dbDirTrack) {
			if ($userFolder->nodeExists($dbDirTrack->getTrackpath())) {
				$node = $userFolder->get($dbDirTrack->getTrackpath());
				if (!$node instanceof File) {
					// not a file
					$this->trackMapper->delete($dbDirTrack);
				}
			} else {
				// does not exist
				$this->trackMapper->delete($dbDirTrack);
			}
		}
	}

	#[NoAdminRequired]
	public function deleteTrack(int $id): DataResponse {
		return new DataResponse([
			'success' => $this->processService->deleteTrack($this->userId, $id),
		]);
	}

	#[NoAdminRequired]
	public function deleteTracks(array $ids): DataResponse {
		$deleted = [];
		$notDeleted = [];

		foreach ($ids as $id) {
			if ($this->processService->deleteTrack($this->userId, $id)) {
				$deleted[] = $id;
			} else {
				$notDeleted[] = $id;
			}
		}

		return new DataResponse([
			'deleted' => $deleted,
			'not_deleted' => $notDeleted,
		]);
	}

	/**
	 * @param int $dirId
	 * @return Response
	 * @throws \OCP\DB\Exception
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function getKml(int $dirId): Response {
		try {
			$dbDir = $this->directoryMapper->getDirectoryOfUser($dirId, $this->userId);
		} catch (DoesNotExistException|MultipleObjectsReturnedException $e) {
			$response = new Response();
			$response->setStatus(Http::STATUS_NOT_FOUND);
			return $response;
		}

		$dirName = basename($dbDir->getPath());
		$kmlData = $this->kmlConversionService->exportDirToKml($this->userId, $dbDir);
		$response = new DataDownloadResponse($kmlData, $dirName . '.GpxPod.kml', 'application/vnd.google-earth.kml+xml');
		return $response;
	}

	/**
	 * @param int $dirId
	 * @return Response
	 * @throws \OCP\DB\Exception
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function getKmz(int $dirId): Response {
		try {
			$dbDir = $this->directoryMapper->getDirectoryOfUser($dirId, $this->userId);
		} catch (DoesNotExistException|MultipleObjectsReturnedException $e) {
			$response = new Response();
			$response->setStatus(Http::STATUS_NOT_FOUND);
			return $response;
		}

		$dirName = basename($dbDir->getPath());
		$kmzData = $this->kmlConversionService->exportDirToKmz($this->userId, $dbDir);
		$response = new DataDownloadResponse($kmzData, $dirName . '.GpxPod.kmz', 'application/vnd.google-earth.kmz');
		return $response;
	}
}
