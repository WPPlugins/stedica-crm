/**
 * The installable app on this device: the offline copy (a per-device, per-user choice kept in
 * localStorage), changes queued while offline (IndexedDB, sent in order when back online), and
 * push reminders. Only the standalone /crm/ app uses any of this.
 */
import apiFetch from '@wordpress/api-fetch';
import { useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

import data from './data';
import { listSeparator } from './i18n';
import { notify } from './notices';

const DB_NAME = 'stedica-crm';
const STORE = 'queue';
const FLAG = () => `scrmOffline:${ data.user?.id || 0 }`;
const NS = '/stedica-crm/v1';

// Writes that can wait for the network: logging an activity, adding or changing a task, and
// editing a contact. Anything else needs the server's answer at once.
const QUEUEABLE = [
	{ methods: [ 'POST' ], path: /^\/(contacts|companies|deals)\/\d+\/activities$/ },
	{ methods: [ 'POST' ], path: /^\/tasks$/ },
	{ methods: [ 'POST', 'PUT', 'PATCH' ], path: /^\/tasks\/\d+$/ },
	{ methods: [ 'POST', 'PUT', 'PATCH' ], path: /^\/contacts\/\d+$/ },
];

const listeners = new Set();
const announce = () => listeners.forEach( ( listener ) => listener() );

export const isApp = () => data.shell === 'app';

/**
 * Whether this device keeps an offline copy for the signed-in user.
 *
 * @return {boolean} On or off.
 */
export function offlineEnabled() {
	try {
		return isApp() && window.localStorage.getItem( FLAG() ) === '1';
	} catch {
		return false;
	}
}

async function tellWorker( message ) {
	if ( ! ( 'serviceWorker' in window.navigator ) ) {
		return;
	}
	try {
		const registration = await window.navigator.serviceWorker.ready;
		registration.active?.postMessage( message );
	} catch {
		// No worker: nothing is kept.
	}
}

/**
 * Turns the offline copy on or off for this device and user. Off drops the copy.
 *
 * @param {boolean} on On or off.
 */
export async function setOffline( on ) {
	try {
		if ( on ) {
			window.localStorage.setItem( FLAG(), '1' );
		} else {
			window.localStorage.removeItem( FLAG() );
		}
	} catch {
		// Storage blocked: the copy stays off.
	}
	await tellWorker( { type: 'state', user: data.user?.id || 0, offline: on && offlineEnabled() } );
	announce();
}

/**
 * Drops every copy and queued change on this device (on log out).
 */
export async function forgetDevice() {
	await tellWorker( { type: 'clear' } );
	try {
		window.localStorage.removeItem( FLAG() );
	} catch {
		// Nothing to remove.
	}
	await withStore( 'readwrite', ( store ) => store.clear() ).catch( () => null );
}

function openDb() {
	return new Promise( ( resolve, reject ) => {
		if ( ! window.indexedDB ) {
			reject( new Error( 'no indexedDB' ) );
			return;
		}
		const opening = window.indexedDB.open( DB_NAME, 1 );
		opening.onupgradeneeded = () => opening.result.createObjectStore( STORE, { keyPath: 'id', autoIncrement: true } );
		opening.onsuccess = () => resolve( opening.result );
		opening.onerror = () => reject( opening.error );
	} );
}

async function withStore( mode, action ) {
	const db = await openDb();
	return new Promise( ( resolve, reject ) => {
		const transaction = db.transaction( STORE, mode );
		const result = action( transaction.objectStore( STORE ) );
		transaction.oncomplete = () => resolve( result?.result );
		transaction.onerror = () => reject( transaction.error );
	} );
}

/**
 * Queued changes for the signed-in user, oldest first.
 *
 * @return {Promise<Object[]>} Changes.
 */
export async function queued() {
	try {
		const all = ( await withStore( 'readonly', ( store ) => store.getAll() ) ) || [];
		return all.filter( ( item ) => item.user === ( data.user?.id || 0 ) );
	} catch {
		return [];
	}
}

/**
 * Drops one queued change.
 *
 * @param {number} id Queue id.
 */
export async function discard( id ) {
	await withStore( 'readwrite', ( store ) => store.delete( id ) ).catch( () => null );
	announce();
}

function queueable( options ) {
	const method = ( options.method || 'GET' ).toUpperCase();
	const path = ( options.path || '' ).split( '?' )[ 0 ];
	if ( method === 'GET' || ! path.startsWith( `${ NS }/` ) ) {
		return null;
	}
	const rest = path.slice( NS.length );
	return QUEUEABLE.some( ( rule ) => rule.methods.includes( method ) && rule.path.test( rest ) ) ? { method, path: rest } : null;
}

async function enqueue( target, options ) {
	await withStore( 'readwrite', ( store ) =>
		store.add( { user: data.user?.id || 0, method: target.method, path: target.path, data: options.data || {}, created: new Date().toISOString(), error: '' } )
	);
	notify( __( 'Saved on this device. It will be sent when you are back online.', 'stedica-crm' ) );
	announce();
}

let replaying = false;

/**
 * Sends queued changes in order. A change the server refuses (a newer version, a deleted
 * record) stays in the list with the reason, for the person to look at or discard.
 *
 * @return {Promise<number>} Changes sent.
 */
export async function replay() {
	if ( replaying || ! window.navigator.onLine ) {
		return 0;
	}
	replaying = true;
	let sent = 0;
	try {
		for ( const item of await queued() ) {
			if ( item.error ) {
				continue;
			}
			try {
				await apiFetch( { path: NS + item.path, method: item.method, data: item.data, scrmReplay: true } );
				await withStore( 'readwrite', ( store ) => store.delete( item.id ) );
				sent++;
			} catch ( failure ) {
				if ( failure?.code === 'fetch_error' || failure?.code === 'stedica_crm_offline' ) {
					break;
				}
				await withStore( 'readwrite', ( store ) => store.put( { ...item, error: failure?.message || String( failure?.code || 'error' ) } ) );
			}
		}
	} finally {
		replaying = false;
		announce();
	}
	return sent;
}

/**
 * Sets the app up on this device: the worker, the queue and replays.
 */
export function startDevice() {
	if ( ! isApp() ) {
		return;
	}
	if ( 'serviceWorker' in window.navigator && data.urls?.sw ) {
		window.navigator.serviceWorker.register( data.urls.sw, { scope: data.urls.app } ).catch( () => {} );
	}
	// The worker learns whose copy to keep, which also drops another user's.
	tellWorker( { type: 'state', user: data.user?.id || 0, offline: offlineEnabled() } );

	apiFetch.use( async ( options, next ) => {
		const target = options.scrmReplay ? null : queueable( options );
		if ( ! target || ! offlineEnabled() ) {
			return next( options );
		}
		if ( ! window.navigator.onLine ) {
			await enqueue( target, options );
			return { queued: true };
		}
		try {
			return await next( options );
		} catch ( failure ) {
			if ( failure?.code === 'fetch_error' || failure?.code === 'stedica_crm_offline' ) {
				await enqueue( target, options );
				return { queued: true };
			}
			throw failure;
		}
	} );

	window.addEventListener( 'online', () => {
		announce();
		replay();
	} );
	window.addEventListener( 'offline', announce );
	replay();
}

/**
 * The device's state, kept current: online, the offline copy, queued and refused changes.
 *
 * @return {{online: boolean, offline: boolean, items: Object[]}} State.
 */
export function useDevice() {
	const [ state, setState ] = useState( { online: window.navigator.onLine, offline: offlineEnabled(), items: [] } );
	useEffect( () => {
		let live = true;
		const update = () =>
			queued().then( ( items ) => {
				if ( live ) {
					setState( { online: window.navigator.onLine, offline: offlineEnabled(), items } );
				}
			} );
		listeners.add( update );
		update();
		return () => {
			live = false;
			listeners.delete( update );
		};
	}, [] );
	return state;
}

const toBytes = ( base64url ) => {
	const padded = base64url.replace( /-/g, '+' ).replace( /_/g, '/' ).padEnd( Math.ceil( base64url.length / 4 ) * 4, '=' );
	return Uint8Array.from( window.atob( padded ), ( char ) => char.charCodeAt( 0 ) );
};

/**
 * Whether this browser can take push reminders here.
 *
 * @return {boolean} Supported.
 */
export const pushSupported = () => isApp() && 'serviceWorker' in window.navigator && 'PushManager' in window && 'Notification' in window;

/**
 * This device's push subscription, if any.
 *
 * @return {Promise<PushSubscription|null>} Subscription.
 */
export async function currentSubscription() {
	if ( ! pushSupported() ) {
		return null;
	}
	const registration = await window.navigator.serviceWorker.ready;
	return registration.pushManager.getSubscription();
}

/**
 * A short name for this device, from the browser.
 *
 * @return {string} Name.
 */
function deviceName() {
	const agent = window.navigator.userAgent;
	const system = [ 'iPhone', 'iPad', 'Android', 'Windows', 'Mac OS X', 'Linux' ].find( ( name ) => agent.includes( name ) ) || '';
	const browser = [ 'Edg', 'Firefox', 'Chrome', 'Safari' ].find( ( name ) => agent.includes( name ) ) || '';
	return [ browser === 'Edg' ? 'Edge' : browser, system.replace( 'Mac OS X', 'macOS' ) ].filter( Boolean ).join( listSeparator() );
}

/**
 * Turns reminders on for this device: asks the browser, then saves the subscription.
 *
 * @param {string} publicKey The site's public key.
 * @return {Promise<Object>} The push state from the server.
 */
export async function subscribePush( publicKey ) {
	const registration = await window.navigator.serviceWorker.ready;
	const subscription = ( await registration.pushManager.getSubscription() ) || ( await registration.pushManager.subscribe( { userVisibleOnly: true, applicationServerKey: toBytes( publicKey ) } ) );
	const json = subscription.toJSON();
	return apiFetch( { path: `${ NS }/push/subscriptions`, method: 'POST', data: { endpoint: json.endpoint, keys: json.keys, device: deviceName() } } );
}

/**
 * Turns reminders off for this device.
 *
 * @return {Promise<Object>} The push state from the server.
 */
export async function unsubscribePush() {
	const subscription = await currentSubscription();
	if ( ! subscription ) {
		return apiFetch( { path: `${ NS }/push` } );
	}
	const endpoint = subscription.endpoint;
	await subscription.unsubscribe().catch( () => null );
	return apiFetch( { path: `${ NS }/push/subscriptions`, method: 'DELETE', data: { endpoint } } );
}
