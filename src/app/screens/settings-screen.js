/**
 * Settings: general options, custom fields, lifecycle stages, pipelines, products, quotes and
 * invoices, tags and lists, and tracking and privacy.
 */
import apiFetch from '@wordpress/api-fetch';
import { Button, CheckboxControl, ExternalLink, FormTokenField, Modal, Notice, SelectControl, Spinner, TextareaControl, TextControl } from '@wordpress/components';
import { DataForm } from '@wordpress/dataviews/wp';
import { useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { arrowDown, arrowUp, close, pencil, plus, trash } from '@wordpress/icons';

import { normalizeError, post, request } from '../api';
import { ExtensionBoundary, settingsTabs } from '../extensions';
import data from '../data';
import { useIsPhone } from '../hooks';
import { notify } from '../notices';
import { navigate } from '../router';
import { companyFieldsResource, contactFieldsResource, dealFieldsResource, listsResource, pageGroupsResource, stagesResource, tagsResource, useStages } from '../resources';
import { PipelinesSettings, ProductsSettings } from './settings-deals';
import DocumentSettings from './settings-documents';
import EmailSettings, { secretStatus } from './settings-email';
import IntegrationsSettings from './settings-integrations';
import MailboxesSettings from './settings-mailboxes';

/**
 * A settings form over /settings: shows the given fields and saves only what changed.
 *
 * @param {Object}   props
 * @param {Object[]} props.fields  DataForm fields.
 * @param {Function} [props.before] Receives the saved settings; rendered above the fields.
 * @param {Function} [props.after]  Receives the saved settings; rendered below the fields.
 * @param {Function} [props.outside] Receives the saved settings; rendered after the form.
 */
function SettingsForm( { fields, before, after, outside } ) {
	const [ saved, setSaved ] = useState( null );
	const [ edits, setEdits ] = useState( {} );
	const [ isSaving, setIsSaving ] = useState( false );
	const [ error, setError ] = useState( null );

	useEffect( () => {
		request( '/settings' )
			.then( setSaved )
			.catch( async ( failure ) => setError( ( await normalizeError( failure ) ).message ) );
	}, [] );

	async function save( event ) {
		event.preventDefault();
		setIsSaving( true );
		setError( null );
		try {
			setSaved( await request( '/settings', { method: 'POST', data: edits } ) );
			setEdits( {} );
			notify( __( 'Settings saved.', 'stedica-crm' ) );
		} catch ( failure ) {
			setError( ( await normalizeError( failure ) ).message );
		} finally {
			setIsSaving( false );
		}
	}

	if ( ! saved ) {
		return error ? <p role="alert">{ error }</p> : <Spinner />;
	}
	return (
		<>
			<form className="scrm-card scrm-settings" onSubmit={ save } noValidate>
				{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
				{ before?.( saved ) }
				<DataForm
					data={ { ...saved, ...edits } }
					fields={ fields }
					form={ { layout: { type: 'regular' }, fields: fields.map( ( field ) => field.id ) } }
					onChange={ ( changes ) => setEdits( ( previous ) => ( { ...previous, ...changes } ) ) }
				/>
				{ after?.( saved ) }
				<div className="scrm-form__actions">
					<Button variant="primary" type="submit" isBusy={ isSaving } disabled={ isSaving || Object.keys( edits ).length === 0 } __next40pxDefaultSize>
						{ __( 'Save settings', 'stedica-crm' ) }
					</Button>
				</div>
			</form>
			{ outside?.( saved ) }
		</>
	);
}

function General() {
	const fields = useMemo(
		() => [
			{
				id: 'app_slug',
				label: __( 'App address', 'stedica-crm' ),
				type: 'text',
				description: __( 'The path of the installable app on your site. Lowercase letters, numbers and hyphens.', 'stedica-crm' ),
				isValid: { required: true, pattern: '^[a-z0-9\\-]{1,40}$' },
			},
			{ id: 'sales_sees_own_only', label: __( 'Sales users see only their own and unassigned records', 'stedica-crm' ), type: 'boolean' },
			{ id: 'audit_retention_days', label: __( 'Keep the activity log for (days)', 'stedica-crm' ), type: 'integer', isValid: { min: 7, max: 3650 } },
			{
				id: 'push_reminders',
				label: __( 'Task reminders on phones and computers', 'stedica-crm' ),
				type: 'boolean',
				description: __( 'Off by default. When on, each person can turn on reminders for their own devices under This device in the app. Reminders go through the browser’s push service (Google, Mozilla, Apple or Microsoft), encrypted so the service cannot read them.', 'stedica-crm' ),
			},
			{
				id: 'delete_data_on_uninstall',
				label: __( 'Delete all CRM data when the plugin is deleted', 'stedica-crm' ),
				type: 'boolean',
				description: __( 'Off by default, so your contacts survive a reinstall. Deactivating never deletes anything.', 'stedica-crm' ),
			},
		],
		[]
	);
	return (
		<SettingsForm
			fields={ fields }
			after={ ( saved ) => (
				<>
					<p className="scrm-settings__app">
						{ __( 'Open this address on your phone and add it to the home screen:', 'stedica-crm' ) } <ExternalLink href={ saved.app_url }>{ saved.app_url }</ExternalLink>
					</p>
					<p className="scrm-settings__app">
						<a href="#/setup">{ __( 'Open the setup checklist', 'stedica-crm' ) }</a>
					</p>
				</>
			) }
		/>
	);
}

/**
 * The Companies House key, kept encrypted like the email keys.
 */
function CompaniesHouseKey() {
	const [ status, setStatus ] = useState( null );
	const [ typed, setTyped ] = useState( '' );
	const [ saving, setSaving ] = useState( false );
	useEffect( () => {
		request( '/email/connections' )
			.then( ( result ) => setStatus( result.secrets?.companies_house_key || 'missing' ) )
			.catch( () => setStatus( 'missing' ) );
	}, [] );
	if ( ! status ) {
		return <Spinner />;
	}
	async function save() {
		setSaving( true );
		try {
			const result = await post( '/email/secrets', { secrets: { companies_house_key: typed.trim() } } );
			setStatus( result.secrets?.companies_house_key || 'missing' );
			setTyped( '' );
			data.registries = ( await request( '/settings' ) ).registries;
			notify( __( 'Key saved.', 'stedica-crm' ) );
		} catch ( failure ) {
			notify( ( await normalizeError( failure ) ).message );
		} finally {
			setSaving( false );
		}
	}
	return (
		<>
			<TextControl
				label={ __( 'Companies House API key', 'stedica-crm' ) }
				help={ secretStatus( status, 'companies_house_key' ) }
				type="password"
				autoComplete="new-password"
				value={ typed }
				onChange={ setTyped }
				disabled={ status === 'constant' }
				__next40pxDefaultSize
				__nextHasNoMarginBottom
			/>
			<div className="scrm-form__actions">
				<Button variant="secondary" onClick={ save } isBusy={ saving } disabled={ saving || ! typed.trim() } __next40pxDefaultSize>
					{ __( 'Save key', 'stedica-crm' ) }
				</Button>
			</div>
		</>
	);
}

function CompanyData() {
	const fields = useMemo(
		() => [
			{
				id: 'company_logos',
				label: __( 'Show company logos', 'stedica-crm' ),
				type: 'boolean',
				description: __( 'Off by default. When on, the icon each company’s own website publishes is fetched from that website and kept on yours, checked again every 30 days. No other service is involved. Turning this off deletes the logos.', 'stedica-crm' ),
			},
			{
				id: 'registry_companies_house',
				label: __( 'Look up UK companies in Companies House', 'stedica-crm' ),
				type: 'boolean',
				description: __( 'Needs a free API key from Companies House, below. Only the name or number someone searches for is sent.', 'stedica-crm' ),
			},
			{
				id: 'registry_gleif',
				label: __( 'Look up companies in GLEIF (LEI, worldwide)', 'stedica-crm' ),
				type: 'boolean',
				description: __( 'Companies with a Legal Entity Identifier. Only the name or number someone searches for is sent.', 'stedica-crm' ),
			},
			{
				id: 'registry_sec',
				label: __( 'Look up US listed companies in SEC EDGAR', 'stedica-crm' ),
				type: 'boolean',
				description: __( 'The SEC asks every automated client to name itself, so your site’s name and admin email are sent with each lookup, along with what is searched for.', 'stedica-crm' ),
			},
			{
				id: 'registry_sirene',
				label: __( 'Look up French companies in the Annuaire des entreprises', 'stedica-crm' ),
				type: 'boolean',
				description: __( 'The French government’s public company directory (SIRENE). Only the name or number someone searches for is sent.', 'stedica-crm' ),
			},
			{
				id: 'quality_mx',
				label: __( 'Check that email domains take mail', 'stedica-crm' ),
				type: 'boolean',
				description: __( 'On by default. Asks your server’s own DNS whether each contact’s email domain has a mail server, and flags those that do not. Nothing is sent to the address.', 'stedica-crm' ),
			},
		],
		[]
	);
	return (
		<SettingsForm
			fields={ fields }
			after={ ( saved ) => {
				// The app's registry list follows what was just saved.
				data.registries = saved.registries;
				return null;
			} }
			outside={ () => (
				<section className="scrm-card scrm-settings scrm-settings__more">
					<CompaniesHouseKey />
				</section>
			) }
		/>
	);
}

function TrackingStatus( { status } ) {
	return (
		<div className="scrm-tracking-status">
			<Notice status={ status.consent_api ? 'success' : 'warning' } isDismissible={ false }>
				{ status.consent_api
					? __( 'A cookie banner that supports the WP Consent API is active. Its “statistics” choice decides when tracking starts, everywhere.', 'stedica-crm' )
					: __( 'No cookie banner with WP Consent API support was found, so no visits are recorded. Install one, and each visitor is tracked once they allow statistics in it.', 'stedica-crm' ) }
			</Notice>
		</div>
	);
}

function PageGroups( { postTypes } ) {
	const live = pageGroupsResource.use();
	const [ draft, setDraft ] = useState( null );
	const [ categories, setCategories ] = useState( [] );
	const [ error, setError ] = useState( null );
	const [ saving, setSaving ] = useState( false );
	const groups = draft ?? live;

	useEffect( () => {
		apiFetch( { path: '/wp/v2/categories?per_page=100&_fields=id,name&orderby=count&order=desc' } )
			.then( setCategories )
			.catch( () => {} );
	}, [] );

	const set = ( index, changes ) => setDraft( groups.map( ( group, i ) => ( i === index ? { ...group, ...changes } : group ) ) );
	const move = ( index, delta ) => {
		const next = [ ...groups ];
		next.splice( index + delta, 0, next.splice( index, 1 )[ 0 ] );
		setDraft( next );
	};

	async function save() {
		setSaving( true );
		setError( null );
		try {
			const clean = groups.map( ( group ) => ( { ...group, patterns: ( group.patterns || [] ).map( ( p ) => p.trim() ).filter( Boolean ) } ) );
			await request( '/page-groups', { method: 'PUT', data: { groups: clean } } );
			await pageGroupsResource.refresh();
			setDraft( null );
			notify( __( 'Page groups saved.', 'stedica-crm' ) );
		} catch ( rejection ) {
			setError( ( await normalizeError( rejection ) ).message );
		} finally {
			setSaving( false );
		}
	}

	return (
		<section className="scrm-card">
			<h2 className="scrm-card__title">{ __( 'Page groups', 'stedica-crm' ) }</h2>
			<p className="scrm-hint">{ __( 'Group pages by what they say about a visitor, such as Pricing, Careers or Support. Contacts show which groups they visited, and segments can use them. A page belongs to the first group it matches.', 'stedica-crm' ) }</p>
			{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
			{ groups.length === 0 && <p className="scrm-empty">{ __( 'No page groups yet.', 'stedica-crm' ) }</p> }
			<ul className="scrm-form-fields">
				{ groups.map( ( group, index ) => (
					<li key={ group.key || `new-${ index }` } className="scrm-form-fields__row">
						<TextControl label={ __( 'Name', 'stedica-crm' ) } value={ group.name } onChange={ ( name ) => set( index, { name } ) } __next40pxDefaultSize __nextHasNoMarginBottom />
						<TextareaControl
							label={ __( 'Addresses, one per line', 'stedica-crm' ) }
							help={ __( 'A * matches anything. For example: /pricing or /blog/*', 'stedica-crm' ) }
							value={ ( group.patterns || [] ).join( '\n' ) }
							onChange={ ( text ) => set( index, { patterns: text.split( '\n' ) } ) }
							rows={ 2 }
							__nextHasNoMarginBottom
						/>
						<fieldset className="scrm-fieldset">
							<legend>{ __( 'Or every item of these types', 'stedica-crm' ) }</legend>
							{ postTypes.map( ( type ) => (
								<CheckboxControl
									key={ type.value }
									label={ type.label }
									checked={ ( group.post_types || [] ).includes( type.value ) }
									onChange={ ( on ) => set( index, { post_types: on ? [ ...( group.post_types || [] ), type.value ] : ( group.post_types || [] ).filter( ( t ) => t !== type.value ) } ) }
									__nextHasNoMarginBottom
								/>
							) ) }
						</fieldset>
						{ categories.length > 0 && (
							<FormTokenField
								label={ __( 'Or posts in these categories', 'stedica-crm' ) }
								value={ ( group.terms || [] ).map( ( id ) => categories.find( ( c ) => c.id === id )?.name ).filter( Boolean ) }
								suggestions={ categories.map( ( c ) => c.name ) }
								onChange={ ( names ) => set( index, { terms: names.map( ( name ) => categories.find( ( c ) => c.name === name )?.id ).filter( Boolean ) } ) }
								__experimentalExpandOnFocus
								__experimentalValidateInput={ ( name ) => categories.some( ( c ) => c.name === name ) }
								__next40pxDefaultSize
								__nextHasNoMarginBottom
							/>
						) }
						<div className="scrm-form-fields__tools">
							<Button icon={ arrowUp } label={ __( 'Move up', 'stedica-crm' ) } onClick={ () => move( index, -1 ) } disabled={ index === 0 } />
							<Button icon={ arrowDown } label={ __( 'Move down', 'stedica-crm' ) } onClick={ () => move( index, 1 ) } disabled={ index === groups.length - 1 } />
							<Button icon={ close } label={ __( 'Remove', 'stedica-crm' ) } onClick={ () => setDraft( groups.filter( ( _, i ) => i !== index ) ) } />
						</div>
					</li>
				) ) }
			</ul>
			<Button variant="secondary" icon={ plus } onClick={ () => setDraft( [ ...groups, { key: '', name: '', patterns: [], post_types: [], terms: [] } ] ) } disabled={ groups.length >= 50 }>
				{ __( 'Add page group', 'stedica-crm' ) }
			</Button>
			{ draft && (
				<div className="scrm-form__actions">
					<Button variant="tertiary" onClick={ () => ( setDraft( null ), setError( null ) ) }>{ __( 'Cancel', 'stedica-crm' ) }</Button>
					<Button variant="primary" onClick={ save } isBusy={ saving } disabled={ saving || groups.some( ( g ) => ! g.name.trim() ) }>
						{ __( 'Save page groups', 'stedica-crm' ) }
					</Button>
				</div>
			) }
		</section>
	);
}

function Tracking() {
	const fields = useMemo(
		() => [
			{
				id: 'tracking_enabled',
				label: __( 'Track page visits and site searches', 'stedica-crm' ),
				type: 'boolean',
				description: __( 'Off by default. Visits are linked to a contact when they send a form. No IP addresses are stored with visits, and nothing is sent to another service.', 'stedica-crm' ),
			},
			{ id: 'tracking_anonymous_days', label: __( 'Keep visits of unknown visitors for (days)', 'stedica-crm' ), type: 'integer', isValid: { min: 7, max: 730 } },
			{ id: 'tracking_identified_days', label: __( 'Keep visits of contacts for (days)', 'stedica-crm' ), type: 'integer', isValid: { min: 30, max: 1095 } },
		],
		[]
	);
	return (
		<SettingsForm
			fields={ fields }
			before={ ( saved ) => <TrackingStatus status={ saved.tracking_status } /> }
			after={ () => (
				<div className="scrm-hint">
					<p>{ __( 'Nobody is tracked until they allow statistics in your cookie banner. Global Privacy Control is always respected, and CRM users and bots are never tracked.', 'stedica-crm' ) }</p>
					<p>
						{ __( 'Put this shortcode on your privacy or cookie page so visitors can stop being tracked:', 'stedica-crm' ) } <code>[stedica_crm_tracking_opt_out]</code>
					</p>
					<p>{ __( 'Suggested text for your privacy policy is in Settings, Privacy, under Policy Guide.', 'stedica-crm' ) }</p>
				</div>
			) }
			outside={ ( saved ) => <PageGroups postTypes={ saved.tracking_status.post_types } /> }
		/>
	);
}

function FieldEditor( { objectType, field, types, onClose } ) {
	const [ label, setLabel ] = useState( field?.label ?? '' );
	const [ type, setType ] = useState( field?.type ?? 'text' );
	const [ options, setOptions ] = useState( ( field?.options ?? [] ).map( ( o ) => o.label ).join( '\n' ) );
	const [ sensitive, setSensitive ] = useState( field?.is_sensitive ?? false );
	const [ error, setError ] = useState( null );
	const choice = type === 'select' || type === 'multiselect';

	async function save() {
		// Keep existing option values for options whose label did not change.
		const labels = options.split( '\n' ).map( ( l ) => l.trim() ).filter( Boolean );
		const payload = { label, is_sensitive: sensitive };
		if ( choice ) {
			payload.options = labels.map( ( l ) => field?.options?.find( ( o ) => o.label === l ) ?? { label: l } );
		}
		try {
			if ( field ) {
				await request( `/fields/${ field.id }`, { method: 'PATCH', data: payload } );
			} else {
				await post( '/fields', { ...payload, object_type: objectType, type } );
			}
			onClose( true );
		} catch ( rejection ) {
			setError( ( await normalizeError( rejection ) ).message );
		}
	}

	return (
		<Modal title={ field ? __( 'Edit field', 'stedica-crm' ) : __( 'Add field', 'stedica-crm' ) } onRequestClose={ () => onClose( false ) }>
			<div className="scrm-form">
				{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
				<TextControl label={ __( 'Name', 'stedica-crm' ) } value={ label } onChange={ setLabel } __next40pxDefaultSize __nextHasNoMarginBottom />
				<SelectControl
					label={ __( 'Type', 'stedica-crm' ) }
					value={ type }
					options={ Object.entries( types ).map( ( [ value, l ] ) => ( { value, label: l } ) ) }
					onChange={ setType }
					disabled={ !! field }
					help={ field ? __( 'A field\'s type cannot change once it holds values.', 'stedica-crm' ) : undefined }
					__next40pxDefaultSize
					__nextHasNoMarginBottom
				/>
				{ choice && (
					<TextareaControl label={ __( 'Options, one per line', 'stedica-crm' ) } value={ options } onChange={ setOptions } rows={ 5 } __nextHasNoMarginBottom />
				) }
				<CheckboxControl
					label={ __( 'Sensitive information', 'stedica-crm' ) }
					help={ __( 'Health, beliefs, finances and similar. The app’s exports always leave it out. Someone who manages CRM settings can include it from the command line.', 'stedica-crm' ) }
					checked={ sensitive }
					onChange={ setSensitive }
					__nextHasNoMarginBottom
				/>
				<div className="scrm-form__actions">
					<Button variant="tertiary" onClick={ () => onClose( false ) }>{ __( 'Cancel', 'stedica-crm' ) }</Button>
					<Button variant="primary" onClick={ save } disabled={ ! label.trim() || ( choice && ! options.trim() ) }>{ __( 'Save', 'stedica-crm' ) }</Button>
				</div>
			</div>
		</Modal>
	);
}

function Fields() {
	const [ objectType, setObjectType ] = useState( 'contact' );
	const resource = { contact: contactFieldsResource, company: companyFieldsResource, deal: dealFieldsResource }[ objectType ];
	const { fields, types } = resource.use();
	const [ editing, setEditing ] = useState( null );

	async function move( index, delta ) {
		// Rewrite every position that changes, so gaps or ties left by deletions never stick.
		const order = [ ...fields ];
		order.splice( index + delta, 0, order.splice( index, 1 )[ 0 ] );
		await Promise.all(
			order
				.map( ( field, position ) => ( field.position === position ? null : request( `/fields/${ field.id }`, { method: 'PATCH', data: { position } } ) ) )
				.filter( Boolean )
		);
		resource.refresh();
	}

	async function destroy( field ) {
		// eslint-disable-next-line no-alert
		if ( ! window.confirm( sprintf( /* translators: %s: field name. */ __( 'Delete “%s” and every value stored in it?', 'stedica-crm' ), field.label ) ) ) {
			return;
		}
		try {
			await request( `/fields/${ field.id }`, { method: 'DELETE' } );
			resource.refresh();
		} catch ( rejection ) {
			notify( ( await normalizeError( rejection ) ).message );
		}
	}

	return (
		<section className="scrm-card">
			<div className="scrm-card__head">
				<SelectControl
					label={ __( 'Fields for', 'stedica-crm' ) }
					value={ objectType }
					options={ [
						{ value: 'contact', label: __( 'Contacts', 'stedica-crm' ) },
						{ value: 'company', label: __( 'Companies', 'stedica-crm' ) },
						{ value: 'deal', label: __( 'Deals', 'stedica-crm' ) },
					] }
					onChange={ setObjectType }
					__next40pxDefaultSize
					__nextHasNoMarginBottom
				/>
				<Button variant="primary" icon={ plus } onClick={ () => setEditing( 'new' ) } __next40pxDefaultSize>
					{ __( 'Add field', 'stedica-crm' ) }
				</Button>
			</div>
			{ fields.length === 0 ? (
				<p className="scrm-empty">{ __( 'No custom fields yet. Add the information your business tracks, such as plan, budget or birthday.', 'stedica-crm' ) }</p>
			) : (
				<ul className="scrm-rows">
					{ fields.map( ( field, index ) => (
						<li key={ field.id } className="scrm-rows__row">
							<span className="scrm-rows__main">
								<strong>{ field.label }</strong>
								<span>
									{ types[ field.type ] ?? field.type }
									{ field.is_sensitive && ` · ${ __( 'Sensitive', 'stedica-crm' ) }` }
								</span>
							</span>
							<Button icon={ arrowUp } label={ __( 'Move up', 'stedica-crm' ) } onClick={ () => move( index, -1 ) } disabled={ index === 0 } />
							<Button icon={ arrowDown } label={ __( 'Move down', 'stedica-crm' ) } onClick={ () => move( index, 1 ) } disabled={ index === fields.length - 1 } />
							<Button icon={ pencil } label={ __( 'Edit', 'stedica-crm' ) } onClick={ () => setEditing( field ) } />
							<Button icon={ trash } label={ __( 'Delete', 'stedica-crm' ) } isDestructive onClick={ () => destroy( field ) } />
						</li>
					) ) }
				</ul>
			) }
			{ editing && (
				<FieldEditor
					objectType={ objectType }
					field={ editing === 'new' ? null : editing }
					types={ types }
					onClose={ ( changed ) => {
						setEditing( null );
						if ( changed ) {
							resource.refresh();
							notify( __( 'Field saved.', 'stedica-crm' ) );
						}
					} }
				/>
			) }
		</section>
	);
}

function Stages() {
	const live = useStages();
	const [ draft, setDraft ] = useState( null );
	const [ reassign, setReassign ] = useState( {} );
	const [ error, setError ] = useState( null );
	const rows = draft ?? live.map( ( s ) => ( { key: s.value, label: s.label, count: s.count ?? 0 } ) );
	const removed = live.filter( ( s ) => ! rows.some( ( r ) => r.key === s.value ) );
	const set = ( next ) => setDraft( next );

	async function save() {
		setError( null );
		try {
			await request( '/stages', { method: 'PUT', data: { stages: rows.map( ( r ) => ( r.key ? { key: r.key, label: r.label } : { label: r.label } ) ), reassign } } );
			await stagesResource.refresh();
			setDraft( null );
			setReassign( {} );
			notify( __( 'Stages saved.', 'stedica-crm' ) );
		} catch ( rejection ) {
			setError( ( await normalizeError( rejection ) ).message );
		}
	}

	return (
		<section className="scrm-card">
			{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
			<p className="scrm-hint">{ __( 'Stages describe where each contact is in your sales process. Rename, reorder, add or remove them.', 'stedica-crm' ) }</p>
			<ul className="scrm-rows">
				{ rows.map( ( row, index ) => (
					<li key={ row.key || `new-${ index }` } className="scrm-rows__row">
						<TextControl
							label={ __( 'Stage name', 'stedica-crm' ) }
							hideLabelFromVision
							value={ row.label }
							onChange={ ( label ) => set( rows.map( ( r, i ) => ( i === index ? { ...r, label } : r ) ) ) }
							__next40pxDefaultSize
							__nextHasNoMarginBottom
						/>
						<span className="scrm-rows__count">
							{ /* translators: %d: number of contacts. */ sprintf( _n( '%d contact', '%d contacts', row.count ?? 0, 'stedica-crm' ), row.count ?? 0 ) }
						</span>
						<Button icon={ arrowUp } label={ __( 'Move up', 'stedica-crm' ) } disabled={ index === 0 } onClick={ () => set( rows.map( ( r, i ) => ( i === index - 1 ? rows[ index ] : i === index ? rows[ index - 1 ] : r ) ) ) } />
						<Button icon={ arrowDown } label={ __( 'Move down', 'stedica-crm' ) } disabled={ index === rows.length - 1 } onClick={ () => set( rows.map( ( r, i ) => ( i === index + 1 ? rows[ index ] : i === index ? rows[ index + 1 ] : r ) ) ) } />
						<Button icon={ close } label={ __( 'Remove', 'stedica-crm' ) } disabled={ rows.length === 1 } onClick={ () => set( rows.filter( ( _, i ) => i !== index ) ) } />
					</li>
				) ) }
			</ul>
			<Button variant="secondary" icon={ plus } onClick={ () => set( [ ...rows, { key: '', label: '', count: 0 } ] ) }>
				{ __( 'Add stage', 'stedica-crm' ) }
			</Button>
			{ removed.length > 0 && (
				<div className="scrm-reassign">
					{ removed.map( ( stage ) => (
						<SelectControl
							key={ stage.value }
							label={ sprintf( /* translators: %s: stage name. */ __( 'Move the contacts in “%s” to', 'stedica-crm' ), stage.label ) }
							value={ reassign[ stage.value ] ?? '' }
							options={ [ { value: '', label: '—' }, ...rows.filter( ( r ) => r.key ).map( ( r ) => ( { value: r.key, label: r.label } ) ) ] }
							onChange={ ( target ) => setReassign( { ...reassign, [ stage.value ]: target } ) }
							__next40pxDefaultSize
							__nextHasNoMarginBottom
						/>
					) ) }
				</div>
			) }
			{ draft && (
				<div className="scrm-form__actions">
					<Button variant="tertiary" onClick={ () => ( setDraft( null ), setReassign( {} ) ) }>{ __( 'Cancel', 'stedica-crm' ) }</Button>
					<Button variant="primary" onClick={ save } disabled={ rows.some( ( r ) => ! r.label.trim() ) || removed.some( ( s ) => ! reassign[ s.value ] ) }>
						{ __( 'Save stages', 'stedica-crm' ) }
					</Button>
				</div>
			) }
		</section>
	);
}

function NamedItems( { title, resource, path, describe, extra } ) {
	const items = resource.use();
	const [ name, setName ] = useState( '' );

	async function act( promise, message ) {
		try {
			await promise;
			await resource.refresh();
			notify( message );
		} catch ( rejection ) {
			notify( ( await normalizeError( rejection ) ).message );
		}
	}

	return (
		<section className="scrm-card">
			<h2 className="scrm-card__title">{ title }</h2>
			<ul className="scrm-rows">
				{ items.map( ( item ) => (
					<li key={ item.id } className="scrm-rows__row">
						<span className="scrm-rows__main">
							<strong>{ item.name }</strong>
							<span>{ describe( item ) }</span>
							{ extra?.( item, act ) }
						</span>
						<Button
							icon={ pencil }
							label={ __( 'Rename', 'stedica-crm' ) }
							onClick={ () => {
								// eslint-disable-next-line no-alert
								const next = window.prompt( __( 'New name', 'stedica-crm' ), item.name );
								if ( next && next.trim() && next !== item.name ) {
									act( request( `${ path }/${ item.id }`, { method: 'PATCH', data: { name: next } } ), __( 'Renamed.', 'stedica-crm' ) );
								}
							} }
						/>
						<Button
							icon={ trash }
							isDestructive
							label={ __( 'Delete', 'stedica-crm' ) }
							onClick={ () => {
								// eslint-disable-next-line no-alert
								if ( window.confirm( sprintf( /* translators: %s: name. */ __( 'Delete “%s”? Contacts stay; only this label goes.', 'stedica-crm' ), item.name ) ) ) {
									act( request( `${ path }/${ item.id }`, { method: 'DELETE' } ), __( 'Deleted.', 'stedica-crm' ) );
								}
							} }
						/>
					</li>
				) ) }
			</ul>
			<div className="scrm-inline-add">
				<TextControl label={ __( 'New name', 'stedica-crm' ) } hideLabelFromVision placeholder={ __( 'New name', 'stedica-crm' ) } value={ name } onChange={ setName } __next40pxDefaultSize __nextHasNoMarginBottom />
				<Button
					variant="secondary"
					icon={ plus }
					disabled={ ! name.trim() }
					onClick={ () => {
						act( post( path, { name } ), __( 'Added.', 'stedica-crm' ) );
						setName( '' );
					} }
					__next40pxDefaultSize
				>
					{ __( 'Add', 'stedica-crm' ) }
				</Button>
			</div>
		</section>
	);
}

/**
 * The groups of the Settings menu.
 *
 * @return {Object[]} Groups: { id, title }.
 */
const GROUPS = () => [
	{ id: 'workspace', title: __( 'Workspace', 'stedica-crm' ) },
	{ id: 'contacts', title: __( 'Contacts', 'stedica-crm' ) },
	{ id: 'sales', title: __( 'Sales', 'stedica-crm' ) },
	{ id: 'email', title: __( 'Email', 'stedica-crm' ) },
	{ id: 'connect', title: __( 'Connect', 'stedica-crm' ) },
	{ id: 'more', title: __( 'More', 'stedica-crm' ) },
];

/**
 * The built-in sections, in menu order.
 *
 * @return {Object[]} Sections: { name, group, title, description }.
 */
const SECTIONS = () => [
	{ name: 'general', group: 'workspace', title: __( 'General', 'stedica-crm' ), description: __( 'The app address, who sees which records, and how long the activity log is kept.', 'stedica-crm' ) },
	{ name: 'companydata', group: 'workspace', title: __( 'Company data', 'stedica-crm' ), description: __( 'Company logos, lookups in public company registers, and whether email domains take mail.', 'stedica-crm' ) },
	{ name: 'tracking', group: 'workspace', title: __( 'Tracking & privacy', 'stedica-crm' ), description: __( 'Whether page visits are tracked, how long they are kept, and how pages are grouped.', 'stedica-crm' ) },
	{ name: 'fields', group: 'contacts', title: __( 'Custom fields', 'stedica-crm' ), description: __( 'Extra fields for contacts, companies and deals.', 'stedica-crm' ) },
	{ name: 'stages', group: 'contacts', title: __( 'Lifecycle stages', 'stedica-crm' ), description: __( 'The stages that show where each contact is in your sales process.', 'stedica-crm' ) },
	{ name: 'labels', group: 'contacts', title: __( 'Tags & lists', 'stedica-crm' ), description: __( 'Tags to group contacts, and the lists people subscribe to.', 'stedica-crm' ) },
	{ name: 'pipelines', group: 'sales', title: __( 'Pipelines', 'stedica-crm' ), description: __( 'Your deal pipelines, their stages and the win probability of each stage.', 'stedica-crm' ) },
	{ name: 'products', group: 'sales', title: __( 'Products', 'stedica-crm' ), description: __( 'The products and services you add to deals, quotes and invoices.', 'stedica-crm' ) },
	{ name: 'documents', group: 'sales', title: __( 'Quotes and invoices', 'stedica-crm' ), description: __( 'Your business details and logo, and the notes and terms on new quotes and invoices.', 'stedica-crm' ) },
	{ name: 'email', group: 'email', title: __( 'Email', 'stedica-crm' ), description: __( 'Who your emails come from and the service that sends them.', 'stedica-crm' ) },
	{ name: 'mailboxes', group: 'email', title: __( 'Mailboxes', 'stedica-crm' ), description: __( 'Inboxes the CRM reads, so replies are logged on each contact.', 'stedica-crm' ) },
	{ name: 'integrations', group: 'connect', title: __( 'Integrations', 'stedica-crm' ), description: __( 'Plugins that share contacts and orders with the CRM, and abilities for AI assistants.', 'stedica-crm' ) },
];

/**
 * The address of a section.
 *
 * @param {string} name Section name.
 * @return {string} Hash.
 */
const sectionHref = ( name ) => ( 'general' === name ? '#/settings' : `#/settings/${ name }` );

/**
 * The content of a built-in section.
 *
 * @param {string} name Section name.
 * @return {Element} Content.
 */
function sectionContent( name ) {
	return ( {
		general: <General />,
		email: <EmailSettings />,
		mailboxes: <MailboxesSettings />,
		integrations: <IntegrationsSettings />,
		companydata: <CompanyData />,
		tracking: <Tracking />,
		fields: <Fields />,
		stages: <Stages />,
		pipelines: <PipelinesSettings />,
		products: <ProductsSettings />,
		documents: <DocumentSettings />,
		labels: (
			<div className="scrm-two">
				<NamedItems
					title={ __( 'Tags', 'stedica-crm' ) }
					resource={ tagsResource }
					path="/tags"
					describe={ ( t ) => /* translators: %d: number of contacts. */ sprintf( _n( '%d contact', '%d contacts', t.count, 'stedica-crm' ), t.count ) }
				/>
				<NamedItems
					title={ __( 'Lists', 'stedica-crm' ) }
					resource={ listsResource }
					path="/lists"
					describe={ ( l ) =>
						l.pending > 0
							? /* translators: 1: subscribed count, 2: unsubscribed count, 3: count waiting to confirm by email. */ sprintf( __( '%1$d subscribed · %2$d unsubscribed · %3$d waiting for confirmation', 'stedica-crm' ), l.subscribed, l.unsubscribed, l.pending )
							: /* translators: 1: subscribed count, 2: unsubscribed count. */ sprintf( __( '%1$d subscribed · %2$d unsubscribed', 'stedica-crm' ), l.subscribed, l.unsubscribed )
					}
					extra={ ( l, act ) => (
						<CheckboxControl
							label={ __( 'On the preferences page', 'stedica-crm' ) }
							help={ __( 'Anyone who gets your emails can join it there.', 'stedica-crm' ) }
							checked={ !! l.is_public }
							onChange={ ( is_public ) => act( request( `/lists/${ l.id }`, { method: 'PATCH', data: { is_public } } ), is_public ? __( 'The list shows on the preferences page.', 'stedica-crm' ) : __( 'The list is hidden from the preferences page.', 'stedica-crm' ) ) }
							__nextHasNoMarginBottom
						/>
					) }
				/>
			</div>
		),
	} )[ name ];
}

export default function SettingsScreen( { rest } ) {
	const isPhone = useIsPhone();
	settingsTabs.useRevision();
	const extra = settingsTabs.all();
	const groups = GROUPS();
	const groupIds = groups.map( ( g ) => g.id );
	const sections = [ ...SECTIONS(), ...extra.map( ( tab ) => ( { name: tab.id, title: tab.title, description: tab.description, group: groupIds.includes( tab.group ) ? tab.group : 'more' } ) ) ];
	// Each section has its own address (#/settings/pipelines), so links and the back button open it.
	const active = sections.find( ( s ) => s.name === rest[ 0 ] ) || sections[ 0 ];
	const grouped = groups.map( ( g ) => ( { ...g, items: sections.filter( ( s ) => s.group === g.id ) } ) ).filter( ( g ) => g.items.length );
	const headingRef = useRef( null );
	const shown = useRef( active.name );

	// A new section moves the focus to its heading, as a new page would.
	useEffect( () => {
		if ( shown.current !== active.name ) {
			shown.current = active.name;
			headingRef.current?.focus();
		}
	}, [ active.name ] );

	const added = extra.find( ( t ) => t.id === active.name );
	const Tab = added?.component;

	return (
		<div className="scrm-settings-layout">
			{ isPhone ? (
				<SelectControl
					className="scrm-settings-picker"
					label={ __( 'Settings section', 'stedica-crm' ) }
					value={ active.name }
					onChange={ ( name ) => navigate( 'general' === name ? '/settings' : `/settings/${ name }` ) }
					__next40pxDefaultSize
					__nextHasNoMarginBottom
				>
					{ grouped.map( ( g ) => (
						<optgroup key={ g.id } label={ g.title }>
							{ g.items.map( ( s ) => (
								<option key={ s.name } value={ s.name }>
									{ s.title }
								</option>
							) ) }
						</optgroup>
					) ) }
				</SelectControl>
			) : (
				<nav className="scrm-settings-nav" aria-label={ __( 'Settings sections', 'stedica-crm' ) }>
					{ grouped.map( ( g ) => (
						<div key={ g.id } className="scrm-settings-nav__group">
							<p className="scrm-settings-nav__heading" id={ `scrm-settings-group-${ g.id }` }>
								{ g.title }
							</p>
							<ul aria-labelledby={ `scrm-settings-group-${ g.id }` }>
								{ g.items.map( ( s ) => (
									<li key={ s.name }>
										<a href={ sectionHref( s.name ) } className={ s.name === active.name ? 'is-active' : undefined } aria-current={ s.name === active.name ? 'page' : undefined }>
											{ s.title }
										</a>
									</li>
								) ) }
							</ul>
						</div>
					) ) }
				</nav>
			) }
			<section className="scrm-settings-panel" aria-labelledby="scrm-settings-title">
				<header className="scrm-settings-panel__header">
					<h2 id="scrm-settings-title" className="scrm-settings-panel__title" ref={ headingRef } tabIndex={ -1 }>
						{ active.title }
					</h2>
					{ active.description && <p className="scrm-settings-panel__description">{ active.description }</p> }
				</header>
				<div className="scrm-settings-panel__body" key={ active.name }>
					{ Tab ? (
						<ExtensionBoundary name={ added.id }>
							<Tab />
						</ExtensionBoundary>
					) : (
						sectionContent( active.name )
					) }
				</div>
			</section>
		</div>
	);
}
