/**
 * Small shared caches for lists every screen needs: tags, lists, segments, owners, stages,
 * pipelines, page groups, custom fields, campaigns, quote and invoice settings and store products. Each is fetched once per page load and
 * refreshed after an edit.
 */
import { useEffect, useSyncExternalStore } from '@wordpress/element';

import { request } from './api';
import data from './data';

function createResource( path, initial, enabled = true ) {
	let value = initial;
	let loaded = false;
	let loading = null;
	const listeners = new Set();
	const emit = () => listeners.forEach( ( listener ) => listener() );

	const load = () => {
		loading ??= request( path )
			.then( ( result ) => {
				value = result;
				loaded = true;
				emit();
			} )
			.catch( () => {} )
			.finally( () => {
				loading = null;
			} );
		return loading;
	};

	const subscribe = ( listener ) => {
		listeners.add( listener );
		return () => listeners.delete( listener );
	};

	return {
		/**
		 * The current value; loads it on first use.
		 *
		 * @return {*} Value.
		 */
		use() {
			const current = useSyncExternalStore( subscribe, () => value );
			useEffect( () => {
				if ( ! loaded && enabled ) {
					load();
				}
			}, [] );
			return current;
		},
		/**
		 * Fetches again, for after an edit.
		 *
		 * @return {Promise<void>} Done.
		 */
		refresh() {
			loaded = false;
			return load();
		},
	};
}

export const tagsResource = createResource( '/tags', [] );
export const listsResource = createResource( '/lists', [] );
export const segmentsResource = createResource( '/segments', [] );
export const ownersResource = createResource( '/owners', [] );
export const stagesResource = createResource( '/stages', data.lifecycleStages || [] );
export const contactFieldsResource = createResource( '/fields?object_type=contact', { fields: [], types: {} } );
export const companyFieldsResource = createResource( '/fields?object_type=company', { fields: [], types: {} } );
export const dealFieldsResource = createResource( '/fields?object_type=deal', { fields: [], types: {} } );
export const pipelinesResource = createResource( '/pipelines', [] );
export const pageGroupsResource = createResource( '/page-groups', [] );
export const campaignsResource = createResource( '/campaigns?per_page=100&orderby=updated_at&order=desc', [], !! data.can?.email );
export const automationsResource = createResource( '/automations?per_page=100&orderby=updated_at&order=desc', [], !! data.can?.automate );
export const documentSettingsResource = createResource( '/documents/settings', null );
export const storeProductsResource = createResource( '/store/products', { products: [], categories: [] }, !! ( data.woocommerce || data.edd ) );

/**
 * Stages as {value, label}, live after edits in Settings.
 *
 * @return {Array<{value: string, label: string}>} Stages.
 */
export const useStages = () => stagesResource.use();

/**
 * Owner pickers' options, with "Unassigned" (0) first.
 *
 * @param {string} unassigned Label for no owner.
 * @return {Array<{value: number, label: string}>} Options.
 */
export function useOwnerOptions( unassigned ) {
	const owners = ownersResource.use();
	return [
		{ value: 0, label: unassigned },
		...owners.map( ( owner ) => ( { value: owner.id, label: owner.name } ) ),
	];
}
