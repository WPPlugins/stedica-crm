/**
 * One-click filters, each with its count, as above the contact list.
 */
import { useEffect, useState } from '@wordpress/element';

import { list } from '../api';
import { formatNumber } from '../money';

/**
 * Counts records per filter value, one request each, again when `key` changes.
 *
 * @param {string}   resource REST resource, such as documents.
 * @param {Object[]} options  { value, query }: the query that counts each value.
 * @param {string}   key      Reload key.
 * @return {Object|null} Value => count (null for a count that failed), or null while loading.
 */
export function useCounts( resource, options, key ) {
	const [ counts, setCounts ] = useState( null );
	useEffect( () => {
		let live = true;
		Promise.all(
			options.map( ( option ) =>
				list( resource, { ...option.query, per_page: 1, _fields: 'id' } )
					.then( ( result ) => result.totalItems )
					.catch( () => null )
			)
		).then( ( totals ) => {
			if ( live ) {
				setCounts( Object.fromEntries( options.map( ( option, i ) => [ option.value, totals[ i ] ] ) ) );
			}
		} );
		return () => {
			live = false;
		};
		// The options are rebuilt on each render; `key` says when they mean something new.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ resource, key ] );
	return counts;
}

/**
 * The filter buttons.
 *
 * @param {Object}   props          Props.
 * @param {Object[]} props.items    { value, label, count }; count is a number or undefined while loading.
 * @param {string}   props.value    The chosen value.
 * @param {Function} props.onChange Called with a value.
 * @param {string}   props.label    Accessible name of the group.
 * @return {Element} Filters.
 */
export default function Facets( { items, value, onChange, label } ) {
	return (
		<div className="scrm-facets" role="group" aria-label={ label }>
			{ items.map( ( item ) => {
				const known = typeof item.count === 'number';
				return (
					<button key={ item.value || 'all' } type="button" className={ `scrm-facet${ value === item.value ? ' is-active' : '' }${ known && 0 === item.count ? ' is-empty' : '' }` } aria-pressed={ value === item.value } onClick={ () => onChange( item.value ) }>
						<span className="scrm-facet__label">{ item.label }</span>
						<span className="scrm-facet__count" aria-hidden={ ! known }>
							{ known ? formatNumber( item.count ) : '…' }
						</span>
					</button>
				);
			} ) }
		</div>
	);
}
