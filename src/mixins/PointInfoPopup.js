/*!
 * SPDX-FileCopyrightText: 2015 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { Marker, Popup } from 'maplibre-gl'
import { formatDateTime } from '../dateFormat.js'
import { basename } from '@nextcloud/paths'
import { metersToDistance, metersToElevation, kmphToSpeed, formatExtensionKey, formatExtensionValue, escapeHtml } from '../utils.js'
import { emit } from '@nextcloud/event-bus'
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import { showSuccess, showError } from '@nextcloud/dialogs'
import { measureState, lngLatDistance, setPaintPropertyAndRepaint } from '../mapUtils.js'

export default {
	data() {
		return {
			nonPersistentPopup: null,
			nonPersistentMarker: null,
			popups: [],
			hoveringAMarker: false,
		}
	},

	computed: {
		/**
		 * Invisible but hoverable circle layer set above each track point,
		 * letting us know the hovered point directly from the map mouse events.
		 */
		ghostPointsLayerId() {
			return this.layerId + '-ghost-points'
		},
	},

	watch: {
		ready(newVal) {
			if (newVal) {
				this.listenToPointInfoEvents()
			}
		},
		lineWidth() {
			this.setGhostRadius()
		},
		opacity() {
			this.nonPersistentMarker?.setOpacity(this.opacity)
		},
	},

	unmounted() {
		this.releasePointInfoEvents()
		this.clearPopups()
		this.removeTemporaryMarker()
		this.removeGhostPoints()
	},

	methods: {
		getGhostRadius() {
			return Math.max(this.lineWidth, 30)
		},

		setGhostRadius() {
			if (this.map.getLayer(this.ghostPointsLayerId)) {
				setPaintPropertyAndRepaint(this.map, this.ghostPointsLayerId, 'circle-radius', this.getGhostRadius())
			}
		},

		addGhostPoints() {
			if (!this.track?.geojson) {
				return
			}
			const entries = this.getTrackEntries()
			this.map.addSource(this.ghostPointsLayerId, {
				type: 'geojson',
				data: {
					type: 'FeatureCollection',
					features: entries.map((entry, i) => {
						return {
							type: 'Feature',
							geometry: {
								coordinates: [entry.point[0], entry.point[1]],
								type: 'Point',
							},
							properties: {
								pointIndex: i,
							},
						}
					}),
				},
			})
			this.map.addLayer({
				type: 'circle',
				source: this.ghostPointsLayerId,
				id: this.ghostPointsLayerId,
				filter: ['==', '$type', 'Point'],
				paint: {
					'circle-opacity': 0,
					'circle-radius': this.getGhostRadius(),
				},
			})
		},

		refreshGhostPoints() {
			this.removeGhostPoints()
			this.addGhostPoints()
		},

		removeGhostPoints() {
			if (this.map.getLayer(this.ghostPointsLayerId)) {
				this.map.removeLayer(this.ghostPointsLayerId)
			}
			if (this.map.getSource(this.ghostPointsLayerId)) {
				this.map.removeSource(this.ghostPointsLayerId)
			}
			this.trackEntries = null
			this.removeTemporaryMarker()
			this.removeTemporaryPopup()
		},

		/**
		 * Flat list of track points, one entry per global point index, cached
		 * until the ghost points are rebuilt: { point, previous } where point
		 * is the raw coordinate array [lng, lat, elevation, timestamp, extensions]
		 * and previous the raw coordinate array of the previous point in the
		 * same line (null at line starts).
		 */
		getTrackEntries() {
			if (!this.trackEntries) {
				const entries = []
				this.track?.geojson?.features.forEach((feature) => {
					if (feature.geometry.type === 'LineString') {
						this.pushLineEntries(entries, feature.geometry.coordinates)
					} else if (feature.geometry.type === 'MultiLineString') {
						feature.geometry.coordinates.forEach((coords) => {
							this.pushLineEntries(entries, coords)
						})
					}
				})
				this.trackEntries = entries
			}
			return this.trackEntries
		},

		pushLineEntries(entries, coords) {
			coords.forEach((c, i) => {
				entries.push({
					point: c,
					previous: i > 0 ? coords[i - 1] : null,
				})
			})
		},

		/**
		 * Traveled distance (meters) up to the given global point index. It
		 * resets at each line start unless global track colorization is enabled.
		 */
		getTraveledDistance(pointIndex) {
			const entries = this.getTrackEntries()
			if (pointIndex === null || pointIndex >= entries.length) {
				return 0
			}
			const useGlobalTrack = this.settings.global_track_colorization === '1'
			let distance = 0
			let prevLngLat = null
			for (let i = 0; i <= pointIndex; i++) {
				const { point, previous } = entries[i]
				const curLngLat = { lng: point[0], lat: point[1] }
				if (previous === null) {
					if (!useGlobalTrack) {
						distance = 0
					}
					prevLngLat = curLngLat
					continue
				}
				if (prevLngLat !== null) {
					distance += lngLatDistance(prevLngLat, curLngLat)
				}
				prevLngLat = curLngLat
			}
			return distance
		},

		/**
		 * Global index of the track point closest to the given position, used
		 * when no ghost point is under the cursor (click between points).
		 */
		findPoint(lngLat) {
			const entries = this.getTrackEntries()
			let minDist = Infinity
			let minDistPointIndex = null
			entries.forEach((entry, i) => {
				const dist = lngLatDistance(lngLat, { lng: entry.point[0], lat: entry.point[1] })
				if (dist < minDist) {
					minDist = dist
					minDistPointIndex = i
				}
			})
			return { minDistPointIndex }
		},

		// among the hovered features, use the ghost point closest to the cursor
		getHoveredPoint(e) {
			let bestPointIndex = null
			let minDist = Infinity
			e.features?.forEach(feature => {
				const pointIndex = feature.properties?.pointIndex
				if (pointIndex === undefined || pointIndex === null) {
					return
				}
				const entry = this.getTrackEntries()[pointIndex]
				if (entry === undefined) {
					return
				}
				const dist = lngLatDistance(e.lngLat, { lng: entry.point[0], lat: entry.point[1] })
				if (dist < minDist) {
					minDist = dist
					bestPointIndex = pointIndex
				}
			})
			return bestPointIndex === null
				? null
				: { pointIndex: bestPointIndex }
		},

		showPointPopupAtIndex(pointIndex, persist = false) {
			const entries = this.getTrackEntries()
			const entry = entries[pointIndex]
			if (entry === undefined) {
				return
			}
			const point = entry.point
			const previousPoint = entry.previous
			const traveledDistance = this.getTraveledDistance(pointIndex)

			if (this.nonPersistentPopup) {
				this.nonPersistentPopup.remove()
				this.nonPersistentPopup = null
			}

			const containerClass = persist ? 'class="with-button"' : ''
			const trackNameHtml = '<strong>' + t('gpxpod', 'Track') + '</strong>: '
				+ escapeHtml(basename(this.track.trackpath ?? '')) + '<br>'
			const dataHtml = (point[3] === null && point[2] === null)
				? trackNameHtml + t('gpxpod', 'No data')
				: trackNameHtml
					+ (point[3] !== null ? ('<strong>' + t('gpxpod', 'Date') + '</strong>: ' + formatDateTime(point[3], true) + '<br>') : '')
					+ (point[2] !== null
						? ('<strong>' + t('gpxpod', 'Altitude') + '</strong>: ' + metersToElevation(point[2], this.settings.distance_unit) + '<br>')
						: '')
					+ (point[3] !== null && previousPoint !== null && previousPoint[3] !== null
						? ('<strong>' + t('gpxpod', 'Speed') + '</strong>: ' + kmphToSpeed(this.getPointSpeed(point, previousPoint), this.settings.distance_unit) + '<br>')
						: '')
					+ (traveledDistance
						? ('<strong>' + t('gpxpod', 'Traveled distance') + '</strong>: ' + metersToDistance(traveledDistance, this.settings.distance_unit))
						: '')
					+ this.getExtensionsPopupText(point)
					+ (persist
						? '<br><button class="cutBefore" title="' + t('gpxpod', 'Remove all points before this one and save the result in a new file') + '">'
						+ t('gpxpod', 'Cut before') + '</button>'
						+ '<button class="cutAfter" title="' + t('gpxpod', 'Remove all points after this one and save the result in a new file') + '">'
						+ t('gpxpod', 'Cut after') + '</button>'
						: '')
			const html = '<div ' + containerClass + ' style="border-color: ' + escapeHtml(this.color) + ';">'
				+ dataHtml
				+ '</div>'
			// anchor the temporary popup aside so it does not cover the marker
			// the cursor is on, which would make it flicker
			const popup = new Popup({
				className: persist ? 'transparent less-transparent' : 'transparent',
				anchor: persist ? undefined : 'right',
				offset: persist ? undefined : 10,
				closeButton: persist,
				closeOnClick: !persist,
				closeOnMove: !persist,
			})
				.setLngLat([point[0], point[1]])
				.setHTML(html)
				.addTo(this.map)
			if (persist) {
				this.storePersistentPopup(pointIndex, popup)
				const cutBeforeButton = popup.getElement().querySelector('.cutBefore')
				cutBeforeButton.addEventListener('click', async (event) => {
					console.debug('[gpxpod] cut before', point, this.track)
					const req = {
						before: point[3],
					}
					const url = generateUrl('/apps/gpxpod/tracks/{trackId}/cut', { trackId: this.track.id })
					axios.post(url, req).then((response) => {
						console.debug('[gpxpod] cut before response', response.data)
						emit('track-add', { directoryId: this.track.directoryId, track: response.data })
						showSuccess(t('gpxpod', 'New track created: {trackPath}', { trackPath: response.data.trackpath }))
					}).catch((error) => {
						console.error(error)
						showError(t('gpxpod', 'Failed to cut track'))
					})
				})
				const cutAfterButton = popup.getElement().querySelector('.cutAfter')
				cutAfterButton.addEventListener('click', async (event) => {
					console.debug('[gpxpod] cut after', point, this.track)
					const req = {
						after: point[3],
					}
					const url = generateUrl('/apps/gpxpod/tracks/{trackId}/cut', { trackId: this.track.id })
					axios.post(url, req).then((response) => {
						console.debug('[gpxpod] cut after response', response.data)
						emit('track-add', { directoryId: this.track.directoryId, track: response.data })
						showSuccess(t('gpxpod', 'New track created: {trackPath}', { trackPath: response.data.trackpath }))
					}).catch((error) => {
						console.error(error)
						showError(t('gpxpod', 'Failed to cut track'))
					})
				})
			} else {
				this.nonPersistentPopup = popup
			}
		},

		/**
		 * Move the temporary marker to the hovered point. The popup only shows
		 * up when hovering this marker, not the line itself.
		 */
		showHoverMarker(hovered) {
			if (!hovered || this.hoveringAMarker) {
				return
			}
			this.addMarker(hovered.pointIndex)
		},

		addMarker(pointIndex) {
			this.removeTemporaryMarker()
			const entry = this.getTrackEntries()[pointIndex]
			if (entry === undefined) {
				return
			}
			const point = entry.point
			const el = document.createElement('div')
			const markerDiameter = 3 * this.lineWidth
			el.className = 'track-point-marker'
			el.style.backgroundColor = this.color
			el.style.width = markerDiameter + 'px'
			el.style.height = markerDiameter + 'px'
			el.style.borderRadius = '50%'
			if (this.border) {
				const borderWidth = 0.1 * markerDiameter
				el.style.border = borderWidth + 'px solid ' + this.borderColor
			}
			el.style.cursor = 'pointer'

			const marker = new Marker({ anchor: 'center', element: el })
				.setLngLat([point[0], point[1]])
				.setOpacity(this.opacity)
				.addTo(this.map)
			marker.pointIndex = pointIndex
			this.nonPersistentMarker = marker

			el.addEventListener('mouseenter', () => {
				this.hoveringAMarker = true
				this.removeTemporaryPopup()
				// no temp popup when a persistent one is there for this point
				if (this.popups.some(p => p.pointIndex === pointIndex)) {
					return
				}
				this.showPointPopupAtIndex(pointIndex, false)
			})
			el.addEventListener('mouseleave', () => {
				this.hoveringAMarker = false
				this.removeTemporaryPopup()
			})
			el.addEventListener('click', (e) => {
				this.removeTemporaryPopup()
				this.showPointPopupAtIndex(pointIndex, true)
				e.preventDefault()
				e.stopPropagation()
			})
		},

		removeTemporaryMarker() {
			if (this.nonPersistentMarker) {
				this.nonPersistentMarker.remove()
				this.nonPersistentMarker = null
			}
		},

		getExtensionsPopupText(point) {
			if (point[4]?.unsupported) {
				const unsupported = point[4].unsupported
				return '<br>'
					+ Object.keys(unsupported).map(extKey => {
						return '<strong>' + escapeHtml(formatExtensionKey(extKey)) + '</strong>: '
							+ escapeHtml(String(formatExtensionValue(extKey, unsupported[extKey], this.settings.distance_unit)))
					}).join('<br>')
			}
			return ''
		},

		storePersistentPopup(pointIndex, popup) {
			this.removePersistentPopup(pointIndex)
			this.popups.push({ pointIndex, popup })
			popup.on('close', () => {
				this.removePersistentPopup(pointIndex)
			})
		},

		removePersistentPopup(pointIndex) {
			const i = this.popups.findIndex(p => p.pointIndex === pointIndex)
			if (i !== -1) {
				const [removed] = this.popups.splice(i, 1)
				removed.popup.remove()
			}
		},

		removeTemporaryPopup() {
			if (this.nonPersistentPopup) {
				this.nonPersistentPopup.remove()
				this.nonPersistentPopup = null
			}
		},

		clearPopups() {
			this.removeTemporaryPopup()
			// iterate a copy, closing a popup prunes it from this.popups
			;[...this.popups].forEach(p => {
				p.popup.remove()
			})
			this.popups = []
		},

		getPointSpeed(point, previousPoint) {
			const ts1 = previousPoint[3]
			const ts2 = point[3]
			if (ts1 === null || ts2 === null) {
				return null
			}

			const distance = lngLatDistance(
				{ lng: previousPoint[0], lat: previousPoint[1] },
				{ lng: point[0], lat: point[1] },
			)
			const time = ts2 - ts1
			// high frequency loggers can store whole seconds only, consecutive
			// points then have identical timestamps
			if (!(time > 0)) {
				return null
			}
			return distance / time * 3.6
		},

		onMouseMovePointInfo(e) {
			if (measureState.active) {
				return
			}
			this.map.getCanvas().style.cursor = 'pointer'
			const hovered = this.getHoveredPoint(e)
			if (hovered === null || this.nonPersistentMarker?.pointIndex === hovered.pointIndex) {
				return
			}
			this.showHoverMarker(hovered)
			emit('track-point-hover', { trackId: this.track.id, pointIndex: hovered.pointIndex })
		},

		onMouseLeavePointInfo() {
			if (measureState.active) {
				return
			}
			this.map.getCanvas().style.cursor = ''
		},

		onClickPointInfo(e) {
			if (measureState.active) {
				return
			}
			const hovered = this.getHoveredPoint(e)
			const pointIndex = hovered !== null
				? hovered.pointIndex
				: this.findPoint(e.lngLat).minDistPointIndex
			if (pointIndex !== null) {
				this.showPointPopupAtIndex(pointIndex, true)
			}
		},

		onMapClicked() {
			this.removeTemporaryMarker()
		},

		listenToPointInfoEvents() {
			const layerIds = [this.ghostPointsLayerId, this.invisibleBorderLayerId].filter(Boolean)
			this.map.on('click', layerIds, this.onClickPointInfo)
			this.map.on('mousemove', layerIds, this.onMouseMovePointInfo)
			this.map.on('mouseleave', layerIds, this.onMouseLeavePointInfo)
			this.map.on('click', this.onMapClicked)
		},

		releasePointInfoEvents() {
			const layerIds = [this.ghostPointsLayerId, this.invisibleBorderLayerId].filter(Boolean)
			this.map.off('click', layerIds, this.onClickPointInfo)
			this.map.off('mousemove', layerIds, this.onMouseMovePointInfo)
			this.map.off('mouseleave', layerIds, this.onMouseLeavePointInfo)
			this.map.off('click', this.onMapClicked)
		},
	},
}
