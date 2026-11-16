/**
 * The advanced filter: conditions joined by all/any, plus an "exclude" block, with a live
 * count from the server. Applying it filters the list; saving it creates a segment, or
 * changes the one being edited. Segments can also be renamed and deleted.
 */
import { Button, DropdownMenu, FormTokenField, MenuGroup, MenuItem, Modal, Notice, SelectControl, TextControl } from '@wordpress/components';
import { useEffect, useMemo, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { close, moreVertical, plus } from '@wordpress/icons';

import { normalizeError, post, request } from '../api';
import data, { can } from '../data';
import { filterFields } from '../extensions';
import { builderToDefinition, filterCatalog, NO_VALUE } from '../filters';
import { notify } from '../notices';
import { automationsResource, campaignsResource, contactFieldsResource, listsResource, ownersResource, pageGroupsResource, segmentsResource, storeProductsResource, tagsResource, useStages } from '../resources';

const EMPTY = { match: 'all', conditions: [ { field: '', op: '', value: '' } ], exclude: { match: 'any', conditions: [] } };

function ValueInput( { field, op, value, onChange } ) {
	if ( ! field || field.input === 'none' || NO_VALUE.includes( op ) ) {
		return null;
	}
	if ( field.input === 'multi' ) {
		const selected = ( Array.isArray( value ) ? value : [] ).map( ( v ) => field.options.find( ( o ) => String( o.value ) === String( v ) )?.label ).filter( Boolean );
		return (
			<FormTokenField
				label={ __( 'Values', 'stedica-crm' ) }
				value={ selected }
				suggestions={ field.options.map( ( o ) => o.label ) }
				onChange={ ( labels ) => onChange( labels.map( ( label ) => field.options.find( ( o ) => o.label === label )?.value ).filter( ( v ) => v !== undefined ) ) }
				__experimentalExpandOnFocus
				__experimentalValidateInput={ ( label ) => field.options.some( ( o ) => o.label === label ) }
				__next40pxDefaultSize
				__nextHasNoMarginBottom
			/>
		);
	}
	if ( field.input === 'single' ) {
		return (
			<SelectControl
				label={ __( 'Value', 'stedica-crm' ) }
				value={ String( value ?? '' ) }
				options={ [ { value: '', label: '—' }, ...field.options.map( ( o ) => ( { value: String( o.value ), label: o.label } ) ) ] }
				onChange={ ( v ) => onChange( Number( v ) || v ) }
				__next40pxDefaultSize
				__nextHasNoMarginBottom
			/>
		);
	}
	const days = [ 'in_last_days', 'not_in_last_days', 'in_next_days' ].includes( op );
	return (
		<TextControl
			label={ __( 'Value', 'stedica-crm' ) }
			type={ days || field.input === 'number' ? 'number' : field.input === 'date' ? 'date' : 'text' }
			value={ value ?? '' }
			onChange={ onChange }
			__next40pxDefaultSize
			__nextHasNoMarginBottom
		/>
	);
}

export function Conditions( { title, block, catalog, onChange } ) {
	const fieldOptions = [ { value: '', label: __( 'Choose a field…', 'stedica-crm' ) }, ...catalog.map( ( f ) => ( { value: f.id, label: `${ f.group } · ${ f.label }` } ) ) ];
	const setRow = ( index, patch ) => onChange( { ...block, conditions: block.conditions.map( ( row, i ) => ( i === index ? { ...row, ...patch } : row ) ) } );

	return (
		<fieldset className="scrm-builder__block">
			<legend>{ title }</legend>
			<SelectControl
				label={ __( 'Match', 'stedica-crm' ) }
				value={ block.match }
				options={ [
					{ value: 'all', label: __( 'All of these', 'stedica-crm' ) },
					{ value: 'any', label: __( 'Any of these', 'stedica-crm' ) },
				] }
				onChange={ ( match ) => onChange( { ...block, match } ) }
				__next40pxDefaultSize
				__nextHasNoMarginBottom
			/>
			{ block.conditions.map( ( row, index ) => {
				const field = catalog.find( ( f ) => f.id === row.field );
				return (
					<div className="scrm-builder__row" key={ index }>
						<SelectControl
							label={ __( 'Field', 'stedica-crm' ) }
							value={ row.field }
							options={ fieldOptions }
							onChange={ ( id ) => {
								const next = catalog.find( ( f ) => f.id === id );
								// Fields with no value (deals, tasks, clicks) carry `true`, so the row counts as complete.
								setRow( index, { field: id, op: next?.ops[ 0 ]?.value ?? '', value: next?.input === 'none' ? true : '' } );
							} }
							__next40pxDefaultSize
							__nextHasNoMarginBottom
						/>
						{ field && (
							<SelectControl
								label={ __( 'Comparison', 'stedica-crm' ) }
								value={ row.op }
								options={ field.ops }
								onChange={ ( op ) => setRow( index, { op } ) }
								__next40pxDefaultSize
								__nextHasNoMarginBottom
							/>
						) }
						<ValueInput field={ field } op={ row.op } value={ row.value } onChange={ ( value ) => setRow( index, { value } ) } />
						<Button
							icon={ close }
							label={ __( 'Remove condition', 'stedica-crm' ) }
							onClick={ () => onChange( { ...block, conditions: block.conditions.filter( ( _, i ) => i !== index ) } ) }
						/>
					</div>
				);
			} ) }
			<Button variant="secondary" icon={ plus } onClick={ () => onChange( { ...block, conditions: [ ...block.conditions, { field: '', op: '', value: '' } ] } ) }>
				{ __( 'Add condition', 'stedica-crm' ) }
			</Button>
		</fieldset>
	);
}

/**
 * The filter catalogue with live data.
 *
 * @param {boolean} forScoring Leave out sensitive fields and score conditions.
 * @return {Array<Object>} Catalogue.
 */
export function useFilterCatalog( forScoring = false ) {
	const stages = useStages();
	const owners = ownersResource.use();
	const tags = tagsResource.use();
	const lists = listsResource.use();
	const { fields } = contactFieldsResource.use();
	const pageGroups = pageGroupsResource.use();
	const store = storeProductsResource.use();
	const campaigns = campaignsResource.use();
	const automations = automationsResource.use();
	const extensionFields = filterFields.useRevision();
	return useMemo(
		() => filterCatalog( { stages, owners, tags, lists, fields, pageGroups, store, campaigns, automations, forScoring } ),
		// eslint-disable-next-line react-hooks/exhaustive-deps -- The revision says extensions registered more fields.
		[ stages, owners, tags, lists, fields, pageGroups, store, campaigns, automations, forScoring, extensionFields ]
	);
}

/**
 * A saved definition as builder state.
 *
 * @param {Object} definition Definition.
 * @return {Object} Builder.
 */
export function definitionToBuilder( definition ) {
	const block = ( part, match ) => ( {
		match: part?.match || match,
		conditions: ( part?.conditions || [] ).map( ( c ) => ( { field: c.field, op: c.op, value: c.value ?? '' } ) ),
	} );
	const main = block( definition, 'all' );
	return { ...main, conditions: main.conditions.length ? main.conditions : EMPTY.conditions, exclude: block( definition?.exclude, 'any' ) };
}

/**
 * Whether the signed-in person may rename, change or delete a segment: the person who
 * saved it, or someone who may delete records.
 *
 * @param {Object} segment Segment.
 * @return {boolean} May change.
 */
export const mayChangeSegment = ( segment ) => !! segment && ( can( 'delete' ) || Number( segment.created_by ) === Number( data.user?.id ) );

/**
 * Rename, change the filter of, or delete the chosen segment.
 *
 * @param {Object}   props
 * @param {Object}   props.segment      Segment.
 * @param {Function} props.onEditFilter Opens the builder on it.
 * @param {Function} props.onDeleted    Called after deleting.
 */
export function SegmentActions( { segment, onEditFilter, onDeleted } ) {
	const [ renaming, setRenaming ] = useState( false );
	const [ name, setName ] = useState( segment.name );
	const [ busy, setBusy ] = useState( false );

	async function rename( event ) {
		event.preventDefault();
		setBusy( true );
		try {
			await request( `/segments/${ segment.id }`, { method: 'PATCH', data: { name: name.trim(), version: segment.version } } );
			await segmentsResource.refresh();
			notify( __( 'Segment renamed.', 'stedica-crm' ) );
			setRenaming( false );
		} catch ( rejection ) {
			notify( ( await normalizeError( rejection ) ).message );
		} finally {
			setBusy( false );
		}
	}

	async function destroy() {
		// eslint-disable-next-line no-alert
		if ( ! window.confirm( sprintf( /* translators: %s: segment name. */ __( 'Delete the segment “%s”? The contacts in it stay.', 'stedica-crm' ), segment.name ) ) ) {
			return;
		}
		try {
			await request( `/segments/${ segment.id }`, { method: 'DELETE' } );
			await segmentsResource.refresh();
			notify( __( 'Segment deleted.', 'stedica-crm' ) );
			onDeleted();
		} catch ( rejection ) {
			notify( ( await normalizeError( rejection ) ).message );
		}
	}

	return (
		<>
			<DropdownMenu icon={ moreVertical } label={ __( 'Segment actions', 'stedica-crm' ) }>
				{ ( { onClose } ) => (
					<MenuGroup>
						<MenuItem
							onClick={ () => {
								onClose();
								setName( segment.name );
								setRenaming( true );
							} }
						>
							{ __( 'Rename', 'stedica-crm' ) }
						</MenuItem>
						<MenuItem
							onClick={ () => {
								onClose();
								onEditFilter();
							} }
						>
							{ __( 'Change the filter', 'stedica-crm' ) }
						</MenuItem>
						<MenuItem
							isDestructive
							onClick={ () => {
								onClose();
								destroy();
							} }
						>
							{ __( 'Delete', 'stedica-crm' ) }
						</MenuItem>
					</MenuGroup>
				) }
			</DropdownMenu>
			{ renaming && (
				<Modal title={ __( 'Rename segment', 'stedica-crm' ) } onRequestClose={ () => setRenaming( false ) }>
					<form className="scrm-form" onSubmit={ rename }>
						<TextControl label={ __( 'Name', 'stedica-crm' ) } value={ name } onChange={ setName } __next40pxDefaultSize __nextHasNoMarginBottom />
						<div className="scrm-form__actions">
							<Button variant="tertiary" onClick={ () => setRenaming( false ) }>{ __( 'Cancel', 'stedica-crm' ) }</Button>
							<Button variant="primary" type="submit" isBusy={ busy } disabled={ busy || ! name.trim() }>
								{ __( 'Save', 'stedica-crm' ) }
							</Button>
						</div>
					</form>
				</Modal>
			) }
		</>
	);
}

export default function SegmentBuilder( { initial, onApply, onClose, segment = null } ) {
	const catalog = useFilterCatalog();
	const [ builder, setBuilder ] = useState( initial || ( segment ? definitionToBuilder( segment.definition ) : EMPTY ) );
	const [ count, setCount ] = useState( null );
	const [ error, setError ] = useState( null );
	const [ name, setName ] = useState( '' );
	const definition = useMemo( () => builderToDefinition( builder ), [ builder ] );

	useEffect( () => {
		if ( ! definition ) {
			setCount( null );
			return undefined;
		}
		let live = true;
		const timer = setTimeout( () => {
			post( '/segments/preview', { definition } )
				.then( ( result ) => live && ( setCount( result.count ), setError( null ) ) )
				.catch( async ( rejection ) => live && setError( ( await normalizeError( rejection ) ).message ) );
		}, 400 );
		return () => {
			live = false;
			clearTimeout( timer );
		};
	}, [ definition ] );

	async function save() {
		try {
			const saved = await post( '/segments', { name, definition } );
			await segmentsResource.refresh();
			notify( __( 'Segment saved.', 'stedica-crm' ) );
			onApply( null, saved.id );
		} catch ( rejection ) {
			setError( ( await normalizeError( rejection ) ).message );
		}
	}

	async function updateSegment() {
		try {
			await request( `/segments/${ segment.id }`, { method: 'PATCH', data: { definition, version: segment.version } } );
			await segmentsResource.refresh();
			notify( __( 'Segment updated.', 'stedica-crm' ) );
			onApply( null, segment.id );
		} catch ( rejection ) {
			setError( ( await normalizeError( rejection ) ).message );
		}
	}

	return (
		<Modal title={ __( 'Advanced filter', 'stedica-crm' ) } onRequestClose={ onClose } size="large">
			<div className="scrm-builder">
				{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
				<Conditions title={ __( 'Show contacts that match', 'stedica-crm' ) } block={ builder } catalog={ catalog } onChange={ ( block ) => setBuilder( { ...builder, match: block.match, conditions: block.conditions } ) } />
				<Conditions title={ __( 'But leave out contacts that match', 'stedica-crm' ) } block={ builder.exclude } catalog={ catalog } onChange={ ( exclude ) => setBuilder( { ...builder, exclude } ) } />
				<p className="scrm-builder__count" aria-live="polite">
					{ count === null
						? __( 'Add a condition to see how many contacts match.', 'stedica-crm' )
						: /* translators: %d: number of contacts. */ sprintf( _n( '%d contact matches.', '%d contacts match.', count, 'stedica-crm' ), count ) }
				</p>
				<div className="scrm-builder__footer">
					{ segment && (
						<div className="scrm-builder__save">
							<Button variant="primary" onClick={ updateSegment } disabled={ ! definition || !! error } __next40pxDefaultSize>
								{
									/* translators: %s: segment name. */
									sprintf( __( 'Update “%s”', 'stedica-crm' ), segment.name )
								}
							</Button>
						</div>
					) }
					{ ! segment && can( 'edit' ) && (
						<div className="scrm-builder__save">
							<TextControl label={ __( 'Save as a segment named', 'stedica-crm' ) } value={ name } onChange={ setName } __next40pxDefaultSize __nextHasNoMarginBottom />
							<Button variant="secondary" onClick={ save } disabled={ ! definition || ! name.trim() } __next40pxDefaultSize>
								{ __( 'Save segment', 'stedica-crm' ) }
							</Button>
						</div>
					) }
					<div className="scrm-form__actions">
						<Button variant="tertiary" onClick={ () => onApply( null ) } __next40pxDefaultSize>{ __( 'Clear filter', 'stedica-crm' ) }</Button>
						<Button variant="primary" onClick={ () => onApply( definition ? builder : null ) } disabled={ !! error } __next40pxDefaultSize>
							{ __( 'Apply', 'stedica-crm' ) }
						</Button>
					</div>
				</div>
			</div>
		</Modal>
	);
}
