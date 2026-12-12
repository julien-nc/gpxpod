/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Native date formatting helpers, replacing @nextcloud/moment.
 * All functions work on local time like moment did, and the fixed format
 * helpers produce the exact same output as the moment format tokens they
 * replace so stored and exported values keep the same representation.
 */

/**
 * Convert a date-ish value to a Date object.
 *
 * @param {string|number|Date} value a date string, a unix timestamp (in seconds) or a Date
 * @return {Date} the corresponding date
 */
export function parseDate(value) {
	if (value instanceof Date) {
		return value
	}
	return new Date(typeof value === 'number' ? value * 1000 : value)
}

/**
 * Format a date as a local 'YYYY-MM-DD' string.
 *
 * @param {string|number|Date} value a date string, a unix timestamp (in seconds) or a Date
 * @return {string} the 'YYYY-MM-DD' string
 */
export function formatDateIso(value) {
	const date = parseDate(value)
	const pad = (n) => String(n).padStart(2, '0')
	return date.getFullYear() + '-' + pad(date.getMonth() + 1) + '-' + pad(date.getDate())
}

/**
 * Format a date as a local 'HH:mm:ss' string.
 *
 * @param {string|number|Date} value a date string, a unix timestamp (in seconds) or a Date
 * @return {string} the 'HH:mm:ss' string
 */
export function formatTimeOfDay(value) {
	const date = parseDate(value)
	const pad = (n) => String(n).padStart(2, '0')
	return pad(date.getHours()) + ':' + pad(date.getMinutes()) + ':' + pad(date.getSeconds())
}

/**
 * Local UTC offset of a date, as moment's 'Z' token ('+HH:mm').
 *
 * @param {Date} date the date
 * @return {string} the offset string
 */
function offsetString(date) {
	const offsetMinutes = -date.getTimezoneOffset()
	const sign = offsetMinutes >= 0 ? '+' : '-'
	const abs = Math.abs(offsetMinutes)
	return sign + String(Math.floor(abs / 60)).padStart(2, '0') + ':' + String(abs % 60).padStart(2, '0')
}

/**
 * Format a date as a local 'YYYY-MM-DD HH:mm:ss' string, optionally followed
 * by the local UTC offset in parentheses like moment's 'Z' token ('+02:00').
 * Replaces the moment tokens 'YYYY-MM-DD HH:mm:ss' and 'YYYY-MM-DD HH:mm:ss (Z)'.
 *
 * @param {string|number|Date} value a date string, a unix timestamp (in seconds) or a Date
 * @param {boolean} offsetInParens append the local UTC offset in parentheses
 * @return {string} the formatted date
 */
export function formatDateTime(value, offsetInParens = false) {
	let formatted = formatDateIso(value) + ' ' + formatTimeOfDay(value)
	if (offsetInParens) {
		formatted += ' (' + offsetString(parseDate(value)) + ')'
	}
	return formatted
}

// moment 'L' and 'LLL' display the date with the locale's conventional layout,
// replicate them with Intl using the Nextcloud user locale
let localeDateFormatter = null
let localeTimeFormatter = null

/**
 * Get the user locale, like @nextcloud/l10n's getLocale() did for moment,
 * in a form accepted by Intl ('fr' or 'de_DE' -> 'de-DE').
 *
 * @return {string} the locale identifier
 */
function intlLocale() {
	// the initial state is set by the server, fall back to the browser locale
	const locale = window.OC?.getLocale?.() ?? navigator.language
	return locale.replace(/_/g, '-')
}

/**
 * Format a date like moment's 'L' token (locale numeric date).
 *
 * @param {string|number|Date} value a date string, a unix timestamp (in seconds) or a Date
 * @return {string} the formatted date
 */
export function formatDateLocalized(value) {
	localeDateFormatter ??= new Intl.DateTimeFormat(intlLocale(), {
		year: 'numeric',
		month: '2-digit',
		day: '2-digit',
	})
	return localeDateFormatter.format(parseDate(value))
}

/**
 * Format a date like moment's 'LLL' token (locale date and time, without seconds).
 *
 * @param {string|number|Date} value a date string, a unix timestamp (in seconds) or a Date
 * @return {string} the formatted date
 */
export function formatDateTimeLocalized(value) {
	const date = parseDate(value)
	localeDateFormatter ??= new Intl.DateTimeFormat(intlLocale(), {
		year: 'numeric',
		month: 'long',
		day: 'numeric',
	})
	localeTimeFormatter ??= new Intl.DateTimeFormat(intlLocale(), {
		hour: 'numeric',
		minute: '2-digit',
	})
	return localeDateFormatter.format(date) + ' ' + localeTimeFormatter.format(date)
}
