/**
 * Who a campaign goes to: lists and segments to include and to leave out, with a live count
 * from the server. The count already leaves out everyone who withdrew, objected,
 * unsubscribed or bounced.
 */
import { FormTokenField, Spinner } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

import { normalizeError, post } from '../api';
import { listsResource, segmentsResource } from '../resources';

function Picker( { label, options, value, onChange, disabled } ) {
	const selected = value.map( ( id ) => options.find( ( o ) => o.value === id )?.label ).filter( Boolean );
	return (
		<FormTokenField
			label={ label }
			value={ selected }
			suggestions={ options.map( ( o ) => o.label ) }
			onChange={ ( labels ) => onChange( labels.map( ( text ) => options.find( ( o ) => o.label === text )?.value ).filter( ( id ) => id !== undefined ) ) }
			__experimentalExpandOnFocus
			__experimentalValidateInput={ ( text ) => options.some( ( o ) => o.label === text ) }
			disabled={ disabled }
			help=""
			__next40pxDefaultSize
			__nextHasNoMarginBottom
		/>
	);
}

/**
 * The live count for an audience.
 *
 * @param {Object} audience Audience.
 * @return {{count: number|null, error: string|null}} Count, or null while it loads.
 */
export function useAudienceCount( audience ) {
	const [ state, setState ] = useState( { count: null, error: null } );
	const key = JSON.stringify( audience );
	useEffect( () => {
		let live = true;
		const empty = ! audience.lists.length && ! audience.segments.length;
		if ( empty ) {
			setState( { count: 0, error: null } );
			return undefined;
		}
		setState( ( previous ) => ( { ...previous, count: null } ) );
		const timer = window.setTimeout( () => {
			post( '/campaigns/audience-count', { audience } )
				.then( ( result ) => live && setState( { count: result.count, error: null } ) )
				.catch( async ( rejection ) => live && setState( { count: null, error: ( await normalizeError( rejection ) ).message } ) );
		}, 400 );
		return () => {
			live = false;
			window.clearTimeout( timer );
		};
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ key ] );
	return state;
}

export default function AudiencePicker( { audience, onChange, disabled = false } ) {
	const lists = listsResource.use().map( ( l ) => ( { value: l.id, label: l.name } ) );
	const segments = segmentsResource.use().map( ( s ) => ( { value: s.id, label: s.name } ) );
	const { count, error } = useAudienceCount( audience );
	const set = ( key ) => ( ids ) => onChange( { ...audience, [ key ]: ids } );

	return (
		<div className="scrm-audience">
			<Picker
				label={ __( 'Send to subscribers of these lists', 'stedica-crm' ) }
				options={ lists }
				value={ audience.lists }
				onChange={ set( 'lists' ) }
				disabled={ disabled }
			/>
			<div>
				<Picker label={ __( 'And to contacts in these segments', 'stedica-crm' ) } options={ segments } value={ audience.segments } onChange={ set( 'segments' ) } disabled={ disabled } />
				<p className="scrm-hint">{ __( 'Only those who gave consent to email or are subscribed to any list.', 'stedica-crm' ) }</p>
			</div>
			<Picker label={ __( 'Leave out subscribers of these lists', 'stedica-crm' ) } options={ lists } value={ audience.exclude_lists } onChange={ set( 'exclude_lists' ) } disabled={ disabled } />
			<Picker label={ __( 'Leave out contacts in these segments', 'stedica-crm' ) } options={ segments } value={ audience.exclude_segments } onChange={ set( 'exclude_segments' ) } disabled={ disabled } />
			<p className="scrm-audience__count" aria-live="polite">
				{ error && <span role="alert">{ error }</span> }
				{ ! error && count === null && <Spinner /> }
				{ ! error &&
					count !== null &&
					( audience.lists.length || audience.segments.length
						? /* translators: %d: number of contacts. */ sprintf( _n( 'Reaches %d contact right now.', 'Reaches %d contacts right now.', count, 'stedica-crm' ), count )
						: __( 'Choose at least one list or segment.', 'stedica-crm' ) ) }
			</p>
			<p className="scrm-hint">{ __( 'Anyone who unsubscribed, withdrew consent, objected, bounced or marked an email as spam is always left out, and checked again just before each email goes.', 'stedica-crm' ) }</p>
		</div>
	);
}
