/**
 * Stedica CRM tracking opt-out button ([stedica_crm_tracking_opt_out]). Works whether or not
 * the tracker is on the page: it sets the opt-out cookie itself, and when the tracker is
 * there it also forgets this browser's visits.
 */
( function () {
	'use strict';

	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest ? event.target.closest( '.stedica-crm-opt-out' ) : null;
		if ( ! button ) {
			return;
		}
		document.cookie = 'scrm_optout=1; path=/; max-age=34128000; samesite=lax' + ( window.location.protocol === 'https:' ? '; secure' : '' );
		if ( typeof window.stedicaCRMOptOut === 'function' ) {
			window.stedicaCRMOptOut();
		}
		button.disabled = true;
		button.textContent = button.getAttribute( 'data-done' ) || '';
	} );
} )();
