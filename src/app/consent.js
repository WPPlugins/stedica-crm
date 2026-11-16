/**
 * Consent purposes and statuses, as the ledger names them.
 */
import { __ } from '@wordpress/i18n';

/**
 * @return {Object<string, string>} Purpose key → label.
 */
export const consentPurposes = () => ( {
	email: __( 'Email marketing', 'stedica-crm' ),
	sms: __( 'Text messages', 'stedica-crm' ),
	profiling: __( 'Profiling and scoring', 'stedica-crm' ),
	enrichment: __( 'Data enrichment', 'stedica-crm' ),
	ad_sharing: __( 'Sharing with ad platforms', 'stedica-crm' ),
} );

/**
 * @return {Object<string, string>} Status key → label.
 */
export const consentStatuses = () => ( {
	granted: __( 'Given', 'stedica-crm' ),
	withdrawn: __( 'Withdrawn', 'stedica-crm' ),
	objected: __( 'Objected', 'stedica-crm' ),
} );

/**
 * Where a ledger entry came from.
 *
 * @param {string} source Source key.
 * @return {string} Label.
 */
export const consentSource = ( source ) =>
	( {
		form: __( 'Form', 'stedica-crm' ),
		import: __( 'Import', 'stedica-crm' ),
		bulk: __( 'Added to a list by staff', 'stedica-crm' ),
		manual: __( 'Recorded by staff', 'stedica-crm' ),
		gpc: __( 'Global Privacy Control signal', 'stedica-crm' ),
		double_opt_in: __( 'Confirmed by email', 'stedica-crm' ),
		unsubscribe: __( 'Unsubscribe link', 'stedica-crm' ),
		preferences: __( 'Email preferences page', 'stedica-crm' ),
		portal: __( 'Client portal', 'stedica-crm' ),
	} )[ source ] ?? source;
