/**
 * Stedica CRM cart capture, on the checkout page only.
 *
 * Under the email field it shows either a box to tick before the cart is saved, or a line
 * saying it is saved with a link to stop that. The cart is sent once the email looks valid,
 * and again when it changes. Works with the block checkout and the classic one; the block
 * checkout re-renders, so the note is put back if it disappears.
 */
( function () {
	'use strict';

	var config = window.stedicaCRMCart;
	if ( ! config || document.cookie.indexOf( 'scrm_cart_optout=' ) !== -1 ) {
		return;
	}

	// Global Privacy Control turns the notice into a box to tick, as the server does.
	var gpc = navigator.globalPrivacyControl === true;
	var ask = !! config.ask || gpc;
	var SELECTOR = 'input#email, input#billing_email, input[name="billing_email"]';
	// A cart saved earlier in this session: the box starts ticked, and unticking it removes the cart.
	var sent = ask && config.saved ? 'saved' : '';
	var stopped = false;
	var timer = null;

	function post( url, body ) {
		return window.fetch( url, {
			method: 'POST',
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': config.nonce,
				'X-Stedica-Cart': config.token,
			},
			body: JSON.stringify( body || {} ),
		} );
	}

	function ticked() {
		var box = document.getElementById( 'scrm-cart-consent' );
		return !! ( box && box.checked );
	}

	function send() {
		var field = document.querySelector( SELECTOR );
		var email = field ? String( field.value || '' ).trim() : '';
		if ( stopped || ! /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test( email ) ) {
			return;
		}
		if ( ask && ! ticked() ) {
			if ( sent ) {
				sent = '';
				post( config.capture, { email: email, consent: false, gpc: gpc } ).catch( function () {} );
			}
			return;
		}
		var key = email + '|' + ticked();
		if ( key === sent ) {
			return;
		}
		sent = key;
		post( config.capture, { email: email, consent: ticked(), gpc: gpc } ).catch( function () {
			sent = '';
		} );
	}

	function later() {
		window.clearTimeout( timer );
		timer = window.setTimeout( send, 800 );
	}

	function note( field ) {
		if ( document.getElementById( 'scrm-cart-note' ) ) {
			return;
		}
		var anchor = field.closest( '.wc-block-components-text-input, .form-row' ) || field;
		var p = document.createElement( 'p' );
		p.id = 'scrm-cart-note';
		p.className = 'stedica-crm-cart-note';
		if ( stopped ) {
			p.textContent = config.text.stopped;
		} else if ( ask ) {
			var label = document.createElement( 'label' );
			var box = document.createElement( 'input' );
			box.type = 'checkbox';
			box.id = 'scrm-cart-consent';
			box.checked = !! sent;
			label.htmlFor = box.id;
			label.appendChild( box );
			label.appendChild( document.createTextNode( ' ' + config.text.ask ) );
			p.appendChild( label );
		} else {
			p.appendChild( document.createTextNode( config.text.notice + ' ' ) );
			var stop = document.createElement( 'button' );
			stop.type = 'button';
			stop.className = 'stedica-crm-cart-note__stop';
			stop.textContent = config.text.stop;
			stop.addEventListener( 'click', function () {
				stopped = true;
				p.textContent = config.text.stopped;
				post( config.forget ).catch( function () {} );
			} );
			p.appendChild( stop );
		}
		anchor.parentNode.insertBefore( p, anchor.nextSibling );
	}

	function watch() {
		var field = document.querySelector( SELECTOR );
		if ( field ) {
			note( field );
		}
	}

	document.addEventListener( 'change', function ( event ) {
		if ( event.target.matches( SELECTOR ) || event.target.id === 'scrm-cart-consent' ) {
			later();
		}
	} );
	document.addEventListener(
		'blur',
		function ( event ) {
			if ( event.target.matches && event.target.matches( SELECTOR ) ) {
				later();
			}
		},
		true
	);

	new window.MutationObserver( watch ).observe( document.body, { childList: true, subtree: true } );
	watch();
	// A signed-in customer's email is already filled in.
	window.setTimeout( send, 1500 );
} )();
