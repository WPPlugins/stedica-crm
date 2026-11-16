/**
 * A server-paginated list of records, built on DataViews. The view (search, filters, sort,
 * page) maps onto REST query parameters; nothing is filtered in the browser.
 */
import { DataViews } from '@wordpress/dataviews/wp';
import { useEffect, useMemo, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

import { list, normalizeError } from '../api';
import { useIsPhone } from '../hooks';

/**
 * Turns a DataViews view into query parameters.
 *
 * @param {Object} view   DataViews view.
 * @param {Object} params Field id => REST parameter, for fields whose parameter differs.
 * @return {Object} Query.
 */
export function viewToQuery( view, params = {} ) {
	const query = {
		page: view.page || 1,
		per_page: view.perPage || 20,
	};
	if ( view.search ) {
		query.search = view.search;
	}
	if ( view.sort?.field ) {
		query.orderby = params[ view.sort.field ] || view.sort.field;
		query.order = view.sort.direction === 'asc' ? 'asc' : 'desc';
	}
	for ( const filter of view.filters || [] ) {
		if ( filter.operator === 'is' && filter.value !== undefined && filter.value !== '' ) {
			query[ params[ filter.field ] || filter.field ] = filter.value;
		}
	}
	return query;
}

export default function RecordList( {
	resource,
	fields,
	initialView,
	params,
	actions,
	onOpen,
	reloadKey,
	empty,
	search = true,
	toQuery = viewToQuery,
	onQueryChange,
	initialLayout,
	resetPageKey,
} ) {
	const isPhone = useIsPhone();
	const [ view, setView ] = useState( initialView );
	const [ state, setState ] = useState( {
		items: [],
		totalItems: 0,
		totalPages: 1,
		isLoading: true,
		error: null,
	} );

	// Phones get the stacked list layout; the user's table choices survive a rotation back.
	const shownView = useMemo(
		() => ( isPhone ? { ...view, type: 'list' } : view ),
		[ isPhone, view ]
	);
	const query = useMemo( () => toQuery( view, params ), [ view, params, toQuery ] );

	useEffect( () => {
		onQueryChange?.( query );
	}, [ query, onQueryChange ] );

	// A new segment or filter starts again at page 1.
	useEffect( () => {
		setView( ( previous ) => ( previous.page === 1 ? previous : { ...previous, page: 1 } ) );
	}, [ resetPageKey ] );

	useEffect( () => {
		let live = true;
		setState( ( previous ) => ( { ...previous, isLoading: true } ) );
		list( resource, query )
			.then( ( page ) => live && setState( { ...page, isLoading: false, error: null } ) )
			.catch( async ( error ) => {
				const { message } = await normalizeError( error );
				if ( live ) {
					setState( ( previous ) => ( { ...previous, isLoading: false, error: message } ) );
				}
			} );
		return () => {
			live = false;
		};
	}, [ resource, query, reloadKey ] );

	return (
		<div className="scrm-list">
			{ state.error && (
				<p className="scrm-list__error" role="alert">
					{ state.error }
				</p>
			) }
			<DataViews
				data={ state.items }
				fields={ fields }
				view={ shownView }
				onChangeView={ ( next ) =>
					setView( isPhone ? { ...next, type: view.type } : next )
				}
				paginationInfo={ {
					totalItems: state.totalItems,
					totalPages: state.totalPages,
				} }
				isLoading={ state.isLoading }
				defaultLayouts={ initialLayout || { table: {}, list: {} } }
				actions={ actions }
				getItemId={ ( item ) => String( item.id ) }
				isItemClickable={ () => !! onOpen }
				onClickItem={ onOpen }
				search={ search }
				searchLabel={ __( 'Search', 'stedica-crm' ) }
				empty={ empty }
			/>
		</div>
	);
}
