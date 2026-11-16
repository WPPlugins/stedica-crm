/**
 * Store words shared by the Store screen, the contact page, the list and the filters: RFM
 * segments, order statuses and cart statuses.
 */
import { __, sprintf } from '@wordpress/i18n';
import { listSeparator } from './i18n';

/**
 * RFM segments, best first, as Rfm::SEGMENTS on the server.
 *
 * @return {Array<{value: string, label: string, help: string}>} Segments.
 */
export const rfmSegments = () => [
	{ value: 'champions', label: __( 'Champions', 'stedica-crm' ), help: __( 'Bought recently and buy often.', 'stedica-crm' ) },
	{ value: 'loyal', label: __( 'Loyal customers', 'stedica-crm' ), help: __( 'Buy often, though not in the last few weeks.', 'stedica-crm' ) },
	{ value: 'potential', label: __( 'Potential loyalists', 'stedica-crm' ), help: __( 'Recent customers with a few orders.', 'stedica-crm' ) },
	{ value: 'new', label: __( 'New customers', 'stedica-crm' ), help: __( 'A first order, very recently.', 'stedica-crm' ) },
	{ value: 'promising', label: __( 'Promising', 'stedica-crm' ), help: __( 'A first order, fairly recently.', 'stedica-crm' ) },
	{ value: 'need_attention', label: __( 'Need attention', 'stedica-crm' ), help: __( 'Average on recency and frequency.', 'stedica-crm' ) },
	{ value: 'about_to_sleep', label: __( 'About to sleep', 'stedica-crm' ), help: __( 'Below average, and slipping away.', 'stedica-crm' ) },
	{ value: 'cant_lose', label: __( 'Can’t lose them', 'stedica-crm' ), help: __( 'Bought very often, but long ago.', 'stedica-crm' ) },
	{ value: 'at_risk', label: __( 'At risk', 'stedica-crm' ), help: __( 'Bought often, but not for a while.', 'stedica-crm' ) },
	{ value: 'hibernating', label: __( 'Hibernating', 'stedica-crm' ), help: __( 'A few orders, long ago.', 'stedica-crm' ) },
	{ value: 'lost', label: __( 'Lost', 'stedica-crm' ), help: __( 'One order, long ago.', 'stedica-crm' ) },
];

/**
 * A segment's label.
 *
 * @param {string} value Segment key.
 * @return {string} Label, or an empty string.
 */
export const segmentLabel = ( value ) => rfmSegments().find( ( s ) => s.value === value )?.label ?? '';

/**
 * The segment of a recency and frequency pair, as Rfm::segment() on the server.
 *
 * @param {number} r Recency, 1 to 5.
 * @param {number} f Frequency, 1 to 5.
 * @return {string} Segment key.
 */
export function segmentOf( r, f ) {
	if ( r >= 4 && f >= 4 ) {
		return 'champions';
	}
	if ( r === 3 && f >= 4 ) {
		return 'loyal';
	}
	if ( r >= 4 && f >= 2 ) {
		return 'potential';
	}
	if ( r === 5 ) {
		return 'new';
	}
	if ( r === 4 ) {
		return 'promising';
	}
	if ( r === 3 ) {
		return f === 3 ? 'need_attention' : 'about_to_sleep';
	}
	if ( f === 5 ) {
		return 'cant_lose';
	}
	if ( f >= 3 ) {
		return 'at_risk';
	}
	return r === 2 ? 'hibernating' : 'lost';
}

/**
 * WooCommerce's order statuses, for orders mirrored with their raw status.
 *
 * @param {string} status Status without the wc- prefix.
 * @return {string} Label.
 */
export function orderStatusLabel( status ) {
	return (
		{
			pending: __( 'Pending payment', 'stedica-crm' ),
			processing: __( 'Processing', 'stedica-crm' ),
			'on-hold': __( 'On hold', 'stedica-crm' ),
			completed: __( 'Completed', 'stedica-crm' ),
			cancelled: __( 'Cancelled', 'stedica-crm' ),
			refunded: __( 'Refunded', 'stedica-crm' ),
			failed: __( 'Failed', 'stedica-crm' ),
			trash: __( 'In the trash', 'stedica-crm' ),
		}[ status ] ?? status
	);
}

/**
 * Cart statuses.
 *
 * @return {Array<{value: string, label: string}>} Statuses.
 */
export const cartStatuses = () => [
	{ value: 'active', label: __( 'Shopping', 'stedica-crm' ) },
	{ value: 'abandoned', label: __( 'Abandoned', 'stedica-crm' ) },
	{ value: 'recovered', label: __( 'Recovered', 'stedica-crm' ) },
	{ value: 'converted', label: __( 'Bought', 'stedica-crm' ) },
	{ value: 'lost', label: __( 'Lost', 'stedica-crm' ) },
];

/**
 * A cart status's label.
 *
 * @param {string} value Status.
 * @return {string} Label.
 */
export const cartStatusLabel = ( value ) => cartStatuses().find( ( s ) => s.value === value )?.label ?? value;

/**
 * A cart's contents in a few words: "Mug, Tee and 2 more".
 *
 * @param {Array<{name: string, quantity: number}>} items Items.
 * @return {string} Summary.
 */
export function cartSummary( items = [] ) {
	const names = items.map( ( item ) => ( item.quantity > 1 ? `${ item.name } × ${ item.quantity }` : item.name ) );
	if ( names.length <= 2 ) {
		return names.join( listSeparator() );
	}
	/* translators: 1: two product names, 2: how many more products. */
	return sprintf( __( '%1$s and %2$d more', 'stedica-crm' ), names.slice( 0, 2 ).join( listSeparator() ), names.length - 2 );
}
