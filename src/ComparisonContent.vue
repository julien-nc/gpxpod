<!--
  - SPDX-FileCopyrightText: 2015 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcContent app-name="gpxpod">
		<ComparisonNavigation
			:pairs="pairs"
			:stats="stats"
			:selected-pair="selectedPair"
			:selected-criteria="selectedCriteria"
			@pair-selected="onPairSelected"
			@criteria-selected="onCriteriaSelected"
			@show-sidebar-clicked="showSidebar = !showSidebar" />
		<NcAppContent
			:list-max-width="50"
			:list-min-width="20"
			:list-size="20"
			:show-details="false">
			<MaplibreMap
				:comparison-geojsons="selectedPairGeojsons"
				:comparison-criteria="selectedCriteria"
				:settings="settings"
				:show-mouse-position-control="settings.show_mouse_position_control === '1'"
				:use-sky="settings.use_sky === '1'"
				:unit="distanceUnit"
				:with-top-left-button="true"
				@save-options="saveOptions"
				@map-state-change="saveOptions" />
		</NcAppContent>
		<ComparisonSidebar
			:show="showSidebar"
			:settings="settings"
			:stats="stats"
			@close="showSidebar = false" />
	</NcContent>
</template>

<script>
import NcAppContent from '@nextcloud/vue/components/NcAppContent'
import NcContent from '@nextcloud/vue/components/NcContent'

import ComparisonNavigation from './components/comparison/ComparisonNavigation.vue'
import ComparisonSidebar from './components/comparison/ComparisonSidebar.vue'
import MaplibreMap from './components/map/MaplibreMap.vue'

import { loadState } from '@nextcloud/initial-state'
import { showError } from '@nextcloud/dialogs'
import { emit } from '@nextcloud/event-bus'
import { basename } from '@nextcloud/paths'

export default {
	name: 'ComparisonContent',

	components: {
		ComparisonSidebar,
		MaplibreMap,
		ComparisonNavigation,
		NcAppContent,
		NcContent,
	},

	props: {
	},

	data() {
		return {
			settings: loadState('gpxpod', 'settings', {}),
			names: loadState('gpxpod', 'names', []),
			geojsons: loadState('gpxpod', 'geojsons', {}),
			stats: loadState('gpxpod', 'stats', {}),
			processErrors: loadState('gpxpod', 'process_errors', []),
			selectedPair: null,
			selectedCriteria: 'time',
			showSidebar: false,
		}
	},

	computed: {
		distanceUnit() {
			return this.settings.distance_unit ?? 'metric'
		},
		pairs() {
			const result = []
			for (let i = 0; i < this.names.length; i++) {
				for (let j = i + 1; j < this.names.length; j++) {
					result.push({
						id: this.names[i] + '|' + this.names[j],
						value: [this.names[i], this.names[j]],
						label: basename(this.names[i]) + ' -> ' + basename(this.names[j]),
					})
				}
			}
			console.debug('pairs', result)
			return result
		},
		selectedPairGeojsons() {
			if (this.selectedPair === null) {
				return null
			}
			const tPath1 = this.selectedPair.value[0]
			const tPath2 = this.selectedPair.value[1]
			const g1 = this.geojsons[tPath1]?.[tPath2]
			const g2 = this.geojsons[tPath2]?.[tPath1]
			// one of the two sides can be missing when the comparison of
			// this pair failed (missing time data for example)
			if (!g1 || !g2) {
				return null
			}
			return [g1, g2]
		},
	},

	watch: {
	},

	beforeMount() {
		console.debug('gpxComp settings', this.settings)
		console.debug('gpxComp pairs', this.pairs)
		console.debug('gpxComp geojsons', this.geojsons)
		console.debug('gpxComp stats', this.stats)

		if (this.pairs.length > 0) {
			this.selectedPair = this.pairs[0]
			const bounds = this.getSelectedPairBounds()
			if (bounds !== null) {
				this.settings.initialBounds = bounds
			}
		}
	},

	mounted() {
		emit('nav-toggled')
		for (const error of this.processErrors) {
			showError(error)
		}
	},

	methods: {
		onPairSelected(newValue) {
			this.selectedPair = newValue
			this.zoomOnComparisonBounds()
		},
		onCriteriaSelected(newValue) {
			this.selectedCriteria = newValue
		},
		getSelectedPairBounds() {
			const gs = this.selectedPairGeojsons
			if (gs === null) {
				return null
			}
			let north = null
			let south = null
			let east = null
			let west = null
			gs.forEach(g => {
				g.features.forEach(f => {
					f.geometry.coordinates.forEach(c => {
						if (north === null || c[1] > north) {
							north = c[1]
						}
						if (south === null || c[1] < south) {
							south = c[1]
						}
						if (east === null || c[0] > east) {
							east = c[0]
						}
						if (west === null || c[0] < west) {
							west = c[0]
						}
					})
				})
			})
			return north === null
				? null
				: {
						north,
						south,
						east,
						west,
					}
		},
		zoomOnComparisonBounds() {
			const bounds = this.getSelectedPairBounds()
			if (bounds !== null) {
				emit('zoom-on-bounds', bounds)
			}
		},
		saveOptions(values) {
			Object.assign(this.settings, values)
		},
	},
}
</script>

<style scoped lang="scss">
body {
	min-height: 100%;
	height: auto;
}
</style>
