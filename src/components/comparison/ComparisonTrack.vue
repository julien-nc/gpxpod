<!--
  - SPDX-FileCopyrightText: 2015 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script>
import WatchLineBorderColor from '../../mixins/WatchLineBorderColor.js'
import BringTrackToTop from '../../mixins/BringTrackToTop.js'

import { metersToDistance, metersToElevation, formatDuration, escapeHtml } from '../../utils.js'

import { basename } from '@nextcloud/paths'
import { Marker, Popup } from 'maplibre-gl'
import { measureState, lngLatDistance, setPaintPropertyAndRepaint } from '../../mapUtils.js'

export default {
	name: 'ComparisonTrack',

	components: {
	},

	mixins: [
		WatchLineBorderColor,
		BringTrackToTop,
	],

	props: {
		geojson: {
			type: Object,
			required: true,
		},
		comparisonCriteria: {
			type: String,
			default: 'time',
		},
		map: {
			type: Object,
			required: true,
		},
		lineWidth: {
			type: Number,
			default: 5,
		},
		borderColor: {
			type: String,
			default: 'black',
		},
		settings: {
			type: Object,
			required: true,
		},
	},

	data() {
		return {
			ready: false,
			onTop: false,
			nonPersistentPopup: null,
			nonPersistentMarker: null,
			popups: [],
			hoveringAMarker: false,
		}
	},

	computed: {
		layerId() {
			return String(this.geojson.id)
		},
		borderLayerId() {
			return this.layerId + '-border'
		},
		invisibleBorderLayerId() {
			return this.layerId + '-invisible-border'
		},
		/**
		 * Invisible but hoverable circle layer set above each point of the
		 * divergence segments, letting us know the hovered point directly from
		 * the map mouse events.
		 */
		ghostPointsLayerId() {
			return this.layerId + '-ghost-points'
		},
		color() {
			return '#0693e3'
		},
		processedGeojsonData() {
			console.debug('[gpxpod] compute comparison geojson', this.geojson)
			// use short point list for hovered track when we don't have the data yet
			const result = {
				type: 'FeatureCollection',
				features: (this.geojson.features ?? []).map(f => {
					return {
						...f,
						properties: {
							...f.properties,
							color: this.getFeatureColor(f, this.comparisonCriteria),
						},
					}
				}),
			}
			return result
		},
	},

	watch: {
		color(newVal) {
			if (this.map.getLayer(this.layerId)) {
				setPaintPropertyAndRepaint(this.map, this.layerId, 'line-color', newVal)
			}
		},
		onTop(newVal) {
			if (newVal) {
				this.bringToTop()
			}
		},
		lineWidth() {
			this.setGhostRadius()
		},
		processedGeojsonData() {
			console.debug('[gpxpod] processedGeojsonData has changed')
			this.remove()
			this.init()
		},
	},

	mounted() {
		console.debug('[gpxpod] comparison track mounted!!!!!', String(this.geojson.id))
		this.init()
	},

	unmounted() {
		console.debug('[gpxpod] destroy comparison track', String(this.geojson.id))
		this.remove()
	},

	methods: {
		getFeatureColor(feature, criteria) {
			const props = feature.properties ?? {}
			if (criteria === 'time') {
				if (props.quicker) {
					return 'lightgreen'
				} else if (props.slower) {
					return 'red'
				}
			} else if (criteria === 'distance') {
				if (props.shorter) {
					return 'lightgreen'
				} else if (props.longer) {
					return 'red'
				}
			} else if (criteria === 'elevation') {
				if (props.lessPositiveDeniv) {
					return 'lightgreen'
				} else if (props.morePositiveDeniv) {
					return 'red'
				}
			}
			return this.color
		},
		bringToTop() {
			if (this.map.getLayer(this.borderLayerId)) {
				this.map.moveLayer(this.borderLayerId)
			}
			if (this.map.getLayer(this.layerId)) {
				this.map.moveLayer(this.layerId)
			}
		},
		getGhostRadius() {
			return Math.max(this.lineWidth, 30)
		},

		setGhostRadius() {
			if (this.map.getLayer(this.ghostPointsLayerId)) {
				setPaintPropertyAndRepaint(this.map, this.ghostPointsLayerId, 'circle-radius', this.getGhostRadius())
			}
		},

		/**
		 * Flat list of divergence segment points, one entry per global point
		 * index, cached until the ghost points are removed:
		 * { point, props } where point is the coordinate array and props the
		 * properties of the segment feature the point belongs to.
		 */
		getTrackEntries() {
			if (!this.trackEntries) {
				const entries = []
				this.processedGeojsonData.features.forEach((feature) => {
					if (feature.geometry.type === 'LineString') {
						feature.geometry.coordinates.forEach((c) => {
							entries.push({
								point: c,
								props: feature.properties ?? {},
							})
						})
					}
				})
				this.trackEntries = entries
			}
			return this.trackEntries
		},

		addGhostPoints() {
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
								...entry.props,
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

		/**
		 * Global index of the point closest to the given position, used when no
		 * ghost point is under the cursor (click between points).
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

		listenToPointInfoEvents() {
			const layerIds = [this.ghostPointsLayerId, this.invisibleBorderLayerId]
			this.map.on('click', layerIds, this.onClickPoint)
			this.map.on('mousemove', layerIds, this.onMouseMove)
			this.map.on('mouseleave', layerIds, this.onMouseLeave)
			this.map.on('click', this.onMapClicked)
		},
		releasePointInfoEvents() {
			const layerIds = [this.ghostPointsLayerId, this.invisibleBorderLayerId]
			this.map.off('click', layerIds, this.onClickPoint)
			this.map.off('mousemove', layerIds, this.onMouseMove)
			this.map.off('mouseleave', layerIds, this.onMouseLeave)
			this.map.off('click', this.onMapClicked)
		},
		onMouseMove(e) {
			if (measureState.active) {
				return
			}
			this.map.getCanvas().style.cursor = 'pointer'
			const hovered = this.getHoveredPoint(e)
			if (hovered === null || this.nonPersistentMarker?.pointIndex === hovered.pointIndex) {
				return
			}
			this.showHoverMarker(hovered)
		},
		onMouseLeave() {
			if (measureState.active) {
				return
			}
			this.map.getCanvas().style.cursor = ''
		},
		onClickPoint(e) {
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
			el.style.backgroundColor = entry.props.color ?? this.color
			el.style.width = markerDiameter + 'px'
			el.style.height = markerDiameter + 'px'
			el.style.borderRadius = '50%'
			const borderWidth = 0.1 * markerDiameter
			el.style.border = borderWidth + 'px solid ' + this.borderColor
			el.style.cursor = 'pointer'

			const marker = new Marker({ anchor: 'center', element: el })
				.setLngLat([point[0], point[1]])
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
		showPointPopupAtIndex(pointIndex, persist = false) {
			const entry = this.getTrackEntries()[pointIndex]
			if (entry === undefined) {
				return
			}
			if (this.nonPersistentPopup) {
				this.nonPersistentPopup.remove()
				this.nonPersistentPopup = null
			}
			const content = this.getPopupContent(entry.props)
			const containerClass = persist ? 'class="with-button"' : ''
			const html = '<div ' + containerClass + ' style="border-color: ' + escapeHtml(this.color) + ';">' + content + '</div>'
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
				.setLngLat([entry.point[0], entry.point[1]])
				.setHTML(html)
				.addTo(this.map)
			if (persist) {
				this.storePersistentPopup(pointIndex, popup)
			} else {
				this.nonPersistentPopup = popup
			}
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
		getPopupContent(props) {
			if (props.time) {
				const distanceColor = props.longer
					? 'red'
					: props.shorter
						? 'green'
						: 'blue'
				const d1 = metersToDistance(props.distance, this.settings.distance_unit)
				const d2 = metersToDistance(props.distanceOther, this.settings.distance_unit)
				const distanceText = props.longer
					? t('gpxpod', '{d1} is longer than {d2}', { d1, d2 })
					: props.shorter
						? t('gpxpod', '{d1} is shorter than {d2}', { d1, d2 })
						: t('gpxpod', '{d1} is equal to {d2}', { d1, d2 })

				const timeColor = props.slower
					? 'red'
					: props.quicker
						? 'green'
						: 'blue'
				const t1 = formatDuration(props.time)
				const t2 = formatDuration(props.timeOther)
				const timeText = props.slower
					? t('gpxpod', '{t1} is slower than {t2}', { t1, t2 })
					: props.quicker
						? t('gpxpod', '{t1} is quicker than {t2}', { t1, t2 })
						: t('gpxpod', '{t1} is equal to {t2}', { t1, t2 })

				const denivColor = props.morePositiveDeniv
					? 'red'
					: props.lessPositiveDeniv
						? 'green'
						: 'blue'
				const e1 = metersToElevation(props.positiveDeniv, this.settings.distance_unit)
				const e2 = metersToElevation(props.positiveDenivOther, this.settings.distance_unit)
				const denivText = props.morePositiveDeniv
					? t('gpxpod', '{e1} climbs more than {e2}', { e1, e2 })
					: props.lessPositiveDeniv
						? t('gpxpod', '{e1} climbs less than {e2}', { e1, e2 })
						: t('gpxpod', '{e1} is equal to {e2}', { e1, e2 })

				return '<h2>' + basename(this.geojson.id) + '</h2>'
					+ '<strong style="color: ' + distanceColor + ';">' + t('gpxpod', 'Distance') + '</strong>: '
					+ '<span>' + distanceText + '</span><br>'
					+ '<strong style="color: ' + timeColor + ';">' + t('gpxpod', 'Time') + '</strong>: '
					+ '<span>' + timeText + '</span><br>'
					+ '<strong style="color: ' + denivColor + ';">' + t('gpxpod', 'Cumulative elevation gain') + '</strong>: '
					+ '<span>' + denivText + '</span><br>'
			}
			return t('gpxpod', 'There is no divergence here')
		},
		remove() {
			if (this.map.getLayer(this.layerId)) {
				this.map.removeLayer(this.layerId)
				this.map.removeLayer(this.borderLayerId)
				this.map.removeLayer(this.invisibleBorderLayerId)
			}
			if (this.map.getSource(this.layerId)) {
				this.map.removeSource(this.layerId)
			}
			this.releasePointInfoEvents()
			this.clearPopups()
			this.removeTemporaryMarker()
			this.removeGhostPoints()
		},
		init() {
			this.map.addSource(this.layerId, {
				type: 'geojson',
				lineMetrics: true,
				data: this.processedGeojsonData,
			})
			this.map.addLayer({
				type: 'line',
				source: this.layerId,
				id: this.invisibleBorderLayerId,
				paint: {
					'line-opacity': 0,
					'line-width': Math.max(this.lineWidth, 30),
				},
				layout: {
					'line-cap': 'round',
					'line-join': 'round',
				},
			})
			this.map.addLayer({
				type: 'line',
				source: this.layerId,
				id: this.borderLayerId,
				paint: {
					'line-color': this.borderColor,
					'line-width': this.lineWidth * 1.6,
				},
				layout: {
					'line-cap': 'round',
					'line-join': 'round',
				},
				filter: ['!=', '$type', 'Point'],
			})
			this.map.addLayer({
				type: 'line',
				source: this.layerId,
				id: this.layerId,
				paint: {
					'line-color': ['get', 'color'],
					'line-width': this.lineWidth,
				},
				layout: {
					'line-cap': 'round',
					'line-join': 'round',
				},
				filter: ['!=', '$type', 'Point'],
			})

			this.ready = true
			this.addGhostPoints()
			this.listenToPointInfoEvents()
		},
	},
	render(h) {
		return null
	},
}
</script>
