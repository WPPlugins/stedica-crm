/**
 * Pieces shared by the pipeline, the deal page and the cards on contacts and companies:
 * moving a deal (a menu on desktop, a sheet on phones, never drag-only), marking it lost
 * with a reason, the one-step "new deal" form, and a compact deal list.
 */
import { Button, CheckboxControl, DropdownMenu, MenuGroup, MenuItem, Modal, Notice, RadioControl, SelectControl, Spinner, TextControl } from '@wordpress/components';
import { dateI18n, getSettings } from '@wordpress/date';
import { useCallback, useEffect, useMemo, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { moreVertical, plus } from '@wordpress/icons';

import { list, normalizeError, post, update } from '../api';
import data, { can } from '../data';
import { useCompanyOptions } from '../hooks';
import { formatMoney } from '../money';
import { notify } from '../notices';
import { pipelinesResource, useOwnerOptions } from '../resources';
import { ContactPicker } from './pickers';

/**
 * The translated name of an outcome.
 *
 * @param {string} outcome open, won or lost.
 * @return {string} Label.
 */
export const outcomeLabel = ( outcome ) =>
	( {
		open: __( 'Open', 'stedica-crm' ),
		won: __( 'Won', 'stedica-crm' ),
		lost: __( 'Lost', 'stedica-crm' ),
	} )[ outcome ] ?? outcome;

/**
 * Roles a contact can play in a deal.
 *
 * @return {Array<{value: string, label: string}>} Options, "No role" first.
 */
export const roleOptions = () => [
	{ value: '', label: __( 'No role', 'stedica-crm' ) },
	{ value: 'decision_maker', label: __( 'Decision maker', 'stedica-crm' ) },
	{ value: 'champion', label: __( 'Champion', 'stedica-crm' ) },
	{ value: 'influencer', label: __( 'Influencer', 'stedica-crm' ) },
	{ value: 'user', label: __( 'User', 'stedica-crm' ) },
	{ value: 'billing', label: __( 'Billing', 'stedica-crm' ) },
	{ value: 'other', label: __( 'Other', 'stedica-crm' ) },
];

/**
 * A date (YYYY-MM-DD) in the site's date format.
 *
 * @param {string|null} date Date.
 * @return {string} Text, or an empty string.
 */
export const formatDate = ( date ) => ( date ? dateI18n( getSettings().formats.date, `${ date }T12:00:00` ) : '' );

/**
 * Whether an open deal is past its expected close date.
 *
 * @param {Object} deal Deal.
 * @return {boolean} Late.
 */
export const isLate = ( deal ) => deal.outcome === 'open' && !! deal.expected_close && deal.expected_close < dateI18n( 'Y-m-d', new Date() );

/**
 * Saves a change to a deal from the version it was loaded at.
 *
 * @param {Object} deal    Deal.
 * @param {Object} changes Changed values.
 * @return {Promise<Object>} The saved deal.
 */
export const saveDeal = ( deal, changes ) => update( 'deals', deal.id, { ...changes, version: deal.version } );

/**
 * Asks why a deal was lost, then marks it lost.
 *
 * @param {Object}   props
 * @param {Object}   props.deal    Deal.
 * @param {Function} props.onClose Called on cancel.
 * @param {Function} props.onSaved Receives the saved deal.
 */
export function LostDialog( { deal, onClose, onSaved } ) {
	const reasons = data.lostReasons || [];
	const [ choice, setChoice ] = useState( reasons[ 0 ] ?? '' );
	const [ other, setOther ] = useState( '' );
	const [ error, setError ] = useState( null );
	const [ saving, setSaving ] = useState( false );
	const reason = choice === '__other' ? other.trim() : choice;

	async function save() {
		setSaving( true );
		try {
			onSaved( await saveDeal( deal, { outcome: 'lost', lost_reason: reason } ) );
		} catch ( rejection ) {
			setError( ( await normalizeError( rejection ) ).message );
			setSaving( false );
		}
	}

	return (
		<Modal title={ sprintf( /* translators: %s: deal name. */ __( 'Mark “%s” as lost', 'stedica-crm' ), deal.name ) } onRequestClose={ onClose } size="small">
			<div className="scrm-form">
				{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
				<RadioControl
					label={ __( 'Why was it lost?', 'stedica-crm' ) }
					selected={ choice }
					options={ [ ...reasons.map( ( r ) => ( { value: r, label: r } ) ), { value: '__other', label: __( 'Something else', 'stedica-crm' ) } ] }
					onChange={ setChoice }
				/>
				{ choice === '__other' && (
					<TextControl label={ __( 'Reason', 'stedica-crm' ) } value={ other } onChange={ setOther } __next40pxDefaultSize __nextHasNoMarginBottom />
				) }
				<div className="scrm-form__actions">
					<Button variant="tertiary" onClick={ onClose } __next40pxDefaultSize>{ __( 'Cancel', 'stedica-crm' ) }</Button>
					<Button variant="primary" isDestructive onClick={ save } isBusy={ saving } disabled={ saving || ! reason } __next40pxDefaultSize>
						{ __( 'Mark as lost', 'stedica-crm' ) }
					</Button>
				</div>
			</div>
		</Modal>
	);
}

/**
 * Moves a deal to another stage, or marks it won or lost. Calls `onMoved` with the saved
 * deal, or with null when the move was refused (the caller reloads).
 *
 * @param {Object}   props
 * @param {Object}   props.deal     Deal.
 * @param {Object}   props.pipeline The deal's pipeline, with stages.
 * @param {Function} props.onMoved  Receives the saved deal or null.
 * @param {boolean}  [props.asSheet] Show a full sheet (phones) instead of a menu.
 */
export function MoveDeal( { deal, pipeline, onMoved, asSheet = false } ) {
	const [ losing, setLosing ] = useState( false );
	const [ sheet, setSheet ] = useState( false );

	async function move( changes ) {
		try {
			const saved = await saveDeal( deal, changes );
			notify( changes.outcome === 'won' ? __( 'Deal won.', 'stedica-crm' ) : __( 'Deal moved.', 'stedica-crm' ) );
			onMoved( saved );
		} catch ( rejection ) {
			notify( ( await normalizeError( rejection ) ).message );
			onMoved( null );
		}
	}

	const stages = ( pipeline?.stages ?? [] ).filter( ( stage ) => stage.id !== deal.stage_id );
	const lost = losing && (
		<LostDialog
			deal={ deal }
			onClose={ () => setLosing( false ) }
			onSaved={ ( saved ) => {
				setLosing( false );
				notify( __( 'Deal marked lost.', 'stedica-crm' ) );
				onMoved( saved );
			} }
		/>
	);

	if ( asSheet ) {
		return (
			<>
				<Button variant="secondary" size="compact" onClick={ () => setSheet( true ) }>
					{ __( 'Move', 'stedica-crm' ) }
				</Button>
				{ sheet && (
					<Modal title={ sprintf( /* translators: %s: deal name. */ __( 'Move “%s”', 'stedica-crm' ), deal.name ) } onRequestClose={ () => setSheet( false ) } className="scrm-sheet">
						<div className="scrm-sheet__options">
							{ stages.map( ( stage ) => (
								<Button
									key={ stage.id }
									variant="secondary"
									onClick={ () => {
										setSheet( false );
										move( { stage_id: stage.id } );
									} }
									__next40pxDefaultSize
								>
									{ stage.name }
								</Button>
							) ) }
							<Button
								variant="primary"
								onClick={ () => {
									setSheet( false );
									move( { outcome: 'won' } );
								} }
								__next40pxDefaultSize
							>
								{ __( 'Won', 'stedica-crm' ) }
							</Button>
							<Button
								variant="secondary"
								isDestructive
								onClick={ () => {
									setSheet( false );
									setLosing( true );
								} }
								__next40pxDefaultSize
							>
								{ __( 'Lost…', 'stedica-crm' ) }
							</Button>
						</div>
					</Modal>
				) }
				{ lost }
			</>
		);
	}

	return (
		<>
			<DropdownMenu icon={ moreVertical } label={ sprintf( /* translators: %s: deal name. */ __( 'Move “%s”', 'stedica-crm' ), deal.name ) } toggleProps={ { size: 'small' } }>
				{ ( { onClose } ) => (
					<>
						<MenuGroup label={ __( 'Move to', 'stedica-crm' ) }>
							{ stages.map( ( stage ) => (
								<MenuItem
									key={ stage.id }
									onClick={ () => {
										onClose();
										move( { stage_id: stage.id } );
									} }
								>
									{ stage.name }
								</MenuItem>
							) ) }
						</MenuGroup>
						<MenuGroup>
							<MenuItem
								onClick={ () => {
									onClose();
									move( { outcome: 'won' } );
								} }
							>
								{ __( 'Mark won', 'stedica-crm' ) }
							</MenuItem>
							<MenuItem
								isDestructive
								onClick={ () => {
									onClose();
									setLosing( true );
								} }
							>
								{ __( 'Mark lost…', 'stedica-crm' ) }
							</MenuItem>
						</MenuGroup>
					</>
				) }
			</DropdownMenu>
			{ lost }
		</>
	);
}

/**
 * The one-step form: a deal with an existing or new contact and company.
 *
 * @param {Object}   props
 * @param {Object}   [props.defaults] pipeline_id, stage_id, contact_id, contact_name, company_id.
 * @param {Function} props.onClose    Called on cancel.
 * @param {Function} props.onSaved    Receives the new deal.
 */
export function QuickDealForm( { defaults = {}, onClose, onSaved } ) {
	const pipelines = pipelinesResource.use();
	const owners = useOwnerOptions( __( 'Unassigned', 'stedica-crm' ) );
	const companies = useCompanyOptions();
	const [ values, setValues ] = useState( {
		name: '',
		pipeline_id: defaults.pipeline_id ?? pipelines[ 0 ]?.id ?? 0,
		stage_id: defaults.stage_id ?? 0,
		value: '',
		expected_close: '',
		owner_id: data.user?.id ?? 0,
		contact_id: defaults.contact_id ?? null,
		company_id: defaults.company_id ?? 0,
	} );
	const [ newContact, setNewContact ] = useState( false );
	const [ person, setPerson ] = useState( { first_name: '', last_name: '', email: '', phone: '' } );
	const [ newCompany, setNewCompany ] = useState( '' );
	const [ error, setError ] = useState( null );
	const [ saving, setSaving ] = useState( false );
	const set = ( key ) => ( value ) => setValues( ( previous ) => ( { ...previous, [ key ]: value } ) );
	const pipeline = useMemo( () => pipelines.find( ( p ) => p.id === Number( values.pipeline_id ) ) ?? pipelines[ 0 ], [ pipelines, values.pipeline_id ] );

	async function save( event ) {
		event.preventDefault();
		setSaving( true );
		setError( null );
		const payload = {
			deal: {
				name: values.name,
				pipeline_id: pipeline?.id,
				value: values.value === '' ? 0 : Number( values.value ),
				expected_close: values.expected_close || null,
				owner_id: Number( values.owner_id ) || null,
			},
		};
		if ( Number( values.stage_id ) ) {
			payload.deal.stage_id = Number( values.stage_id );
		}
		if ( newContact ) {
			payload.contact = person;
		} else if ( values.contact_id ) {
			payload.contact_id = values.contact_id;
		}
		if ( Number( values.company_id ) > 0 ) {
			payload.company_id = Number( values.company_id );
		} else if ( newCompany.trim() ) {
			payload.company_name = newCompany.trim();
		}
		try {
			onSaved( await post( '/deals/quick', payload ) );
		} catch ( rejection ) {
			setError( ( await normalizeError( rejection ) ).message );
			setSaving( false );
		}
	}

	const field = ( key, label, type = 'text' ) => (
		<TextControl label={ label } type={ type } value={ person[ key ] } onChange={ ( v ) => setPerson( { ...person, [ key ]: v } ) } __next40pxDefaultSize __nextHasNoMarginBottom />
	);

	return (
		<Modal title={ __( 'New deal', 'stedica-crm' ) } onRequestClose={ onClose } size="medium">
			<form className="scrm-form" onSubmit={ save }>
				{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
				<TextControl label={ __( 'Deal name', 'stedica-crm' ) } value={ values.name } onChange={ set( 'name' ) } required __next40pxDefaultSize __nextHasNoMarginBottom />
				<div className="scrm-form__row">
					{ pipelines.length > 1 && (
						<SelectControl
							label={ __( 'Pipeline', 'stedica-crm' ) }
							value={ String( pipeline?.id ?? '' ) }
							options={ pipelines.map( ( p ) => ( { value: String( p.id ), label: p.name } ) ) }
							onChange={ ( v ) => setValues( { ...values, pipeline_id: Number( v ), stage_id: 0 } ) }
							__next40pxDefaultSize
							__nextHasNoMarginBottom
						/>
					) }
					<SelectControl
						label={ __( 'Stage', 'stedica-crm' ) }
						value={ String( values.stage_id || pipeline?.stages[ 0 ]?.id || '' ) }
						options={ ( pipeline?.stages ?? [] ).map( ( s ) => ( { value: String( s.id ), label: s.name } ) ) }
						onChange={ set( 'stage_id' ) }
						__next40pxDefaultSize
						__nextHasNoMarginBottom
					/>
				</div>
				<div className="scrm-form__row">
					<TextControl
						label={ sprintf( /* translators: %s: currency code. */ __( 'Value (%s)', 'stedica-crm' ), data.currency ) }
						type="number"
						min="0"
						step="0.01"
						value={ values.value }
						onChange={ set( 'value' ) }
						__next40pxDefaultSize
						__nextHasNoMarginBottom
					/>
					<TextControl label={ __( 'Expected close', 'stedica-crm' ) } type="date" value={ values.expected_close } onChange={ set( 'expected_close' ) } __next40pxDefaultSize __nextHasNoMarginBottom />
				</div>
				<SelectControl
					label={ __( 'Owner', 'stedica-crm' ) }
					value={ String( values.owner_id ?? 0 ) }
					options={ owners.map( ( o ) => ( { value: String( o.value ), label: o.label } ) ) }
					onChange={ set( 'owner_id' ) }
					__next40pxDefaultSize
					__nextHasNoMarginBottom
				/>
				<fieldset className="scrm-fieldset">
					<legend>{ __( 'Contact', 'stedica-crm' ) }</legend>
					<CheckboxControl label={ __( 'A new contact', 'stedica-crm' ) } checked={ newContact } onChange={ setNewContact } __nextHasNoMarginBottom />
					{ newContact ? (
						<div className="scrm-form__grid">
							{ field( 'first_name', __( 'First name', 'stedica-crm' ) ) }
							{ field( 'last_name', __( 'Last name', 'stedica-crm' ) ) }
							{ field( 'email', __( 'Email', 'stedica-crm' ), 'email' ) }
							{ field( 'phone', __( 'Phone', 'stedica-crm' ), 'tel' ) }
						</div>
					) : (
						<ContactPicker value={ values.contact_id } valueLabel={ defaults.contact_name } onChange={ set( 'contact_id' ) } />
					) }
				</fieldset>
				<fieldset className="scrm-fieldset">
					<legend>{ __( 'Company', 'stedica-crm' ) }</legend>
					<SelectControl
						label={ __( 'Existing company', 'stedica-crm' ) }
						value={ String( values.company_id ?? 0 ) }
						options={ [ { value: '0', label: __( 'None, or a new one below', 'stedica-crm' ) }, ...companies.map( ( c ) => ( { value: String( c.value ), label: c.label } ) ) ] }
						onChange={ set( 'company_id' ) }
						__next40pxDefaultSize
						__nextHasNoMarginBottom
					/>
					{ ! Number( values.company_id ) && (
						<TextControl label={ __( 'New company name', 'stedica-crm' ) } value={ newCompany } onChange={ setNewCompany } __next40pxDefaultSize __nextHasNoMarginBottom />
					) }
				</fieldset>
				<div className="scrm-form__actions">
					<Button variant="tertiary" onClick={ onClose } __next40pxDefaultSize>{ __( 'Cancel', 'stedica-crm' ) }</Button>
					<Button variant="primary" type="submit" isBusy={ saving } disabled={ saving || ! values.name.trim() } __next40pxDefaultSize>
						{ __( 'Create deal', 'stedica-crm' ) }
					</Button>
				</div>
			</form>
		</Modal>
	);
}

/**
 * A short list of deals for cards (contact, company, Today).
 *
 * @param {Object}        props
 * @param {Array<Object>} props.deals    Deals.
 * @param {Function}      [props.extra]  Extra line for a deal.
 */
export function DealRows( { deals, extra } ) {
	return (
		<ul className="scrm-deal-rows">
			{ deals.map( ( deal ) => (
				<li key={ deal.id }>
					<a href={ `#/deals/${ deal.id }` }>
						<span className="scrm-deal-rows__main">
							<strong>{ deal.name }</strong>
							<span>
								{ deal.outcome === 'open' ? deal.stage_name : outcomeLabel( deal.outcome ) }
								{ deal.company_name && ` · ${ deal.company_name }` }
								{ extra && extra( deal ) }
							</span>
						</span>
						<span className={ `scrm-deal-rows__value is-${ deal.outcome }` }>{ formatMoney( deal.value, deal.currency ) }</span>
					</a>
				</li>
			) ) }
		</ul>
	);
}

/**
 * Deals of a contact or company, with "Add deal" prefilled.
 *
 * @param {Object} props
 * @param {Object} props.query    List query, such as { contact_id: 7 }.
 * @param {Object} props.defaults QuickDealForm defaults.
 */
export function DealsCard( { query, defaults } ) {
	const [ deals, setDeals ] = useState( null );
	const [ adding, setAdding ] = useState( false );
	const key = JSON.stringify( query );

	const load = useCallback( () => {
		list( 'deals', { ...JSON.parse( key ), per_page: 20, orderby: 'updated_at', order: 'desc' } )
			.then( ( r ) => setDeals( r.items ) )
			.catch( () => setDeals( [] ) );
	}, [ key ] );
	useEffect( load, [ load ] );

	const open = ( deals ?? [] ).filter( ( d ) => d.outcome === 'open' );
	return (
		<section className="scrm-card">
			<div className="scrm-card__head">
				<h2 className="scrm-card__title">{ __( 'Deals', 'stedica-crm' ) }</h2>
				{ can( 'edit' ) && (
					<Button variant="secondary" icon={ plus } onClick={ () => setAdding( true ) } size="compact">
						{ __( 'Add deal', 'stedica-crm' ) }
					</Button>
				) }
			</div>
			{ deals === null && <Spinner /> }
			{ deals?.length === 0 && <p className="scrm-empty">{ __( 'No deals yet.', 'stedica-crm' ) }</p> }
			{ deals?.length > 0 && (
				<>
					{ open.length > 0 && (
						<p className="scrm-hint">
							{ sprintf(
								/* translators: 1: number of open deals, 2: their total value. */
								_n( '%1$d open deal worth %2$s', '%1$d open deals worth %2$s', open.length, 'stedica-crm' ),
								open.length,
								formatMoney( open.reduce( ( sum, d ) => sum + d.value, 0 ) )
							) }
						</p>
					) }
					<DealRows deals={ deals } />
				</>
			) }
			{ adding && (
				<QuickDealForm
					defaults={ defaults }
					onClose={ () => setAdding( false ) }
					onSaved={ () => {
						setAdding( false );
						notify( __( 'Deal created.', 'stedica-crm' ) );
						load();
					} }
				/>
			) }
		</section>
	);
}
