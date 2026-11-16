/**
 * Labels and small helpers the email screens share: campaign and send statuses, the
 * editor's address, and dates the API stores in UTC.
 */
import { dateI18n, getSettings } from '@wordpress/date';
import { __ } from '@wordpress/i18n';
import { addQueryArgs } from '@wordpress/url';

import data from './data';
import { formatPercent } from './money';

/**
 * Campaign statuses.
 *
 * @return {Object<string, string>} Status → label.
 */
export const campaignStatuses = () => ( {
	draft: __( 'Draft', 'stedica-crm' ),
	scheduled: __( 'Scheduled', 'stedica-crm' ),
	preparing: __( 'Preparing', 'stedica-crm' ),
	sending: __( 'Sending', 'stedica-crm' ),
	paused: __( 'Paused', 'stedica-crm' ),
	sent: __( 'Sent', 'stedica-crm' ),
	cancelled: __( 'Cancelled', 'stedica-crm' ),
} );

/**
 * Send statuses.
 *
 * @return {Object<string, string>} Status → label.
 */
export const sendStatuses = () => ( {
	queued: __( 'Queued', 'stedica-crm' ),
	sending: __( 'Sending', 'stedica-crm' ),
	sent: __( 'Sent', 'stedica-crm' ),
	failed: __( 'Failed', 'stedica-crm' ),
	skipped: __( 'Not sent', 'stedica-crm' ),
} );

/**
 * What kind of email a send was.
 *
 * @return {Object<string, string>} Kind → label.
 */
export const sendKinds = () => ( {
	campaign: __( 'Campaign', 'stedica-crm' ),
	recovery: __( 'Cart recovery', 'stedica-crm' ),
	optin: __( 'Confirmation', 'stedica-crm' ),
	direct: __( 'One-to-one', 'stedica-crm' ),
	test: __( 'Test', 'stedica-crm' ),
	automation: __( 'Automation', 'stedica-crm' ),
	document: __( 'Quote or invoice', 'stedica-crm' ),
} );

/** Campaign statuses whose content and audience can still change. */
export const EDITABLE = [ 'draft', 'scheduled', 'paused' ];

/** Campaign statuses with a report to show. */
export const REPORTED = [ 'preparing', 'sending', 'paused', 'sent', 'cancelled' ];

/**
 * A date the API stores in UTC ("2026-11-03 14:00:00" or RFC 3339), in the site's format.
 *
 * @param {string}  value     Date.
 * @param {boolean} [time]    Include the time.
 * @return {string} Formatted date, or an empty string.
 */
export function formatWhen( value, time = true ) {
	if ( ! value ) {
		return '';
	}
	const text = String( value );
	const iso = /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}(:\d{2})?$/.test( text ) ? text.replace( ' ', 'T' ) + 'Z' : text;
	return dateI18n( time ? getSettings().formats.datetime : getSettings().formats.date, iso );
}

/**
 * The email editor's address in wp-admin. The /crm/ app opens it too: the block editor
 * needs the WordPress admin.
 *
 * @param {string} kind campaign or template.
 * @param {number} id   Record.
 * @return {string} URL.
 */
export function editorUrl( kind, id ) {
	return addQueryArgs( data.urls?.emailEditor || '', { [ kind ]: id, from: data.shell === 'app' ? 'app' : 'admin' } );
}

/**
 * A share as a percentage, or a dash when there is nothing to divide.
 *
 * @param {number} part  Part.
 * @param {number} whole Whole.
 * @return {string} Text.
 */
export function share( part, whole ) {
	return whole ? formatPercent( part / whole ) : '—';
}

/**
 * An empty audience.
 *
 * @return {Object} Audience.
 */
export const emptyAudience = () => ( { lists: [], segments: [], exclude_lists: [], exclude_segments: [] } );
