/* global CONFIG */
/**
 * Stedica CRM service worker, served from the app's own address by App_Shell, which sets
 * CONFIG first: { version, app, restPath, restRoute, name, icon, offline }.
 *
 * Push: shows task reminders and opens the app when one is clicked.
 *
 * Offline copy, only when the person turned it on for this device in the app: the app page,
 * its files and the CRM's REST GET answers are fetched from the network as usual and a copy
 * is kept; the copy is used only when the network fails. Copies are kept per user, dropped
 * when the choice is turned off or another user opens the app, and ignored after 7 days.
 * Changes made offline are queued by the app itself, not here.
 */

const STATE_CACHE = 'scrm-state';
const STATE_KEY = '/__stedica-crm/state';
const COPY_PREFIX = 'scrm-copy-';
const STORED_HEADER = 'X-Stedica-Crm-Stored';
const MAX_AGE = 7 * 24 * 60 * 60 * 1000;

let known = null;

const copyName = ( user ) => `${ COPY_PREFIX }${ user }`;

async function readState() {
	try {
		const cache = await caches.open( STATE_CACHE );
		const hit = await cache.match( STATE_KEY );
		known = hit ? await hit.json() : { user: 0, offline: false };
	} catch ( error ) {
		known = { user: 0, offline: false };
	}
	return known;
}

async function writeState( state ) {
	known = state;
	const cache = await caches.open( STATE_CACHE );
	await cache.put( STATE_KEY, new Response( JSON.stringify( state ), { headers: { 'Content-Type': 'application/json' } } ) );
}

async function dropCopies( keepUser ) {
	const names = await caches.keys();
	await Promise.all( names.filter( ( name ) => name.startsWith( COPY_PREFIX ) && name !== copyName( keepUser ) ).map( ( name ) => caches.delete( name ) ) );
}

readState();

self.addEventListener( 'install', () => self.skipWaiting() );
self.addEventListener( 'activate', ( event ) => event.waitUntil( self.clients.claim() ) );

self.addEventListener( 'message', ( event ) => {
	const message = event.data || {};
	if ( message.type === 'state' ) {
		const user = Number( message.user ) || 0;
		const offline = !! message.offline && user > 0;
		event.waitUntil( writeState( { user, offline } ).then( () => dropCopies( offline ? user : -1 ) ) );
	} else if ( message.type === 'clear' ) {
		event.waitUntil( writeState( { user: 0, offline: false } ).then( () => dropCopies( -1 ) ) );
	}
} );

/**
 * What a request is: the app page, a CRM REST read, one of the page's files, or nothing
 * this worker touches.
 *
 * @param {Request} request Request.
 * @return {string} page, api, asset or an empty string.
 */
function kind( request ) {
	if ( request.method !== 'GET' ) {
		return '';
	}
	const url = new URL( request.url );
	if ( url.origin !== self.location.origin ) {
		return '';
	}
	if ( request.mode === 'navigate' ) {
		const app = new URL( CONFIG.app );
		return url.pathname === app.pathname && ( app.search === '' || url.search === app.search ) ? 'page' : '';
	}
	if ( url.pathname.startsWith( CONFIG.restPath ) || ( url.searchParams.get( 'rest_route' ) || '' ).startsWith( CONFIG.restRoute ) ) {
		return 'api';
	}
	return [ 'script', 'style', 'font', 'image' ].includes( request.destination ) ? 'asset' : '';
}

/**
 * The copy's key: the address without a nonce in it.
 *
 * @param {Request} request Request.
 * @return {string} Key.
 */
function keyFor( request ) {
	const url = new URL( request.url );
	url.searchParams.delete( '_wpnonce' );
	url.hash = '';
	return url.href;
}

async function keep( cache, key, response ) {
	const body = await response.clone().blob();
	const headers = new Headers( response.headers );
	headers.set( STORED_HEADER, String( Date.now() ) );
	await cache.put( key, new Response( body, { status: response.status, statusText: response.statusText, headers } ) );
}

async function handle( request, type ) {
	const state = known || ( await readState() );
	if ( ! state.offline || ! state.user ) {
		return fetch( request );
	}
	const cache = await caches.open( copyName( state.user ) );
	const key = keyFor( request );
	try {
		const response = await fetch( request );
		// Never keep a sign-in page served in place of the app, or anything that failed.
		if ( response.ok && ! response.redirected && response.type === 'basic' ) {
			await keep( cache, key, response );
		}
		return response;
	} catch ( error ) {
		const hit = await cache.match( key );
		if ( hit && Date.now() - Number( hit.headers.get( STORED_HEADER ) || 0 ) < MAX_AGE ) {
			return hit;
		}
		if ( type === 'api' ) {
			return new Response( JSON.stringify( { code: 'stedica_crm_offline', message: CONFIG.offline, data: { status: 503 } } ), {
				status: 503,
				headers: { 'Content-Type': 'application/json' },
			} );
		}
		throw error;
	}
}

self.addEventListener( 'fetch', ( event ) => {
	const type = kind( event.request );
	if ( ! type || ( known && ! known.offline ) ) {
		return;
	}
	event.respondWith( handle( event.request, type ) );
} );

self.addEventListener( 'push', ( event ) => {
	let message = {};
	try {
		message = event.data ? event.data.json() : {};
	} catch ( error ) {
		message = {};
	}
	event.waitUntil(
		self.registration.showNotification( message.title || CONFIG.name, {
			body: message.body || '',
			tag: message.tag || undefined,
			icon: CONFIG.icon,
			data: { url: message.url || CONFIG.app },
		} )
	);
} );

self.addEventListener( 'notificationclick', ( event ) => {
	event.notification.close();
	let target = CONFIG.app;
	try {
		const wanted = new URL( event.notification.data?.url || CONFIG.app );
		if ( wanted.origin === self.location.origin ) {
			target = wanted.href;
		}
	} catch ( error ) {
		target = CONFIG.app;
	}
	event.waitUntil(
		( async () => {
			const windows = await self.clients.matchAll( { type: 'window', includeUncontrolled: true } );
			const open = windows.find( ( client ) => client.url.startsWith( CONFIG.app ) );
			if ( open ) {
				await open.focus();
				return open.navigate ? open.navigate( target ).catch( () => null ) : null;
			}
			return self.clients.openWindow( target );
		} )()
	);
} );
