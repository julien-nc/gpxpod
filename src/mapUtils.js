/*!
 * SPDX-FileCopyrightText: 2015 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { reactive } from 'vue'

/**
 * Distance between two {lng, lat} points, like maplibre-gl LngLat.distanceTo()
 * (haversine with earth radius 6371008.8). Keeping it local avoids importing
 * maplibre-gl into modules that are eagerly loaded on every page.
 *
 * @param {object} lngLat1 {lng, lat}
 * @param {object} lngLat2 {lng, lat}
 * @return {number} the distance in meters
 */
export function lngLatDistance(lngLat1, lngLat2) {
	const rad = Math.PI / 180
	const lat1 = lngLat1.lat * rad
	const lat2 = lngLat2.lat * rad
	const a = Math.sin(lat1) * Math.sin(lat2)
		+ Math.cos(lat1) * Math.cos(lat2) * Math.cos((lngLat2.lng - lngLat1.lng) * rad)
	const earthRadius = 6371008.8
	return earthRadius * Math.acos(Math.min(a, 1))
}

/**
 * Shared flag telling the map click/hover handlers (point info popups,
 * waypoint popups, picture markers) to stay silent while a measure tool
 * mode is active, so drawing on the map does not trigger popups.
 */
export const measureState = reactive({
	active: false,
})

export const mapImages = {
	Bar: 'mapIcons/symbols/bar.png',
	'Bike Trail': 'mapIcons/symbols/bike-trail.png',
	'Block, Blue': 'mapIcons/symbols/block-blue.png',
	'Block, Green': 'mapIcons/symbols/block-green.png',
	'Block, Red': 'mapIcons/symbols/block-red.png',
	Campground: 'mapIcons/symbols/campground.png',
	'Contact, Alien': 'mapIcons/symbols/contact-alien.png',
	'Contact, Big Ears': 'mapIcons/symbols/contact-bigears.png',
	'Contact, Cat': 'mapIcons/symbols/contact-cat.png',
	'Contact, Dog': 'mapIcons/symbols/contact-dog.png',
	'Contact, Female3': 'mapIcons/symbols/contact-female3.png',
	'Blue Diamond': 'mapIcons/symbols/diamond-blue.png',
	'Green Diamond': 'mapIcons/symbols/diamond-green.png',
	'Red Diamond': 'mapIcons/symbols/diamond-red.png',
	'Dot, White': 'mapIcons/symbols/dot.png',
	'Drinking Water': 'mapIcons/symbols/drinking-water.png',
	'Flag, Blue': 'mapIcons/symbols/flag-blue.png',
	'Flag, Green': 'mapIcons/symbols/flag-green.png',
	'Flag, Red': 'mapIcons/symbols/flag-red.png',
	'Geocache Found': 'mapIcons/symbols/geocache-open.png',
	Geocache: 'mapIcons/symbols/geocache.png',
	'Trail Head': 'mapIcons/symbols/hike.png',
	'Medical Facility': 'mapIcons/symbols/medical.png',
	Residence: 'mapIcons/symbols/residence.png',
	'Skull and Crossbones': 'mapIcons/symbols/skullcross.png',
	arrow: 'mapIcons/symbols/arrow-small.png',
}
export const mapVectorImages = {
	marker: 'mapIcons/marker.svg',
	'Pin, Blue': 'mapIcons/pin-blue.svg',
	'Pin, Red': 'mapIcons/pin-red.svg',
	'Pin, Green': 'mapIcons/pin-green.svg',
}

export function getPaces(coords) {
	const timestamps = coords.map(c => c[3])
	const lngLats = coords.map((c) => ({ lng: c[0], lat: c[1] }))
	const paces = []

	let i, distanceToPrev
	let j = 0
	let distWindow = 0

	let distanceFromStart = 0
	paces.push(0)

	// if there is a missing time : pace is 0
	for (i = 0; i < coords.length; i++) {
		if (!timestamps[i]) {
			return coords.map(c => 0)
		}
	}

	for (i = 1; i < coords.length; i++) {
		// in km
		distanceToPrev = lngLatDistance(lngLats[i - 1], lngLats[i]) / 1000
		distanceFromStart += distanceToPrev
		distWindow += distanceToPrev

		if (distanceFromStart < 1) {
			paces.push(0)
		} else {
			// get the pace (time to do the last km/mile) for this point
			while (j < i && distWindow > 1) {
				j++
				distWindow = distWindow - (lngLatDistance(lngLats[j - 1], lngLats[j]) / 1000)
				/*
				if (unit === 'metric') {
					distWindow = distWindow - (gpxpod.map.distance([latlngs[j - 1][0], latlngs[j - 1][1]], [latlngs[j][0], latlngs[j][1]]) / 1000)
				} else if (unit === 'nautical') {
					distWindow = distWindow - (METERSTONAUTICALMILES * gpxpod.map.distance([latlngs[j - 1][0], latlngs[j - 1][1]], [latlngs[j][0], latlngs[j][1]]))
				} else if (unit === 'english') {
					distWindow = distWindow - (METERSTOMILES * gpxpod.map.distance([latlngs[j - 1][0], latlngs[j - 1][1]], [latlngs[j][0], latlngs[j][1]]))
				}
				*/
			}
			// the j to consider is j-1 (when dist between j and i is more than 1)
			// in minutes
			paces.push((timestamps[i] - timestamps[j - 1]) / 60)
		}
	}
	return paces
}

/**
 * Get the total traveled distance in meters, computed by summing the distance
 * between consecutive geojson points. The value is computed once and cached
 * on the track object.
 *
 * @param {object} track track object with a geojson property
 * @return {number|null} distance in meters, or null if the geojson is not loaded
 */
export function getTraveledDistance(track) {
	if (!track?.geojson) {
		return null
	}
	if (track.traveledDistance === undefined) {
		let total = 0
		track.geojson.features.forEach((feature) => {
			if (feature.geometry.type === 'LineString') {
				total += sumLineDistance(feature.geometry.coordinates)
			} else if (feature.geometry.type === 'MultiLineString') {
				feature.geometry.coordinates.forEach((coords) => {
					total += sumLineDistance(coords)
				})
			}
		})
		track.traveledDistance = total
	}
	return track.traveledDistance
}

function sumLineDistance(coords) {
	let total = 0
	for (let i = 1; i < coords.length; i++) {
		total += lngLatDistance({ lng: coords[i - 1][0], lat: coords[i - 1][1] }, { lng: coords[i][0], lat: coords[i][1] })
	}
	return total
}

/**
 * Check that the browser provides a working WebGL context, which maplibre-gl requires.
 * Getting a context object is not enough, disabled or lost contexts return null extensions.
 */
export function webglSupported() {
	try {
		const canvas = document.createElement('canvas')
		const gl = canvas.getContext('webgl2') ?? canvas.getContext('webgl')
		return Boolean(gl) && gl.getSupportedExtensions() !== null
	} catch {
		return false
	}
}

/**
 * Set a paint property and make sure the change is rendered right away.
 *
 * WORKAROUND for https://github.com/maplibre/maplibre-gl-js/issues/3001,
 * this can be removed once the issue is fixed upstream and the fixed
 * maplibre-gl version is required.
 *
 * With terrain enabled, maplibre does not honor paint property changes:
 * the render-to-texture tile cache is not freed when the paint properties
 * change, so the change only becomes visible on the next camera movement
 * and then lags one update behind (see also
 * https://github.com/maplibre/maplibre-gl-js/discussions/2318).
 * Freeing the RTT cache and repainting once the paint transition is over
 * makes the change visible immediately.
 *
 * @param {object} map the maplibre Map instance
 * @param {string} layerId the id of the layer to update
 * @param {string} name the paint property name
 * @param {unknown} value the paint property value
 */
export function setPaintPropertyAndRepaint(map, layerId, name, value) {
	map.setPaintProperty(layerId, name, value)
	map.triggerRepaint()
	if (!map.terrain) {
		return
	}
	// the default paint transition duration is 300ms, wait for it to end
	setTimeout(() => {
		// the map or terrain may have been removed in the meantime
		const tileManager = map.terrain?.tileManager
		if (typeof tileManager?.releaseAllRTT === 'function') {
			tileManager.releaseAllRTT()
			map.triggerRepaint()
		}
	}, 400)
}
