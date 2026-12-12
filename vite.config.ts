/**
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { createAppConfig } from '@nextcloud/vite-config'
import type { CodeSplittingGroup } from 'rolldown'

const isProduction = process.env.NODE_ENV === 'production'

// Heavy libraries are pinned to their own chunks so that they only load when
// the code statically or dynamically importing them is actually needed.
// The default groups of @nextcloud/vite-config are replaced: their `shared`
// group (minShareCount: 2) merges libraries and app modules shared by several
// (mostly async) chunks into the chunk loaded eagerly by every entry, which
// makes e.g. maplibre-gl load on every page including admin settings and the
// files list plugin.
const codeSplittingGroups: CodeSplittingGroup[] = [
	// the Buffer/process shims injected by vite-plugin-node-polyfills must not
	// be glued to a heavy vendor chunk (e.g. maplibre) they happen to be
	// colocated with, otherwise eager chunks importing the shim load the
	// whole vendor chunk
	{ name: 'polyfills', test: /vite-plugin-node-polyfills/ },
	// the vue runtime is needed eagerly by every entry, keep it separate from
	// chart.js (bundled with it by vue-chartjs) so the chart library stays lazy
	{ name: 'vue', test: /node_modules[\\/](vue[\\/]|@vue[\\/])/ },
	{ name: 'maplibre', test: /node_modules[\\/]maplibre-gl[\\/]/ },
	{ name: 'chartjs', test: /node_modules[\\/](chart\.js|vue-chartjs|chartjs-plugin-zoom|@kurkle)[\\/]/ },
	{ name: 'slider', test: /node_modules[\\/]@vueform[\\/]/ },
	// vendor modules shared by several chunks; restricted to node_modules and
	// to modules statically reachable from the entries so that async-only app
	// modules are not merged into this eagerly loaded chunk. entriesAware
	// splits it by entry set so an entry like the files list plugin does not
	// load the vue components of the other entries
	{ name: 'shared', test: /node_modules/, minShareCount: 2, minSize: 70_000, tags: ['$initial'], entriesAware: true },
	// modules statically reachable from the entries, grouped by the set of
	// entries using them (no merge threshold so an entry does not load
	// another entry's eager modules)
	{ name: 'initial', tags: ['$initial'], entriesAware: true, entriesAwareMergeThreshold: 0 },
]

const appConfig = createAppConfig({
	vueGpxpod: 'src/vueGpxpod.js',
	vueGpxComparison: 'src/vueGpxComparison.js',
	filesPlugin: 'src/filesPlugin.ts',
	adminSettings: 'src/adminSettings.js',
}, {
	codeSplitting: { groups: codeSplittingGroups },
	config: {
		css: {
			modules: {
				localsConvention: 'camelCase',
			},
			/*
			preprocessorOptions: {
				scss: {
					api: 'modern-compiler',
				},
			},
			*/
		},
		build: {
			cssCodeSplit: true,
		},
		worker: {
			rollupOptions: {
				output: {
					entryFileNames: 'js/[name]-[hash].js',
				},
			},
		},
	},
	inlineCSS: { relativeCSSInjection: true },
	minify: isProduction,
})

export default appConfig
