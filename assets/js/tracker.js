/**
 * Stedica CRM tracker. Counts page views and site searches, only once the visitor consents:
 * by the WP Consent API's "statistics" consent when a compliant banner is present, otherwise
 * by the server's answer, which is yes only when a consent tool says so through the
 * stedica_crm_tracking_consent filter. Global Privacy Control and an opt-out
 * are always honoured. Nothing is stored in the browser by this script; the visitor cookie is
 * set by the server, and only after tracking is allowed.
 */
( function () {
	'use strict';

	var config = window.stedicaCRMTracker;
	if ( ! config || ! window.fetch || ! window.URLSearchParams ) {
		return;
	}
	var started = false;
	var keys = [ 'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'gclid', 'fbclid', 'msclkid', 'ttclid', 'li_fat_id' ];

	function optedOut() {
		return /(?:^|;\s*)scrm_optout=1/.test( document.cookie );
	}

	function campaign() {
		var query = new URLSearchParams( window.location.search );
		var found = {};
		keys.forEach( function ( key ) {
			var value = query.get( key );
			if ( value ) {
				found[ key ] = value.slice( 0, 100 );
			}
		} );
		return found;
	}

	function send( type, extra ) {
		var body = {
			type: type,
			path: window.location.pathname,
			post_id: config.postId || 0,
			referrer: document.referrer || '',
			utm: campaign(),
		};
		Object.keys( extra || {} ).forEach( function ( key ) {
			body[ key ] = extra[ key ];
		} );
		return window
			.fetch( config.collect, {
				method: 'POST',
				credentials: 'same-origin',
				keepalive: true,
				headers: { 'Content-Type': 'application/json' },
				body: JSON.stringify( body ),
			} )
			.catch( function () {} );
	}

	function start() {
		if ( started || optedOut() ) {
			return;
		}
		started = true;
		// The search is sent after the view, so the visitor cookie exists for it.
		var view = send( 'view' );
		if ( config.search ) {
			view.then( function () {
				send( 'search', { query: config.search } );
			} );
		}
	}

	window.stedicaCRMOptOut = function () {
		document.cookie = 'scrm_optout=1; path=/; max-age=34128000; samesite=lax';
		window.fetch( config.collect, { method: 'DELETE', credentials: 'same-origin' } ).catch( function () {} );
	};

	if ( optedOut() || navigator.globalPrivacyControl === true ) {
		return;
	}

	if ( config.consentApi && typeof window.wp_has_consent === 'function' ) {
		if ( window.wp_has_consent( 'statistics' ) ) {
			start();
		}
		document.addEventListener( 'wp_listen_for_consent_change', function ( event ) {
			if ( event.detail && event.detail.statistics === 'allow' ) {
				start();
			}
		} );
		return;
	}

	window
		.fetch( config.mode, { credentials: 'omit' } )
		.then( function ( response ) {
			return response.json();
		} )
		.then( function ( mode ) {
			if ( mode && mode.allowed ) {
				start();
			}
		} )
		.catch( function () {} );
} )();
