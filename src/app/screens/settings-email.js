/**
 * Settings → Email: who emails come from, the footer, the two connections (marketing and
 * transactional) with their keys and webhook addresses, tracking, double opt-in and the
 * sending speed. Keys are write-only: the screen only ever shows whether one is saved.
 */
import { Button, ClipboardButton, Notice, SelectControl, Spinner, TextControl } from '@wordpress/components';
import { DataForm } from '@wordpress/dataviews/wp';
import { useEffect, useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

import { normalizeError, post, request } from '../api';
import DnsRecords from '../components/dns-records';
import data from '../data';
import { notify } from '../notices';

const SECRET_LABELS = () => ( {
	ses_key_id: __( 'Access key ID', 'stedica-crm' ),
	ses_secret: __( 'Secret access key', 'stedica-crm' ),
	postmark_key: __( 'Server API token', 'stedica-crm' ),
	sendgrid_key: __( 'API key', 'stedica-crm' ),
	sendgrid_webhook_key: __( 'Event Webhook verification key', 'stedica-crm' ),
	mailgun_key: __( 'API key', 'stedica-crm' ),
	mailgun_webhook_key: __( 'Webhook signing key', 'stedica-crm' ),
	brevo_key: __( 'API key', 'stedica-crm' ),
	resend_key: __( 'API key', 'stedica-crm' ),
	resend_webhook_secret: __( 'Webhook signing secret', 'stedica-crm' ),
} );

export function secretStatus( status, name ) {
	const constant = `STEDICA_CRM_${ name.toUpperCase() }`;
	switch ( status ) {
		case 'constant':
			/* translators: %s: PHP constant name. */
			return sprintf( __( 'Set in wp-config.php (%s).', 'stedica-crm' ), constant );
		case 'saved':
			return __( 'Saved. Type a new one to replace it.', 'stedica-crm' );
		case 'unreadable':
			return __( 'Saved, but it can no longer be read (the site’s security keys changed). Enter it again.', 'stedica-crm' );
		default:
			/* translators: %s: PHP constant name. */
			return sprintf( __( 'Not set. You can also define %s in wp-config.php, which keeps it out of the database.', 'stedica-crm' ), constant );
	}
}

function Provider( { provider, connections, values, onChange, onSecrets } ) {
	const [ typed, setTyped ] = useState( {} );
	const [ saving, setSaving ] = useState( false );
	const labels = SECRET_LABELS();
	const names = [ ...provider.secrets, ...provider.webhook_secrets ];

	async function saveKeys() {
		setSaving( true );
		try {
			const result = await post( '/email/secrets', { secrets: typed } );
			onSecrets( result.secrets );
			setTyped( {} );
			notify( __( 'Keys saved.', 'stedica-crm' ) );
		} catch ( rejection ) {
			notify( ( await normalizeError( rejection ) ).message );
		} finally {
			setSaving( false );
		}
	}

	return (
		<fieldset className="scrm-fieldset scrm-provider">
			<legend>{ provider.label }</legend>
			{ names.map( ( name ) => (
				<TextControl
					key={ name }
					label={ labels[ name ] || name }
					help={ secretStatus( connections.secrets[ name ], name ) }
					type="password"
					autoComplete="new-password"
					value={ typed[ name ] || '' }
					onChange={ ( value ) => setTyped( ( previous ) => ( { ...previous, [ name ]: value } ) ) }
					disabled={ connections.secrets[ name ] === 'constant' }
					__next40pxDefaultSize
					__nextHasNoMarginBottom
				/>
			) ) }
			{ names.length > 0 && (
				<Button variant="secondary" onClick={ saveKeys } isBusy={ saving } disabled={ saving || ! Object.values( typed ).some( ( v ) => v.trim() ) } __next40pxDefaultSize>
					{ __( 'Save keys', 'stedica-crm' ) }
				</Button>
			) }
			{ provider.key === 'ses' && (
				<TextControl label={ __( 'AWS region', 'stedica-crm' ) } help={ __( 'Where your SES account sends from, such as us-east-1 or eu-west-1.', 'stedica-crm' ) } value={ values.email_ses_region } onChange={ ( email_ses_region ) => onChange( { email_ses_region } ) } __next40pxDefaultSize __nextHasNoMarginBottom />
			) }
			{ provider.key === 'mailgun' && (
				<>
					<TextControl label={ __( 'Sending domain', 'stedica-crm' ) } help={ __( 'The domain you verified in Mailgun, such as mg.example.com.', 'stedica-crm' ) } value={ values.email_mailgun_domain } onChange={ ( email_mailgun_domain ) => onChange( { email_mailgun_domain } ) } __next40pxDefaultSize __nextHasNoMarginBottom />
					<SelectControl
						label={ __( 'Region', 'stedica-crm' ) }
						value={ values.email_mailgun_region }
						options={ [
							{ value: 'us', label: __( 'United States', 'stedica-crm' ) },
							{ value: 'eu', label: __( 'European Union', 'stedica-crm' ) },
						] }
						onChange={ ( email_mailgun_region ) => onChange( { email_mailgun_region } ) }
						__next40pxDefaultSize
						__nextHasNoMarginBottom
					/>
				</>
			) }
			{ provider.webhook_url && (
				<div className="scrm-webhook">
					<p>
						{ /* translators: %s: provider name. */ sprintf( __( 'So bounces and spam complaints reach the CRM, add this address in %s for bounce, complaint and unsubscribe events:', 'stedica-crm' ), provider.label ) }
					</p>
					<code className="scrm-webhook__url">{ provider.webhook_url }</code>
					<ClipboardButton variant="tertiary" text={ provider.webhook_url } onCopy={ () => notify( __( 'Copied.', 'stedica-crm' ) ) }>
						{ __( 'Copy', 'stedica-crm' ) }
					</ClipboardButton>
					<p className="scrm-hint">{ __( 'The address contains a secret: share it only with the provider.', 'stedica-crm' ) }</p>
				</div>
			) }
		</fieldset>
	);
}

function TestConnection() {
	const [ kind, setKind ] = useState( 'marketing' );
	const [ email, setEmail ] = useState( data.user?.email || '' );
	const [ busy, setBusy ] = useState( false );
	async function send() {
		setBusy( true );
		try {
			await post( '/email/test-connection', { kind, email: email.trim() } );
			/* translators: %s: email address. */
			notify( sprintf( __( 'Test sent to %s. Check the inbox and the spam folder.', 'stedica-crm' ), email.trim() ) );
		} catch ( rejection ) {
			notify( ( await normalizeError( rejection ) ).message );
		} finally {
			setBusy( false );
		}
	}
	return (
		<div className="scrm-inline-add">
			<SelectControl
				label={ __( 'Connection', 'stedica-crm' ) }
				value={ kind }
				options={ [
					{ value: 'marketing', label: __( 'Marketing', 'stedica-crm' ) },
					{ value: 'transactional', label: __( 'Transactional', 'stedica-crm' ) },
				] }
				onChange={ setKind }
				__next40pxDefaultSize
				__nextHasNoMarginBottom
			/>
			<TextControl label={ __( 'Send a test to', 'stedica-crm' ) } type="email" value={ email } onChange={ setEmail } __next40pxDefaultSize __nextHasNoMarginBottom />
			<Button variant="secondary" onClick={ send } isBusy={ busy } disabled={ busy || ! /\S+@\S+\.\S+/.test( email ) } __next40pxDefaultSize>
				{ __( 'Send test', 'stedica-crm' ) }
			</Button>
		</div>
	);
}

export default function EmailSettings() {
	const [ saved, setSaved ] = useState( null );
	const [ connections, setConnections ] = useState( null );
	const [ edits, setEdits ] = useState( {} );
	const [ saving, setSaving ] = useState( false );
	const [ error, setError ] = useState( null );
	const [ checkingDns, setCheckingDns ] = useState( false );

	const checkDns = async () => {
		setCheckingDns( true );
		try {
			const dns = await request( '/email/dns?fresh=1' );
			setConnections( ( current ) => ( { ...current, dns } ) );
		} catch ( failure ) {
			setError( ( await normalizeError( failure ) ).message );
		} finally {
			setCheckingDns( false );
		}
	};

	const load = () =>
		Promise.all( [ request( '/settings' ), request( '/email/connections' ) ] )
			.then( ( [ settings, found ] ) => {
				setSaved( settings );
				setConnections( found );
			} )
			.catch( async ( failure ) => setError( ( await normalizeError( failure ) ).message ) );
	useEffect( () => {
		load();
	}, [] );

	const providerOptions = useMemo( () => ( connections?.providers || [] ).map( ( p ) => ( { value: p.key, label: p.label } ) ), [ connections ] );

	if ( ! saved || ! connections ) {
		return error ? <p role="alert">{ error }</p> : <Spinner />;
	}
	const values = { ...saved, ...edits };
	const change = ( patch ) => setEdits( ( previous ) => ( { ...previous, ...patch } ) );
	const inUse = [ ...new Set( [ values.email_marketing, values.email_transactional ] ) ].filter( ( key ) => key !== 'wp_mail' );

	async function save( event ) {
		event.preventDefault();
		setSaving( true );
		setError( null );
		try {
			setSaved( await request( '/settings', { method: 'POST', data: edits } ) );
			setEdits( {} );
			setConnections( await request( '/email/connections' ) );
			notify( __( 'Settings saved.', 'stedica-crm' ) );
		} catch ( failure ) {
			setError( ( await normalizeError( failure ) ).message );
		} finally {
			setSaving( false );
		}
	}

	const form = ( fields ) => <DataForm data={ values } fields={ fields } form={ { layout: { type: 'regular' }, fields: fields.map( ( f ) => f.id ) } } onChange={ change } />;
	const sender = [
		{ id: 'email_from_name', label: __( 'From name', 'stedica-crm' ), type: 'text', description: __( 'Empty uses the site title.', 'stedica-crm' ) },
		{ id: 'email_from_email', label: __( 'From address', 'stedica-crm' ), type: 'email', description: __( 'Use an address on your own domain, verified with your provider. Empty uses the site’s admin address.', 'stedica-crm' ) },
		{ id: 'email_reply_to', label: __( 'Reply-to address', 'stedica-crm' ), type: 'email' },
		{ id: 'email_postal_address', label: __( 'Postal address', 'stedica-crm' ), type: 'text', Edit: 'textarea', description: __( 'Shown in every campaign’s footer. Anti-spam laws such as CAN-SPAM require it; campaigns cannot be sent without it.', 'stedica-crm' ) },
		{ id: 'email_footer', label: __( 'Footer text', 'stedica-crm' ), type: 'text', Edit: 'textarea', description: __( 'Optional: why people get your emails, such as “You signed up on our website.”', 'stedica-crm' ) },
	];
	const behaviour = [
		{ id: 'email_track_clicks', label: __( 'Track clicks', 'stedica-crm' ), type: 'boolean', description: __( 'Links go through your site first, so the CRM knows who clicked. Scoring rules can count clicks towards engagement.', 'stedica-crm' ) },
		{ id: 'email_track_opens', label: __( 'Track opens', 'stedica-crm' ), type: 'boolean', description: __( 'Adds an invisible image. Apple Mail and some security tools load it on their own, so opens are only an estimate and never count towards scores.', 'stedica-crm' ) },
		{ id: 'email_double_opt_in', label: __( 'Ask form sign-ups to confirm (double opt-in)', 'stedica-crm' ), type: 'boolean', description: __( 'People who join a list through a form get an email with a confirmation link and stay “waiting” until they click it. Imports and contacts you add yourself are not affected.', 'stedica-crm' ) },
		{ id: 'email_fallback', label: __( 'Use WordPress mail when a provider fails', 'stedica-crm' ), type: 'boolean', description: __( 'If the provider refuses a message or cannot be reached, send it with wp_mail() instead of reporting it as failed.', 'stedica-crm' ) },
		{
			id: 'email_hourly_limit',
			label: __( 'Emails per hour (0 = automatic)', 'stedica-crm' ),
			type: 'integer',
			isValid: { min: 0, max: 100000 },
			/* translators: %d: emails per hour. */
			description: sprintf( __( 'Automatic is 300 an hour through WordPress mail and 3,000 through a provider. Now: %d an hour.', 'stedica-crm' ), connections.hourly_limit ),
		},
		{ id: 'email_dkim_selector', label: __( 'DKIM selector (optional)', 'stedica-crm' ), type: 'text', description: __( 'The selector your provider uses, such as “pm” for Postmark, so the check above can look for the DKIM record.', 'stedica-crm' ) },
	];

	return (
		<form className="scrm-settings scrm-email-settings" onSubmit={ save } noValidate>
			{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
			{ ! connections.encryption && <Notice status="warning" isDismissible={ false }>{ __( 'This server cannot encrypt saved keys (the sodium extension is missing). Define the keys in wp-config.php instead.', 'stedica-crm' ) }</Notice> }
			<section className="scrm-card">
				<h2 className="scrm-card__title">{ __( 'Sender and footer', 'stedica-crm' ) }</h2>
				{ form( sender ) }
				<DnsRecords check={ connections.dns } checking={ checkingDns } onCheck={ checkDns } />
			</section>
			<section className="scrm-card">
				<h2 className="scrm-card__title">{ __( 'Connections', 'stedica-crm' ) }</h2>
				<p className="scrm-muted">{ __( 'Campaigns and cart recovery emails use the marketing connection. Confirmations, tests and one-to-one emails use the transactional one. WordPress mail works with any SMTP plugin you already use.', 'stedica-crm' ) }</p>
				<div className="scrm-form__grid">
					<SelectControl label={ __( 'Marketing', 'stedica-crm' ) } value={ values.email_marketing } options={ providerOptions } onChange={ ( email_marketing ) => change( { email_marketing } ) } __next40pxDefaultSize __nextHasNoMarginBottom />
					<SelectControl label={ __( 'Transactional', 'stedica-crm' ) } value={ values.email_transactional } options={ providerOptions } onChange={ ( email_transactional ) => change( { email_transactional } ) } __next40pxDefaultSize __nextHasNoMarginBottom />
				</div>
				{ inUse.map( ( key ) => {
					const provider = connections.providers.find( ( p ) => p.key === key );
					return provider ? <Provider key={ key } provider={ provider } connections={ connections } values={ values } onChange={ change } onSecrets={ ( secrets ) => setConnections( { ...connections, secrets } ) } /> : null;
				} ) }
				{ Object.keys( edits ).some( ( key ) => [ 'email_marketing', 'email_transactional' ].includes( key ) ) ? (
					<p className="scrm-hint">{ __( 'Save the settings, then send a test.', 'stedica-crm' ) }</p>
				) : (
					<TestConnection />
				) }
			</section>
			<section className="scrm-card">
				<h2 className="scrm-card__title">{ __( 'Tracking, sign-ups and speed', 'stedica-crm' ) }</h2>
				{ form( behaviour ) }
			</section>
			<div className="scrm-form__actions">
				<Button variant="primary" type="submit" isBusy={ saving } disabled={ saving || Object.keys( edits ).length === 0 } __next40pxDefaultSize>
					{ __( 'Save settings', 'stedica-crm' ) }
				</Button>
			</div>
		</form>
	);
}
