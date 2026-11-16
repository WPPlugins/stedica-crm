/**
 * Hash routing: #/contacts/12?new=1. It works the same inside wp-admin and in the /crm/ app,
 * and needs nothing from the server.
 */
import { useSyncExternalStore } from '@wordpress/element';

const listeners = new Set();

function parse() {
	const hash = window.location.hash.replace( /^#/, '' ) || '/today';
	const [ path, query = '' ] = hash.split( '?' );
	return {
		path: path.replace( /\/+$/, '' ) || '/today',
		query: new URLSearchParams( query ),
	};
}

let current = parse();

window.addEventListener( 'hashchange', () => {
	current = parse();
	listeners.forEach( ( listener ) => listener() );
} );

const subscribe = ( listener ) => {
	listeners.add( listener );
	return () => listeners.delete( listener );
};

/**
 * The current route.
 *
 * @return {{path: string, query: URLSearchParams}} Route.
 */
export const useRoute = () => useSyncExternalStore( subscribe, () => current );

/**
 * Goes to a route.
 *
 * @param {string} to Route, e.g. /contacts/12.
 */
export const navigate = ( to ) => {
	window.location.hash = to;
};
