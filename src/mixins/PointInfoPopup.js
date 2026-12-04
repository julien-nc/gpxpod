/**
 * SPDX-FileCopyrightText: 2015 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { LngLat, Popup } from 'maplibre-gl'
import moment from '@nextcloud/moment'
import { metersToDistance, metersToElevation, kmphToSpeed, formatExtensionKey, formatExtensionValue } from '../utils.js'
import { emit } from '@nextcloud/event-bus'
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import { showSuccess, showError } from '@nextcloud/dialogs'
import { measureState } from '../mapUtils.js'

export default {
	data() {
		return {
			nonPersistentPopup: null,
			popups: [],
		}
	},

	watch: {
		ready(newVal) {
			if (newVal) {
				this.listenToPointInfoEvents()
			}
		},
	},

	unmounted() {
		this.releasePointInfoEvents()
		this.clearPopups()
	},

	methods: {
		findPoint(lngLat) {
			if (!this.track.geojson) {
				return null
			}
			let minDist = 40000000
			let minDistPoint = null
			let minDistPointIndex = null
			let tmpDist
			let tmpIndex = 0
			this.track.geojson.features.forEach((feature) => {
				if (feature.geometry.type === 'LineString') {
					for (let i = 0; i < feature.geometry.coordinates.length; i++) {
						const c = feature.geometry.coordinates[i]
						tmpDist = lngLat.distanceTo(new LngLat(c[0], c[1]))
						if (tmpDist < minDist) {
							minDist = tmpDist
							minDistPoint = [
								...c,
								feature.geometry.coordinates[i - 1] ?? null,
							]
							minDistPointIndex = tmpIndex
						}
						tmpIndex++
					}
				} else if (feature.geometry.type === 'MultiLineString') {
					feature.geometry.coordinates.forEach((coords) => {
						for (let i = 0; i < coords.length; i++) {
							const c = coords[i]
							tmpDist = lngLat.distanceTo(new LngLat(c[0], c[1]))
							if (tmpDist < minDist) {
								minDist = tmpDist
								minDistPoint = [
									...c,
									coords[i - 1] ?? null,
								]
								minDistPointIndex = tmpIndex
							}
							tmpIndex++
						}
					})
				}
			})
			// compute traveled distance
			const useGlobalTrack = this.settings.global_track_colorization === '1'
			tmpIndex = 0
			let traveledDistance = 0
			this.track.geojson.features.forEach((feature) => {
				if (tmpIndex <= minDistPointIndex) {
					if (feature.geometry.type === 'LineString') {
						if (feature.geometry.coordinates.length > 0) {
							if (!useGlobalTrack) {
								traveledDistance = 0
							}
							const firstLinePoint = feature.geometry.coordinates[0]
							let prevLatLng = new LngLat(firstLinePoint[0], firstLinePoint[1])
							tmpIndex++
							for (let i = 1; i < feature.geometry.coordinates.length && tmpIndex <= minDistPointIndex; i++) {
								const c = feature.geometry.coordinates[i]
								const curLatLng = new LngLat(c[0], c[1])
								traveledDistance += prevLatLng.distanceTo(curLatLng)
								prevLatLng = curLatLng
								tmpIndex++
							}
						}
					} else if (feature.geometry.type === 'MultiLineString') {
						feature.geometry.coordinates.forEach((coords) => {
							if (tmpIndex <= minDistPointIndex) {
								if (!useGlobalTrack) {
									traveledDistance = 0
								}
								const firstLinePoint = coords[0]
								let prevLatLng = new LngLat(firstLinePoint[0], firstLinePoint[1])
								tmpIndex++
								for (let i = 1; i < coords.length && tmpIndex <= minDistPointIndex; i++) {
									const c = coords[i]
									const curLatLng = new LngLat(c[0], c[1])
									traveledDistance += prevLatLng.distanceTo(curLatLng)
									prevLatLng = curLatLng
									tmpIndex++
								}
							}
						})
					}
				}
			})

			console.debug('found', minDistPoint, 'traveled', traveledDistance)
			return { minDistPoint, minDistPointIndex, traveledDistance }
		},
		showPointPopup(lngLat, persist = false) {
			if (!this.track.geojson) {
				return
			}
			const { minDistPoint, minDistPointIndex, traveledDistance } = this.findPoint(lngLat)
			if (minDistPoint !== null) {
				const previousPoint = minDistPoint[minDistPoint.length - 1]

				if (this.nonPersistentPopup) {
					this.nonPersistentPopup.remove()
				}

				const containerClass = persist ? 'class="with-button"' : ''
				const dataHtml = (minDistPoint[3] === null && minDistPoint[2] === null)
					? t('gpxpod', 'No data')
					: (minDistPoint[3] !== null ? ('<strong>' + t('gpxpod', 'Date') + '</strong>: ' + moment.unix(minDistPoint[3]).format('YYYY-MM-DD HH:mm:ss (Z)') + '<br>') : '')
						+ (minDistPoint[2] !== null
							? ('<strong>' + t('gpxpod', 'Altitude') + '</strong>: ' + metersToElevation(minDistPoint[2], this.settings.distance_unit) + '<br>')
							: '')
						+ (minDistPoint[3] !== null && previousPoint !== null && previousPoint[3] !== null
							? ('<strong>' + t('gpxpod', 'Speed') + '</strong>: ' + kmphToSpeed(this.getPointSpeed(minDistPoint), this.settings.distance_unit) + '<br>')
							: '')
						+ (traveledDistance
							? ('<strong>' + t('gpxpod', 'Traveled distance') + '</strong>: ' + metersToDistance(traveledDistance, this.settings.distance_unit))
							: '')
						+ this.getExtensionsPopupText(minDistPoint)
						+ (persist
							? '<br><button class="cutBefore" title="' + t('gpxpod', 'Remove all points before this one and save the result in a new file') + '">'
							+ t('gpxpod', 'Cut before') + '</button>'
							+ '<button class="cutAfter" title="' + t('gpxpod', 'Remove all points after this one and save the result in a new file') + '">'
							+ t('gpxpod', 'Cut after') + '</button>'
							: '')
				const html = '<div ' + containerClass + ' style="border-color: ' + this.track.color + ';">'
					+ dataHtml
					+ '</div>'
				const popup = new Popup({
					className: persist ? 'transparent less-transparent' : 'transparent',
					closeButton: persist,
					closeOnClick: !persist,
					closeOnMove: !persist,
				})
					.setLngLat([minDistPoint[0], minDistPoint[1]])
					.setHTML(html)
					.addTo(this.map)
				if (persist) {
					this.popups.push(popup)
					const cutBeforeButton = popup.getElement().querySelector('.cutBefore')
					cutBeforeButton.addEventListener('click', async (event) => {
						console.debug('[gpxpod] cut before', minDistPoint, this.track)
						const req = {
							before: minDistPoint[3],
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
						console.debug('[gpxpod] cut after', minDistPoint, this.track)
						const req = {
							after: minDistPoint[3],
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
					emit('track-point-hover', { trackId: this.track.id, pointIndex: minDistPointIndex })
					this.nonPersistentPopup = popup
				}
			}
		},
		getExtensionsPopupText(point) {
			if (point[4]?.unsupported) {
				const unsupported = point[4].unsupported
				return '<br>'
					+ Object.keys(unsupported).map(extKey => {
						return '<strong>' + formatExtensionKey(extKey) + '</strong>: ' + formatExtensionValue(extKey, unsupported[extKey], this.settings.distance_unit)
					}).join('<br>')
			}
			return ''
		},
		clearPopups() {
			if (this.nonPersistentPopup) {
				this.nonPersistentPopup.remove()
			}
			this.popups.forEach(p => {
				p.remove()
			})
			this.popups = []
		},
		getPointSpeed(p) {
			const previousPoint = p[p.length - 1]
			const ll1 = new LngLat(previousPoint[0], previousPoint[1])
			const ts1 = previousPoint[3]
			const ll2 = new LngLat(p[0], p[1])
			const ts2 = p[3]
			if (ts1 === null || ts2 === null) {
				return null
			}

			const distance = ll1.distanceTo(ll2)
			const time = ts2 - ts1
			// high frequency loggers can store whole seconds only, consecutive
			// points then have identical timestamps
			if (!(time > 0)) {
				return null
			}
			return distance / time * 3.6
		},
		onMouseEnterPointInfo(e) {
			if (measureState.active) {
				return
			}
			this.map.getCanvas().style.cursor = 'pointer'
			this.showPointPopup(e.lngLat, false)
		},
		onMouseLeavePointInfo(e) {
			if (measureState.active) {
				return
			}
			this.map.getCanvas().style.cursor = ''
			if (this.nonPersistentPopup) {
				this.nonPersistentPopup.remove()
			}
		},
		onClickPointInfo(e) {
			if (measureState.active) {
				return
			}
			this.showPointPopup(e.lngLat, true)
		},
		listenToPointInfoEvents() {
			this.map.on('click', this.invisibleBorderLayerId, this.onClickPointInfo)
			this.map.on('mouseenter', this.invisibleBorderLayerId, this.onMouseEnterPointInfo)
			this.map.on('mouseleave', this.invisibleBorderLayerId, this.onMouseLeavePointInfo)
		},
		releasePointInfoEvents() {
			this.map.off('click', this.invisibleBorderLayerId, this.onClickPointInfo)
			this.map.off('mouseenter', this.invisibleBorderLayerId, this.onMouseEnterPointInfo)
			this.map.off('mouseleave', this.invisibleBorderLayerId, this.onMouseLeavePointInfo)
		},
	},
}
