/**
 * Settings, Mailboxes: shared mailboxes the CRM reads for mail from and to contacts.
 * Passwords are sent once and never shown again.
 */
import { Button, CheckboxControl, Modal, Notice, SelectControl, Spinner, TextareaControl, TextControl } from '@wordpress/components';
import { useCallback, useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

import { normalizeError, post, request } from '../api';
import { formatCount } from '../components/migration';
import { listSeparator, timeAgo } from '../i18n';
import { notify } from '../notices';

const SECURITY = () => [
	{ value: 'ssl', label: __( 'SSL/TLS (port 993)', 'stedica-crm' ) },
	{ value: 'starttls', label: __( 'STARTTLS (port 143)', 'stedica-crm' ) },
	{ value: 'none', label: __( 'None: only a mail bridge on this server', 'stedica-crm' ) },
];

const EMPTY = { label: '', email: '', host: '', port: 993, security: 'ssl', username: '', password: '', folders: 'INBOX', active: true };

/**
 * Adds or edits a mailbox, with a connection test.
 *
 * @param {Object}   props
 * @param {Object}   props.mailbox  Saved mailbox, or null for a new one.
 * @param {Function} props.onClose  Closes the form.
 * @param {Function} props.onSaved  Receives the saved mailbox.
 */
function MailboxForm( { mailbox, onClose, onSaved } ) {
	const [ values, setValues ] = useState( mailbox ? { ...EMPTY, ...mailbox, password: '' } : EMPTY );
	const [ busy, setBusy ] = useState( '' );
	const [ error, setError ] = useState( null );
	const [ tested, setTested ] = useState( null );
	const set = ( key ) => ( value ) => {
		setTested( null );
		setValues( ( previous ) => {
			const next = { ...previous, [ key ]: value };
			if ( key === 'security' && [ 993, 143 ].includes( Number( previous.port ) ) ) {
				next.port = value === 'ssl' ? 993 : 143;
			}
			return next;
		} );
	};
	const payload = () => {
		const data = { ...values, port: Number( values.port ) || 0 };
		if ( ! data.password ) {
			delete data.password;
		}
		return data;
	};

	async function test() {
		setBusy( 'test' );
		setError( null );
		try {
			setTested( await post( '/mailboxes/test', { ...payload(), id: mailbox?.id ?? 0 } ) );
		} catch ( failure ) {
			setError( ( await normalizeError( failure ) ).message );
		} finally {
			setBusy( '' );
		}
	}

	async function save( event ) {
		event.preventDefault();
		setBusy( 'save' );
		setError( null );
		try {
			const saved = mailbox ? await post( `/mailboxes/${ mailbox.id }`, payload() ) : await post( '/mailboxes', payload() );
			notify( __( 'Mailbox saved.', 'stedica-crm' ) );
			onSaved( saved );
		} catch ( failure ) {
			setError( ( await normalizeError( failure ) ).message );
			setBusy( '' );
		}
	}

	return (
		<Modal title={ mailbox ? __( 'Edit mailbox', 'stedica-crm' ) : __( 'Add a mailbox', 'stedica-crm' ) } onRequestClose={ onClose } size="medium">
			<form className="scrm-form" onSubmit={ save } noValidate>
				{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
				<TextControl label={ __( 'Email address', 'stedica-crm' ) } type="email" value={ values.email } onChange={ set( 'email' ) } help={ __( 'Mail sent from this address counts as sent by your team.', 'stedica-crm' ) } __next40pxDefaultSize __nextHasNoMarginBottom />
				<TextControl label={ __( 'Name', 'stedica-crm' ) } value={ values.label } onChange={ set( 'label' ) } placeholder={ __( 'Sales', 'stedica-crm' ) } __next40pxDefaultSize __nextHasNoMarginBottom />
				<div className="scrm-two">
					<TextControl label={ __( 'IMAP server', 'stedica-crm' ) } value={ values.host } onChange={ set( 'host' ) } placeholder="imap.example.com" __next40pxDefaultSize __nextHasNoMarginBottom />
					<TextControl label={ __( 'Port', 'stedica-crm' ) } type="number" min={ 1 } max={ 65535 } value={ String( values.port ) } onChange={ set( 'port' ) } __next40pxDefaultSize __nextHasNoMarginBottom />
				</div>
				<SelectControl label={ __( 'Security', 'stedica-crm' ) } value={ values.security } options={ SECURITY() } onChange={ set( 'security' ) } __next40pxDefaultSize __nextHasNoMarginBottom />
				<TextControl label={ __( 'User name', 'stedica-crm' ) } value={ values.username } onChange={ set( 'username' ) } help={ __( 'Usually the email address.', 'stedica-crm' ) } autoComplete="off" __next40pxDefaultSize __nextHasNoMarginBottom />
				<TextControl
					label={ __( 'Password', 'stedica-crm' ) }
					type="password"
					value={ values.password }
					onChange={ set( 'password' ) }
					autoComplete="new-password"
					placeholder={ mailbox?.password_set ? __( 'Saved. Leave empty to keep it.', 'stedica-crm' ) : '' }
					help={ __( 'Use an app password where your provider offers one. It is stored encrypted and never shown again.', 'stedica-crm' ) }
					__next40pxDefaultSize
					__nextHasNoMarginBottom
				/>
				<TextareaControl label={ __( 'Folders', 'stedica-crm' ) } value={ values.folders } onChange={ set( 'folders' ) } rows={ 2 } help={ __( 'One per line, up to five. Add your Sent folder to log mail you send from your own email program.', 'stedica-crm' ) } __nextHasNoMarginBottom />
				<CheckboxControl label={ __( 'Read this mailbox', 'stedica-crm' ) } checked={ !! values.active } onChange={ set( 'active' ) } __nextHasNoMarginBottom />
				{ tested && tested.ok && (
					<Notice status="success" isDismissible={ false }>
						{ __( 'Connected and signed in.', 'stedica-crm' ) }{ ' ' }
						{ Object.entries( tested.folders )
							.map( ( [ folder, count ] ) => /* translators: 1: folder name, 2: number of messages. */ sprintf( _n( '%1$s: %2$s message', '%1$s: %2$s messages', count, 'stedica-crm' ), folder, formatCount( count ) ) )
							.join( listSeparator() ) }
					</Notice>
				) }
				{ tested && ! tested.ok && <Notice status="error" isDismissible={ false }>{ tested.error }</Notice> }
				<div className="scrm-form__actions">
					<Button variant="tertiary" onClick={ onClose } __next40pxDefaultSize>
						{ __( 'Cancel', 'stedica-crm' ) }
					</Button>
					<Button variant="secondary" onClick={ test } isBusy={ busy === 'test' } disabled={ !! busy } __next40pxDefaultSize>
						{ __( 'Test connection', 'stedica-crm' ) }
					</Button>
					<Button variant="primary" type="submit" isBusy={ busy === 'save' } disabled={ !! busy } __next40pxDefaultSize>
						{ __( 'Save mailbox', 'stedica-crm' ) }
					</Button>
				</div>
			</form>
		</Modal>
	);
}

export default function MailboxesSettings() {
	const [ mailboxes, setMailboxes ] = useState( null );
	const [ error, setError ] = useState( null );
	const [ editing, setEditing ] = useState( undefined );
	const [ deleting, setDeleting ] = useState( null );
	const [ checking, setChecking ] = useState( 0 );

	const load = useCallback(
		() =>
			request( '/mailboxes' )
				.then( ( payload ) => setMailboxes( payload.mailboxes ) )
				.catch( async ( failure ) => setError( ( await normalizeError( failure ) ).message ) ),
		[]
	);
	useEffect( () => {
		load();
	}, [ load ] );

	async function check( mailbox ) {
		setChecking( mailbox.id );
		try {
			const result = await post( `/mailboxes/${ mailbox.id }/check` );
			notify(
				result.error
					? result.error
					: /* translators: %d: number of emails. */ sprintf( _n( 'Checked. %d email logged.', 'Checked. %d emails logged.', result.logged, 'stedica-crm' ), result.logged )
			);
			load();
		} catch ( failure ) {
			notify( ( await normalizeError( failure ) ).message );
		} finally {
			setChecking( 0 );
		}
	}

	async function remove( mailbox ) {
		try {
			await request( `/mailboxes/${ mailbox.id }`, { method: 'DELETE' } );
			notify( __( 'Mailbox deleted.', 'stedica-crm' ) );
			setDeleting( null );
			load();
		} catch ( failure ) {
			notify( ( await normalizeError( failure ) ).message );
		}
	}

	if ( ! mailboxes ) {
		return error ? <p role="alert">{ error }</p> : <Spinner />;
	}

	return (
		<section className="scrm-card scrm-settings scrm-mailboxes">
			<h2 className="scrm-card__title">{ __( 'Mailboxes', 'stedica-crm' ) }</h2>
			<p className="scrm-muted">
				{ __( 'The CRM reads these mailboxes every five minutes and logs each email from or to one of your contacts on that contact’s timeline, with replies linked to the email they answer. Mail from anyone else is ignored and nobody is added as a contact. Mail is never marked as read, moved or deleted.', 'stedica-crm' ) }
			</p>
			<p className="scrm-hint">
				{ __( 'Everyone who can see a contact can read the email logged on it. To log mail you send from your own email program, put the address of a mailbox listed here in Bcc, or add your Sent folder.', 'stedica-crm' ) }
			</p>
			{ mailboxes.length === 0 && <p>{ __( 'No mailboxes yet.', 'stedica-crm' ) }</p> }
			<ul className="scrm-mailbox-list">
				{ mailboxes.map( ( mailbox ) => (
					<li key={ mailbox.id } className="scrm-mailbox">
						<div className="scrm-mailbox__main">
							<strong>{ mailbox.label || mailbox.email }</strong>
							<span className="scrm-muted">
								{ mailbox.label ? `${ mailbox.email } · ` : '' }
								{ mailbox.host }
							</span>
							<span className="scrm-hint">
								{ ! mailbox.active && <span className="scrm-chip">{ __( 'Off', 'stedica-crm' ) }</span> }{ ' ' }
								{ mailbox.checked_at
									? /* translators: 1: when the mailbox was last checked, e.g. "5 minutes ago", 2: number of emails logged. */ sprintf( _n( 'Checked %1$s · %2$s email logged', 'Checked %1$s · %2$s emails logged', mailbox.logged, 'stedica-crm' ), timeAgo( mailbox.checked_at ), formatCount( mailbox.logged ) )
									: __( 'Not checked yet.', 'stedica-crm' ) }
							</span>
							{ mailbox.last_error && <Notice status="error" isDismissible={ false }>{ mailbox.last_error }</Notice> }
						</div>
						<div className="scrm-mailbox__actions">
							<Button variant="secondary" size="compact" onClick={ () => check( mailbox ) } isBusy={ checking === mailbox.id } disabled={ !! checking || ! mailbox.active }>
								{ __( 'Check now', 'stedica-crm' ) }
							</Button>
							<Button variant="tertiary" size="compact" onClick={ () => setEditing( mailbox ) }>
								{ __( 'Edit', 'stedica-crm' ) }
							</Button>
							<Button variant="tertiary" size="compact" isDestructive onClick={ () => setDeleting( mailbox ) }>
								{ __( 'Delete', 'stedica-crm' ) }
							</Button>
						</div>
					</li>
				) ) }
			</ul>
			<div className="scrm-form__actions">
				<Button variant="primary" onClick={ () => setEditing( null ) } __next40pxDefaultSize>
					{ __( 'Add a mailbox', 'stedica-crm' ) }
				</Button>
			</div>
			{ editing !== undefined && (
				<MailboxForm
					mailbox={ editing }
					onClose={ () => setEditing( undefined ) }
					onSaved={ () => {
						setEditing( undefined );
						load();
					} }
				/>
			) }
			{ deleting && (
				<Modal title={ __( 'Delete mailbox', 'stedica-crm' ) } onRequestClose={ () => setDeleting( null ) } size="small">
					<p>
						{ /* translators: %s: mailbox name or address. */ sprintf( __( 'Stop reading “%s”? Email already logged stays on the timelines.', 'stedica-crm' ), deleting.label || deleting.email ) }
					</p>
					<div className="scrm-form__actions">
						<Button variant="tertiary" onClick={ () => setDeleting( null ) } __next40pxDefaultSize>
							{ __( 'Cancel', 'stedica-crm' ) }
						</Button>
						<Button variant="primary" isDestructive onClick={ () => remove( deleting ) } __next40pxDefaultSize>
							{ __( 'Delete', 'stedica-crm' ) }
						</Button>
					</div>
				</Modal>
			) }
		</section>
	);
}
