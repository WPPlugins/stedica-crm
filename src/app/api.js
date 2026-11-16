/**
 * Thin wrappers over the stedica-crm/v1 REST API. apiFetch adds the nonce and rewrites
 * PATCH and DELETE to POST with an override header for hosts that block them.
 */
import apiFetch from '@wordpress/api-fetch';
import { __ } from '@wordpress/i18n';
import { addQueryArgs } from '@wordpress/url';

const NS = '/stedica-crm/v1';

/**
 * A page of records with its totals.
 *
 * @param {string} resource Collection, e.g. contacts.
 * @param {Object} query    Query parameters.
 * @return {Promise<{items: Object[], totalItems: number, totalPages: number}>} Page.
 */
export async function list( resource, query = {} ) {
	const response = await apiFetch( {
		path: addQueryArgs( `${ NS }/${ resource }`, query ),
		parse: false,
	} );
	return {
		items: await response.json(),
		totalItems: Number( response.headers.get( 'X-WP-Total' ) || 0 ),
		totalPages: Number( response.headers.get( 'X-WP-TotalPages' ) || 1 ),
	};
}

export const get = ( resource, id ) =>
	apiFetch( { path: `${ NS }/${ resource }/${ id }` } );

export const create = ( resource, data ) =>
	apiFetch( { path: `${ NS }/${ resource }`, method: 'POST', data } );

export const update = ( resource, id, data ) =>
	apiFetch( { path: `${ NS }/${ resource }/${ id }`, method: 'PATCH', data } );

export const remove = ( resource, id ) =>
	apiFetch( { path: `${ NS }/${ resource }/${ id }`, method: 'DELETE' } );

/**
 * Any other route under the plugin's namespace.
 *
 * @param {string} path    Path after the namespace, e.g. /settings.
 * @param {Object} options apiFetch options.
 * @return {Promise<*>} Parsed response.
 */
export const request = ( path, options = {} ) =>
	apiFetch( { path: NS + path, ...options } );

/**
 * POST to a route under the plugin's namespace.
 *
 * @param {string} path Path after the namespace.
 * @param {Object} data Body.
 * @return {Promise<*>} Parsed response.
 */
export const post = ( path, data = {} ) => request( path, { method: 'POST', data } );

/**
 * Uploads a file as multipart form data.
 *
 * @param {string} path Path after the namespace.
 * @param {File}   file File.
 * @return {Promise<*>} Parsed response.
 */
export function upload( path, file ) {
	const body = new window.FormData();
	body.append( 'file', file );
	return apiFetch( { path: NS + path, method: 'POST', body } );
}

/**
 * A human message for a failed request. With `parse: false`, apiFetch rejects with the raw
 * Response, so both shapes are handled.
 *
 * @param {*} error Rejection value.
 * @return {Promise<{message: string, code: string, data: Object}>} Normalised error.
 */
export async function normalizeError( error ) {
	let body = error;
	if ( typeof Response !== 'undefined' && error instanceof Response ) {
		try {
			body = await error.json();
		} catch {
			body = {};
		}
	}
	return {
		message:
			body?.message ||
			__( 'Something went wrong. Please try again.', 'stedica-crm' ),
		code: body?.code || 'unknown',
		data: body?.data || {},
	};
}
