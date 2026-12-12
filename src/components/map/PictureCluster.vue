<!--
  - SPDX-FileCopyrightText: 2015 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script>
import { Popup, Marker } from 'maplibre-gl'
import { formatDateTimeLocalized } from '../../dateFormat.js'
import { generateUrl } from '@nextcloud/router'
import { escapeHtml } from '../../utils.js'
import { basename } from '@nextcloud/paths'

const LAYER_SUFFIXES = {
	CLUSTERS_COUNT: 'cluster-count',
}

const PHOTO_MARKER_SIZE = 45

const GALLERY_MAX_LEAVES = 1000

export default {
	name: 'PictureCluster',

	components: {
	},

	mixins: [],

	inject: ['isPublicPage', 'shareToken'],

	props: {
		pictures: {
			type: Array,
			required: true,
		},
		map: {
			type: Object,
			required: true,
		},
		circleBorderColor: {
			type: String,
			default: 'black',
		},
	},

	emits: ['picture-hover-in', 'picture-hover-out'],

	data() {
		return {
			ready: false,
			stringId: 'pictureCluster',
			hoverPopup: null,
			clickPopups: {},
			singleMarkers: {},
			singleMarkersOnScreen: {},
			clusterMarkers: {},
			clusterMarkersOnScreen: {},
			clusterGalleryPopup: null,
		}
	},

	computed: {
		clusterGeojsonData() {
			const features = this.pictures.map((pic) => {
				return {
					type: 'Feature',
					properties: {
						id: pic.id,
						path: pic.path,
						file_id: pic.file_id,
						date_taken: pic.date_taken,
						direction: pic.direction,
						directory_id: pic.directory_id,
					},
					geometry: {
						type: 'Point',
						coordinates: [pic.lng, pic.lat],
					},
				}
			})
			const geojson = {
				type: 'FeatureCollection',
				features,
			}
			return geojson
		},
	},

	watch: {
		clusterGeojsonData(n) {
			console.debug('[gpxpod] Cluster pictures changed', n)
			this.remove()
			this.init()
			this.updateMarkers()
		},
	},

	mounted() {
		this.init()
	},

	unmounted() {
		this.remove()
	},

	methods: {
		remove() {
			Object.values(LAYER_SUFFIXES).forEach((s) => {
				if (this.map.getLayer(this.stringId + s)) {
					this.map.removeLayer(this.stringId + s)
				}
			})
			if (this.map.getSource(this.stringId)) {
				this.map.removeSource(this.stringId)
			}
			// release event handlers
			this.map.off('render', this.onMapRender)
			this.map.off('rotate', this.onMapRotate)

			// cleanup single markers
			Object.values(this.singleMarkers).forEach(m => {
				const markerElement = m.getElement()
				markerElement.removeEventListener('mouseenter', markerElement.mouseEnterListener)
				markerElement.removeEventListener('mouseleave', markerElement.mouseLeaveListener)
				markerElement.removeEventListener('click', markerElement.clickListener)
				m.remove()
			})
			this.singleMarkers = {}
			this.singleMarkersOnScreen = {}

			// cleanup cluster markers
			Object.values(this.clusterMarkers).forEach(m => {
				const markerElement = m.getElement()
				markerElement.removeEventListener('mouseenter', markerElement.mouseEnterListener)
				markerElement.removeEventListener('mouseleave', markerElement.mouseLeaveListener)
				markerElement.removeEventListener('click', markerElement.clickListener)
				m.remove()
			})
			this.clusterMarkers = {}
			this.clusterMarkersOnScreen = {}

			// cleanup single marker popups
			Object.values(this.clickPopups).forEach(p => {
				p.remove()
			})
			this.clickPopups = {}

			// cleanup cluster gallery popup
			this.clusterGalleryPopup?.remove()
			this.clusterGalleryPopup = null
		},
		bringToTop() {
			Object.values(LAYER_SUFFIXES).forEach((s) => {
				if (this.map.getLayer(this.stringId + s)) {
					this.map.moveLayer(this.stringId + s)
				}
			})
		},
		init() {
			this.map.addSource(this.stringId, {
				type: 'geojson',
				data: this.clusterGeojsonData,
				cluster: true,
				// keep clustering up to the max map zoom so pictures at the same
				// location always show as a cluster instead of stacking invisibly;
				// maxzoom must match clusterMaxZoom otherwise tiles stop subdividing
				// past it and clusters can never dissolve when zooming in
				maxzoom: 22,
				clusterMaxZoom: 22,
				clusterRadius: 50,
			})

			// we keep this one because otherwise the source does not return any features
			// so this does not show anything but is necessary
			this.map.addLayer({
				id: this.stringId + LAYER_SUFFIXES.CLUSTERS_COUNT,
				type: 'symbol',
				source: this.stringId,
				filter: ['has', 'point_count'],
				layout: {
					'text-field': '',
					// 'text-field': '{point_count_abbreviated}',
					// 'text-font': ['DIN Offc Pro Medium', 'Arial Unicode MS Bold'],
					// 'text-size': 12,
				},
			})

			this.map.on('render', this.onMapRender)
			this.map.on('rotate', this.onMapRotate)
			this.onMapRotate()

			this.ready = true
		},
		onMapRender(e) {
			if (this.map.getSource(this.stringId) && this.map.isSourceLoaded(this.stringId)) {
				this.updateMarkers()
			}
		},
		onMapRotate() {
			// arrows and popups are CSS-rotated by their photo direction relative to map
			// north; expose the map bearing so they can compensate (see .picture-direction-arrow--wrapper)
			this.map.getContainer().style.setProperty('--map-bearing', this.map.getBearing() + 'deg')
		},
		async updateMarkers() {
			const newSingleMarkers = {}
			const newClusterMarkers = {}
			const features = this.map.querySourceFeatures(this.stringId)
			const clusterSource = this.map.getSource(this.stringId)

			// for every cluster on the screen, create an HTML marker for it (if we didn't yet),
			// and add it to the map if it's not there already
			for (const feature of features) {
				const coords = feature.geometry.coordinates

				if (feature.properties.cluster) {
					const cluster = feature.properties
					const id = cluster.cluster_id
					const count = cluster.point_count
					const onePictureFeature = await this.getOnePictureOfCluster(id, clusterSource)
					const onePicture = onePictureFeature.properties

					if (!this.clusterMarkers[id]) {
						const previewUrl = this.isPublicPage
							? generateUrl('/apps/files_sharing/publicpreview/{shareToken}?file={filePath}&fileId={fileId}&x=341&y=256&a=true', {
									shareToken: this.shareToken,
									filePath: onePicture.path,
									fileId: onePicture.file_id,
								})
							: generateUrl('core/preview?fileId={fileId}&x=341&y=256&a=1', { fileId: onePicture.file_id })
						const el = this.createMarkerElement(previewUrl, true, count)
						this.clusterMarkers[id] = this.createClusterMarker(id, el, coords, onePicture, previewUrl)
					}
					newClusterMarkers[id] = this.clusterMarkers[id]

					if (!this.clusterMarkersOnScreen[id]) {
						this.clusterMarkers[id].addTo(this.map)
					}
				} else {
					const picture = feature.properties
					const id = picture.id

					if (!this.singleMarkers[id]) {
						const previewUrl = this.isPublicPage
							? generateUrl('/apps/files_sharing/publicpreview/{shareToken}?file={filePath}&fileId={fileId}&x=341&y=256&a=true', {
									shareToken: this.shareToken,
									filePath: picture.path,
									fileId: picture.file_id,
								})
							: generateUrl('core/preview?fileId={fileId}&x=341&y=256&a=1', { fileId: picture.file_id })
						const el = this.createMarkerElement(previewUrl, false, 0, picture.direction)
						this.singleMarkers[id] = this.createSingleMarker(id, el, coords, picture, previewUrl)
					}
					newSingleMarkers[id] = this.singleMarkers[id]

					if (!this.singleMarkersOnScreen[id]) {
						this.singleMarkers[id].addTo(this.map)
					}
				}
			}

			// for every single marker we've added previously, remove those that are no longer visible
			for (const id in this.singleMarkersOnScreen) {
				if (!newSingleMarkers[id]) {
					this.singleMarkersOnScreen[id].remove()
				}
			}
			this.singleMarkersOnScreen = newSingleMarkers

			// for every cluster marker we've added previously, remove those that are no longer visible
			for (const id in this.clusterMarkersOnScreen) {
				if (!newClusterMarkers[id]) {
					this.clusterMarkersOnScreen[id].remove()
				}
			}
			this.clusterMarkersOnScreen = newClusterMarkers
		},
		async getOnePictureOfCluster(clusterId, clusterSource) {
			return new Promise((resolve, reject) => {
				clusterSource.getClusterLeaves(clusterId, 1, 0)
					.then((features) => {
						resolve(features[0])
					})
					.catch((error) => {
						reject(error)
					})
			})
		},
		createSingleMarker(id, el, coords, picture, previewUrl) {
			const marker = new Marker({
				element: el,
				offset: [0, -(PHOTO_MARKER_SIZE + 10) / 2],
			})
				.setLngLat(coords)
			const markerElement = marker.getElement()
			// mouseenter
			markerElement.mouseEnterListener = () => {
				this.onUnclusteredPointMouseEnter(coords, picture, previewUrl)
			}
			markerElement.addEventListener('mouseenter', markerElement.mouseEnterListener)
			// mouseleave
			markerElement.mouseLeaveListener = () => {
				this.onUnclusteredPointMouseLeave(coords, picture)
			}
			markerElement.addEventListener('mouseleave', markerElement.mouseLeaveListener)
			// click
			markerElement.clickListener = () => {
				this.onUnclusteredPointClick(coords, picture, previewUrl)
			}
			markerElement.addEventListener('click', markerElement.clickListener)
			return marker
		},
		createClusterMarker(id, el, coords, picture, previewUrl) {
			const marker = new Marker({
				element: el,
			})
				.setLngLat(coords)
			const markerElement = marker.getElement()
			// mouseenter
			markerElement.mouseEnterListener = () => {
				this.onClusterMouseEnter()
			}
			markerElement.addEventListener('mouseenter', markerElement.mouseEnterListener)
			// mouseleave
			markerElement.mouseLeaveListener = () => {
				this.onClusterMouseLeave()
			}
			markerElement.addEventListener('mouseleave', markerElement.mouseLeaveListener)
			// click
			markerElement.clickListener = () => {
				this.onClusterClick(id, coords)
			}
			markerElement.addEventListener('click', markerElement.clickListener)
			return marker
		},
		createMarkerElement(previewUrl, isCluster = false, count = 0, direction = null) {
			const mainDiv = document.createElement('div')
			mainDiv.classList.add(isCluster ? 'picture-cluster-marker' : 'picture-marker')
			const innerDiv = document.createElement('div')
			mainDiv.appendChild(innerDiv)
			innerDiv.classList.add(isCluster ? 'picture-cluster-marker--content' : 'picture-marker--content')
			innerDiv.setAttribute('style',
				'width: ' + PHOTO_MARKER_SIZE + 'px;'
				+ 'height: ' + PHOTO_MARKER_SIZE + 'px;'
				+ 'border: 2px solid var(--color-border);'
				+ 'border-radius: var(--border-radius);')
			const imgDiv = document.createElement('div')
			imgDiv.setAttribute('style', 'background-image: url(\'' + previewUrl + '\');'
			+ 'width: 100%;'
			+ 'height: 100%;'
			+ 'background-size: cover;'
			+ 'background-position: center center;'
			+ 'background-repeat: no-repeat;'
			+ 'background-color: white;',
			)
			innerDiv.appendChild(imgDiv)
			if (isCluster) {
				const countDiv = document.createElement('div')
				countDiv.classList.add('picture-cluster-marker--count')
				countDiv.textContent = count > 99 ? '99+' : count
				innerDiv.appendChild(countDiv)
			} else if (direction !== null && direction !== undefined) {
				const arrowWrapper = document.createElement('div')
				arrowWrapper.classList.add('picture-direction-arrow--wrapper')
				arrowWrapper.style.setProperty('--direction', direction + 'deg')
				const arrow = document.createElement('div')
				arrow.classList.add('picture-direction-arrow')
				arrowWrapper.appendChild(arrow)
				mainDiv.appendChild(arrowWrapper)
			}
			return mainDiv
		},
		getPicturePopupHtml(picture, previewUrl, persistent = false) {
			const formattedDate = formatDateTimeLocalized(picture.date_taken)
			return '<div class="photo-tooltip-wrapper" style="border-color: var(--color-primary);">'
				+ '<img class="photo-tooltip" src=' + previewUrl + '/>'
				+ '<div style="display: flex; flex-direction: column; justify-content: center; text-align: center;">'
				+ '<strong>' + formattedDate + '</strong>'
				+ '<p class="tooltip-photo-name">' + escapeHtml(basename(picture.path)) + '</p>'
				+ (picture.direction !== null && picture.direction !== undefined
					? '<p><b>' + t('gpxpod', 'Direction') + ': </b><span class="photo-direction" style="display: inline-block; '
					+ '--direction: ' + picture.direction + 'deg;">⬆</span> ' + picture.direction + '°</p>'
					: '')
				+ (persistent
					? '<a href="'
					+ (this.isPublicPage
						? generateUrl('/s/' + this.shareToken)
						: generateUrl('/f/' + picture.file_id))
					+ '" target="_blank">' + t('gpxpod', 'Open in Files') + '</a>'
					: '')
				+ '</div>'
				+ '</div>'
		},
		onUnclusteredPointClick(pictureCoords, picture, previewUrl) {
			const coordinates = pictureCoords.slice()

			// Ensure that if the map is zoomed out such that
			// multiple copies of the feature are visible, the
			// popup appears over the copy being pointed to.
			while (Math.abs(pictureCoords[0] - coordinates[0]) > 180) {
				coordinates[0] += pictureCoords[0] > coordinates[0] ? 360 : -360
			}

			// avoid adding multiple popups for the same marker
			if (!this.clickPopups[picture.id]) {
				const html = this.getPicturePopupHtml(picture, previewUrl, true)
				const popup = new Popup({
					anchor: 'left',
					offset: [PHOTO_MARKER_SIZE / 2, -(PHOTO_MARKER_SIZE / 2) - 10],
					maxWidth: '355px',
					closeButton: true,
					closeOnClick: false,
					closeOnMove: false,
					className: 'photo-persistent-popup',
				})
					.setLngLat(coordinates)
					.setHTML(html)

				popup.on('close', () => { delete this.clickPopups[picture.id] })
				popup.addTo(this.map)
				this.clickPopups[picture.id] = popup
			}
		},
		onUnclusteredPointMouseEnter(pictureCoords, picture, previewUrl) {
			this.map.getCanvas().style.cursor = 'pointer'
			this.bringToTop()

			// display a popup if there is no 'click' one for this pic
			if (!this.clickPopups[picture.id]) {
				const coordinates = pictureCoords.slice()
				const html = this.getPicturePopupHtml(picture, previewUrl, false)
				this.hoverPopup = new Popup({
					anchor: 'left',
					offset: [PHOTO_MARKER_SIZE / 2, -(PHOTO_MARKER_SIZE / 2) - 10],
					maxWidth: '355px',
					closeButton: false,
					closeOnClick: true,
					closeOnMove: true,
				})
					.setLngLat(coordinates)
					.setHTML(html)
					.addTo(this.map)
			}

			this.$emit('picture-hover-in', { pictureId: picture.id, dirId: picture.directory_id })
		},
		onUnclusteredPointMouseLeave(pictureCoords, picture) {
			this.map.getCanvas().style.cursor = ''
			this.hoverPopup?.remove()
			this.hoverPopup = null

			this.$emit('picture-hover-out', { pictureId: picture.id, dirId: picture.directory_id })
		},
		async onClusterClick(clusterId, clusterCoords) {
			try {
				const clusterSource = this.map.getSource(this.stringId)
				const leaves = await clusterSource.getClusterLeaves(clusterId, GALLERY_MAX_LEAVES, 0)
				const zoom = Math.min(
					await clusterSource.getClusterExpansionZoom(clusterId),
					this.map.getMaxZoom(),
				)
				if (this.leavesWouldOverlap(leaves, zoom)) {
					this.openClusterGalleryPopup(clusterCoords, leaves)
					return
				}
				this.map.easeTo({
					center: clusterCoords,
					zoom,
				})
			} catch (err) {
				console.error(err)
			}
		},
		// true when zooming to zoom would leave the leaves' markers overlapping,
		// i.e. the pictures cannot be displayed separately at that zoom
		leavesWouldOverlap(leaves, zoom) {
			if (leaves.length < 2) {
				return false
			}
			// world pixel width at this zoom, MapLibre's tile size is 512
			const pixelsPerDegree = 512 * Math.pow(2, zoom) / 360
			const [lng, lat] = leaves[0].geometry.coordinates
			return leaves.every((leaf) => {
				const [otherLng, otherLat] = leaf.geometry.coordinates
				const dx = (otherLng - lng) * pixelsPerDegree * Math.cos(lat * Math.PI / 180)
				const dy = (otherLat - lat) * pixelsPerDegree
				return Math.hypot(dx, dy) < PHOTO_MARKER_SIZE
			})
		},
		openClusterGalleryPopup(clusterCoords, leaves) {
			this.clusterGalleryPopup?.remove()
			this.clusterGalleryPopup = null

			const itemsHtml = leaves.map((leaf) => {
				const picture = leaf.properties
				const previewUrl = this.isPublicPage
					? generateUrl('/apps/files_sharing/publicpreview/{shareToken}?file={filePath}&fileId={fileId}&x=341&y=256&a=true', {
							shareToken: this.shareToken,
							filePath: picture.path,
							fileId: picture.file_id,
						})
					: generateUrl('core/preview?fileId={fileId}&x=341&y=256&a=1', { fileId: picture.file_id })
				const fileUrl = this.isPublicPage
					? generateUrl('/s/' + this.shareToken)
					: generateUrl('/f/' + picture.file_id)
				const formattedDate = formatDateTimeLocalized(picture.date_taken)
				return '<div class="picture-cluster-gallery--item">'
					+ '<a href="' + fileUrl + '" target="_blank"><img src="' + previewUrl + '"/></a>'
					+ '<p class="picture-cluster-gallery--name">' + escapeHtml(basename(picture.path)) + '</p>'
					+ '<p class="picture-cluster-gallery--date">' + formattedDate + '</p>'
					+ '</div>'
			}).join('')

			const html = '<div class="picture-cluster-gallery">' + itemsHtml + '</div>'
			this.clusterGalleryPopup = new Popup({
				anchor: 'left',
				offset: [PHOTO_MARKER_SIZE / 2, -(PHOTO_MARKER_SIZE / 2) - 10],
				maxWidth: '400px',
				closeButton: true,
				closeOnClick: true,
				className: 'picture-cluster-popup',
			})
				.setLngLat(clusterCoords)
				.setHTML(html)
				.addTo(this.map)
		},
		onClusterMouseEnter(e) {
			this.bringToTop()
		},
		onClusterMouseLeave(e) {
		},
	},
	render(h) {
		return null
	},
}
</script>
