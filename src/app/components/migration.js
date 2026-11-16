/**
 * Imports from other CRMs on this site, email services and the site's own accounts: choose
 * a source, give its key or choices, see what it holds and how it maps, confirm, then the
 * Import screen runs it batch by batch.
 *
 * A service's key lives only in the browser's memory: the parent keeps it in a ref, sends it
 * with each request that needs it and forgets it when the import ends. It is never saved.
 */
import { Button, CheckboxControl, Notice, RadioControl, SelectControl, Spinner, TextControl } from '@wordpress/components';
import { getSettings } from '@wordpress/date';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

import { normalizeError, post, request } from '../api';
import data from '../data';
import { listSeparator } from '../i18n';
import { listsResource, useOwnerOptions, useStages } from '../resources';
import { TagPicker } from './pickers';

const locale = () => getSettings().l10n?.locale?.replace( '_', '-' ) || undefined;

/**
 * A whole number in the user's language, such as 1,250.
 *
 * @param {number} value Number.
 * @return {string} Formatted number.
 */
export const formatCount = ( value ) => new Intl.NumberFormat( locale() ).format( Number( value ) || 0 );

/**
 * A ref for a step's heading, focused when the step appears so keyboard and screen reader
 * users start reading at the new step.
 *
 * @param {boolean} ready Whether the heading is on screen yet.
 * @return {Object} Ref for the heading.
 */
export function useStepFocus( ready = true ) {
	const ref = useRef( null );
	useEffect( () => {
		if ( ready ) {
			ref.current?.focus();
		}
	}, [ ready ] );
	return ref;
}

/**
 * The sources this site offers, with a button for each available one.
 *
 * @param {Object}   props
 * @param {Function} props.onChoose Called with the chosen source.
 * @param {string}   props.busyKey  The source being read, if any.
 * @param {?string}  props.error    Message from the last attempt.
 */
export function Sources( { onChoose, busyKey, error } ) {
	const [ sources, setSources ] = useState( null );
	const [ loadError, setLoadError ] = useState( null );

	useEffect( () => {
		request( '/imports/sources' )
			.then( setSources )
			.catch( async ( rejection ) => {
				setLoadError( ( await normalizeError( rejection ) ).message );
				setSources( [] );
			} );
	}, [] );

	if ( ! sources ) {
		return <Spinner />;
	}
	const available = sources.filter( ( source ) => source.available );
	const missing = sources.filter( ( source ) => ! source.available && source.kind === 'plugin' );
	const groups = [
		[ __( 'On this site', 'stedica-crm' ), available.filter( ( source ) => source.kind !== 'service' ) ],
		[ __( 'Email services and CRMs online', 'stedica-crm' ), available.filter( ( source ) => source.kind === 'service' ) ],
	].filter( ( [ , items ] ) => items.length > 0 );

	return (
		<section className="scrm-card scrm-import" aria-labelledby="scrm-import-sources">
			<h2 className="scrm-card__title" id="scrm-import-sources">{ __( 'Move from another system', 'stedica-crm' ) }</h2>
			<p>{ __( 'Bring contacts over with their companies, tags, lists, custom fields and notes. You see what will come over, and how it maps, before anything is imported.', 'stedica-crm' ) }</p>
			{ ( error || loadError ) && <Notice status="error" isDismissible={ false }>{ error || loadError }</Notice> }
			{ groups.map( ( [ title, items ] ) => (
				<div key={ title }>
					<h3>{ title }</h3>
					<ul className="scrm-mapping">
						{ items.map( ( source ) => (
							<li key={ source.key } className="scrm-mapping__row">
								<span className="scrm-mapping__column">
									<strong>{ source.label }</strong>
									{ source.description && <small className="scrm-hint">{ source.description }</small> }
								</span>
								<div>
									<Button
										variant="secondary"
										onClick={ () => onChoose( source ) }
										isBusy={ busyKey === source.key }
										disabled={ !! busyKey }
										accessibleWhenDisabled
										__next40pxDefaultSize
									>
										{ /* translators: %s: where the contacts come from, such as FluentCRM. */ sprintf( __( 'Import from %s', 'stedica-crm' ), source.label ) }
									</Button>
								</div>
							</li>
						) ) }
					</ul>
				</div>
			) ) }
			{ missing.length > 0 && (
				<p className="scrm-hint">
					{ sprintf(
						/* translators: %s: names of CRM and email plugins, separated by commas. */
						__( 'Not found on this site, or holding no contacts: %s. Their data is read straight from their tables, so the plugin may be deactivated.', 'stedica-crm' ),
						missing.map( ( source ) => source.label ).join( listSeparator() )
					) }
				</p>
			) }
		</section>
	);
}

/**
 * The key and choices a source needs before it can be read.
 *
 * @param {Object}   props
 * @param {Object}   props.source    Source.
 * @param {boolean}  props.busy      Whether the source is being read.
 * @param {?string}  props.error     Message from the last attempt.
 * @param {Function} props.onSubmit  Called with { credentials, choices }.
 * @param {Function} props.onBack    Back to the sources.
 */
export function Connect( { source, busy, error, onSubmit, onBack } ) {
	const heading = useStepFocus();
	const [ credentials, setCredentials ] = useState( {} );
	const [ choices, setChoices ] = useState( () => Object.fromEntries( source.choices.map( ( choice ) => [ choice.key, [] ] ) ) );
	const missing = source.credentials.some( ( credential ) => ! ( credentials[ credential.key ] || '' ).trim() ) || source.choices.some( ( choice ) => ! choices[ choice.key ].length );

	function toggle( key, value, checked ) {
		const current = choices[ key ].filter( ( item ) => item !== value );
		setChoices( { ...choices, [ key ]: checked ? [ ...current, value ] : current } );
	}

	function submit( event ) {
		event.preventDefault();
		if ( ! missing && ! busy ) {
			onSubmit( { credentials, choices } );
		}
	}

	return (
		<section className="scrm-card scrm-import" aria-labelledby="scrm-import-connect">
			<h2 className="scrm-card__title" id="scrm-import-connect" ref={ heading } tabIndex={ -1 }>
				{ /* translators: %s: where the contacts come from, such as HubSpot. */ sprintf( __( 'Import from %s', 'stedica-crm' ), source.label ) }
			</h2>
			{ source.description && <p>{ source.description }</p> }
			{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
			<form className="scrm-import" onSubmit={ submit } autoComplete="off">
				{ source.credentials.map( ( credential ) => (
					<TextControl
						key={ credential.key }
						type="password"
						label={ credential.label }
						help={ credential.help }
						value={ credentials[ credential.key ] || '' }
						onChange={ ( value ) => setCredentials( { ...credentials, [ credential.key ]: value } ) }
						autoComplete="off"
						spellCheck={ false }
						data-1p-ignore
						data-lpignore="true"
						__next40pxDefaultSize
						__nextHasNoMarginBottom
					/>
				) ) }
				{ source.choices.map( ( choice ) => (
					<fieldset key={ choice.key }>
						<legend><strong>{ choice.label }</strong></legend>
						{ choice.options.map( ( option ) => (
							<CheckboxControl
								key={ option.value }
								label={ sprintf(
									/* translators: 1: an option, such as a role, 2: how many contacts it has. */
									__( '%1$s (%2$s)', 'stedica-crm' ),
									option.label,
									formatCount( option.count )
								) }
								checked={ choices[ choice.key ].includes( option.value ) }
								onChange={ ( checked ) => toggle( choice.key, option.value, checked ) }
								__nextHasNoMarginBottom
							/>
						) ) }
					</fieldset>
				) ) }
				<div className="scrm-form__actions">
					<Button variant="tertiary" onClick={ onBack }>{ __( 'Back', 'stedica-crm' ) }</Button>
					<Button variant="primary" type="submit" isBusy={ busy } disabled={ busy || missing } accessibleWhenDisabled __next40pxDefaultSize>
						{ __( 'Continue', 'stedica-crm' ) }
					</Button>
				</div>
			</form>
		</section>
	);
}

/**
 * What the source holds, how each value maps and what to do with it, then start.
 *
 * @param {Object}   props
 * @param {Object}   props.job       The prepared import.
 * @param {Function} props.onStarted Called with the started import.
 * @param {Function} props.onCancel  Drops the import.
 */
export function MigrationMapping( { job, onStarted, onCancel } ) {
	const [ fields, setFields ] = useState( null );
	const heading = useStepFocus( !! fields );
	const [ mapping, setMapping ] = useState( () => Object.fromEntries( job.rows.map( ( row ) => [ row.key, job.mapping[ row.key ] ?? 'skip' ] ) ) );
	const [ dedupe, setDedupe ] = useState( 'update' );
	const [ tagIds, setTagIds ] = useState( [] );
	const [ listId, setListId ] = useState( 0 );
	const [ consent, setConsent ] = useState( false );
	const [ ownerId, setOwnerId ] = useState( data.user?.id ?? 0 );
	const stages = useStages();
	const [ stage, setStage ] = useState( '' );
	const lists = listsResource.use();
	const owners = useOwnerOptions( __( 'Nobody', 'stedica-crm' ) );
	const [ error, setError ] = useState( null );
	const [ busy, setBusy ] = useState( false );

	useEffect( () => {
		request( '/imports/targets' )
			.then( ( targets ) => setFields( targets.filter( ( target ) => target.value.startsWith( 'cf:' ) ) ) )
			.catch( () => setFields( [] ) );
	}, [] );

	const preview = job.preview;
	const chosen = Object.values( mapping ).filter( ( target ) => ! [ 'skip', 'new' ].includes( target ) );
	const twice = chosen.find( ( target, index ) => chosen.indexOf( target ) !== index );
	const created = Object.values( mapping ).filter( ( target ) => target === 'new' ).length;
	const counts = [
		[ __( 'Contacts', 'stedica-crm' ), preview.contacts ],
		[ __( 'Companies', 'stedica-crm' ), preview.companies ],
		[ __( 'Tags', 'stedica-crm' ), preview.tags ],
		[ __( 'Notes', 'stedica-crm' ), preview.notes ],
	];

	function targetsFor( row ) {
		if ( row.type === 'core' ) {
			return [
				{ value: row.key.slice( 5 ), label: __( 'Import', 'stedica-crm' ) },
				{ value: 'skip', label: __( 'Do not import', 'stedica-crm' ) },
			];
		}
		return [
			{ value: 'new', label: __( 'Create a new field', 'stedica-crm' ) },
			...( fields || [] ),
			{ value: 'phone', label: __( 'Phone', 'stedica-crm' ) },
			{ value: 'job_title', label: __( 'Job title', 'stedica-crm' ) },
			{ value: 'company', label: __( 'Company', 'stedica-crm' ) },
			{ value: 'skip', label: __( 'Do not import', 'stedica-crm' ) },
		];
	}

	async function start() {
		setBusy( true );
		setError( null );
		try {
			const options = { mapping, dedupe, tag_ids: tagIds, list_id: listId, consent, owner_id: ownerId };
			if ( stage ) {
				options.lifecycle_stage = stage;
			}
			onStarted( await post( `/imports/${ job.id }/start`, options ) );
		} catch ( rejection ) {
			setError( ( await normalizeError( rejection ) ).message );
			setBusy( false );
		}
	}

	if ( ! fields ) {
		return <Spinner />;
	}
	return (
		<section className="scrm-card scrm-import" aria-labelledby="scrm-import-mapping">
			<h2 className="scrm-card__title" id="scrm-import-mapping" ref={ heading } tabIndex={ -1 }>
				{ sprintf(
					/* translators: 1: where the contacts come from, such as FluentCRM, 2: number of contacts. */
					_n( '%1$s: %2$s contact', '%1$s: %2$s contacts', preview.contacts, 'stedica-crm' ),
					job.file_name,
					formatCount( preview.contacts )
				) }
			</h2>
			{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
			<div className="scrm-stats">
				{ counts.map( ( [ label, value ] ) => (
					<div key={ label } className="scrm-stat">
						<span className="scrm-stat__value">{ formatCount( value ) }</span>
						<span className="scrm-stat__label">{ label }</span>
					</div>
				) ) }
			</div>

			{ preview.lists.length > 0 && (
				<>
					<h3>{ __( 'Lists', 'stedica-crm' ) }</h3>
					<p className="scrm-hint">{ __( 'Lists are matched by name and created when new. Members join them only if you confirm consent below; unsubscribes always come over.', 'stedica-crm' ) }</p>
					<ul>
						{ preview.lists.map( ( item ) => (
							<li key={ item.name }>
								{ sprintf(
									/* translators: 1: list name, 2: number of members. */
									_n( '%1$s: %2$s member', '%1$s: %2$s members', item.count, 'stedica-crm' ),
									item.name,
									formatCount( item.count )
								) }
							</li>
						) ) }
					</ul>
				</>
			) }

			<h3>{ __( 'What comes over', 'stedica-crm' ) }</h3>
			<p className="scrm-hint">{ __( 'Choose where each value goes. A new field is created only when you start the import.', 'stedica-crm' ) }</p>
			<ul className="scrm-mapping">
				{ job.rows.map( ( row ) => (
					<li key={ row.key } className="scrm-mapping__row">
						<span className="scrm-mapping__column">
							<strong>{ row.label }</strong>
							{ row.options?.length > 0 && <span>{ row.options.slice( 0, 4 ).join( listSeparator() ) }</span> }
						</span>
						<SelectControl
							label={ sprintf( /* translators: %s: column name. */ __( 'Field for %s', 'stedica-crm' ), row.label ) }
							hideLabelFromVision
							value={ mapping[ row.key ] }
							options={ targetsFor( row ) }
							onChange={ ( target ) => setMapping( { ...mapping, [ row.key ]: target } ) }
							__next40pxDefaultSize
							__nextHasNoMarginBottom
						/>
					</li>
				) ) }
			</ul>
			{ created > 0 && (
				<p className="scrm-hint">
					{ sprintf(
						/* translators: %d: number of fields. */
						_n( '%d new contact field will be created when the import starts.', '%d new contact fields will be created when the import starts.', created, 'stedica-crm' ),
						created
					) }
				</p>
			) }
			{ twice && <Notice status="warning" isDismissible={ false }>{ __( 'Two values are mapped to the same field. Map each field once.', 'stedica-crm' ) }</Notice> }

			<h3>{ __( 'Options', 'stedica-crm' ) }</h3>
			<RadioControl
				label={ __( 'When an email address is already in the CRM', 'stedica-crm' ) }
				help={ __( 'Either way, unsubscribes, bounces and complaints are recorded.', 'stedica-crm' ) }
				selected={ dedupe }
				options={ [
					{ value: 'update', label: __( 'Update the existing contact (values the source lacks are never erased)', 'stedica-crm' ) },
					{ value: 'skip', label: __( 'Leave the existing contact as it is', 'stedica-crm' ) },
				] }
				onChange={ setDedupe }
			/>
			<div className="scrm-import__options">
				<TagPicker label={ __( 'Tag every imported contact with', 'stedica-crm' ) } value={ tagIds } onChange={ setTagIds } />
				<SelectControl
					label={ __( 'Owner', 'stedica-crm' ) }
					value={ String( ownerId ) }
					options={ owners.map( ( o ) => ( { value: String( o.value ), label: o.label } ) ) }
					onChange={ ( v ) => setOwnerId( Number( v ) ) }
					__next40pxDefaultSize
					__nextHasNoMarginBottom
				/>
				<SelectControl
					label={ __( 'Stage for new contacts', 'stedica-crm' ) }
					help={ __( 'Used when the source has no stage for a contact.', 'stedica-crm' ) }
					value={ stage }
					options={ [ { value: '', label: __( 'Default stage', 'stedica-crm' ) }, ...stages.map( ( s ) => ( { value: s.value, label: s.label } ) ) ] }
					onChange={ setStage }
					__next40pxDefaultSize
					__nextHasNoMarginBottom
				/>
				<SelectControl
					label={ __( 'Also add subscribed people to', 'stedica-crm' ) }
					value={ String( listId ) }
					options={ [ { value: '0', label: __( 'No list', 'stedica-crm' ) }, ...lists.map( ( l ) => ( { value: String( l.id ), label: l.name } ) ) ] }
					onChange={ ( v ) => setListId( Number( v ) ) }
					__next40pxDefaultSize
					__nextHasNoMarginBottom
				/>
			</div>
			<CheckboxControl
				className="scrm-consent"
				label={ __( 'These people agreed to receive messages from me, and I can show when and how.', 'stedica-crm' ) }
				help={ __( 'Without this, nobody is added to a list. Unsubscribes, bounces and complaints come over either way, and nobody who said no is subscribed again.', 'stedica-crm' ) }
				checked={ consent }
				onChange={ setConsent }
				__nextHasNoMarginBottom
			/>
			<div className="scrm-form__actions">
				<Button variant="tertiary" onClick={ onCancel }>{ __( 'Cancel', 'stedica-crm' ) }</Button>
				<Button variant="primary" onClick={ start } isBusy={ busy } disabled={ busy || !! twice || ( listId > 0 && ! consent ) } accessibleWhenDisabled __next40pxDefaultSize>
					{ __( 'Import contacts', 'stedica-crm' ) }
				</Button>
			</div>
		</section>
	);
}

/**
 * What a finished migration did besides creating and updating contacts.
 *
 * @param {Object} props
 * @param {Object} props.stats The import's stats.
 */
export function MigrationReport( { stats } ) {
	const lines = [
		[ 'subscribed', ( n ) => /* translators: %s: number of list memberships. */ _n( '%s list membership was added, with the consent recorded.', '%s list memberships were added, with the consent recorded.', n, 'stedica-crm' ) ],
		[ 'not_confirmed', ( n ) => /* translators: %s: number of list memberships. */ _n( '%s list membership was not added: the sign-up was never confirmed, or the consent box was not ticked.', '%s list memberships were not added: the sign-ups were never confirmed, or the consent box was not ticked.', n, 'stedica-crm' ) ],
		[ 'refused', ( n ) => /* translators: %s: number of list memberships. */ _n( '%s list membership was not added because the person had unsubscribed, withdrawn consent or complained.', '%s list memberships were not added because the people had unsubscribed, withdrawn consent or complained.', n, 'stedica-crm' ) ],
		[ 'unsubscribed', ( n ) => /* translators: %s: number of unsubscribes. */ _n( '%s unsubscribe from a list came over.', '%s unsubscribes from lists came over.', n, 'stedica-crm' ) ],
		[ 'withdrawn', ( n ) => /* translators: %s: number of people. */ _n( '%s person had unsubscribed from all email, so their email consent is recorded as withdrawn.', '%s people had unsubscribed from all email, so their email consent is recorded as withdrawn.', n, 'stedica-crm' ) ],
		[ 'suppressed', ( n ) => /* translators: %s: number of email addresses. */ _n( '%s address that bounced or complained was added to the suppression list.', '%s addresses that bounced or complained were added to the suppression list.', n, 'stedica-crm' ) ],
		[ 'notes', ( n ) => /* translators: %s: number of notes. */ _n( '%s note was added to a timeline.', '%s notes were added to timelines.', n, 'stedica-crm' ) ],
		[ 'linked', ( n ) => /* translators: %s: number of contacts. */ _n( '%s contact was linked to its WordPress account.', '%s contacts were linked to their WordPress accounts.', n, 'stedica-crm' ) ],
		[ 'no_email', ( n ) => /* translators: %s: number of records. */ _n( '%s record had no email address, so it was skipped.', '%s records had no email address, so they were skipped.', n, 'stedica-crm' ) ],
		[ 'values_skipped', ( n ) => /* translators: %s: number of values. */ _n( '%s value did not fit its field and was left out.', '%s values did not fit their fields and were left out.', n, 'stedica-crm' ) ],
	].filter( ( [ key ] ) => Number( stats?.[ key ] ) > 0 );

	if ( ! lines.length ) {
		return null;
	}
	return (
		<ul>
			{ lines.map( ( [ key, text ] ) => (
				<li key={ key }>{ sprintf( text( Number( stats[ key ] ) ), formatCount( stats[ key ] ) ) }</li>
			) ) }
		</ul>
	);
}
