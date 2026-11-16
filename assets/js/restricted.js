/**
 * Stedica CRM restricted content: asks the site whether this visitor may see each locked
 * block and, if so, shows its content. Asks again after a lead form on the page is sent, so
 * a lead magnet opens as soon as the visitor qualifies.
 */
( function () {
	'use strict';

	var config = window.stedicaCRMRestricted;

	// The request goes only to the configured endpoint, with whole numbers from the block, so
	// markup pasted into a post cannot make this script fetch or show anything else.
	function address( block ) {
		var post = parseInt( block.getAttribute( 'data-post' ), 10 );
		var index = parseInt( block.getAttribute( 'data-block' ), 10 );
		if ( ! config || ! config.endpoint || ! ( post > 0 ) || ! ( index >= 0 ) ) {
			return null;
		}
		var url = new URL( config.endpoint, window.location.href );
		if ( url.origin !== window.location.origin ) {
			return null;
		}
		url.searchParams.set( 'post', String( post ) );
		url.searchParams.set( 'block', String( index ) );
		return url.toString();
	}

	function check() {
		document.querySelectorAll( '.stedica-crm-restricted[data-post]' ).forEach( function ( block ) {
			var url = address( block );
			if ( ! url ) {
				return;
			}
			window
				.fetch( url, { credentials: 'same-origin', cache: 'no-store' } )
				.then( function ( response ) {
					return response.ok ? response.json() : null;
				} )
				.then( function ( result ) {
					if ( result && result.allowed && typeof result.html === 'string' ) {
						var open = document.createElement( 'div' );
						open.className = 'stedica-crm-restricted is-open';
						open.innerHTML = result.html;
						block.replaceWith( open );
					}
				} )
				.catch( function () {} );
		} );
	}

	document.addEventListener( 'stedicaCRMFormSubmitted', function () {
		window.setTimeout( check, 300 );
	} );

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', check );
	} else {
		check();
	}
} )();
