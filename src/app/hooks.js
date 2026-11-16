/**
 * Shared data hooks.
 */
import { useEffect, useState } from '@wordpress/element';
import { useViewportMatch } from '@wordpress/compose';

import { list } from './api';

/**
 * Companies for a picker, alphabetical. Refetched when `revision` changes.
 *
 * @param {number} revision Bump to refetch.
 * @return {Array<{value: number, label: string}>} Options.
 */
export function useCompanyOptions( revision = 0 ) {
	const [ options, setOptions ] = useState( [] );
	useEffect( () => {
		let live = true;
		list( 'companies', { per_page: 100, orderby: 'name', order: 'asc' } )
			.then(
				( { items } ) =>
					live &&
					setOptions(
						items.map( ( company ) => ( {
							value: company.id,
							label: company.name,
						} ) )
					)
			)
			.catch( () => {} );
		return () => {
			live = false;
		};
	}, [ revision ] );
	return options;
}

/**
 * Whether the screen is phone-sized (below WordPress's 782px admin breakpoint).
 *
 * @return {boolean} Phone-sized.
 */
export const useIsPhone = () => useViewportMatch( 'medium', '<' );
