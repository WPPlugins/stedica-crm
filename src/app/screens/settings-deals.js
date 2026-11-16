/**
 * Settings for deals: pipelines and their stages, deal options, and the product catalogue.
 */
import { Button, Modal, Notice, SelectControl, Spinner, TextareaControl, TextControl } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { arrowDown, arrowUp, close, pencil, plus, trash } from '@wordpress/icons';

import { create, list, normalizeError, post, remove, request, update } from '../api';
import data from '../data';
import { formatMoney } from '../money';
import { notify } from '../notices';
import { pipelinesResource } from '../resources';

function PipelineEditor( { pipeline, pipelines, onChanged } ) {
	const [ name, setName ] = useState( pipeline.name );
	const [ rows, setRows ] = useState( pipeline.stages );
	const [ reassign, setReassign ] = useState( {} );
	const [ error, setError ] = useState( null );
	const [ deleting, setDeleting ] = useState( false );
	const [ moveTo, setMoveTo ] = useState( '' );

	useEffect( () => {
		setName( pipeline.name );
		setRows( pipeline.stages );
		setReassign( {} );
		setError( null );
	}, [ pipeline ] );

	const removed = pipeline.stages.filter( ( s ) => ! rows.some( ( r ) => r.id === s.id ) );
	const needsTarget = removed.filter( ( s ) => s.deal_count > 0 );
	const dirty = name !== pipeline.name || JSON.stringify( rows ) !== JSON.stringify( pipeline.stages );
	const totalDeals = pipeline.stages.reduce( ( sum, s ) => sum + s.deal_count, 0 );
	const set = ( index, key ) => ( value ) => setRows( rows.map( ( r, i ) => ( i === index ? { ...r, [ key ]: value } : r ) ) );
	const swap = ( index, other ) => {
		const next = [ ...rows ];
		[ next[ index ], next[ other ] ] = [ next[ other ], next[ index ] ];
		setRows( next );
	};

	async function save() {
		setError( null );
		try {
			await request( `/pipelines/${ pipeline.id }`, {
				method: 'PUT',
				data: {
					name,
					stages: rows.map( ( r ) => ( { ...( r.id ? { id: r.id } : {} ), name: r.name, probability: Number( r.probability ) } ) ),
					reassign,
				},
			} );
			notify( __( 'Pipeline saved.', 'stedica-crm' ) );
			onChanged();
		} catch ( rejection ) {
			setError( ( await normalizeError( rejection ) ).message );
		}
	}

	async function destroy() {
		try {
			await request( `/pipelines/${ pipeline.id }`, { method: 'DELETE', data: { move_to: Number( moveTo ) || 0 } } );
			notify( __( 'Pipeline deleted.', 'stedica-crm' ) );
			setDeleting( false );
			onChanged( true );
		} catch ( rejection ) {
			setError( ( await normalizeError( rejection ) ).message );
			setDeleting( false );
		}
	}

	const otherStages = pipelines.filter( ( p ) => p.id !== pipeline.id ).flatMap( ( p ) => p.stages.map( ( s ) => ( { value: String( s.id ), label: `${ p.name } · ${ s.name }` } ) ) );

	return (
		<section className="scrm-card">
			{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
			<TextControl label={ __( 'Pipeline name', 'stedica-crm' ) } value={ name } onChange={ setName } __next40pxDefaultSize __nextHasNoMarginBottom />
			<p className="scrm-hint">{ __( 'The win probability of each stage weights the forecast: a deal worth 1,000 in a 40% stage counts as 400.', 'stedica-crm' ) }</p>
			<ul className="scrm-rows">
				{ rows.map( ( row, index ) => (
					<li key={ row.id || `new-${ index }` } className="scrm-rows__row">
						<TextControl label={ __( 'Stage name', 'stedica-crm' ) } hideLabelFromVision value={ row.name } onChange={ set( index, 'name' ) } __next40pxDefaultSize __nextHasNoMarginBottom />
						<TextControl
							className="scrm-rows__probability"
							label={ __( 'Win probability (%)', 'stedica-crm' ) }
							hideLabelFromVision
							type="number"
							min="0"
							max="100"
							value={ String( row.probability ) }
							onChange={ set( index, 'probability' ) }
							__next40pxDefaultSize
							__nextHasNoMarginBottom
						/>
						<span className="scrm-rows__unit" aria-hidden="true">
							%
						</span>
						<span className="scrm-rows__count">{ sprintf( /* translators: %d: number of deals. */ _n( '%d deal', '%d deals', row.deal_count ?? 0, 'stedica-crm' ), row.deal_count ?? 0 ) }</span>
						<Button icon={ arrowUp } label={ __( 'Move up', 'stedica-crm' ) } disabled={ index === 0 } onClick={ () => swap( index, index - 1 ) } />
						<Button icon={ arrowDown } label={ __( 'Move down', 'stedica-crm' ) } disabled={ index === rows.length - 1 } onClick={ () => swap( index, index + 1 ) } />
						<Button icon={ close } label={ __( 'Remove', 'stedica-crm' ) } disabled={ rows.length === 1 } onClick={ () => setRows( rows.filter( ( _, i ) => i !== index ) ) } />
					</li>
				) ) }
			</ul>
			<Button variant="secondary" icon={ plus } onClick={ () => setRows( [ ...rows, { id: 0, name: '', probability: 50, deal_count: 0 } ] ) }>
				{ __( 'Add stage', 'stedica-crm' ) }
			</Button>
			{ needsTarget.length > 0 && (
				<div className="scrm-reassign">
					{ needsTarget.map( ( stage ) => (
						<SelectControl
							key={ stage.id }
							label={ sprintf( /* translators: %s: stage name. */ __( 'Move the deals in “%s” to', 'stedica-crm' ), stage.name ) }
							value={ String( reassign[ stage.id ] ?? '' ) }
							options={ [ { value: '', label: '—' }, ...rows.filter( ( r ) => r.id ).map( ( r ) => ( { value: String( r.id ), label: r.name } ) ) ] }
							onChange={ ( target ) => setReassign( { ...reassign, [ stage.id ]: Number( target ) } ) }
							__next40pxDefaultSize
							__nextHasNoMarginBottom
						/>
					) ) }
				</div>
			) }
			<div className="scrm-form__actions">
				{ pipelines.length > 1 && (
					<Button variant="tertiary" isDestructive icon={ trash } onClick={ () => setDeleting( true ) }>
						{ __( 'Delete pipeline', 'stedica-crm' ) }
					</Button>
				) }
				<span className="scrm-toolbar__spacer" />
				{ dirty && (
					<Button variant="tertiary" onClick={ () => ( setName( pipeline.name ), setRows( pipeline.stages ), setReassign( {} ) ) }>
						{ __( 'Cancel', 'stedica-crm' ) }
					</Button>
				) }
				<Button
					variant="primary"
					onClick={ save }
					disabled={ ! dirty || ! name.trim() || rows.some( ( r ) => ! r.name.trim() || r.probability === '' || Number( r.probability ) < 0 || Number( r.probability ) > 100 ) || needsTarget.some( ( s ) => ! reassign[ s.id ] ) }
					__next40pxDefaultSize
				>
					{ __( 'Save pipeline', 'stedica-crm' ) }
				</Button>
			</div>
			{ deleting && (
				<Modal title={ sprintf( /* translators: %s: pipeline name. */ __( 'Delete “%s”?', 'stedica-crm' ), pipeline.name ) } onRequestClose={ () => setDeleting( false ) } size="small">
					<div className="scrm-form">
						{ totalDeals > 0 ? (
							<SelectControl
								label={ sprintf( /* translators: %d: number of deals. */ _n( 'Move its %d deal to', 'Move its %d deals to', totalDeals, 'stedica-crm' ), totalDeals ) }
								value={ moveTo }
								options={ [ { value: '', label: '—' }, ...otherStages ] }
								onChange={ setMoveTo }
								__next40pxDefaultSize
								__nextHasNoMarginBottom
							/>
						) : (
							<p>{ __( 'It has no deals.', 'stedica-crm' ) }</p>
						) }
						<div className="scrm-form__actions">
							<Button variant="tertiary" onClick={ () => setDeleting( false ) }>{ __( 'Cancel', 'stedica-crm' ) }</Button>
							<Button variant="primary" isDestructive onClick={ destroy } disabled={ totalDeals > 0 && ! moveTo } __next40pxDefaultSize>
								{ __( 'Delete pipeline', 'stedica-crm' ) }
							</Button>
						</div>
					</div>
				</Modal>
			) }
		</section>
	);
}

function DealOptions() {
	const [ saved, setSaved ] = useState( null );
	const [ currency, setCurrency ] = useState( '' );
	const [ days, setDays ] = useState( '' );
	const [ reasons, setReasons ] = useState( '' );
	const [ error, setError ] = useState( null );

	useEffect( () => {
		request( '/settings' )
			.then( ( settings ) => {
				setSaved( settings );
				setCurrency( settings.currency );
				setDays( String( settings.deal_stalled_days ) );
				setReasons( settings.lost_reasons_in_use.join( '\n' ) );
			} )
			.catch( async ( rejection ) => setError( ( await normalizeError( rejection ) ).message ) );
	}, [] );

	async function save() {
		setError( null );
		try {
			const next = await post( '/settings', {
				currency: currency.trim().toUpperCase(),
				deal_stalled_days: Number( days ),
				lost_reasons: reasons
					.split( '\n' )
					.map( ( r ) => r.trim() )
					.filter( Boolean ),
			} );
			setSaved( next );
			data.currency = next.currency;
			data.lostReasons = next.lost_reasons_in_use;
			notify( __( 'Settings saved.', 'stedica-crm' ) );
		} catch ( rejection ) {
			setError( ( await normalizeError( rejection ) ).message );
		}
	}

	if ( ! saved ) {
		return error ? <p role="alert">{ error }</p> : <Spinner />;
	}
	return (
		<section className="scrm-card scrm-form">
			<h2 className="scrm-card__title">{ __( 'Deal options', 'stedica-crm' ) }</h2>
			{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
			<div className="scrm-form__row">
				<TextControl
					label={ __( 'Currency', 'stedica-crm' ) }
					help={ __( 'A three-letter code such as MXN, USD or EUR. New deals use it.', 'stedica-crm' ) }
					value={ currency }
					maxLength={ 3 }
					onChange={ setCurrency }
					__next40pxDefaultSize
					__nextHasNoMarginBottom
				/>
				<TextControl
					label={ __( 'A deal needs attention after (days)', 'stedica-crm' ) }
					help={ __( 'Open deals with nothing logged for this long show in the attention panel.', 'stedica-crm' ) }
					type="number"
					min="1"
					max="365"
					value={ days }
					onChange={ setDays }
					__next40pxDefaultSize
					__nextHasNoMarginBottom
				/>
			</div>
			<TextareaControl
				label={ __( 'Reasons a deal is lost, one per line', 'stedica-crm' ) }
				help={ __( 'Offered when someone marks a deal lost. The pipeline report counts them.', 'stedica-crm' ) }
				value={ reasons }
				onChange={ setReasons }
				rows={ 6 }
				__nextHasNoMarginBottom
			/>
			<div className="scrm-form__actions">
				<Button variant="primary" onClick={ save } disabled={ ! /^[A-Za-z]{3}$/.test( currency.trim() ) || ! ( Number( days ) >= 1 && Number( days ) <= 365 ) } __next40pxDefaultSize>
					{ __( 'Save deal options', 'stedica-crm' ) }
				</Button>
			</div>
		</section>
	);
}

export function PipelinesSettings() {
	const pipelines = pipelinesResource.use();
	const [ selected, setSelected ] = useState( 0 );
	const [ adding, setAdding ] = useState( false );
	const [ newName, setNewName ] = useState( '' );
	const pipeline = pipelines.find( ( p ) => p.id === selected ) ?? pipelines[ 0 ];

	async function add() {
		try {
			const created = await post( '/pipelines', { name: newName } );
			await pipelinesResource.refresh();
			setSelected( created.id );
			setAdding( false );
			setNewName( '' );
			notify( __( 'Pipeline added.', 'stedica-crm' ) );
		} catch ( rejection ) {
			notify( ( await normalizeError( rejection ) ).message );
		}
	}

	if ( ! pipeline ) {
		return <Spinner />;
	}
	return (
		<div className="scrm-settings-deals">
			<div className="scrm-card__head">
				<SelectControl
					label={ __( 'Pipeline', 'stedica-crm' ) }
					value={ String( pipeline.id ) }
					options={ pipelines.map( ( p ) => ( { value: String( p.id ), label: p.name } ) ) }
					onChange={ ( v ) => setSelected( Number( v ) ) }
					__next40pxDefaultSize
					__nextHasNoMarginBottom
				/>
				<Button variant="secondary" icon={ plus } onClick={ () => setAdding( true ) } __next40pxDefaultSize>
					{ __( 'Add pipeline', 'stedica-crm' ) }
				</Button>
			</div>
			<PipelineEditor
				pipeline={ pipeline }
				pipelines={ pipelines }
				onChanged={ async ( deleted ) => {
					await pipelinesResource.refresh();
					if ( deleted ) {
						setSelected( 0 );
					}
				} }
			/>
			<DealOptions />
			{ adding && (
				<Modal title={ __( 'Add pipeline', 'stedica-crm' ) } onRequestClose={ () => setAdding( false ) } size="small">
					<div className="scrm-form">
						<TextControl label={ __( 'Pipeline name', 'stedica-crm' ) } value={ newName } onChange={ setNewName } __next40pxDefaultSize __nextHasNoMarginBottom />
						<p className="scrm-hint">{ __( 'It starts with five stages you can rename, reorder or remove.', 'stedica-crm' ) }</p>
						<div className="scrm-form__actions">
							<Button variant="tertiary" onClick={ () => setAdding( false ) }>{ __( 'Cancel', 'stedica-crm' ) }</Button>
							<Button variant="primary" onClick={ add } disabled={ ! newName.trim() } __next40pxDefaultSize>{ __( 'Add pipeline', 'stedica-crm' ) }</Button>
						</div>
					</div>
				</Modal>
			) }
		</div>
	);
}

function ProductEditor( { product, onClose } ) {
	const [ values, setValues ] = useState( { name: product?.name ?? '', sku: product?.sku ?? '', price: String( product?.price ?? '' ), description: product?.description ?? '' } );
	const [ error, setError ] = useState( null );
	const set = ( key ) => ( value ) => setValues( { ...values, [ key ]: value } );

	async function save() {
		const payload = { ...values, price: values.price === '' ? 0 : Number( values.price ) };
		try {
			if ( product ) {
				await update( 'products', product.id, { ...payload, version: product.version } );
			} else {
				await create( 'products', payload );
			}
			onClose( true );
		} catch ( rejection ) {
			setError( ( await normalizeError( rejection ) ).message );
		}
	}

	return (
		<Modal title={ product ? __( 'Edit product', 'stedica-crm' ) : __( 'Add product', 'stedica-crm' ) } onRequestClose={ () => onClose( false ) }>
			<div className="scrm-form">
				{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
				<TextControl label={ __( 'Name', 'stedica-crm' ) } value={ values.name } onChange={ set( 'name' ) } __next40pxDefaultSize __nextHasNoMarginBottom />
				<div className="scrm-form__row">
					<TextControl label={ __( 'SKU', 'stedica-crm' ) } value={ values.sku } onChange={ set( 'sku' ) } __next40pxDefaultSize __nextHasNoMarginBottom />
					<TextControl
						label={ sprintf( /* translators: %s: currency code. */ __( 'Price (%s)', 'stedica-crm' ), data.currency ) }
						type="number"
						min="0"
						step="0.01"
						value={ values.price }
						onChange={ set( 'price' ) }
						__next40pxDefaultSize
						__nextHasNoMarginBottom
					/>
				</div>
				<TextareaControl label={ __( 'Description', 'stedica-crm' ) } value={ values.description } onChange={ set( 'description' ) } rows={ 3 } __nextHasNoMarginBottom />
				<div className="scrm-form__actions">
					<Button variant="tertiary" onClick={ () => onClose( false ) }>{ __( 'Cancel', 'stedica-crm' ) }</Button>
					<Button variant="primary" onClick={ save } disabled={ ! values.name.trim() } __next40pxDefaultSize>{ __( 'Save', 'stedica-crm' ) }</Button>
				</div>
			</div>
		</Modal>
	);
}

export function ProductsSettings() {
	const [ products, setProducts ] = useState( null );
	const [ editing, setEditing ] = useState( null );
	const load = () =>
		list( 'products', { per_page: 100, orderby: 'name', order: 'asc' } )
			.then( ( r ) => setProducts( r.items ) )
			.catch( () => setProducts( [] ) );
	useEffect( () => {
		load();
	}, [] );

	async function destroy( product ) {
		// eslint-disable-next-line no-alert
		if ( ! window.confirm( sprintf( /* translators: %s: product name. */ __( 'Delete “%s”? Deals that already include it keep their line.', 'stedica-crm' ), product.name ) ) ) {
			return;
		}
		try {
			await remove( 'products', product.id );
			load();
		} catch ( rejection ) {
			notify( ( await normalizeError( rejection ) ).message );
		}
	}

	return (
		<section className="scrm-card">
			<div className="scrm-card__head">
				<h2 className="scrm-card__title">{ __( 'Products and services', 'stedica-crm' ) }</h2>
				<Button variant="primary" icon={ plus } onClick={ () => setEditing( 'new' ) } __next40pxDefaultSize>
					{ __( 'Add product', 'stedica-crm' ) }
				</Button>
			</div>
			<p className="scrm-hint">{ __( 'What you sell, for deal line items. With WooCommerce active, its products can be added to deals too.', 'stedica-crm' ) }</p>
			{ products === null && <Spinner /> }
			{ products?.length === 0 && <p className="scrm-empty">{ __( 'No products yet.', 'stedica-crm' ) }</p> }
			{ products?.length > 0 && (
				<ul className="scrm-rows">
					{ products.map( ( product ) => (
						<li key={ product.id } className="scrm-rows__row">
							<span className="scrm-rows__main">
								<strong>{ product.name }</strong>
								<span>{ [ product.sku, formatMoney( product.price ) ].filter( Boolean ).join( ' · ' ) }</span>
							</span>
							<Button icon={ pencil } label={ __( 'Edit', 'stedica-crm' ) } onClick={ () => setEditing( product ) } />
							<Button icon={ trash } label={ __( 'Delete', 'stedica-crm' ) } isDestructive onClick={ () => destroy( product ) } />
						</li>
					) ) }
				</ul>
			) }
			{ editing && (
				<ProductEditor
					product={ editing === 'new' ? null : editing }
					onClose={ ( changed ) => {
						setEditing( null );
						if ( changed ) {
							notify( __( 'Product saved.', 'stedica-crm' ) );
							load();
						}
					} }
				/>
			) }
		</section>
	);
}
