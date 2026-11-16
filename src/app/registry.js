/**
 * Screen registry. The free plugin registers its screens here, and so does any extension
 * through `window.stedicaCRM.screens.register()`, from a script that depends on the
 * `stedica-crm-app` handle.
 */
import { useSyncExternalStore } from '@wordpress/element';

import { can } from './data';

const screens = new Map();
const listeners = new Set();
let revision = 0;

/**
 * Registers or replaces a screen.
 *
 * @param {Object}   screen            Screen.
 * @param {string}   screen.id         Unique id.
 * @param {string}   screen.path       Base route, e.g. /contacts. Deeper routes go to the same screen.
 * @param {string}   screen.title      Translated title.
 * @param {Object}   screen.icon       Icon element.
 * @param {string}   [screen.description] Translated line under the title, on the screen's main page.
 * @param {string}   [screen.group]    Sidebar group: sales, marketing, insights, connect or admin.
 *                                      Without it, the order decides (below 45 sales, below 55
 *                                      marketing, below 65 insights, below 80 connect, then admin).
 * @param {Function} screen.component  Component; receives `rest` (path segments after the base) and `query`.
 * @param {number}   [screen.order]    Position in the navigation.
 * @param {string}   [screen.cap]      Short capability name (see data.js `can`) needed to see the screen.
 * @param {boolean}  [screen.mobileTab] Whether it gets a tab in the phone's bottom bar.
 * @param {boolean}  [screen.nav]       False keeps it out of the navigation; links reach it.
 * @param {Function} [screen.manual]    Returns the screen's manual for the Manual button:
 *                                      { title, intro, sections: [ { title, text?, items?, steps? } ],
 *                                      related?: [ { label, path } ] }, translated. <b></b> marks UI labels.
 */
export function registerScreen( screen ) {
	if ( ! screen?.id || ! screen?.path || ! screen?.component ) {
		// eslint-disable-next-line no-console
		console.error( 'Stedica CRM: a screen needs an id, a path and a component.', screen );
		return;
	}
	screens.set( screen.id, { order: 50, mobileTab: false, ...screen } );
	revision++;
	listeners.forEach( ( listener ) => listener() );
}

/**
 * Screens the current user may see, in navigation order.
 *
 * @return {Object[]} Screens.
 */
export function getScreens() {
	return [ ...screens.values() ]
		.filter( ( screen ) => ! screen.cap || can( screen.cap ) )
		.sort( ( a, b ) => a.order - b.order );
}

const subscribe = ( listener ) => {
	listeners.add( listener );
	return () => listeners.delete( listener );
};

/**
 * Re-renders the caller whenever a screen is registered, so late extensions appear.
 *
 * @return {number} Registry revision.
 */
export const useScreensRevision = () =>
	useSyncExternalStore( subscribe, () => revision );
