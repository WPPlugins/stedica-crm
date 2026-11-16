/**
 * Stedica CRM client portal: sends each section's form to its REST route without reloading
 * the page. Reading the portal needs no script; only saving does. Stores nothing in the
 * browser. Messages come from the server, already translated.
 */
( function () {
	'use strict';

	var config = window.stedicaCRMPortal;
	var routes = [ 'profile', 'preferences', 'privacy' ];

	// Only the configured endpoint on this site, and only the portal's own routes.
	function endpoint( form ) {
		var route = form.getAttribute( 'data-portal' );
		if ( ! config || ! config.endpoint || routes.indexOf( route ) === -1 ) {
			return null;
		}
		var url = new URL( config.endpoint, window.location.href );
		if ( url.origin !== window.location.origin ) {
			return null;
		}
		url.pathname = url.pathname.replace( /\/?$/, '/' ) + route;
		return url.toString();
	}

	function values( form ) {
		var data = {};
		Array.prototype.forEach.call( form.elements, function ( element ) {
			if ( ! element.name ) {
				return;
			}
			if ( element.name.slice( -2 ) === '[]' ) {
				var key = element.name.slice( 0, -2 );
				data[ key ] = data[ key ] || [];
				if ( element.checked ) {
					data[ key ].push( parseInt( element.value, 10 ) );
				}
			} else if ( element.type === 'checkbox' ) {
				data[ element.name ] = element.checked;
			} else {
				data[ element.name ] = element.value;
			}
		} );
		return data;
	}

	function submit( event ) {
		var form = event.currentTarget;
		var url = endpoint( form );
		if ( ! url ) {
			return;
		}
		event.preventDefault();
		var confirmText = form.getAttribute( 'data-confirm' );
		if ( confirmText && ! window.confirm( confirmText ) ) {
			return;
		}
		var status = form.querySelector( '.stedica-crm-portal__status' );
		var button = form.querySelector( 'button[type="submit"]' );
		var show = function ( text, failed ) {
			if ( status ) {
				status.textContent = text;
				status.classList.toggle( 'is-error', !! failed );
			}
		};
		button.disabled = true;
		show( config.messages.saving, false );
		window
			.fetch( url, {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': config.nonce },
				body: JSON.stringify( values( form ) ),
			} )
			.then( function ( response ) {
				return response.json().then(
					function ( body ) {
						return { ok: response.ok, body: body };
					},
					function () {
						return { ok: false, body: {} };
					}
				);
			} )
			.then( function ( result ) {
				var message = result.body && typeof result.body.message === 'string' ? result.body.message : '';
				show( message || config.messages.error, ! result.ok );
			} )
			.catch( function () {
				show( config.messages.error, true );
			} )
			.then( function () {
				button.disabled = false;
			} );
	}

	function syncChoices( form ) {
		var object = form.querySelector( 'input[name="object"]' );
		var stop = form.querySelector( 'input[name="stop_all"]' );
		var lists = form.querySelectorAll( 'input[name="lists[]"]' );
		var update = function () {
			var off = ( object && object.checked ) || ( stop && stop.checked );
			Array.prototype.forEach.call( lists, function ( box ) {
				box.disabled = off;
				if ( off ) {
					box.checked = false;
				}
			} );
			if ( stop ) {
				stop.disabled = !! ( object && object.checked );
			}
		};
		[ object, stop ].forEach( function ( box ) {
			if ( box ) {
				box.addEventListener( 'change', update );
			}
		} );
		update();
	}

	function init() {
		Array.prototype.forEach.call( document.querySelectorAll( '.stedica-crm-portal form[data-portal]' ), function ( form ) {
			form.addEventListener( 'submit', submit );
			if ( form.getAttribute( 'data-portal' ) === 'preferences' ) {
				syncChoices( form );
			}
		} );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
