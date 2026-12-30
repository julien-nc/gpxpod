<!--
  - SPDX-FileCopyrightText: 2015 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="map-wrapper"
		:class="{ withTopLeftButton, withBottomChart: showBottomChart }"
		:style="{ '--tooltip-opacity': tooltipOpacity, '--bottom-chart-height': bottomChartHeight + 'px' }">
		<div id="gpxpod-map" />
		<div v-if="showBottomChart && chartTrack?.geojson"
			class="map-bottom-chart">
			<NcButton
				class="map-bottom-chart-close"
				variant="tertiary"
				:aria-label="t('gpxpod', 'Hide chart')"
				:title="t('gpxpod', 'Hide chart')"
				@click="$emit('chart-dismissed')">
				<template #icon>
					<CloseIcon :size="20" />
				</template>
			</NcButton>
			<TrackChart
				:track="chartTrack"
				:x-axis="settings.chart_x_axis ?? 'time'"
				:extension="chartExtension?.value ?? ''"
				:extension-type="chartExtension?.type ?? ''"
				:chart-y-scale="settings.chart_y_scale ?? 'none'"
				:displayed-datasets="chartDisplayedDatasets"
				:height="bottomChartHeight"
				:compact="true"
				:settings="settings" />
		</div>
		<NcEmptyContent v-if="!webglSupported"
			class="webgl-fallback"
			:name="t('gpxpod', 'WebGL is not available')">
			<template #icon>
				<WebOffIcon />
			</template>
			<template #description>
				<p>{{ t('gpxpod', 'The map needs WebGL to be rendered but it is disabled in your browser or not supported by your hardware.') }}</p>
				<p>{{ t('gpxpod', 'Enable WebGL (hardware acceleration) or allow it for this website to display the map.') }}</p>
			</template>
		</NcEmptyContent>
		<div v-if="map"
			class="map-content">
			<VMarker v-if="positionMarkerEnabled && positionMarkerLngLat"
				:map="map"
				:lng-lat="positionMarkerLngLat" />
			<!-- some stuff go away when changing the style -->
			<div v-if="mapLoaded">
				<TrackSingleColor v-if="hoveredTrack"
					:track="hoveredTrack"
					:is-hovered="true"
					:map="map"
					:line-width="parseFloat(settings.line_width)"
					:border-color="lineBorderColor"
					:border="settings.line_border === '1'"
					:arrows="settings.direction_arrows === '1'"
					:settings="settings" />
				<PolygonFill v-if="hoveredDirectoryLatLngs"
					layer-id="hover-dir-polygon"
					:lng-lats-list="hoveredDirectoryLatLngs"
					:map="map" />
				<ComparisonTrack v-for="g in comparisonGeojsons"
					:key="g.id"
					:geojson="g"
					:comparison-criteria="comparisonCriteria"
					:border-color="lineBorderColor"
					:map="map"
					:settings="settings" />
				<div v-for="t in tracksToDraw"
					:key="t.id">
					<TrackSingleColor v-if="!t.colorExtensionCriteria && t.colorCriteria === COLOR_CRITERIAS.none.id"
						:track="t"
						:map="map"
						:line-width="parseFloat(settings.line_width)"
						:border-color="lineBorderColor"
						:border="settings.line_border === '1'"
						:arrows="settings.direction_arrows === '1'"
						:opacity="parseFloat(settings.line_opacity)"
						:settings="settings" />
					<TrackGradientColorPointsPerSegment v-else
						:track="t"
						:map="map"
						:color-criteria="t.colorCriteria"
						:color-extension-criteria="t.colorExtensionCriteria"
						:color-extension-criteria-type="t.colorExtensionCriteriaType"
						:line-width="parseFloat(settings.line_width)"
						:border-color="lineBorderColor"
						:border="settings.line_border === '1'"
						:arrows="settings.direction_arrows === '1'"
						:opacity="parseFloat(settings.line_opacity)"
						:settings="settings" />
				</div>
				<MarkerCluster v-if="settings.show_marker_cluster === '1'"
					:map="map"
					:tracks="clusterTracks"
					:circle-border-color="lineBorderColor"
					:settings="settings"
					@track-marker-hover-in="$emit('track-marker-hover-in', $event)"
					@track-marker-hover-out="$emit('track-marker-hover-out', $event)" />
				<PictureCluster v-if="settings.show_picture_cluster === '1'"
					:map="map"
					:pictures="clusterPictures"
					:circle-border-color="lineBorderColor"
					@picture-hover-in="$emit('picture-hover-in', $event)"
					@picture-hover-out="$emit('picture-marker-hover-out', $event)" />
			</div>
		</div>
	</div>
</template>

<script>
import { markRaw, defineAsyncComponent } from 'vue'
import {
	Map,
	Popup,
	FullscreenControl,
	NavigationControl,
	ScaleControl,
	GeolocateControl,
	setWorkerUrl,
} from 'maplibre-gl'
import workerUrl from 'maplibre-gl/dist/maplibre-gl-worker.mjs?worker&url'
import * as maplibregl from 'maplibre-gl'
import MaplibreGeocoder from '@maplibre/maplibre-gl-geocoder'
import '@maplibre/maplibre-gl-geocoder/dist/maplibre-gl-geocoder.css'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcButton from '@nextcloud/vue/components/NcButton'
import WebOffIcon from 'vue-material-design-icons/WebOff.vue'
import CloseIcon from 'vue-material-design-icons/Close.vue'

setWorkerUrl(workerUrl)

import { subscribe, unsubscribe, emit } from '@nextcloud/event-bus'
import { formatDateTime } from '../../dateFormat.js'
import { imagePath, generateUrl } from '@nextcloud/router'
import axios from '@nextcloud/axios'
import { showSuccess, showError } from '@nextcloud/dialogs'
import debounce from 'debounce'

import {
	getRasterTileServers,
	getVectorStyles,
	getExtraTileServers,
	getOpenFreeMapStyles,
	getTerrainSource,
} from '../../tileServers.js'
import { kmphToSpeed, metersToElevation, metersToDistance, minPerKmToPace, formatExtensionKey, formatExtensionValue, escapeHtml } from '../../utils.js'
import { mapImages, mapVectorImages, webglSupported } from '../../mapUtils.js'
import { MousePositionControl, TileControl, TerrainControl, GlobeControl, ImageControl, MeasureControl } from '../../mapControls.js'
import { maplibreForwardGeocode } from '../../nominatimGeocoder.js'

import VMarker from './VMarker.vue'
import TrackSingleColor from './TrackSingleColor.vue'
import MarkerCluster from './MarkerCluster.vue'
import PictureCluster from './PictureCluster.vue'
import TrackGradientColorPointsPerSegment from './TrackGradientColorPointsPerSegment.vue'
import PolygonFill from './PolygonFill.vue'
import ComparisonTrack from '../comparison/ComparisonTrack.vue'
// the bottom chart is only shown on demand, chart.js loads with it
const TrackChart = defineAsyncComponent(() => import('../TrackChart.vue'))

import { COLOR_CRITERIAS } from '../../constants.js'
const DEFAULT_MAP_MAX_ZOOM = 22
const BOTTOM_CHART_HEIGHT = 200
// maptiler vector styles, they require the maptiler logo to be displayed
const maptilerVectorStyles = ['streets', 'satellite', 'outdoor', 'osm', 'dark']

export default {
	name: 'MaplibreMap',

	components: {
		ComparisonTrack,
		TrackGradientColorPointsPerSegment,
		PictureCluster,
		PolygonFill,
		TrackSingleColor,
		MarkerCluster,
		VMarker,
		TrackChart,
		NcEmptyContent,
		NcButton,
		WebOffIcon,
		CloseIcon,
	},

	inject: ['isPublicPage'],

	props: {
		settings: {
			type: Object,
			default: () => ({}),
		},
		showMousePositionControl: {
			type: Boolean,
			default: false,
		},
		useSky: {
			type: Boolean,
			default: false,
		},
		tracksToDraw: {
			type: Array,
			default: () => [],
		},
		hoveredTrack: {
			type: Object,
			default: null,
		},
		hoveredDirectoryBounds: {
			type: Object,
			default: null,
		},
		clusterTracks: {
			type: Array,
			default: () => [],
		},
		clusterPictures: {
			type: Array,
			default: () => [],
		},
		unit: {
			type: String,
			default: 'metric',
		},
		comparisonGeojsons: {
			type: Array,
			default: () => [],
		},
		comparisonCriteria: {
			type: String,
			default: '',
		},
		withTopLeftButton: {
			type: Boolean,
			default: false,
		},
		// track whose chart is displayed below the map: the one explicitly
		// requested with the "Display chart below the map" action
		chartTrack: {
			type: Object,
			default: null,
		},
		chartExtension: {
			type: Object,
			default: null,
		},
		// ids of the chart datasets to display, null means all
		chartDisplayedDatasets: {
			type: Array,
			default: null,
		},
	},

	emits: [
		'track-marker-hover-in',
		'track-marker-hover-out',
		'picture-hover-in',
		'picture-hover-out',
		'picture-marker-hover-out',
		'map-state-change',
		'save-options',
		'map-bounds-change',
		'chart-dismissed',
	],

	data() {
		return {
			webglSupported: true,
			bottomChartHeight: BOTTOM_CHART_HEIGHT,
			map: null,
			styles: {},
			mapLoaded: false,
			mapInitialLoadDone: false,
			defaultStyleKey: 'openfreemapLiberty',
			COLOR_CRITERIAS,
			mousePositionControl: null,
			scaleControl: null,
			terrainControl: null,
			globeControl: null,
			persistentPopups: [],
			nonPersistentPopup: null,
			positionMarkerEnabled: false,
			positionMarkerLngLat: null,
			maptilerImageControl: null,
			logoUrl: this.isPublicPage
				? 'https://api.maptiler.com/resources/logo.svg'
				: generateUrl('/apps/gpxpod/maptiler/resources/logo.svg'),
		}
	},

	computed: {
		tooltipOpacity() {
			const parsed = parseFloat(this.settings?.tooltip_opacity)
			return isNaN(parsed) ? 0.6 : parsed
		},
		showBottomChart() {
			return this.chartTrack !== null
		},
		lineBorderColor() {
			// for testing reactivity in <Tracks*> because layers are actually re-rendered when the map style changes
			// return this.showMousePositionControl
			return ['dark', 'satellite'].includes(this.settings.mapStyle)
				? 'white'
				: 'black'
		},
		hoveredDirectoryLatLngs() {
			if (this.hoveredDirectoryBounds === null) {
				return null
			}
			const b = this.hoveredDirectoryBounds
			return [
				[[b.west, b.north], [b.east, b.north], [b.east, b.south], [b.west, b.south]],
			]
		},
	},

	watch: {
		showMousePositionControl(newValue) {
			if (!this.map) {
				return
			}
			if (newValue) {
				this.map.addControl(this.mousePositionControl, 'bottom-left')
			} else {
				this.map.removeControl(this.mousePositionControl)
			}
		},
		useSky(newValue) {
			if (!this.map) {
				return
			}
			if (newValue) {
				this.setSky()
			} else {
				this.removeSky()
			}
		},
		unit(newValue) {
			this.scaleControl?.setUnit(newValue)
			this.measureControl?.setUnit(newValue)
		},
		'settings.terrainExaggeration': function(newValue) {
			if (!this.map) {
				return
			}
			const value = parseFloat(newValue)
			if (this.map.getTerrain()) {
				this.growTerrain(value)
			}
		},
		// keep the map viewport above the bottom chart so centered hovered points stay visible
		showBottomChart(enabled) {
			if (!this.map) {
				return
			}
			this.map.setPadding({ bottom: enabled ? BOTTOM_CHART_HEIGHT : 0 })
		},
	},

	mounted() {
		if (!webglSupported()) {
			this.webglSupported = false
			return
		}
		this.initMap()
	},

	unmounted() {
		this.map?.remove()
		unsubscribe('nav-toggled', this.onNavToggled)
		unsubscribe('sidebar-toggled', this.onNavToggled)
		unsubscribe('zoom-on-bounds', this.onZoomOnBounds)
		unsubscribe('chart-point-hover', this.onChartPointHover)
		unsubscribe('chart-mouseout', this.clearChartPopups)
		unsubscribe('chart-mouseenter', this.showPositionMarker)
	},

	methods: {
		initMap() {
			const apiKey = this.settings.maptiler_api_key ?? ''
			const isApiKeySet = apiKey && !apiKey.startsWith('get_your_own')
			// default vector style, available without any API key
			this.defaultStyleKey = isApiKeySet ? 'streets' : 'openfreemapLiberty'
			// tile servers and styles
			this.styles = {
				// always available, no API key required
				...getOpenFreeMapStyles(!this.isPublicPage && this.settings.proxy_osm),
				// skip the vector servers if no API key is set
				...(isApiKeySet && getVectorStyles(apiKey, !this.isPublicPage && this.settings.proxy_osm)),
				...getRasterTileServers(apiKey, !this.isPublicPage && this.settings.proxy_osm),
				...getExtraTileServers(this.settings.extra_tile_servers, apiKey, !this.isPublicPage && this.settings.proxy_osm),
			}
			const restoredStyleKey = Object.keys(this.styles).includes(this.settings.mapStyle)
				? this.settings.mapStyle
				: this.defaultStyleKey
			const restoredStyleObj = this.styles[restoredStyleKey]

			// values that are saved in private page
			const centerLngLat = (this.settings.centerLat !== undefined && this.settings.centerLng !== undefined)
				? [parseFloat(this.settings.centerLng), parseFloat(this.settings.centerLat)]
				: [0, 0]
			const mapOptions = {
				container: 'gpxpod-map',
				style: restoredStyleObj.uri ? restoredStyleObj.uri : restoredStyleObj,
				center: centerLngLat,
				zoom: this.settings.zoom ?? 1,
				pitch: this.settings.pitch ?? 0,
				bearing: this.settings.bearing ?? 0,
				maxPitch: 75,
				maxZoom: restoredStyleObj.maxzoom ? (restoredStyleObj.maxzoom - 0.01) : DEFAULT_MAP_MAX_ZOOM,
				transformRequest: (url, resourceType) => {
					return {
						url,
						referrerPolicy: 'origin-when-cross-origin',
					}
				},
			}
			this.map = markRaw(new Map(mapOptions))

			// this is set when loading public pages
			if (this.settings.initialBounds) {
				const nsew = this.settings.initialBounds
				this.map.fitBounds([[nsew.west, nsew.north], [nsew.east, nsew.south]], {
					padding: 50,
					maxZoom: 18,
					animate: false,
				})
			}
			const navigationControl = new NavigationControl({ visualizePitch: true })
			this.scaleControl = new ScaleControl({ unit: this.unit })

			// search
			this.map.addControl(
				new MaplibreGeocoder({ forwardGeocode: maplibreForwardGeocode }, {
					maplibregl,
					placeholder: t('gpxpod', 'Search a location'),
					minLength: 4,
					debounceSearch: 400,
					popup: true,
					showResultsWhileTyping: true,
					flyTo: {
						pitch: 0,
						animate: window.matchMedia('(prefers-reduced-motion: reduce)').matches
							? false
							: undefined,
					},
				}),
				'top-left',
			)
			const geolocateControl = new GeolocateControl({
				trackUserLocation: true,
				positionOptions: {
					enableHighAccuracy: true,
					timeout: 10000,
				},
			})
			this.map.addControl(navigationControl, 'bottom-right')
			this.map.addControl(this.scaleControl, 'top-left')
			this.map.addControl(geolocateControl, 'top-left')

			// measure distances and areas with Terra Draw
			this.measureControl = new MeasureControl({ unit: this.unit })
			this.map.addControl(this.measureControl, 'top-left')

			// mouse position
			this.mousePositionControl = new MousePositionControl()
			if (this.showMousePositionControl) {
				this.map.addControl(this.mousePositionControl, 'bottom-left')
			}

			// custom tile control
			const tileControl = new TileControl({ styles: this.styles, selectedKey: restoredStyleKey })
			tileControl.on('changeStyle', (key) => {
				this.$emit('map-state-change', { mapStyle: key })
				const mapStyleObj = this.styles[key]
				this.map.setMaxZoom(mapStyleObj.maxzoom ? (mapStyleObj.maxzoom - 0.01) : DEFAULT_MAP_MAX_ZOOM)
				if (maptilerVectorStyles.includes(key) && !this.map.hasControl(this.maptilerImageControl)) {
					this.map.addControl(this.maptilerImageControl, 'bottom-left')
				} else if (!maptilerVectorStyles.includes(key) && this.map.hasControl(this.maptilerImageControl)) {
					this.map.removeControl(this.maptilerImageControl)
				}
			})
			this.map.addControl(tileControl, 'top-right')

			this.maptilerImageControl = new ImageControl({
				imgUrl: this.logoUrl,
				imgAlt: 'MapTiler logo',
				linkTarget: 'https://www.maptiler.com',
			})
			if (maptilerVectorStyles.includes(restoredStyleKey)) {
				this.map.addControl(this.maptilerImageControl, 'bottom-left')
			}

			const fullscreenControl = new FullscreenControl()
			this.map.addControl(fullscreenControl, 'top-right')

			this.terrainControl = new TerrainControl()
			this.terrainControl.on('toggleTerrain', this.toggleTerrain)
			this.map.addControl(this.terrainControl, 'top-right')

			this.globeControl = new GlobeControl()
			this.globeControl.on('toggleGlobe', this.toggleGlobe)
			this.map.addControl(this.globeControl, 'top-right')
			if (this.settings.use_globe === '1') {
				this.globeControl.updateGlobeIcon(true)
			}

			this.map.on('style.load', () => {
				if (this.settings.use_globe === '1') {
					this.map.setProjection({
						type: 'globe',
					})
				}
				if (this.useSky) {
					this.setSky()
				}
				// when the style changes, sources/layers are wiped: redraw the layers
				// and re-enable terrain only once the new style is loaded.
				// on the first load, terrain is enabled in the "load" handler below
				if (this.mapInitialLoadDone) {
					this.reRenderLayersAndTerrain()
					this.measureControl?.reset(this.map, 'top-left')
				}
			})

			this.handleMapEvents()

			this.map.once('load', () => {
				this.loadImages()

				const bounds = this.map.getBounds()
				this.$emit('map-bounds-change', {
					north: bounds.getNorth(),
					east: bounds.getEast(),
					south: bounds.getSouth(),
					west: bounds.getWest(),
				})
				setTimeout(() => {
					if (this.settings.use_terrain === '1') {
						this.enableTerrain()
					} else {
						this.disableTerrain()
					}
					this.terrainControl.updateTerrainIcon(this.settings.use_terrain === '1')
				}, 1000)

				this.mapInitialLoadDone = true
			})

			subscribe('nav-toggled', this.onNavToggled)
			subscribe('sidebar-toggled', this.onNavToggled)
			subscribe('zoom-on-bounds', this.onZoomOnBounds)
			subscribe('chart-point-hover', this.onChartPointHover)
			subscribe('chart-mouseout', this.clearChartPopups)
			subscribe('chart-mouseenter', this.showPositionMarker)
		},
		loadImages() {
			// this is needed when switching between vector and raster tile servers, the image is sometimes not removed
			for (const imgKey in mapImages) {
				if (this.map.hasImage(imgKey)) {
					this.map.removeImage(imgKey)
				}
			}
			for (const imgKey in mapVectorImages) {
				if (this.map.hasImage(imgKey)) {
					this.map.removeImage(imgKey)
				}
			}
			const loadImagePromises = Object.keys(mapImages).map((k) => {
				return this.loadImage(k)
			})
			loadImagePromises.push(...Object.keys(mapVectorImages).map((k) => {
				return this.loadVectorImage(k)
			}))
			Promise.allSettled(loadImagePromises)
				.then((promises) => {
					// tracks are waiting for that to load
					this.mapLoaded = true
					promises.forEach(p => {
						if (p.status === 'rejected') {
							console.error(p.reason?.message)
						}
					})
				})
		},
		loadImage(imgKey) {
			return this.map.loadImage(imagePath('gpxpod', mapImages[imgKey]))
				.then(response => {
					this.map.addImage(imgKey, response.data)
				})
		},
		loadVectorImage(imgKey) {
			return new Promise((resolve, reject) => {
				const svgIcon = new Image()
				svgIcon.onload = () => {
					// scale the icon to a reference height of 41px, preserving the
					// SVG aspect ratio instead of stretching it to a square
					const ratio = svgIcon.naturalWidth / svgIcon.naturalHeight
					svgIcon.width = Math.round(41 * ratio)
					svgIcon.height = 41
					this.map.addImage(imgKey, svgIcon)
					resolve()
				}
				svgIcon.onerror = () => {
					reject(new Error('Failed to load ' + imgKey))
				}
				svgIcon.src = imagePath('gpxpod', mapVectorImages[imgKey])
			})
		},
		reRenderLayersAndTerrain() {
			// re render the layers
			this.mapLoaded = false
			setTimeout(() => {
				this.$nextTick(() => {
					this.loadImages()
				})
			}, 500)

			if (this.settings.use_terrain === '1') {
				this.enableTerrain()
			} else {
				this.disableTerrain()
			}
		},
		toggleGlobe() {
			const newEnabled = this.settings.use_globe !== '1'
			this.$emit('save-options', { use_globe: newEnabled ? '1' : '0' })
			this.map.setProjection({
				type: newEnabled ? 'globe' : 'mercator',
			})
			this.globeControl.updateGlobeIcon(newEnabled)
		},
		removeSky() {
			this.map.setSky(undefined)
		},
		setSky() {
			// https://maplibre.org/maplibre-gl-js/docs/examples/sky-with-fog-and-terrain/
			// https://maplibre.org/maplibre-style-spec/sky/
			this.map.setSky({
				'sky-color': '#199EF3',
				'sky-horizon-blend': 0.5,
				'horizon-color': '#ffffff',
				'horizon-fog-blend': 0.5,
				'fog-color': '#0000ff',
				'fog-ground-blend': 0.5,
				'atmosphere-blend': 0,
				/*
				'atmosphere-blend': [
					'interpolate',
					['linear'],
					['zoom'],
					0,
					1,
					10,
					1,
					12,
					0,
				],
				*/
			})
		},
		toggleTerrain() {
			const newEnabled = this.settings.use_terrain !== '1'
			this.$emit('save-options', { use_terrain: newEnabled ? '1' : '0' })
			if (newEnabled) {
				this.enableTerrain()
			} else {
				this.disableTerrain()
			}
			this.terrainControl.updateTerrainIcon(newEnabled)
		},
		enableTerrain(exaggeration = this.settings.terrainExaggeration) {
			if (exaggeration < 0) {
				console.error('Terrain exaggeration cannot be negative.')
				return
			}

			// This function is mapped to a map "data" event. It checks that the terrain
			// tiles are loaded and when so, it starts an animation to make the terrain grow
			const dataEventTerrainGrow = async (evt) => {
				if (!this.map.terrain) {
					return
				}

				if (evt.type !== 'data'
					|| evt.dataType !== 'source'
					|| !('source' in evt)) {
					return
				}

				// if (evt.sourceId !== 'maptiler-terrain') {
				if (evt.sourceId !== 'terrain') {
					return
				}

				const source = evt.source

				if (source.type !== 'raster-dem') {
					return
				}

				if (!evt.isSourceLoaded) {
					return
				}

				// We shut this event off because we want it to happen only once.
				// Yet, we cannot use the "once" method because only the last event of the series
				// has `isSourceLoaded` true
				this.map.off('data', dataEventTerrainGrow)

				this.growTerrain(exaggeration)
			}

			// This is put into a function so that it can be called regardless
			// of the loading state of _this_ the map instance
			const addTerrain = () => {
				// When style is changed,
				this.isTerrainEnabled = true
				// this.settings.terrainExaggeration = exaggeration

				// Mapping it to the "data" event so that we can check that the terrain
				// growing starts only when terrain tiles are loaded (to reduce glitching)
				this.map.on('data', dataEventTerrainGrow)

				this.map.addSource('terrain', getTerrainSource(this.settings, this.map))

				// Setting up the terrain with a 0 exaggeration factor
				// so it loads ~seamlessly and then can grow from there
				this.map.setTerrain({
					source: 'terrain',
					exaggeration: 0,
				})
			}

			// The terrain has already been loaded,
			// we just update the exaggeration.
			if (this.map.getTerrain()) {
				this.isTerrainEnabled = true
				this.growTerrain(exaggeration)
				return
			}

			if (this.map.loaded() || this.isTerrainEnabled) {
				addTerrain()
			} else {
				this.map.once('load', () => {
					if (this.map.getTerrain() && this.map.getSource('terrain')) {
						return
					}
					addTerrain()
				})
			}
		},
		disableTerrain() {
			// It could be disabled already
			if (!this.map.terrain) {
				return
			}

			this.isTerrainEnabled = false
			// this.stopFlattening = false;

			// Duration of the animation in millisec
			const animationLoopDuration = 1 * 1000
			const startTime = performance.now()
			// This is supposedly 0, but it could be something else (e.g. already in the middle of growing, or user defined other)
			const currentExaggeration = this.map.terrain.exaggeration

			// This is again called in a requestAnimationFrame ~loop, until the terrain has grown enough
			// that it has reached the target
			const updateExaggeration = () => {
				if (!this.map.terrain) {
					return
				}

				// If the growing animation is triggered while flattening,
				// then we exist the flatening
				if (this.terrainGrowing) {
					return
				}

				// normalized value in interval [0, 1] of where we are currently in the animation loop
				const positionInLoop = (performance.now() - startTime) / animationLoopDuration

				// The animation goes on until we reached 99% of the growing sequence duration
				if (positionInLoop < 0.99) {
					const exaggerationFactor = Math.pow(1 - positionInLoop, 4)
					const newExaggeration = currentExaggeration * exaggerationFactor
					this.map.terrain.exaggeration = newExaggeration
					requestAnimationFrame(updateExaggeration)
				} else {
					this.map.terrain.exaggeration = 0
					this.terrainGrowing = false
					this.terrainFlattening = false
					this.map.setTerrain(null)
					if (this.map.getSource('terrain')) {
						this.map.removeSource('terrain')
					}
				}

				this.map.triggerRepaint()
			}

			this.terrainGrowing = false
			this.terrainFlattening = true
			requestAnimationFrame(updateExaggeration)
		},
		// from https://github.com/maptiler/maptiler-sdk-js/blob/1d1f349b50e33dfb2630ee13ef009487153ebe2e/src/Map.ts#L899
		growTerrain(exaggeration, durationMs = 1000) {
			// This method assumes the terrain is already built
			if (!this.map.terrain) {
				return
			}

			const startTime = performance.now()
			// This is supposedly 0, but it could be something else (e.g. already in the middle of growing, or user defined other)
			const currentExaggeration = this.map.terrain.exaggeration
			const deltaExaggeration = exaggeration - currentExaggeration

			// This is again called in a requestAnimationFrame ~loop, until the terrain has grown enough
			// that it has reached the target
			const updateExaggeration = () => {
				if (!this.map.terrain) {
					return
				}

				// normalized value in interval [0, 1] of where we are currently in the animation loop
				const positionInLoop = (performance.now() - startTime) / durationMs

				// The animation goes on until we reached 99% of the growing sequence duration
				if (positionInLoop < 0.99) {
					const exaggerationFactor = 1 - Math.pow(1 - positionInLoop, 4)
					const newExaggeration = currentExaggeration + exaggerationFactor * deltaExaggeration
					this.map.terrain.exaggeration = newExaggeration
					requestAnimationFrame(updateExaggeration)
				} else {
					this.terrainGrowing = false
					this.terrainFlattening = false
					this.map.terrain.exaggeration = exaggeration
				}

				this.map.triggerRepaint()
			}

			this.terrainGrowing = true
			this.terrainFlattening = false
			requestAnimationFrame(updateExaggeration)
		},
		handleMapEvents() {
			this.map.on('moveend', this.debouncedSaveMapState)
		},

		debouncedSaveMapState: debounce(function() {
			this.saveMapState()
		}, 1000),

		saveMapState() {
			const { lng, lat } = this.map.getCenter()
			this.$emit('map-state-change', {
				centerLng: lng,
				centerLat: lat,
				zoom: this.map.getZoom(),
				pitch: this.map.getPitch(),
				bearing: this.map.getBearing(),
			})
			const bounds = this.map.getBounds()
			this.$emit('map-bounds-change', {
				north: bounds.getNorth(),
				east: bounds.getEast(),
				south: bounds.getSouth(),
				west: bounds.getWest(),
			})
		},
		onNavToggled() {
			this.clearChartPopups({ keepPersistent: false })
		},
		onZoomOnBounds(nsew) {
			if (this.map) {
				this.map.fitBounds([[nsew.west, nsew.north], [nsew.east, nsew.south]], {
					padding: 50,
					maxZoom: 18,
					animate: window.matchMedia('(prefers-reduced-motion: reduce)').matches
						? false
						: undefined,
				})
			}
		},
		onChartPointHover({ track, point, persist }) {
			// center on hovered point
			if (this.settings.follow_chart_hover === '1') {
				this.map.setCenter([point[0], point[1]])
				// flyTo movement is still ongoing when showing non-persistent popups so they disapear...
				// this.map.flyTo({ center: [lng, lat] })
			}

			// if this is a hover (and not a click) and we don't wanna show popups: show a marker
			if (!persist && this.settings.chart_hover_show_detailed_popup !== '1') {
				this.positionMarkerLngLat = [point[0], point[1]]
			} else {
				this.addPopup(track, point, persist)
			}
		},
		addPopup(track, point, persist) {
			if (this.nonPersistentPopup) {
				this.nonPersistentPopup.remove()
			}
			const containerClass = persist ? 'class="with-button"' : ''
			const extraPointInfo = point[point.length - 1]
			const dataHtml = (point[3] === null && point[2] === null)
				? t('gpxpod', 'No data')
				: (point[3] !== null ? ('<strong>' + t('gpxpod', 'Date') + '</strong>: ' + formatDateTime(point[3], true) + '<br>') : '')
					+ (point[2] !== null ? ('<strong>' + t('gpxpod', 'Altitude') + '</strong>: ' + metersToElevation(point[2], this.settings.distance_unit) + '<br>') : '')
					+ (extraPointInfo.speed ? ('<strong>' + t('gpxpod', 'Speed') + '</strong>: ' + kmphToSpeed(extraPointInfo.speed, this.settings.distance_unit) + '<br>') : '')
					+ (extraPointInfo.pace ? ('<strong>' + t('gpxpod', 'Pace') + '</strong>: ' + minPerKmToPace(extraPointInfo.pace, this.settings.distance_unit) + '<br>') : '')
					+ (extraPointInfo.traveledDistance !== null && extraPointInfo.traveledDistance !== undefined
						? ('<strong>' + t('gpxpod', 'Traveled distance') + '</strong>: ' + metersToDistance(extraPointInfo.traveledDistance, this.settings.distance_unit))
						: '')
					+ (extraPointInfo.extension
						? ('<br><strong>' + escapeHtml(formatExtensionKey(extraPointInfo.extension.key)) + '</strong>: '
							+ escapeHtml(String(formatExtensionValue(extraPointInfo.extension.key, extraPointInfo.extension.value, this.settings.distance_unit))))
						: '')
					+ (persist
						? '<br><button class="cutBefore" title="' + t('gpxpod', 'Remove all points before this one and save the result in a new file') + '">'
						+ t('gpxpod', 'Cut before') + '</button>'
						+ '<button class="cutAfter" title="' + t('gpxpod', 'Remove all points after this one and save the result in a new file') + '">'
						+ t('gpxpod', 'Cut after') + '</button>'
						: '')
			const html = '<div ' + containerClass + ' style="border-color: ' + escapeHtml(extraPointInfo.color) + ';">'
				+ dataHtml
				+ '</div>'
			const popup = new Popup({
				className: persist ? 'transparent less-transparent' : 'transparent',
				closeButton: persist,
				closeOnClick: !persist,
				closeOnMove: !persist,
			})
				.setLngLat([point[0], point[1]])
				.setHTML(html)
				.addTo(this.map)
			if (persist) {
				this.persistentPopups.push(popup)
				const cutBeforeButton = popup.getElement().querySelector('.cutBefore')
				cutBeforeButton.addEventListener('click', async (event) => {
					console.debug('[gpxpod] cut before', point, track)
					const req = {
						before: point[3],
					}
					const url = generateUrl('/apps/gpxpod/tracks/{trackId}/cut', { trackId: track.id })
					axios.post(url, req).then((response) => {
						console.debug('[gpxpod] cut before response', response.data)
						emit('track-add', { directoryId: track.directoryId, track: response.data })
						showSuccess(t('gpxpod', 'New track created: {trackPath}', { trackPath: response.data.trackpath }))
					}).catch((error) => {
						console.error(error)
						showError(t('gpxpod', 'Failed to cut track'))
					})
				})
				const cutAfterButton = popup.getElement().querySelector('.cutAfter')
				cutAfterButton.addEventListener('click', async (event) => {
					console.debug('[gpxpod] cut after', point, track)
					const req = {
						after: point[3],
					}
					const url = generateUrl('/apps/gpxpod/tracks/{trackId}/cut', { trackId: track.id })
					axios.post(url, req).then((response) => {
						console.debug('[gpxpod] cut after response', response.data)
						emit('track-add', { directoryId: track.directoryId, track: response.data })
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
		clearChartPopups({ keepPersistent }) {
			if (this.nonPersistentPopup) {
				this.nonPersistentPopup.remove()
			}
			if (!keepPersistent) {
				this.persistentPopups.forEach(p => {
					p.remove()
				})
				this.persistentPopups = []
			}
			this.positionMarkerEnabled = false
			this.positionMarkerLngLat = null
		},
		showPositionMarker() {
			this.positionMarkerEnabled = true
		},
	},
}
</script>

<style lang="scss">
@import 'maplibre-gl/dist/maplibre-gl.css';

// when the bottom chart is displayed, move the map controls above it
.map-wrapper.withBottomChart {
	.maplibregl-ctrl-bottom-right,
	.maplibregl-ctrl-bottom-left {
		bottom: var(--bottom-chart-height, 200px);
	}
}
</style>

<style scoped lang="scss">
.map-wrapper {
	position: relative;
	width: 100%;
	height: 100%;
	//height: calc(100vh - 77px); /* calculate height of the screen minus the heading */

	#gpxpod-map {
		width: 100%;
		height: 100%;
	}

	.webgl-fallback {
		position: absolute;
		top: 0;
		left: 0;
		width: 100%;
		height: 100%;
	}

	.map-bottom-chart {
		position: absolute;
		bottom: 0;
		left: 0;
		right: 0;
		z-index: 5;
		height: var(--bottom-chart-height, 200px);
		// slightly translucent so the map shows through a bit
		background-color: rgba(var(--color-main-background-rgb), 0.8);
		box-shadow: 0 -2px 6px rgba(0, 0, 0, 0.2);

		.map-bottom-chart-close {
			position: absolute;
			bottom: 2px;
			right: 2px;
			z-index: 6;
			background-color: rgba(var(--color-main-background-rgb), 0.7);
		}
	}
}
</style>
