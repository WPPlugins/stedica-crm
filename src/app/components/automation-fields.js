/**
 * An automation's settings, drawn from the field specs the server sends with each trigger
 * and step: one input per kind (tags, lists, a pipeline stage, conditions, an email…), and
 * the names behind every id, so the flow can say what each step does.
 */
import { Button, CheckboxControl, FormTokenField, SelectControl, TextareaControl, TextControl, ToggleControl } from '@wordpress/components';
import { dateI18n, getSettings } from '@wordpress/date';
import { useEffect, useMemo, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { close, plus } from '@wordpress/icons';
import { addQueryArgs } from '@wordpress/url';

import { list } from '../api';
import { automationInput, automationInputs, ExtensionBoundary } from '../extensions';
import { duration, fieldApplies, fieldDefault, withDefaults } from '../automation';
import { editorUrl } from '../email';
import { listSeparator } from '../i18n';
import { automationsResource, campaignsResource, contactFieldsResource, listsResource, ownersResource, pipelinesResource, segmentsResource, storeProductsResource, tagsResource, useStages } from '../resources';
import { TagPicker } from './pickers';
import { Conditions, useFilterCatalog } from './segment-builder';

let formsPromise = null;

/**
 * The site's forms, loaded once. People who cannot see forms get none.
 *
 * @return {Array<{id: number, name: string}>} Forms.
 */
function useForms() {
	const [ forms, setForms ] = useState( [] );
	useEffect( () => {
		let live = true;
		formsPromise =
			formsPromise ||
			list( 'forms', { per_page: 100, orderby: 'name', order: 'asc' } )
				.then( ( found ) => found.items )
				.catch( () => [] );
		formsPromise.then( ( found ) => live && setForms( found ) );
		return () => {
			live = false;
		};
	}, [] );
	return forms;
}

/**
 * ISO weekdays (1 Monday … 7 Sunday) with the site's names.
 *
 * @return {Array<{value: number, label: string}>} Days.
 */
function weekdays() {
	const names = getSettings().l10n?.weekdays || [];
	return [ 1, 2, 3, 4, 5, 6, 7 ].map( ( day ) => ( { value: day, label: names[ day % 7 ] || String( day ) } ) );
}

/**
 * Names behind every id a setting can hold, for the inputs and the step summaries.
 *
 * @return {Object} Option lists by kind, each [{value, label}].
 */
export function useLookups() {
	const tags = tagsResource.use();
	const lists = listsResource.use();
	const owners = ownersResource.use();
	const segments = segmentsResource.use();
	const automations = automationsResource.use();
	const pipelines = pipelinesResource.use();
	const campaigns = campaignsResource.use();
	const store = storeProductsResource.use();
	const stages = useStages();
	const { fields } = contactFieldsResource.use();
	const forms = useForms();
	return useMemo( () => {
		const named = ( items ) => ( items || [] ).map( ( item ) => ( { value: item.id, label: item.name } ) );
		return {
			tags: named( tags ),
			lists: named( lists ),
			users: named( owners ),
			segments: named( segments ),
			automations: named( automations ),
			pipelines: named( pipelines ),
			dealStages: ( pipelines || [] ).flatMap( ( pipeline ) =>
				( pipeline.stages || [] ).map( ( stage ) => ( {
					value: stage.id,
					/* translators: 1: pipeline name, 2: stage name. */
					label: sprintf( __( '%1$s: %2$s', 'stedica-crm' ), pipeline.name, stage.name ),
				} ) )
			),
			campaigns: named( ( campaigns || [] ).filter( ( c ) => c.type === 'campaign' && c.status !== 'draft' ) ),
			products: store?.products || [],
			categories: store?.categories || [],
			stages: stages || [],
			forms: named( forms ),
			customFields: fields || [],
		};
	}, [ tags, lists, owners, segments, automations, pipelines, campaigns, store, stages, fields, forms ] );
}

/**
 * Contact fields an automation can read or write: the core ones, then custom fields.
 *
 * @param {Object}  meta    Builder meta (core field labels).
 * @param {Object}  lookups Lookups.
 * @param {boolean} dates   Only date fields.
 * @return {Array<{value: string, label: string}>} Options.
 */
function contactFieldOptions( meta, lookups, dates ) {
	const custom = lookups.customFields.filter( ( f ) => ( dates ? f.type === 'date' : true ) ).map( ( f ) => ( { value: `cf:${ f.key }`, label: f.label } ) );
	return dates ? custom : [ ...Object.entries( meta?.fields || {} ).map( ( [ value, label ] ) => ( { value, label } ) ), ...custom ];
}

/**
 * The options a kind picks from.
 *
 * @param {Object} field   Field spec.
 * @param {Object} lookups Lookups.
 * @param {Object} context Builder context.
 * @return {Array<{value: *, label: string}>|null} Options, or null for a kind without a list.
 */
function optionsFor( field, lookups, context ) {
	switch ( field.kind ) {
		case 'tags':
		case 'tag':
			return lookups.tags;
		case 'lists':
		case 'list':
			return lookups.lists;
		case 'users':
		case 'user':
			return lookups.users;
		case 'assignee':
			return [ { value: 'owner', label: __( 'The contact’s owner', 'stedica-crm' ) }, ...lookups.users.map( ( u ) => ( { value: String( u.value ), label: u.label } ) ) ];
		case 'segment':
			return lookups.segments;
		case 'automation':
			return lookups.automations.filter( ( a ) => a.value !== context.automation?.id );
		case 'pipeline':
			return lookups.pipelines;
		case 'deal_stage':
		case 'deal_stages':
			return lookups.dealStages;
		case 'campaigns':
			return lookups.campaigns;
		case 'products':
			return lookups.products;
		case 'categories':
			return lookups.categories;
		case 'forms':
			return lookups.forms;
		case 'stage':
		case 'stages':
			return lookups.stages;
		case 'weekdays':
			return weekdays();
		case 'field':
			return contactFieldOptions( context.meta, lookups, false );
		case 'date_field':
			return contactFieldOptions( context.meta, lookups, true );
		case 'email':
			return Object.values( context.automation?.emails || {} ).map( ( e ) => ( { value: e.id, label: e.name } ) );
		case 'event':
			return ( context.meta?.triggers || [] ).filter( ( t ) => t.event ).map( ( t ) => ( { value: t.key, label: t.label } ) );
		default:
			return field.options || null;
	}
}

/**
 * A setting's value in words, or '' when it says nothing.
 *
 * @param {Object} field   Field spec.
 * @param {*}      value   Value.
 * @param {Object} lookups Lookups.
 * @param {Object} context Builder context.
 * @return {string} Text.
 */
export function describeValue( field, value, lookups, context ) {
	if ( value === undefined || value === null || value === '' || ( Array.isArray( value ) && ! value.length ) ) {
		return '';
	}
	const input = automationInput( field.input );
	if ( input?.describe ) {
		try {
			const text = input.describe( value, context );
			if ( typeof text === 'string' && text ) {
				return text;
			}
		} catch {
			// An extension's describe failed: fall back to the default words.
		}
	}
	const options = optionsFor( field, lookups, context );
	const name = ( v ) => options?.find( ( o ) => String( o.value ) === String( v ) )?.label;
	switch ( field.kind ) {
		case 'bool':
			return value ? field.label : '';
		case 'conditions': {
			const n = ( value.conditions || [] ).filter( ( c ) => c.field && c.op ).length;
			/* translators: %d: number of conditions. */
			return n ? sprintf( _n( '%d condition', '%d conditions', n, 'stedica-crm' ), n ) : '';
		}
		case 'event':
			return name( value.key ) || '';
		case 'mapping':
			/* translators: %d: number of fields. */
			return sprintf( _n( '%d field', '%d fields', value.length, 'stedica-crm' ), value.length );
		case 'date':
			return dateI18n( getSettings().formats.date, value );
		case 'url':
			try {
				return new URL( value ).host;
			} catch {
				return '';
			}
		case 'number':
		case 'decimal':
			return String( value );
		case 'text':
		case 'textarea':
			return field.key === 'secret' ? '' : String( value ).slice( 0, 60 );
		case 'time':
			return String( value );
		default:
			if ( Array.isArray( value ) ) {
				return value
					.map( ( v ) => name( v ) )
					.filter( Boolean )
					.join( listSeparator() );
			}
			return name( value ) || '';
	}
}

/**
 * What a trigger or step is set to, in a few words.
 *
 * @param {Object} spec     Trigger or step spec.
 * @param {Object} settings Settings.
 * @param {Object} lookups  Lookups.
 * @param {Object} context  Builder context.
 * @return {string} Text.
 */
export function summarize( spec, settings, lookups, context ) {
	if ( ! spec ) {
		return '';
	}
	const values = withDefaults( spec.fields, settings );
	if ( spec.key === 'wait' ) {
		return duration( values.amount, values.unit );
	}
	if ( spec.key === 'wait_event' ) {
		const what = values.kind === 'conditions' ? __( 'Matches the conditions', 'stedica-crm' ) : describeValue( spec.fields.find( ( f ) => f.key === 'event' ), values.event, lookups, context );
		/* translators: 1: what is waited for, 2: an amount of time, e.g. "3 days". */
		return what ? sprintf( __( '%1$s, for at most %2$s', 'stedica-crm' ), what, duration( values.amount, values.unit ) ) : '';
	}
	if ( spec.key === 'send_email' ) {
		const email = context.automation?.emails?.[ values.email ];
		return email ? email.subject || email.name : '';
	}
	const parts = [];
	spec.fields.forEach( ( field ) => {
		if ( parts.length >= 2 || ! fieldApplies( field, values, spec.fields ) || field.kind === 'select' ) {
			return;
		}
		const text = describeValue( field, values[ field.key ], lookups, context );
		if ( text ) {
			/* translators: 1: name of a setting, 2: its value. */
			parts.push( field.kind === 'bool' ? text : sprintf( __( '%1$s: %2$s', 'stedica-crm' ), field.label, text ) );
		}
	} );
	return parts.join( listSeparator() );
}

/**
 * Picks several ids or keys from a list, by name.
 *
 * @param {Object}   props
 * @param {Object}   props.field    Field spec.
 * @param {Array}    props.value    Selected values.
 * @param {Array}    props.options  [{value, label}].
 * @param {Function} props.onChange Receives the new list.
 * @param {boolean}  props.disabled Read-only.
 */
function TokenInput( { field, value, options, onChange, disabled } ) {
	const selected = ( Array.isArray( value ) ? value : [] ).map( ( v ) => options.find( ( o ) => String( o.value ) === String( v ) )?.label ).filter( Boolean );
	return (
		<FormTokenField
			label={ field.label }
			value={ selected }
			suggestions={ options.map( ( o ) => o.label ) }
			onChange={ ( labels ) => onChange( labels.map( ( label ) => options.find( ( o ) => o.label === ( typeof label === 'string' ? label : label.value ) )?.value ).filter( ( v ) => v !== undefined ) ) }
			__experimentalExpandOnFocus
			__experimentalValidateInput={ ( label ) => options.some( ( o ) => o.label === label ) }
			__experimentalShowHowTo={ false }
			disabled={ disabled }
			__next40pxDefaultSize
			__nextHasNoMarginBottom
		/>
	);
}

/**
 * The trigger list with its groups, for "What starts it" and "What happens".
 *
 * @param {Object}   props
 * @param {string}   props.label    Label.
 * @param {string}   props.value    Trigger key.
 * @param {Array}    props.triggers Trigger specs.
 * @param {Object}   props.groups   Group labels.
 * @param {Function} props.onChange Receives a key.
 * @param {boolean}  props.disabled Read-only.
 */
export function TriggerSelect( { label, value, triggers, groups, onChange, disabled } ) {
	return (
		<SelectControl label={ label } value={ value || '' } onChange={ onChange } disabled={ disabled } __next40pxDefaultSize __nextHasNoMarginBottom>
			<option value="">{ __( 'Choose…', 'stedica-crm' ) }</option>
			{ Object.entries( groups || {} ).map( ( [ group, groupLabel ] ) => {
				const inGroup = triggers.filter( ( t ) => t.group === group );
				return inGroup.length ? (
					<optgroup key={ group } label={ groupLabel }>
						{ inGroup.map( ( t ) => (
							<option key={ t.key } value={ t.key } disabled={ ! t.available && t.key !== value }>
								{ t.label }
							</option>
						) ) }
					</optgroup>
				) : null;
			} ) }
		</SelectControl>
	);
}

/**
 * Incoming webhook values → contact fields.
 *
 * @param {Object}   props
 * @param {Object}   props.field    Field spec.
 * @param {Array}    props.value    [{from, to}].
 * @param {Array}    props.targets  Contact field options.
 * @param {Function} props.onChange Receives the new list.
 * @param {boolean}  props.disabled Read-only.
 */
function MappingInput( { field, value, targets, onChange, disabled } ) {
	const rows = Array.isArray( value ) ? value : [];
	const set = ( index, patch ) => onChange( rows.map( ( row, i ) => ( i === index ? { ...row, ...patch } : row ) ) );
	return (
		<fieldset className="scrm-auto-mapping">
			<legend>{ field.label }</legend>
			{ field.help && <p className="scrm-hint">{ field.help }</p> }
			{ rows.map( ( row, index ) => (
				<div className="scrm-auto-mapping__row" key={ index }>
					<TextControl label={ __( 'Incoming name', 'stedica-crm' ) } value={ row.from || '' } onChange={ ( from ) => set( index, { from } ) } disabled={ disabled } __next40pxDefaultSize __nextHasNoMarginBottom />
					<SelectControl
						label={ __( 'Saved in', 'stedica-crm' ) }
						value={ row.to || '' }
						options={ [ { value: '', label: __( 'Choose…', 'stedica-crm' ) }, ...targets ] }
						onChange={ ( to ) => set( index, { to } ) }
						disabled={ disabled }
						__next40pxDefaultSize
						__nextHasNoMarginBottom
					/>
					{ ! disabled && <Button icon={ close } label={ __( 'Remove', 'stedica-crm' ) } onClick={ () => onChange( rows.filter( ( _, i ) => i !== index ) ) } /> }
				</div>
			) ) }
			{ ! disabled && (
				<Button variant="secondary" icon={ plus } onClick={ () => onChange( [ ...rows, { from: '', to: '' } ] ) } __next40pxDefaultSize>
					{ __( 'Add a field', 'stedica-crm' ) }
				</Button>
			) }
		</fieldset>
	);
}

/**
 * Conditions on the contact, with the same fields as the segment builder.
 *
 * @param {Object}   props
 * @param {Object}   props.field    Field spec.
 * @param {Object}   props.value    { match, conditions }.
 * @param {Function} props.onChange Receives the new block.
 */
function ConditionsInput( { field, value, onChange } ) {
	const catalog = useFilterCatalog();
	const block = value?.conditions?.length ? value : { match: value?.match || 'all', conditions: [ { field: '', op: '', value: '' } ] };
	return <Conditions title={ field.label } block={ block } catalog={ catalog } onChange={ ( next ) => onChange( { match: next.match, conditions: next.conditions } ) } />;
}

/**
 * Something that happens, as a trigger with its own settings (goals and waits).
 *
 * @param {Object}   props
 * @param {Object}   props.field    Field spec.
 * @param {Object}   props.value    { key, settings }.
 * @param {Function} props.onChange Receives the new event.
 * @param {Object}   props.context  Builder context.
 */
function EventInput( { field, value, onChange, context } ) {
	const triggers = ( context.meta?.triggers || [] ).filter( ( t ) => t.event );
	const spec = triggers.find( ( t ) => t.key === value?.key );
	return (
		<div className="scrm-auto-event">
			<TriggerSelect
				label={ field.label }
				value={ value?.key }
				triggers={ triggers }
				groups={ context.meta?.trigger_groups }
				onChange={ ( key ) => onChange( { key, settings: withDefaults( triggers.find( ( t ) => t.key === key )?.fields, {} ) } ) }
				disabled={ context.readOnly }
			/>
			{ spec && spec.fields.length > 0 && <SettingsFields fields={ spec.fields } settings={ value?.settings || {} } onChange={ ( settings ) => onChange( { ...value, settings } ) } context={ context } /> }
		</div>
	);
}

/**
 * The email a step sends: one of the automation's own emails, a new one, and a link to
 * write it in the email editor.
 *
 * @param {Object}   props
 * @param {Object}   props.field    Field spec.
 * @param {number}   props.value    Email id.
 * @param {Array}    props.options  The automation's emails.
 * @param {Function} props.onChange Receives an id.
 * @param {Object}   props.context  Builder context.
 */
function EmailInput( { field, value, options, onChange, context } ) {
	const [ busy, setBusy ] = useState( false );
	const email = context.automation?.emails?.[ value ];
	async function write() {
		setBusy( true );
		const id = await context.newEmail();
		setBusy( false );
		if ( id ) {
			onChange( id );
		}
	}
	return (
		<div className="scrm-auto-email">
			<SelectControl
				label={ field.label }
				help={ field.help }
				value={ String( value || '' ) }
				options={ [ { value: '', label: field.required ? __( 'Choose…', 'stedica-crm' ) : __( 'Any email from this automation', 'stedica-crm' ) }, ...options.map( ( o ) => ( { value: String( o.value ), label: o.label } ) ) ] }
				onChange={ ( next ) => onChange( Number( next ) || 0 ) }
				disabled={ context.readOnly }
				__next40pxDefaultSize
				__nextHasNoMarginBottom
			/>
			{ field.required && ! context.readOnly && (
				<div className="scrm-auto-email__actions">
					{ email && (
						<Button variant="secondary" href={ context.dirty ? undefined : addQueryArgs( editorUrl( 'campaign', email.id ), { automation: context.automation.id } ) } disabled={ context.dirty } __next40pxDefaultSize>
							{ __( 'Write this email', 'stedica-crm' ) }
						</Button>
					) }
					<Button variant="tertiary" icon={ plus } onClick={ write } isBusy={ busy } disabled={ busy } __next40pxDefaultSize>
						{ __( 'New email', 'stedica-crm' ) }
					</Button>
				</div>
			) }
			{ field.required && email && context.dirty && <p className="scrm-hint">{ __( 'Save the automation before you write the email.', 'stedica-crm' ) }</p> }
			{ email && email.sent > 0 && (
				<p className="scrm-hint">
					{
						/* translators: 1: number of emails sent, 2: number of contacts who clicked. */
						sprintf( _n( '%1$d sent, %2$d clicked.', '%1$d sent, %2$d clicked.', email.sent, 'stedica-crm' ), email.sent, email.clicks )
					}
				</p>
			) }
		</div>
	);
}

/**
 * One setting.
 *
 * @param {Object}   props
 * @param {Object}   props.field    Field spec.
 * @param {*}        props.value    Value.
 * @param {Function} props.onChange Receives the new value.
 * @param {Object}   props.context  Builder context: meta, automation, lookups, readOnly, dirty, newEmail.
 * @param {Object}   props.settings The other settings of the same trigger or step.
 */
export function FieldInput( { field, value, onChange, context, settings = {} } ) {
	const { lookups, readOnly } = context;
	automationInputs.useRevision();
	const extension = automationInput( field.input );
	if ( extension ) {
		const Input = extension.component;
		return (
			<ExtensionBoundary name={ extension.id }>
				<Input field={ field } value={ value } onChange={ onChange } settings={ settings } readOnly={ !! readOnly } context={ context } />
			</ExtensionBoundary>
		);
	}
	const options = optionsFor( field, lookups, context ) || [];
	const common = { label: field.label, help: field.help || undefined, disabled: readOnly, __next40pxDefaultSize: true, __nextHasNoMarginBottom: true };
	switch ( field.kind ) {
		case 'tags':
			return readOnly ? <TokenInput field={ field } value={ value } options={ options } onChange={ onChange } disabled /> : <TagPicker label={ field.label } value={ value || [] } onChange={ onChange } />;
		case 'lists':
		case 'forms':
		case 'campaigns':
		case 'users':
		case 'products':
		case 'categories':
		case 'deal_stages':
		case 'stages':
		case 'thresholds':
		case 'activity_types':
		case 'roles':
			return (
				<div>
					<TokenInput field={ field } value={ value } options={ options } onChange={ onChange } disabled={ readOnly } />
					{ field.help && <p className="scrm-hint">{ field.help }</p> }
				</div>
			);
		case 'weekdays':
			return (
				<fieldset className="scrm-auto-days">
					<legend>{ field.label }</legend>
					{ options.map( ( day ) => (
						<CheckboxControl
							key={ day.value }
							label={ day.label }
							checked={ ( value || [] ).includes( day.value ) }
							onChange={ ( on ) => onChange( on ? [ ...( value || [] ), day.value ].sort() : ( value || [] ).filter( ( d ) => d !== day.value ) ) }
							disabled={ readOnly }
							__nextHasNoMarginBottom
						/>
					) ) }
					{ field.help && <p className="scrm-hint">{ field.help }</p> }
				</fieldset>
			);
		case 'tag':
		case 'list':
		case 'user':
		case 'segment':
		case 'automation':
		case 'pipeline':
		case 'deal_stage':
			return (
				<SelectControl
					{ ...common }
					value={ String( value || '' ) }
					options={ [ { value: '', label: field.kind === 'pipeline' ? __( 'Any pipeline', 'stedica-crm' ) : __( 'Choose…', 'stedica-crm' ) }, ...options.map( ( o ) => ( { value: String( o.value ), label: o.label } ) ) ] }
					onChange={ ( next ) => onChange( Number( next ) || 0 ) }
				/>
			);
		case 'select':
		case 'assignee':
		case 'stage':
		case 'purpose':
		case 'page_group':
		case 'field':
		case 'date_field':
			return (
				<SelectControl
					{ ...common }
					value={ String( value ?? fieldDefault( field ) ?? '' ) }
					options={ [ ...( field.kind === 'select' || field.kind === 'assignee' ? [] : [ { value: '', label: __( 'Choose…', 'stedica-crm' ) } ] ), ...options.map( ( o ) => ( { value: String( o.value ), label: o.label } ) ) ] }
					onChange={ onChange }
				/>
			);
		case 'number':
		case 'decimal':
			return (
				<TextControl
					{ ...common }
					type="number"
					min={ field.min }
					max={ field.max }
					step={ field.kind === 'decimal' ? '0.01' : '1' }
					value={ value ?? '' }
					onChange={ ( next ) => onChange( next === '' ? '' : Number( next ) ) }
				/>
			);
		case 'textarea':
			return <TextareaControl { ...common } value={ value || '' } onChange={ onChange } rows={ 4 } />;
		case 'url':
			return <TextControl { ...common } type="url" value={ value || '' } onChange={ onChange } placeholder="https://" />;
		case 'time':
			return <TextControl { ...common } type="time" value={ value || '' } onChange={ onChange } />;
		case 'date':
			return <TextControl { ...common } type="date" value={ value || '' } onChange={ onChange } />;
		case 'bool':
			return <ToggleControl label={ field.label } help={ field.help || undefined } checked={ !! value } onChange={ onChange } disabled={ readOnly } __nextHasNoMarginBottom />;
		case 'conditions':
			return readOnly ? <p>{ describeValue( field, value, lookups, context ) }</p> : <ConditionsInput field={ field } value={ value } onChange={ onChange } />;
		case 'event':
			return <EventInput field={ field } value={ value } onChange={ onChange } context={ context } />;
		case 'mapping':
			return <MappingInput field={ field } value={ value } targets={ contactFieldOptions( context.meta, lookups, false ) } onChange={ onChange } disabled={ readOnly } />;
		case 'email':
			return <EmailInput field={ field } value={ value } options={ options } onChange={ onChange } context={ context } />;
		default:
			return <TextControl { ...common } value={ value ?? '' } onChange={ onChange } type={ field.key === 'secret' ? 'password' : 'text' } autoComplete="off" />;
	}
}

/**
 * Every setting of a trigger or step that applies, given the others.
 *
 * @param {Object}   props
 * @param {Array}    props.fields   Field specs.
 * @param {Object}   props.settings Settings.
 * @param {Function} props.onChange Receives the new settings.
 * @param {Object}   props.context  Builder context.
 */
export function SettingsFields( { fields, settings, onChange, context } ) {
	return (
		<div className="scrm-auto-fields">
			{ fields
				.filter( ( field ) => fieldApplies( field, settings, fields ) )
				.map( ( field ) => (
					<FieldInput key={ field.key } field={ field } value={ settings[ field.key ] } onChange={ ( value ) => onChange( { ...settings, [ field.key ]: value } ) } context={ context } settings={ settings } />
				) ) }
		</div>
	);
}
