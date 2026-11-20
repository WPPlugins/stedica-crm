/**
 * Stedica CRM lead forms: sends the form without reloading the page, opens the pop-up and
 * slide-in versions, and passes the page's campaign parameters along. Stores nothing in the
 * browser. Messages come from the page, already translated.
 */
( function () {
	'use strict';

	var campaignKeys = [ 'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'gclid', 'fbclid', 'msclkid', 'ttclid', 'li_fat_id' ];

	function campaign() {
		var query = new URLSearchParams( window.location.search );
		var found = {};
		campaignKeys.forEach( function ( key ) {
			var value = query.get( key );
			if ( value ) {
				found[ key ] = value.slice( 0, 100 );
			}
		} );
		return found;
	}

	function values( form ) {
		var data = {};
		Array.prototype.forEach.call( form.elements, function ( element ) {
			if ( ! element.name ) {
				return;
			}
			if ( element.type === 'checkbox' ) {
				data[ element.name ] = element.checked ? '1' : '';
			} else if ( element.type === 'radio' ) {
				// One value per group: the chosen one, or empty when none is.
				if ( element.checked ) {
					data[ element.name ] = element.value;
				} else if ( ! ( element.name in data ) ) {
					data[ element.name ] = '';
				}
			} else {
				data[ element.name ] = element.value;
			}
		} );
		return data;
	}

	var config = window.stedicaCRMForms;

	// Submissions go only to the configured endpoint, for a whole-number form id, so a wrapper
	// pasted into a post cannot send them anywhere else.
	function endpoint( wrapper ) {
		var id = parseInt( wrapper.getAttribute( 'data-form' ), 10 );
		if ( ! config || ! config.endpoint || ! ( id > 0 ) ) {
			return null;
		}
		var url = new URL( config.endpoint, window.location.href );
		if ( url.origin !== window.location.origin ) {
			return null;
		}
		url.pathname = url.pathname.replace( /\/?$/, '/' ) + id + '/submit';
		return url.toString();
	}

	// Follows only web addresses, never javascript: or data: ones.
	function safeRedirect( value ) {
		if ( ! value ) {
			// No redirect set: an empty address would otherwise resolve to this very page.
			return '';
		}
		try {
			var url = new URL( String( value || '' ), window.location.href );
			return url.protocol === 'https:' || url.protocol === 'http:' ? url.toString() : '';
		} catch ( e ) {
			return '';
		}
	}

	function parse( json ) {
		try {
			return JSON.parse( json || '{}' ) || {};
		} catch ( e ) {
			return {};
		}
	}

	function setup( wrapper ) {
		var form = wrapper.querySelector( 'form' );
		var target = endpoint( wrapper );
		if ( ! form || ! target ) {
			return;
		}
		var message = wrapper.querySelector( '.stedica-crm-form__message' );
		var button = form.querySelector( 'button[type="submit"]' );
		var messages = parse( wrapper.getAttribute( 'data-messages' ) );
		var shownAt = Date.now();

		var dialog = wrapper.querySelector( 'dialog' );
		var panel = wrapper.querySelector( '.stedica-crm-form__panel' );
		var opener = wrapper.querySelector( '.stedica-crm-form__open' );
		var closer = wrapper.querySelector( '.stedica-crm-form__close' );
		if ( dialog && opener ) {
			opener.addEventListener( 'click', function () {
				shownAt = Date.now();
				dialog.showModal();
			} );
		}
		if ( panel ) {
			var delay = parseInt( wrapper.getAttribute( 'data-delay' ), 10 ) || 0;
			window.setTimeout( function () {
				shownAt = Date.now();
				panel.hidden = false;
			}, delay * 1000 );
		}
		if ( closer ) {
			closer.addEventListener( 'click', function () {
				if ( dialog ) {
					dialog.close();
				}
				if ( panel ) {
					panel.hidden = true;
				}
			} );
		}

		form.addEventListener( 'submit', function ( event ) {
			event.preventDefault();
			if ( ! form.reportValidity() ) {
				return;
			}
			var data = values( form );
			var honeypot = data._website || '';
			delete data._website;
			button.disabled = true;
			message.textContent = messages.sending || '';
			window
				.fetch( target, {
					method: 'POST',
					credentials: 'same-origin',
					headers: { 'Content-Type': 'application/json' },
					body: JSON.stringify( {
						values: data,
						hp: honeypot,
						js: '1',
						elapsed: Date.now() - shownAt,
						// No query strings: they can carry emails or tokens. Campaign tags go separately.
						page_url: window.location.origin + window.location.pathname,
						attribution: { utm: campaign(), referrer: ( document.referrer || '' ).split( /[?#]/ )[ 0 ] },
						gpc: navigator.globalPrivacyControl === true,
						// Asks for the unlock cookie only where there is restricted content to open.
						unlock: !! document.querySelector( '.stedica-crm-restricted[data-post]' ),
					} ),
				} )
				.then( function ( response ) {
					return response.json().then( function ( body ) {
						return { ok: response.ok, body: body };
					} );
				} )
				.then( function ( result ) {
					if ( ! result.ok ) {
						throw new Error( ( result.body && result.body.message ) || messages.error );
					}
					var redirect = safeRedirect( result.body && result.body.redirect );
					if ( redirect ) {
						window.location.assign( redirect );
						return;
					}
					form.reset();
					form.querySelectorAll( '.stedica-crm-form__field, .stedica-crm-form__consent, .stedica-crm-form__actions' ).forEach( function ( element ) {
						element.hidden = true;
					} );
					message.textContent = ( result.body && result.body.message ) || messages.success;
					document.dispatchEvent( new CustomEvent( 'stedicaCRMFormSubmitted' ) );
				} )
				.catch( function ( error ) {
					message.textContent = error.message || messages.error;
					button.disabled = false;
				} );
		} );
	}

	function init() {
		document.querySelectorAll( '.stedica-crm-form' ).forEach( function ( wrapper ) {
			// One broken wrapper must not stop the other forms on the page.
			try {
				setup( wrapper );
			} catch ( e ) {}
		} );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
