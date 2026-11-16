/**
 * "Personalise": a toolbar button in text blocks that inserts a merge tag such as
 * {{first_name|there}} at the cursor. The word after | shows when the value is unknown.
 */
import apiFetch from '@wordpress/api-fetch';
import { BlockControls } from '@wordpress/block-editor';
import { Button, Popover, Spinner, TextControl, ToolbarButton, ToolbarGroup } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { people } from '@wordpress/icons';
import { insert, registerFormatType, useAnchor } from '@wordpress/rich-text';

const NAME = 'stedica-crm/merge-tag';

let cache = null;

/**
 * The merge tags the site offers, fetched once.
 *
 * @return {Array<{key: string, label: string}>|null} Tags, or null while loading.
 */
export function useMergeTags() {
	const [ tags, setTags ] = useState( cache );
	useEffect( () => {
		if ( cache ) {
			return;
		}
		apiFetch( { path: '/stedica-crm/v1/email/merge-tags' } )
			.then( ( found ) => {
				cache = found;
				setTags( found );
			} )
			.catch( () => setTags( [] ) );
	}, [] );
	return tags;
}

/**
 * A merge tag's text.
 *
 * @param {string} key      Tag.
 * @param {string} fallback Shown when the value is unknown.
 * @return {string} Text such as {{first_name|there}}.
 */
export const tagText = ( key, fallback = '' ) => `{{${ key }${ fallback.trim() ? `|${ fallback.trim().replace( /[{}|]/g, '' ) }` : '' }}}`;

/**
 * The list of tags with a fallback field.
 *
 * @param {Object}   props
 * @param {Function} props.onPick Receives the tag text.
 */
export function MergeTagList( { onPick } ) {
	const tags = useMergeTags();
	const [ fallback, setFallback ] = useState( '' );
	if ( tags === null ) {
		return <Spinner />;
	}
	return (
		<div className="scrm-merge-tags">
			<TextControl
				label={ __( 'When unknown, show', 'stedica-crm' ) }
				help={ __( 'Optional, such as “there” for “Hello there”.', 'stedica-crm' ) }
				value={ fallback }
				onChange={ setFallback }
				__next40pxDefaultSize
				__nextHasNoMarginBottom
			/>
			<ul>
				{ tags.map( ( tag ) => (
					<li key={ tag.key }>
						<Button variant="tertiary" onClick={ () => onPick( tagText( tag.key, fallback ) ) }>
							{ tag.label }
							<code>{ tagText( tag.key ) }</code>
						</Button>
					</li>
				) ) }
			</ul>
		</div>
	);
}

function Edit( { value, onChange, contentRef } ) {
	const [ open, setOpen ] = useState( false );
	const anchor = useAnchor( { editableContentElement: contentRef?.current, settings: { title: __( 'Personalise', 'stedica-crm' ) } } );
	return (
		<>
			{ /* In the block toolbar itself, not the formatting drop-down, so it is easy to find. */ }
			<BlockControls>
				<ToolbarGroup>
					<ToolbarButton icon={ people } label={ __( 'Personalise', 'stedica-crm' ) } onClick={ () => setOpen( true ) } isPressed={ open } aria-haspopup="dialog" aria-expanded={ open } />
				</ToolbarGroup>
			</BlockControls>
			{ open && (
				<Popover anchor={ anchor } placement="bottom" onClose={ () => setOpen( false ) } focusOnMount="firstElement" className="scrm-merge-tags__popover">
					<MergeTagList
						onPick={ ( text ) => {
							onChange( insert( value, text ) );
							setOpen( false );
						} }
					/>
				</Popover>
			) }
		</>
	);
}

/**
 * Registers the toolbar button.
 */
export function registerMergeTags() {
	registerFormatType( NAME, {
		title: __( 'Personalise', 'stedica-crm' ),
		tagName: 'span',
		className: 'scrm-merge-tag',
		edit: Edit,
	} );
}
