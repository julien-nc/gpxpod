<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2015 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GpxPod\Service;

use DateTime;
use DOMDocument;
use OCA\GpxPod\AppInfo\Application;
use OCP\Config\IUserConfig;
use OCP\Security\ICrypto;

class ToolsService {

	public function __construct(
		private ICrypto $crypto,
		private IUserConfig $userConfig,
	) {
	}

	/**
	 * Seconds precision is not enough for high frequency tracks: consecutive
	 * points of a 10 Hz recording can share the same second, making time
	 * deltas (and thus speeds) 0. Return float seconds with millisecond
	 * precision, the maximum precision GPX <time> values carry in practice.
	 */
	public static function timeToFloatSeconds(DateTime $time): float {
		// 'U' = epoch seconds, 'v' = 3-digit milliseconds
		return (float)($time->format('Uv')) / 1000;
	}

	public function getEncryptedUserValue(?string $userId, string $key): string {
		if ($userId === null) {
			return '';
		}
		$rawValue = $this->userConfig->getValueString($userId, Application::APP_ID, $key, lazy: true);
		if ($rawValue === '') {
			return '';
		}
		return $this->decryptUserValue($rawValue);
	}

	/**
	 * Decrypt a value stored by the app with ICrypto::encrypt().
	 * Fall back to the raw value when it is not valid ciphertext, e.g. a
	 * clear-text value left behind by an older app version or a manual edit,
	 * so that a bad stored value does not break the whole page.
	 */
	public function decryptUserValue(string $value): string {
		try {
			return $this->crypto->decrypt($value);
		} catch (\Throwable) {
			return $value;
		}
	}

	/**
	 * @param string $name
	 * @return DOMDocument
	 * @throws \DOMException
	 */
	public function createDomKmlWithHeaders(string $name): DOMDocument {
		$domKml = new DOMDocument('1.0', 'UTF-8');
		$domKml->formatOutput = true;

		$kml = $domKml->appendChild(
			$domKml->createElement('kml')
		);

		$kml->appendChild($domKml->createAttribute('xmlns'))
			->appendChild($domKml->createTextNode('http://www.opengis.net/kml/2.3'));
		$kml->appendChild($domKml->createAttribute('xmlns:atom'))
			->appendChild($domKml->createTextNode('http://www.w3.org/2005/Atom'));

		$document = $kml->appendChild($domKml->createElement('Document'));

		$document->appendChild($domKml->createElement('open'))->appendChild($domKml->createTextNode('1'));
		$document->appendChild($domKml->createElement('visibility'))->appendChild($domKml->createTextNode('1'));
		$document->appendChild($domKml->createElement('name'))->appendChild($domKml->createTextNode($name));
		$document->appendChild($domKml->createElement('atom:generator'))
			->appendChild($domKml->createTextNode('Nextcloud GpxPod'));

		return $domKml;
	}

	/**
	 * @return DOMDocument
	 * @throws \DOMException
	 */
	public function createDomGpxWithHeaders(): DOMDocument {
		$domGpx = new DOMDocument('1.0', 'UTF-8');
		$domGpx->formatOutput = true;

		//root node
		$gpx = $domGpx->createElement('gpx');
		$gpx = $domGpx->appendChild($gpx);

		$gpx_version = $domGpx->createAttribute('version');
		$gpx->appendChild($gpx_version);
		$gpx_version_text = $domGpx->createTextNode('1.0');
		$gpx_version->appendChild($gpx_version_text);

		$gpx_creator = $domGpx->createAttribute('creator');
		$gpx->appendChild($gpx_creator);
		$gpx_creator_text = $domGpx->createTextNode('GpxPod conversion tool');
		$gpx_creator->appendChild($gpx_creator_text);

		$gpx_xmlns_xsi = $domGpx->createAttribute('xmlns:xsi');
		$gpx->appendChild($gpx_xmlns_xsi);
		$gpx_xmlns_xsi_text = $domGpx->createTextNode('http://www.w3.org/2001/XMLSchema-instance');
		$gpx_xmlns_xsi->appendChild($gpx_xmlns_xsi_text);

		$gpx_xmlns = $domGpx->createAttribute('xmlns');
		$gpx->appendChild($gpx_xmlns);
		$gpx_xmlns_text = $domGpx->createTextNode('http://www.topografix.com/GPX/1/0');
		$gpx_xmlns->appendChild($gpx_xmlns_text);

		$gpx_xsi_schemaLocation = $domGpx->createAttribute('xsi:schemaLocation');
		$gpx->appendChild($gpx_xsi_schemaLocation);
		$gpx_xsi_schemaLocation_text = $domGpx->createTextNode('http://www.topografix.com/GPX/1/0 http://www.topografix.com/GPX/1/0/gpx.xsd');
		$gpx_xsi_schemaLocation->appendChild($gpx_xsi_schemaLocation_text);

		$gpx_time = $domGpx->createElement('time');
		$gpx_time = $gpx->appendChild($gpx_time);
		$gpx_time_text = $domGpx->createTextNode($this->utcdate());
		$gpx_time->appendChild($gpx_time_text);

		return $domGpx;
	}

	/**
	 * @param string $content
	 * @return string
	 */
	public function sanitizeGpxContent(string $content): string {
		// if we have something like
		// <time>2022-03-27T15:32:37.504+02:00[Europe/Brussels]</time>
		// this does not work if the string exceeds the php limit, preg_replace will return null
		// in this case we return the raw string
		 return preg_replace('/(<time>[^[<]*)\[[^]]*\](<\/time>)/', '$1$2', $content) ?? $content;
	}

	public function utcdate() {
		return gmdate('Y-m-d\Th:i:s\Z');
	}

	public function remove_utf8_bom(string $text): string {
		$bom = pack('H*', 'EFBBBF');
		$cleanText = preg_replace("/^$bom/", '', $text);
		if ($cleanText === null) {
			return $text;
		}
		return $cleanText;
	}

	public function encodeURIComponent(string $str): string {
		$revert = ['%21' => '!', '%2A' => '*', '%27' => "'", '%28' => '(', '%29' => ')'];
		return strtr(rawurlencode($str), $revert);
	}

	public function formatTimeSeconds(int $time_s): string {
		$minutes = floor($time_s / 60);
		$hours = floor($minutes / 60);

		return sprintf('%02d:%02d:%02d', $hours, $minutes % 60, $time_s % 60);
	}

	public function delTree(string $dir): bool {
		$files = array_diff(scandir($dir), ['.','..']);
		foreach ($files as $file) {
			(is_dir("$dir/$file")) ? $this->delTree("$dir/$file") : unlink("$dir/$file");
		}
		return rmdir($dir);
	}

	/**
	 * Recursive find files from name pattern
	 */
	public function globRecursive(string $path, string $find, bool $recursive = true): array {
		$result = [];
		$dh = opendir($path);
		while (($file = readdir($dh)) !== false) {
			if (substr($file, 0, 1) === '.') {
				continue;
			}
			$rfile = "{$path}/{$file}";
			if (is_dir($rfile) && $recursive) {
				foreach ($this->globRecursive($rfile, $find) as $ret) {
					$result[] = $ret;
				}
			} else {
				if (fnmatch($find, $file)) {
					$result[] = $rfile;
				}
			}
		}
		closedir($dh);
		return $result;
	}

	private function isParentOf(string $parentPath, string $childPath): bool {
		return str_starts_with($childPath, $parentPath);
	}

	/*
	 * search into all directories in PATH environment variable
	 * to find a program and return it if found
	 */
	public function getProgramPath(string $progname): ?string {
		$pathEnv = getenv('path') ?: getenv('PATH') ?: '';
		if (trim($pathEnv) === '') {
			return null;
		}
		$pathArray = explode(PATH_SEPARATOR, $pathEnv);
		$filteredPath = $pathArray;
		// filter path values with open_basedir
		$obd = ini_get('open_basedir');
		if ($obd !== false && $obd !== '') {
			$filteredPath = [];
			$obdArray = explode(PATH_SEPARATOR, $obd);
			foreach ($obdArray as $obdElem) {
				foreach ($pathArray as $pathElem) {
					if ($this->isParentOf($obdElem, $pathElem)) {
						$filteredPath[] = $pathElem;
					}
				}
			}
		}

		// now find the program path
		foreach ($filteredPath as $path) {
			$supposed_gpath = $path . '/' . $progname;
			if (file_exists($supposed_gpath) && is_executable($supposed_gpath)) {
				return $supposed_gpath;
			}
		}
		return null;
	}
}
