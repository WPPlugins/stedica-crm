/**
 * Money in the site's currency and the user's locale, and other numbers people read.
 */
import { getSettings } from '@wordpress/date';

import data from './data';

const locale = () => getSettings().l10n?.locale?.replace( '_', '-' ) || undefined;

/**
 * A full amount, such as $1,250.00 or MX$1,250.00.
 *
 * @param {number} value      Amount.
 * @param {string} [currency] ISO 4217 code; the site's by default.
 * @return {string} Formatted amount.
 */
export function formatMoney( value, currency = data.currency || 'USD' ) {
	try {
		return new Intl.NumberFormat( locale(), { style: 'currency', currency } ).format( Number( value ) || 0 );
	} catch {
		return `${ currency } ${ ( Number( value ) || 0 ).toFixed( 2 ) }`;
	}
}

/**
 * A short amount for tight spaces, such as $12K.
 *
 * @param {number} value      Amount.
 * @param {string} [currency] ISO 4217 code; the site's by default.
 * @return {string} Formatted amount.
 */
export function formatMoneyShort( value, currency = data.currency || 'USD' ) {
	try {
		return new Intl.NumberFormat( locale(), { style: 'currency', currency, notation: 'compact', maximumFractionDigits: 1 } ).format( Number( value ) || 0 );
	} catch {
		return formatMoney( value, currency );
	}
}

/**
 * A count in the user's locale, such as 1,250.
 *
 * @param {number} value Count.
 * @return {string} Formatted count.
 */
export function formatNumber( value ) {
	return new Intl.NumberFormat( locale() ).format( Number( value ) || 0 );
}

/**
 * A ratio as a percentage, such as 42%.
 *
 * @param {number} ratio From 0 to 1.
 * @return {string} Formatted percentage.
 */
export function formatPercent( ratio ) {
	return new Intl.NumberFormat( locale(), { style: 'percent', maximumFractionDigits: 0 } ).format( Number( ratio ) || 0 );
}

/**
 * A file size, such as 2.4 MB.
 *
 * @param {number} bytes Size in bytes.
 * @return {string} Formatted size.
 */
export function formatBytes( bytes ) {
	const units = [ 'byte', 'kilobyte', 'megabyte', 'gigabyte' ];
	let value = Math.max( 0, Number( bytes ) || 0 );
	let index = 0;
	while ( value >= 1024 && index < units.length - 1 ) {
		value /= 1024;
		index++;
	}
	return new Intl.NumberFormat( locale(), { style: 'unit', unit: units[ index ], unitDisplay: index === 0 ? 'long' : 'short', maximumFractionDigits: index > 1 ? 1 : 0 } ).format( value );
}
