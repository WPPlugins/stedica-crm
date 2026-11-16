/**
 * The user's language where WordPress's own scripts would use the site's.
 *
 * The /crm/ app switches to the user's language after WordPress has set up its date script
 * in the site's, so dates would show the site's month names and "3 hours ago" in its words.
 * Month and day names, relative times and number formats come from the browser here, for
 * the user's language, and lists use a separator translators can change.
 */
import { getSettings, setSettings } from '@wordpress/date';
import { _x } from '@wordpress/i18n';

import data from './data';

const tag = ( data.locale || 'en_US' ).replace( '_', '-' );

/**
 * Gives WordPress's date script the user's month and day names, once, at start-up, in the
 * /crm/ app (wp-admin starts in the user's language). Formats and the time zone stay the
 * site's, as in wp-admin.
 */
export function localizeDates() {
	if ( data.shell !== 'app' ) {
		return;
	}
	const settings = getSettings();
	try {
		const list = ( options, dates ) => dates.map( ( date ) => new Intl.DateTimeFormat( tag, options ).format( date ) );
		// Any year works; 14 June 2026 is a Sunday, the first day in WordPress's week.
		const months = [ ...Array( 12 ).keys() ].map( ( month ) => new Date( 2026, month, 15 ) );
		const week = [ ...Array( 7 ).keys() ].map( ( day ) => new Date( 2026, 5, 14 + day ) );
		const names = {
			months: list( { month: 'long' }, months ),
			monthsShort: list( { month: 'short' }, months ),
			weekdays: list( { weekday: 'long' }, week ),
			weekdaysShort: list( { weekday: 'short' }, week ),
		};
		setSettings( { ...settings, l10n: { ...settings.l10n, ...names } } );
		// The date library keeps a language's names once it has them, so they are updated there
		// too. Updating also makes it the library's global language; that is put back.
		const moment = window.moment;
		if ( moment?.updateLocale && settings.l10n?.locale ) {
			const current = moment.locale();
			moment.updateLocale( settings.l10n.locale, names );
			moment.locale( current );
		}
	} catch {
		// A browser without this language keeps the site's names.
	}
}

/**
 * "3 hours ago", "yesterday" or "in 2 days", in the user's language.
 *
 * @param {string|Date} value A date; a string without a time zone is UTC, as the API stores it.
 * @return {string} Relative time, or an empty string for no date.
 */
export function timeAgo( value ) {
	if ( ! value ) {
		return '';
	}
	const text = String( value );
	const time = new Date( /^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(:\d{2})?$/.test( text ) ? text.replace( ' ', 'T' ) + 'Z' : value ).getTime();
	if ( Number.isNaN( time ) ) {
		return '';
	}
	const seconds = Math.round( ( time - Date.now() ) / 1000 );
	const units = [
		[ 'year', 31536000 ],
		[ 'month', 2592000 ],
		[ 'week', 604800 ],
		[ 'day', 86400 ],
		[ 'hour', 3600 ],
		[ 'minute', 60 ],
	];
	const [ unit, size ] = units.find( ( [ , length ] ) => Math.abs( seconds ) >= length ) || [ 'second', 1 ];
	return new Intl.RelativeTimeFormat( tag, { numeric: 'auto' } ).format( Math.round( seconds / size ), unit );
}

/**
 * The separator between list items, in the user's language (", " in English).
 *
 * @return {string} Separator.
 */
export function listSeparator() {
	return /* translators: Placed between list items. There is a space after the comma. */ _x( ', ', 'list separator', 'stedica-crm' );
}

/**
 * Today's date as people say it, such as "Monday, November 16", in the user's language.
 *
 * @param {Date} [date] A date; now by default.
 * @return {string} Formatted day.
 */
export function formatDay( date = new Date() ) {
	return new Intl.DateTimeFormat( tag, { weekday: 'long', month: 'long', day: 'numeric' } ).format( date );
}
