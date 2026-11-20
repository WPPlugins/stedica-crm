/**
 * Forms: the CRM's own lead forms (built here, shown with a block or shortcode) and forms
 * from other form plugins, each off until connected and mapped. /forms/12 edits one.
 */
import { Button, CheckboxControl, Notice, SelectControl, Spinner, TabPanel, TextareaControl, TextControl, ToggleControl, VisuallyHidden } from '@wordpress/components';
import { dateI18n, getSettings } from '@wordpress/date';
import { useCallback, useEffect, useMemo, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { arrowDown, arrowUp, chevronLeft, close, inbox, plus, postComments, scheduled } from '@wordpress/icons';

import { create, get, list, normalizeError, post, remove, request, update } from '../api';
import { TagPicker } from '../components/pickers';
import Kpis from '../components/kpi';
import { consentPurposes } from '../consent';
import { ExtensionBoundary, formFieldTypes, formTemplates } from '../extensions';
import { can } from '../data';
import { notify } from '../notices';
import { listsResource, useOwnerOptions, useStages } from '../resources';
import { navigate } from '../router';
import { listSeparator, timeAgo } from '../i18n';
import { formatNumber } from '../money';

const FIELD_TYPES = () => [
	{ value: 'text', label: __( 'Text', 'stedica-crm' ) },
	{ value: 'email', label: __( 'Email', 'stedica-crm' ) },
	{ value: 'phone', label: __( 'Phone', 'stedica-crm' ) },
	{ value: 'textarea', label: __( 'Paragraph', 'stedica-crm' ) },
	{ value: 'select', label: __( 'Choice', 'stedica-crm' ) },
	{ value: 'checkbox', label: __( 'Checkbox', 'stedica-crm' ) },
];

/**
 * The type choices for one field: the form's own, the ones extensions add, and the field's
 * current type when no extension provides it any more.
 *
 * @param {string} current The field's type.
 * @return {Array} Options.
 */
const typeOptions = ( current ) => {
	const options = [ ...FIELD_TYPES(), ...formFieldTypes.all().map( ( type ) => ( { value: type.id, label: type.label } ) ) ];
	if ( current && ! options.some( ( option ) => option.value === current ) ) {
		/* translators: %s: a field type's internal name. */
		options.push( { value: current, label: sprintf( __( '%s (not available)', 'stedica-crm' ), current ) } );
	}
	return options;
};

const newForm = () => ( {
	id: 0,
	name: '',
	provider: 'builtin',
	enabled: true,
	fields: [
		{ key: 'email', label: __( 'Email', 'stedica-crm' ), type: 'email', required: true, target: 'email', options: [] },
		{ key: 'first_name', label: __( 'First name', 'stedica-crm' ), type: 'text', required: false, target: 'first_name', options: [] },
	],
	settings: {
		submit_label: '',
		success_message: '',
		redirect_url: '',
		tag_ids: [],
		list_id: 0,
		lifecycle_stage: '',
		owner_id: 0,
		consent: { purpose: '', wording: '', required: false },
	},
} );

/**
 * A field key from its label, unique within the form.
 *
 * @param {string}   label Label.
 * @param {string[]} taken Keys already used.
 * @return {string} Key.
 */
function keyFor( label, taken ) {
	const base =
		label
			.toLowerCase()
			.normalize( 'NFD' )
			.replace( /[̀-ͯ]/g, '' )
			.replace( /[^a-z0-9]+/g, '_' )
			.replace( /^_+|_+$/g, '' )
			.slice( 0, 40 ) || 'field';
	let key = base;
	for ( let n = 2; taken.includes( key ); n++ ) {
		key = `${ base }_${ n }`;
	}
	return key;
}

const when = ( iso ) => ( iso ? dateI18n( getSettings().formats.datetime, iso ) : '' );

function FormRow( { form, onToggle } ) {
	return (
		<li className="scrm-rows__row">
			<span className="scrm-rows__main">
				<a href={ `#/forms/${ form.id }` }>
					<strong>{ form.name }</strong>
				</a>
				<span>
					{ [
						/* translators: %d: number of form submissions. */
						sprintf( _n( '%d entry', '%d entries', form.submissions, 'stedica-crm' ), form.submissions ),
						/* translators: %s: time since the latest submission, e.g. "2 hours ago" or "last week". */
						form.last_submission_at ? sprintf( __( 'latest: %s', 'stedica-crm' ), timeAgo( form.last_submission_at ) ) : '',
					]
						.filter( Boolean )
						.join( ' · ' ) }
				</span>
			</span>
			<ToggleControl
				label={
					<>
						<VisuallyHidden>{ form.name }: </VisuallyHidden>
						{ form.enabled ? __( 'On', 'stedica-crm' ) : __( 'Off', 'stedica-crm' ) }
					</>
				}
				checked={ form.enabled }
				onChange={ ( enabled ) => onToggle( form, enabled ) }
				__nextHasNoMarginBottom
			/>
		</li>
	);
}

function FormsOverview() {
	const [ forms, setForms ] = useState( null );
	const [ providers, setProviders ] = useState( [] );
	const [ error, setError ] = useState( null );
	const [ connecting, setConnecting ] = useState( '' );
	const [ find, setFind ] = useState( '' );
	formTemplates.useRevision();
	const templates = formTemplates.all();

	const load = useCallback(
		() =>
			Promise.all( [ list( 'forms', { per_page: 100, orderby: 'name', order: 'asc' } ), request( '/forms/providers' ) ] )
				.then( ( [ page, plugins ] ) => {
					setForms( page.items );
					setProviders( plugins );
				} )
				.catch( async ( rejection ) => setError( ( await normalizeError( rejection ) ).message ) ),
		[]
	);
	useEffect( () => {
		load();
	}, [ load ] );

	async function toggle( form, enabled ) {
		try {
			await update( 'forms', form.id, { enabled, version: form.version } );
			notify( enabled ? __( 'Form turned on.', 'stedica-crm' ) : __( 'Form turned off.', 'stedica-crm' ) );
		} catch ( rejection ) {
			notify( ( await normalizeError( rejection ) ).message );
		}
		load();
	}

	async function connect( provider, form ) {
		setConnecting( `${ provider }:${ form.id }` );
		try {
			const created = await post( '/forms/connect', { provider, provider_form: String( form.id ) } );
			navigate( `/forms/${ created.id }` );
		} catch ( rejection ) {
			notify( ( await normalizeError( rejection ) ).message );
			setConnecting( '' );
		}
	}

	if ( error ) {
		return <p role="alert">{ error }</p>;
	}
	if ( forms === null ) {
		return <Spinner />;
	}
	const builtin = forms.filter( ( form ) => form.provider === 'builtin' );
	const needle = find.trim().toLocaleLowerCase();
	const shown = needle ? builtin.filter( ( form ) => form.name.toLocaleLowerCase().includes( needle ) ) : builtin;
	const entries = forms.reduce( ( sum, form ) => sum + ( Number( form.submissions ) || 0 ), 0 );
	const latest = forms.map( ( form ) => form.last_submission_at ).filter( Boolean ).sort().pop();
	const on = forms.filter( ( form ) => form.enabled ).length;
	const byId = Object.fromEntries( forms.map( ( form ) => [ form.id, form ] ) );
	const active = providers.filter( ( provider ) => provider.active || provider.forms.length );
	const missing = providers.filter( ( provider ) => ! provider.active && ! provider.forms.length );

	return (
		<div className="scrm-forms">
			{ forms.length > 0 && (
				<Kpis
					label={ __( 'Form figures', 'stedica-crm' ) }
					tiles={ [
						{ key: 'on', label: __( 'Forms on', 'stedica-crm' ), value: formatNumber( on ), note: /* translators: %d: number of forms. */ sprintf( _n( 'Of %d form', 'Of %d forms', forms.length, 'stedica-crm' ), forms.length ), icon: inbox, tone: 'blue' },
						{ key: 'entries', label: __( 'Entries', 'stedica-crm' ), value: formatNumber( entries ), note: __( 'Across all forms', 'stedica-crm' ), icon: postComments, tone: 'green' },
						{ key: 'latest', label: __( 'Latest entry', 'stedica-crm' ), value: latest ? timeAgo( latest ) : '—', note: latest ? when( latest ) : __( 'No entries yet.', 'stedica-crm' ), icon: scheduled, tone: 'purple' },
					] }
				/>
			) }
			<section className="scrm-card">
				<div className="scrm-card__head">
					<h2 className="scrm-card__title">{ __( 'Your forms', 'stedica-crm' ) }</h2>
					<div className="scrm-card__actions">
						{ templates.map( ( template ) => (
							<Button key={ template.id } variant="secondary" href={ template.href } __next40pxDefaultSize>
								{ template.label }
							</Button>
						) ) }
						<Button variant="primary" icon={ plus } href="#/forms/new" __next40pxDefaultSize>
							{ __( 'New form', 'stedica-crm' ) }
						</Button>
					</div>
				</div>
				{ builtin.length > 8 && (
					<TextControl
						className="scrm-forms__find"
						label={ __( 'Find a form', 'stedica-crm' ) }
						hideLabelFromVision
						placeholder={ __( 'Find a form', 'stedica-crm' ) }
						type="search"
						value={ find }
						onChange={ setFind }
						__next40pxDefaultSize
						__nextHasNoMarginBottom
					/>
				) }
				{ builtin.length === 0 && <p className="scrm-empty">{ __( 'No forms yet. Create a sign-up or contact form and add it to any page with the Stedica CRM form block.', 'stedica-crm' ) }</p> }
				{ builtin.length > 0 && shown.length === 0 && <p className="scrm-empty">{ __( 'No forms match.', 'stedica-crm' ) }</p> }
				{ shown.length > 0 && (
					<ul className="scrm-rows">
						{ shown.map( ( form ) => (
							<FormRow key={ form.id } form={ form } onToggle={ toggle } />
						) ) }
					</ul>
				) }
			</section>

			<section className="scrm-card">
				<h2 className="scrm-card__title">{ __( 'Forms from other plugins', 'stedica-crm' ) }</h2>
				<p className="scrm-hint">{ __( 'Nothing is saved from another plugin’s form until you connect it, choose where each field goes and turn it on.', 'stedica-crm' ) }</p>
				{ active.map( ( provider ) => (
					<div key={ provider.key } className="scrm-forms__provider">
						<h3 className="scrm-forms__provider-name">{ provider.label }</h3>
						{ provider.forms.length === 0 ? (
							<p className="scrm-empty">{ __( 'No forms found yet. They appear here once created, or after their first submission.', 'stedica-crm' ) }</p>
						) : (
							<ul className="scrm-rows">
								{ provider.forms.map( ( form ) =>
									form.connected_id && byId[ form.connected_id ] ? (
										<FormRow key={ form.id } form={ byId[ form.connected_id ] } onToggle={ toggle } />
									) : (
										<li key={ form.id } className="scrm-rows__row">
											<span className="scrm-rows__main">
												<strong>{ form.name || `#${ form.id }` }</strong>
												<span>{ __( 'Not connected', 'stedica-crm' ) }</span>
											</span>
											<Button variant="secondary" onClick={ () => connect( provider.key, form ) } isBusy={ connecting === `${ provider.key }:${ form.id }` } disabled={ !! connecting } __next40pxDefaultSize>
												{ __( 'Connect', 'stedica-crm' ) }
											</Button>
										</li>
									)
								) }
							</ul>
						) }
					</div>
				) ) }
				{ missing.length > 0 && (
					<p className="scrm-hint">
						{ /* translators: %s: comma-separated list of form plugin names. */ sprintf( __( 'Also works with: %s.', 'stedica-crm' ), missing.map( ( provider ) => provider.label ).join( listSeparator() ) ) }
					</p>
				) }
			</section>
		</div>
	);
}

function FieldsEditor( { form, targets, onChange } ) {
	formFieldTypes.useRevision();
	const builtin = form.provider === 'builtin';
	const fields = form.fields;
	const set = ( index, changes ) => onChange( fields.map( ( field, i ) => ( i === index ? { ...field, ...changes } : field ) ) );
	const move = ( index, delta ) => {
		const next = [ ...fields ];
		next.splice( index + delta, 0, next.splice( index, 1 )[ 0 ] );
		onChange( next );
	};
	const used = fields.map( ( field ) => field.target ).filter( ( target ) => target !== 'none' );
	// Built-in forms draw their own consent checkbox from the Consent settings.
	const targetOptions = ( current ) =>
		targets.filter( ( target ) => ( ! builtin || target.value !== 'consent' ) && ( target.value === 'none' || target.value === current || ! used.includes( target.value ) ) );

	return (
		<section className="scrm-card">
			<h2 className="scrm-card__title">{ builtin ? __( 'Fields', 'stedica-crm' ) : __( 'Where each field goes', 'stedica-crm' ) }</h2>
			{ ! builtin && <p className="scrm-hint">{ __( 'Suggested from the field names and types. Fields set to “Do not save” are left out of the CRM.', 'stedica-crm' ) }</p> }
			{ fields.length === 0 && <p className="scrm-empty">{ __( 'This form has no fields the CRM can read yet. Send it once, then reconnect.', 'stedica-crm' ) }</p> }
			<ul className="scrm-form-fields">
				{ fields.map( ( field, index ) => (
					<li key={ field.key } className="scrm-form-fields__row">
						{ builtin ? (
							<>
								<div className="scrm-form__grid">
									<TextControl label={ __( 'Label', 'stedica-crm' ) } value={ field.label } onChange={ ( label ) => set( index, { label } ) } __next40pxDefaultSize __nextHasNoMarginBottom />
									<SelectControl
										label={ __( 'Type', 'stedica-crm' ) }
										value={ field.type }
										options={ typeOptions( field.type ) }
										onChange={ ( type ) => {
											const extra = formFieldTypes.all().find( ( item ) => item.id === type );
											set( index, extra ? { type, config: { ...( extra.defaults || {} ) }, ...( extra.target ? { target: extra.target } : {} ) } : { type, config: undefined } );
										} }
										__next40pxDefaultSize
										__nextHasNoMarginBottom
									/>
									<SelectControl label={ __( 'Save to', 'stedica-crm' ) } value={ field.target } options={ targetOptions( field.target ) } onChange={ ( target ) => set( index, { target } ) } __next40pxDefaultSize __nextHasNoMarginBottom />
									<CheckboxControl label={ __( 'Required', 'stedica-crm' ) } checked={ field.required } onChange={ ( required ) => set( index, { required } ) } __nextHasNoMarginBottom />
								</div>
								<FieldTypeSettings field={ field } onChange={ ( config ) => set( index, { config } ) } />
								{ field.type === 'select' && (
									<TextareaControl
										label={ __( 'Options, one per line', 'stedica-crm' ) }
										value={ ( field.options || [] ).join( '\n' ) }
										onChange={ ( text ) => set( index, { options: text.split( '\n' ) } ) }
										rows={ 3 }
										__nextHasNoMarginBottom
									/>
								) }
								<div className="scrm-form-fields__tools">
									<Button icon={ arrowUp } label={ __( 'Move up', 'stedica-crm' ) } onClick={ () => move( index, -1 ) } disabled={ index === 0 } />
									<Button icon={ arrowDown } label={ __( 'Move down', 'stedica-crm' ) } onClick={ () => move( index, 1 ) } disabled={ index === fields.length - 1 } />
									<Button icon={ close } label={ __( 'Remove field', 'stedica-crm' ) } onClick={ () => onChange( fields.filter( ( _, i ) => i !== index ) ) } />
								</div>
							</>
						) : (
							<div className="scrm-mapping__row">
								<span className="scrm-mapping__column">
									<strong>{ field.label || field.key }</strong>
									<span>{ field.key }</span>
								</span>
								<SelectControl
									label={ __( 'Save to', 'stedica-crm' ) }
									hideLabelFromVision
									value={ field.target }
									options={ targetOptions( field.target ) }
									onChange={ ( target ) => set( index, { target } ) }
									__next40pxDefaultSize
									__nextHasNoMarginBottom
								/>
							</div>
						) }
					</li>
				) ) }
			</ul>
			{ builtin && (
				<Button
					variant="secondary"
					icon={ plus }
					onClick={ () => {
						const label = __( 'New field', 'stedica-crm' );
						onChange( [ ...fields, { key: keyFor( label, fields.map( ( f ) => f.key ) ), label, type: 'text', required: false, target: 'none', options: [] } ] );
					} }
				>
					{ __( 'Add field', 'stedica-crm' ) }
				</Button>
			) }
		</section>
	);
}

function ConsentEditor( { form, onChange } ) {
	const builtin = form.provider === 'builtin';
	const consent = form.settings.consent;
	const set = ( changes ) => onChange( { ...consent, ...changes } );
	return (
		<section className="scrm-card">
			<h2 className="scrm-card__title">{ __( 'Consent', 'stedica-crm' ) }</h2>
			<div className="scrm-form">
				<SelectControl
					label={ __( 'Ask for consent to', 'stedica-crm' ) }
					value={ consent.purpose }
					options={ [ { value: '', label: __( 'Do not ask', 'stedica-crm' ) }, ...Object.entries( consentPurposes() ).map( ( [ value, label ] ) => ( { value, label } ) ) ] }
					onChange={ ( purpose ) =>
						set( {
							purpose,
							wording: consent.wording || ( purpose === 'email' ? __( 'Yes, send me emails with news and offers. I can unsubscribe at any time.', 'stedica-crm' ) : '' ),
						} )
					}
					__next40pxDefaultSize
					__nextHasNoMarginBottom
				/>
				{ consent.purpose && (
					<>
						<TextareaControl
							label={ __( 'Consent statement', 'stedica-crm' ) }
							help={ __( 'Shown next to the checkbox. The exact text is stored with every consent, as proof of what people agreed to.', 'stedica-crm' ) }
							value={ consent.wording }
							onChange={ ( wording ) => set( { wording } ) }
							rows={ 3 }
							__nextHasNoMarginBottom
						/>
						{ builtin ? (
							<CheckboxControl
								label={ __( 'People must tick it to send the form', 'stedica-crm' ) }
								help={ __( 'Leave this off for a newsletter box on a contact form: consent should not be a condition of getting in touch.', 'stedica-crm' ) }
								checked={ consent.required }
								onChange={ ( required ) => set( { required } ) }
								__nextHasNoMarginBottom
							/>
						) : (
							<p className="scrm-hint">{ __( 'Set the form’s consent checkbox to “Consent checkbox” under Where each field goes, and use the same statement here as on the form.', 'stedica-crm' ) }</p>
						) }
					</>
				) }
			</div>
		</section>
	);
}

function ActionsEditor( { form, onChange } ) {
	const stages = useStages();
	const owners = useOwnerOptions( __( 'Unassigned', 'stedica-crm' ) );
	const lists = listsResource.use();
	const settings = form.settings;
	const emailConsent = settings.consent.purpose === 'email';
	return (
		<section className="scrm-card">
			<h2 className="scrm-card__title">{ __( 'When someone sends it', 'stedica-crm' ) }</h2>
			<div className="scrm-form">
				<p className="scrm-hint">{ __( 'A new email address creates a contact. For an existing contact, only empty fields are filled in; nothing they already have is overwritten.', 'stedica-crm' ) }</p>
				<TagPicker label={ __( 'Add tags', 'stedica-crm' ) } value={ settings.tag_ids } onChange={ ( tagIds ) => onChange( { tag_ids: tagIds } ) } />
				<SelectControl
					label={ __( 'Add to list', 'stedica-crm' ) }
					value={ String( settings.list_id ) }
					options={ [ { value: '0', label: __( 'No list', 'stedica-crm' ) }, ...lists.map( ( l ) => ( { value: String( l.id ), label: l.name } ) ) ] }
					onChange={ ( value ) => onChange( { list_id: Number( value ) } ) }
					disabled={ ! emailConsent }
					help={ emailConsent ? __( 'Only people who tick the consent box are added. Anyone who unsubscribed stays unsubscribed.', 'stedica-crm' ) : __( 'Ask for consent to email marketing first.', 'stedica-crm' ) }
					__next40pxDefaultSize
					__nextHasNoMarginBottom
				/>
				<div className="scrm-form__row">
					<SelectControl
						label={ __( 'Stage for new contacts', 'stedica-crm' ) }
						value={ settings.lifecycle_stage }
						options={ [ { value: '', label: __( 'The default stage', 'stedica-crm' ) }, ...stages ] }
						onChange={ ( stage ) => onChange( { lifecycle_stage: stage } ) }
						__next40pxDefaultSize
						__nextHasNoMarginBottom
					/>
					<SelectControl
						label={ __( 'Owner for new contacts', 'stedica-crm' ) }
						value={ String( settings.owner_id ) }
						options={ owners.map( ( o ) => ( { value: String( o.value ), label: o.label } ) ) }
						onChange={ ( value ) => onChange( { owner_id: Number( value ) } ) }
						__next40pxDefaultSize
						__nextHasNoMarginBottom
					/>
				</div>
			</div>
		</section>
	);
}

function ConfirmationEditor( { settings, onChange } ) {
	return (
		<section className="scrm-card">
			<h2 className="scrm-card__title">{ __( 'Button and confirmation', 'stedica-crm' ) }</h2>
			<div className="scrm-form">
				<TextControl label={ __( 'Button label', 'stedica-crm' ) } placeholder={ __( 'Send', 'stedica-crm' ) } value={ settings.submit_label } onChange={ ( value ) => onChange( { submit_label: value } ) } __next40pxDefaultSize __nextHasNoMarginBottom />
				<TextControl
					label={ __( 'Thank-you message', 'stedica-crm' ) }
					placeholder={ __( 'Thank you! We received your details.', 'stedica-crm' ) }
					value={ settings.success_message }
					onChange={ ( value ) => onChange( { success_message: value } ) }
					__next40pxDefaultSize
					__nextHasNoMarginBottom
				/>
				<TextControl
					label={ __( 'Or send people to this page', 'stedica-crm' ) }
					type="url"
					placeholder="https://"
					value={ settings.redirect_url }
					onChange={ ( value ) => onChange( { redirect_url: value } ) }
					__next40pxDefaultSize
					__nextHasNoMarginBottom
				/>
			</div>
		</section>
	);
}

function Embed( { form } ) {
	return (
		<section className="scrm-card">
			<h2 className="scrm-card__title">{ __( 'Add it to your site', 'stedica-crm' ) }</h2>
			<p>{ __( 'In the block editor, add the “Stedica CRM form” block and choose this form. It can show inline, open from a button, or slide in after a delay.', 'stedica-crm' ) }</p>
			<p>{ __( 'Anywhere else, use a shortcode:', 'stedica-crm' ) }</p>
			<ul className="scrm-codes">
				<li>
					<code>{ `[stedica_crm_form id="${ form.id }"]` }</code>
				</li>
				<li>
					<code>{ `[stedica_crm_form id="${ form.id }" display="modal" button="${ __( 'Get in touch', 'stedica-crm' ) }"]` }</code>
				</li>
				<li>
					<code>{ `[stedica_crm_form id="${ form.id }" display="slide-in" delay="15"]` }</code>
				</li>
			</ul>
			<p className="scrm-hint">{ __( 'The form’s script loads only on pages that show it. Spam is filtered with a hidden field, a minimum time on the page and a limit per visitor, without a captcha.', 'stedica-crm' ) }</p>
		</section>
	);
}

function Entries( { form } ) {
	const [ entries, setEntries ] = useState( null );
	useEffect( () => {
		request( `/forms/${ form.id }/entries` )
			.then( setEntries )
			.catch( () => setEntries( [] ) );
	}, [ form.id ] );
	if ( entries === null ) {
		return <Spinner />;
	}
	const outcome = ( entry ) =>
		( {
			accepted: __( 'Saved', 'stedica-crm' ),
			rejected: __( 'Not saved: no email or name', 'stedica-crm' ),
			/* translators: %s: error message. */
			error: sprintf( __( 'Not saved: %s', 'stedica-crm' ), entry.message ),
		} )[ entry.outcome ] ?? entry.outcome;
	return (
		<section className="scrm-card">
			<h2 className="scrm-card__title">{ __( 'Latest entries', 'stedica-crm' ) }</h2>
			{ entries.length === 0 ? (
				<p className="scrm-empty">{ __( 'No entries yet.', 'stedica-crm' ) }</p>
			) : (
				<ul className="scrm-ledger">
					{ entries.map( ( entry ) => (
						<li key={ entry.id } className="scrm-ledger__row">
							<strong>
								{ when( entry.created_at ) } · { outcome( entry ) }
							</strong>
							<span>
								{ entry.contact_id ? <a href={ `#/contacts/${ entry.contact_id }` }>{ Object.values( entry.data ).find( Boolean ) || __( 'Open the contact', 'stedica-crm' ) }</a> : Object.values( entry.data ).find( Boolean ) }
							</span>
							<details>
								<summary>{ __( 'What they sent', 'stedica-crm' ) }</summary>
								<dl className="scrm-details">
									{ Object.entries( entry.data ).map( ( [ label, value ] ) => (
										<div key={ label } className="scrm-details__row">
											<dt>{ label }</dt>
											<dd>{ value || '—' }</dd>
										</div>
									) ) }
								</dl>
								{ entry.page_url && <span className="scrm-muted">{ entry.page_url }</span> }
							</details>
						</li>
					) ) }
				</ul>
			) }
		</section>
	);
}

/**
 * The settings component an extension gives its field type, if any.
 *
 * @param {Object}   props          Props.
 * @param {Object}   props.field    Field.
 * @param {Function} props.onChange Receives the new config.
 * @return {Element|null} The settings.
 */
function FieldTypeSettings( { field, onChange } ) {
	formFieldTypes.useRevision();
	const type = formFieldTypes.all().find( ( item ) => item.id === field.type );
	if ( ! type?.settings ) {
		return null;
	}
	const Settings = type.settings;
	return (
		<ExtensionBoundary name={ type.id }>
			<Settings field={ field } onChange={ onChange } />
		</ExtensionBoundary>
	);
}

function FormEditor( { id } ) {
	const [ form, setForm ] = useState( id ? null : newForm() );
	const [ targets, setTargets ] = useState( [] );
	const [ error, setError ] = useState( null );
	const [ saving, setSaving ] = useState( false );
	const [ dirty, setDirty ] = useState( false );

	useEffect( () => {
		request( '/forms/targets' )
			.then( setTargets )
			.catch( () => {} );
		if ( id ) {
			get( 'forms', id )
				.then( setForm )
				.catch( async ( rejection ) => setError( ( await normalizeError( rejection ) ).message ) );
		}
	}, [ id ] );

	const change = useCallback( ( changes ) => {
		setForm( ( previous ) => ( { ...previous, ...changes } ) );
		setDirty( true );
	}, [] );
	const changeSettings = useCallback( ( changes ) => {
		setForm( ( previous ) => ( { ...previous, settings: { ...previous.settings, ...changes } } ) );
		setDirty( true );
	}, [] );

	const payload = useMemo( () => {
		if ( ! form ) {
			return null;
		}
		const fields = form.fields.map( ( field ) => ( { ...field, options: ( field.options || [] ).map( ( o ) => o.trim() ).filter( Boolean ) } ) );
		const settings = { ...form.settings, list_id: form.settings.consent.purpose === 'email' ? form.settings.list_id : 0 };
		return { name: form.name, enabled: form.enabled, fields, settings };
	}, [ form ] );

	if ( error && ! form ) {
		return (
			<div className="scrm-card">
				<p role="alert">{ error }</p>
				<Button variant="secondary" icon={ chevronLeft } href="#/forms">{ __( 'Back to forms', 'stedica-crm' ) }</Button>
			</div>
		);
	}
	if ( ! form ) {
		return <Spinner />;
	}
	const builtin = form.provider === 'builtin';

	async function save() {
		setSaving( true );
		setError( null );
		try {
			if ( form.id ) {
				setForm( await update( 'forms', form.id, { ...payload, version: form.version } ) );
				notify( __( 'Form saved.', 'stedica-crm' ) );
			} else {
				const created = await create( 'forms', { ...payload, provider: 'builtin' } );
				notify( __( 'Form created.', 'stedica-crm' ) );
				navigate( `/forms/${ created.id }` );
			}
			setDirty( false );
		} catch ( rejection ) {
			setError( ( await normalizeError( rejection ) ).message );
		} finally {
			setSaving( false );
		}
	}

	async function destroy() {
		// eslint-disable-next-line no-alert
		if ( ! window.confirm( __( 'Delete this form and its entries? Contacts it created stay. Pages that show it will show nothing.', 'stedica-crm' ) ) ) {
			return;
		}
		try {
			await remove( 'forms', form.id );
			notify( __( 'Deleted.', 'stedica-crm' ) );
			navigate( '/forms' );
		} catch ( rejection ) {
			notify( ( await normalizeError( rejection ) ).message );
		}
	}

	const setup = (
		<div className="scrm-forms__editor">
			<FieldsEditor form={ form } targets={ targets } onChange={ ( fields ) => change( { fields } ) } />
			<ConsentEditor form={ form } onChange={ ( consent ) => changeSettings( { consent } ) } />
			<ActionsEditor form={ form } onChange={ changeSettings } />
			{ builtin && <ConfirmationEditor settings={ form.settings } onChange={ changeSettings } /> }
			{ builtin && form.id > 0 && <Embed form={ form } /> }
		</div>
	);

	return (
		<div className="scrm-record">
			<header className="scrm-record__header scrm-forms__header">
				<a className="scrm-record__back" href="#/forms" aria-label={ __( 'Back to forms', 'stedica-crm' ) }>
					←
				</a>
				<div className="scrm-record__title">
					<TextControl
						label={ __( 'Form name', 'stedica-crm' ) }
						value={ form.name }
						onChange={ ( name ) => change( { name } ) }
						placeholder={ __( 'For example: Newsletter sign-up', 'stedica-crm' ) }
						__next40pxDefaultSize
						__nextHasNoMarginBottom
					/>
					{ ! builtin && <p>{ form.provider_label }</p> }
				</div>
				<ToggleControl
					label={ form.enabled ? __( 'On', 'stedica-crm' ) : __( 'Off', 'stedica-crm' ) }
					help={ form.enabled ? __( 'Submissions are saved to the CRM.', 'stedica-crm' ) : __( 'Submissions are ignored.', 'stedica-crm' ) }
					checked={ form.enabled }
					onChange={ ( enabled ) => change( { enabled } ) }
					__nextHasNoMarginBottom
				/>
			</header>
			{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
			<div className="scrm-quick-actions">
				<Button variant="primary" onClick={ save } isBusy={ saving } disabled={ saving || ! form.name.trim() || ( form.id > 0 && ! dirty ) } __next40pxDefaultSize>
					{ form.id ? __( 'Save form', 'stedica-crm' ) : __( 'Create form', 'stedica-crm' ) }
				</Button>
				{ form.id > 0 && can( 'import' ) && (
					<Button variant="tertiary" isDestructive onClick={ destroy } __next40pxDefaultSize>
						{ __( 'Delete form', 'stedica-crm' ) }
					</Button>
				) }
			</div>
			{ form.id > 0 ? (
				<TabPanel
					className="scrm-tabs"
					tabs={ [
						{ name: 'setup', title: __( 'Setup', 'stedica-crm' ) },
						{
							name: 'entries',
							/* translators: %d: number of form submissions. */
							title: sprintf( __( 'Entries (%d)', 'stedica-crm' ), form.submissions ),
						},
					] }
				>
					{ ( tab ) => ( tab.name === 'entries' ? <Entries form={ form } /> : setup ) }
				</TabPanel>
			) : (
				setup
			) }
		</div>
	);
}

export default function FormsScreen( { rest } ) {
	if ( rest[ 0 ] === 'new' ) {
		return <FormEditor id={ 0 } />;
	}
	const id = Number( rest[ 0 ] );
	return id > 0 ? <FormEditor key={ id } id={ id } /> : <FormsOverview />;
}
