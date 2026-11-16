/**
 * Pickers: tags (with inline creation) and contacts (searched on the server).
 */
import { ComboboxControl, FormTokenField } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

import { list, normalizeError, post } from '../api';
import { notify } from '../notices';
import { tagsResource } from '../resources';

/**
 * Tag token field. Typing a name that does not exist creates the tag.
 *
 * @param {Object}        props
 * @param {Array<number>} props.value    Selected tag ids.
 * @param {Function}      props.onChange Receives the new id list.
 * @param {string}        [props.label]  Label.
 */
export function TagPicker( { value = [], onChange, label } ) {
	const tags = tagsResource.use();
	const [ busy, setBusy ] = useState( false );
	const names = value.map( ( id ) => tags.find( ( tag ) => tag.id === id )?.name ).filter( Boolean );

	async function change( tokens ) {
		const ids = [];
		setBusy( true );
		for ( const token of tokens ) {
			const name = String( typeof token === 'string' ? token : token.value ).trim();
			const existing = tags.find( ( tag ) => tag.name.toLowerCase() === name.toLowerCase() );
			if ( existing ) {
				ids.push( existing.id );
				continue;
			}
			try {
				const created = await post( '/tags', { name } );
				ids.push( created.id );
			} catch ( rejection ) {
				const failure = await normalizeError( rejection );
				if ( failure.data?.id ) {
					ids.push( failure.data.id );
				} else {
					notify( failure.message );
				}
			}
		}
		await tagsResource.refresh();
		setBusy( false );
		onChange( [ ...new Set( ids ) ] );
	}

	return (
		<FormTokenField
			label={ label ?? __( 'Tags', 'stedica-crm' ) }
			value={ names }
			suggestions={ tags.map( ( tag ) => tag.name ) }
			onChange={ change }
			disabled={ busy }
			__experimentalExpandOnFocus
			__next40pxDefaultSize
			__nextHasNoMarginBottom
		/>
	);
}

/**
 * Contact search box.
 *
 * @param {Object}      props
 * @param {number|null} props.value         Selected contact id.
 * @param {string}      [props.valueLabel]  Name of the selected contact, shown before any search.
 * @param {Function}    props.onChange      Receives an id or null.
 * @param {string}      [props.label]       Label.
 * @param {number}      [props.excludeId]   A contact to leave out (merges).
 */
export function ContactPicker( { value, valueLabel, onChange, label, excludeId } ) {
	const [ search, setSearch ] = useState( '' );
	const [ options, setOptions ] = useState(
		value ? [ { value: String( value ), label: valueLabel || `#${ value }` } ] : []
	);

	useEffect( () => {
		if ( search.trim().length < 2 ) {
			return undefined;
		}
		let live = true;
		const timer = setTimeout( () => {
			list( 'contacts', { search, per_page: 10, orderby: 'last_name', order: 'asc' } )
				.then( ( { items } ) => {
					if ( live ) {
						setOptions(
							items
								.filter( ( item ) => item.id !== excludeId )
								.map( ( item ) => ( {
									value: String( item.id ),
									label: item.email ? `${ item.name } · ${ item.email }` : item.name,
								} ) )
						);
					}
				} )
				.catch( () => {} );
		}, 250 );
		return () => {
			live = false;
			clearTimeout( timer );
		};
	}, [ search, excludeId ] );

	return (
		<ComboboxControl
			label={ label ?? __( 'Contact', 'stedica-crm' ) }
			value={ value ? String( value ) : null }
			options={ options }
			onFilterValueChange={ setSearch }
			onChange={ ( next ) => onChange( next ? Number( next ) : null ) }
			help={ __( 'Type at least two letters of a name or email.', 'stedica-crm' ) }
			__next40pxDefaultSize
			__nextHasNoMarginBottom
		/>
	);
}
