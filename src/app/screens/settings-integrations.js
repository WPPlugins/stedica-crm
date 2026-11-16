/**
 * Settings, Integrations: which plugins the CRM listens to, the abilities it offers to AI
 * assistants, and AI assist. Everything here is off until someone turns it on.
 */
import { Button, CheckboxControl, Notice, Spinner } from '@wordpress/components';
import { useCallback, useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

import { normalizeError, post, request } from '../api';
import { notify } from '../notices';

const FAMILIES = () => [
	[ 'store', __( 'Store', 'stedica-crm' ) ],
	[ 'course', __( 'Courses', 'stedica-crm' ) ],
	[ 'membership', __( 'Memberships', 'stedica-crm' ) ],
	[ 'subscription', __( 'Subscriptions', 'stedica-crm' ) ],
	[ 'booking', __( 'Bookings', 'stedica-crm' ) ],
	[ 'ticket', __( 'Support', 'stedica-crm' ) ],
	[ 'survey', __( 'Surveys', 'stedica-crm' ) ],
];

const same = ( a, b ) => a.length === b.length && a.every( ( key ) => b.includes( key ) );

/**
 * The import of Easy Digital Downloads' past orders: a button, then progress.
 *
 * @param {Object}   props
 * @param {Object}   props.job      Import status.
 * @param {Function} props.onChange Receives the new status.
 */
function EddImport( { job, onChange } ) {
	const [ busy, setBusy ] = useState( false );
	useEffect( () => {
		if ( ! job?.running ) {
			return undefined;
		}
		const timer = window.setInterval( () => {
			post( '/integrations/edd/run' )
				.then( onChange )
				.catch( () => {} );
		}, 3000 );
		return () => window.clearInterval( timer );
	}, [ job?.running, onChange ] );

	async function start() {
		setBusy( true );
		try {
			onChange( await post( '/integrations/edd/import' ) );
		} catch ( failure ) {
			notify( ( await normalizeError( failure ) ).message );
		} finally {
			setBusy( false );
		}
	}

	if ( job?.running ) {
		const share = job.total > 0 ? Math.min( 100, Math.round( ( job.done / job.total ) * 100 ) ) : 0;
		return (
			<Notice status="info" isDismissible={ false }>
				{ /* translators: 1: orders imported, 2: all orders. */ sprintf( __( 'Importing past orders: %1$d of %2$d.', 'stedica-crm' ), job.done, job.total ) }
				<span className="scrm-progress" aria-hidden="true">
					<span style={ { width: `${ share }%` } } />
				</span>
			</Notice>
		);
	}
	return (
		<div className="scrm-integration__import">
			<Button variant="secondary" onClick={ start } isBusy={ busy } disabled={ busy } __next40pxDefaultSize>
				{ __( 'Import past orders', 'stedica-crm' ) }
			</Button>
			<p className="scrm-hint">
				{ job?.finished_at
					? /* translators: %d: number of orders. */ sprintf( _n( 'Last import: %d order.', 'Last import: %d orders.', job.done, 'stedica-crm' ), job.done )
					: __( 'Reads every past order in the background, oldest first. Safe to run again: orders already copied are updated, not doubled.', 'stedica-crm' ) }
			</p>
		</div>
	);
}

export default function IntegrationsSettings() {
	const [ saved, setSaved ] = useState( null );
	const [ plugins, setPlugins ] = useState( [] );
	const [ abilities, setAbilities ] = useState( [] );
	const [ ai, setAi ] = useState( false );
	const [ error, setError ] = useState( null );
	const [ saving, setSaving ] = useState( false );

	const take = useCallback( ( payload ) => {
		setSaved( payload );
		setPlugins( payload.plugins.filter( ( p ) => p.enabled ).map( ( p ) => p.key ) );
		setAbilities( payload.abilities.items.filter( ( a ) => a.enabled ).map( ( a ) => a.name ) );
		setAi( !! payload.ai.enabled );
	}, [] );

	useEffect( () => {
		request( '/integrations' )
			.then( take )
			.catch( async ( failure ) => setError( ( await normalizeError( failure ) ).message ) );
	}, [ take ] );

	const setEddJob = useCallback( ( job ) => setSaved( ( previous ) => ( { ...previous, edd_import: job } ) ), [] );

	if ( ! saved ) {
		return error ? <p role="alert">{ error }</p> : <Spinner />;
	}

	const savedPlugins = saved.plugins.filter( ( p ) => p.enabled ).map( ( p ) => p.key );
	const savedAbilities = saved.abilities.items.filter( ( a ) => a.enabled ).map( ( a ) => a.name );
	const changes = {
		...( same( plugins, savedPlugins ) ? {} : { plugins } ),
		...( same( abilities, savedAbilities ) ? {} : { abilities } ),
		...( ai === !! saved.ai.enabled ? {} : { ai } ),
	};
	const toggle = ( list, setList, key, on ) => setList( on ? [ ...list, key ] : list.filter( ( k ) => k !== key ) );

	async function save( event ) {
		event.preventDefault();
		setSaving( true );
		setError( null );
		try {
			take( await post( '/integrations', changes ) );
			notify( __( 'Settings saved.', 'stedica-crm' ) );
		} catch ( failure ) {
			setError( ( await normalizeError( failure ) ).message );
		} finally {
			setSaving( false );
		}
	}

	return (
		<form className="scrm-integrations" onSubmit={ save } noValidate>
			{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
			<section className="scrm-card scrm-settings">
				<h2 className="scrm-card__title">{ __( 'Plugins', 'stedica-crm' ) }</h2>
				<p className="scrm-muted">
					{ __( 'Turn on a plugin and what people do in it reaches their contact: enrolments, memberships, bookings, tickets and more, on the timeline, as automation triggers and as scoring signals. People are matched by their WordPress account or email address, and added as contacts when they are new.', 'stedica-crm' ) }
				</p>
				{ FAMILIES().map( ( [ family, title ] ) => {
					const members = saved.plugins.filter( ( p ) => p.family === family );
					if ( ! members.length ) {
						return null;
					}
					return (
						<fieldset key={ family } className="scrm-integration-group">
							<legend>{ title }</legend>
							{ members.map( ( plugin ) => {
								const checked = plugins.includes( plugin.key );
								let help;
								if ( ! plugin.detected ) {
									help = __( 'Not active on this site.', 'stedica-crm' );
								} else if ( plugin.stand_in ) {
									help = __( 'Built on the plugin’s published hooks and tested with a stand-in for it, as it is a paid plugin.', 'stedica-crm' );
								}
								return (
									<div key={ plugin.key } className="scrm-integration">
										<CheckboxControl
											label={ plugin.label }
											help={ help }
											checked={ checked }
											disabled={ ! plugin.detected && ! checked }
											onChange={ ( on ) => toggle( plugins, setPlugins, plugin.key, on ) }
											__nextHasNoMarginBottom
										/>
										{ plugin.key === 'edd' && plugin.detected && plugin.enabled && <EddImport job={ saved.edd_import } onChange={ setEddJob } /> }
									</div>
								);
							} ) }
						</fieldset>
					);
				} ) }
			</section>

			<section className="scrm-card scrm-settings">
				<h2 className="scrm-card__title">{ __( 'Abilities for AI assistants', 'stedica-crm' ) }</h2>
				<p className="scrm-muted">
					{ __( 'Abilities let AI assistants and other tools that use the WordPress Abilities API, for example through an MCP server, work with the CRM. They act as the signed-in WordPress user and can do only what that user can do here.', 'stedica-crm' ) }
				</p>
				{ ! saved.abilities.available && (
					<Notice status="warning" isDismissible={ false }>
						{ __( 'This site’s WordPress has no Abilities API. It comes with WordPress 6.9 and later.', 'stedica-crm' ) }
					</Notice>
				) }
				{ saved.abilities.items.map( ( ability ) => (
					<CheckboxControl
						key={ ability.name }
						label={ ability.label }
						help={
							<>
								{ ability.description } { ability.writes && <span className="scrm-chip">{ __( 'Makes changes', 'stedica-crm' ) }</span> }
							</>
						}
						checked={ abilities.includes( ability.name ) }
						disabled={ ! saved.abilities.available }
						onChange={ ( on ) => toggle( abilities, setAbilities, ability.name, on ) }
						__nextHasNoMarginBottom
					/>
				) ) }
			</section>

			<section className="scrm-card scrm-settings">
				<h2 className="scrm-card__title">{ __( 'AI assist', 'stedica-crm' ) }</h2>
				{ ! saved.ai.available && (
					<Notice status="warning" isDismissible={ false }>
						{ __( 'AI assist needs WordPress 7.0 or later, with an AI service connected to WordPress.', 'stedica-crm' ) }
					</Notice>
				) }
				<CheckboxControl
					label={ __( 'Turn on AI assist', 'stedica-crm' ) }
					help={ __( 'Adds Summarise to contacts, companies and deals, and Draft with AI to the email form. Only when someone clicks one is the record sent to the AI service connected to WordPress: names, job title, company, stage, tags, deal and order figures and recent timeline entries. Email addresses, phone numbers and custom fields are never sent. Read every draft before you send it.', 'stedica-crm' ) }
					checked={ ai }
					disabled={ ! saved.ai.available && ! ai }
					onChange={ setAi }
					__nextHasNoMarginBottom
				/>
			</section>

			<div className="scrm-form__actions">
				<Button variant="primary" type="submit" isBusy={ saving } disabled={ saving || Object.keys( changes ).length === 0 } __next40pxDefaultSize>
					{ __( 'Save settings', 'stedica-crm' ) }
				</Button>
			</div>
		</form>
	);
}
