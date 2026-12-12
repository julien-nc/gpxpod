/*!
 * SPDX-FileCopyrightText: 2015 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { createApp } from 'vue'
import ComparisonContent from './ComparisonContent.vue'
import '../css/maplibre.scss'
// import { getRequestToken } from '@nextcloud/auth'
// import { generateFilePath } from '@nextcloud/router'

// __webpack_nonce__ = btoa(getRequestToken()) // eslint-disable-line
// __webpack_public_path__ = generateFilePath('gpxpod', '', 'js/') // eslint-disable-line

document.addEventListener('DOMContentLoaded', async (event) => {
	const app = createApp(ComparisonContent)
	app.mixin({ methods: { t, n } })
	// the comparison page is always the authenticated main page, never public
	app.provide('isPublicPage', false)
	app.mount('#content')
})
