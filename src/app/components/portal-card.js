/**
 * The contact page's Client portal card: giving or removing access to the portal, and the
 * files shared with the contact through it.
 */
import { Button, FormFileUpload, Modal, Notice, Spinner, TextareaControl } from '@wordpress/components';
import { dateI18n, getSettings } from '@wordpress/date';
import { useCallback, useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { trash, upload as uploadIcon } from '@wordpress/icons';

import { normalizeError, post, request } from '../api';
import { can } from '../data';
import { listSeparator, timeAgo } from '../i18n';
import { formatBytes } from '../money';
import { notify } from '../notices';

const day = ( iso ) => ( iso ? dateI18n( getSettings().formats.date, iso ) : '' );

function GrantDialog( { contact, account, onClose, onDone } ) {
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( null );

	async function grant() {
		setBusy( true );
		setError( null );
		try {
			const result = await post( `/contacts/${ contact.id }/portal`, { confirm: !! account } );
			if ( result.needs_confirm ) {
				// An account appeared since the card loaded: show it before going on.
				onDone( null, result.account );
				return;
			}
			onDone( result );
		} catch ( failure ) {
			setError( ( await normalizeError( failure ) ).message );
			setBusy( false );
		}
	}

	return (
		<Modal title={ __( 'Give portal access', 'stedica-crm' ) } onRequestClose={ onClose } size="medium">
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			{ account ? (
				<>
					<p>{ __( 'An account with this email address already exists:', 'stedica-crm' ) }</p>
					<dl className="scrm-details">
						<div className="scrm-details__row">
							<dt>{ __( 'Username', 'stedica-crm' ) }</dt>
							<dd>{ account.login }</dd>
						</div>
						<div className="scrm-details__row">
							<dt>{ __( 'Name', 'stedica-crm' ) }</dt>
							<dd>{ account.name }</dd>
						</div>
						<div className="scrm-details__row">
							<dt>{ __( 'Email', 'stedica-crm' ) }</dt>
							<dd>{ account.email }</dd>
						</div>
						<div className="scrm-details__row">
							<dt>{ __( 'Registered', 'stedica-crm' ) }</dt>
							<dd>{ day( account.registered ) }</dd>
						</div>
						<div className="scrm-details__row">
							<dt>{ __( 'Role', 'stedica-crm' ) }</dt>
							<dd>{ account.roles.join( listSeparator() ) || '—' }</dd>
						</div>
					</dl>
					{ account.staff && (
						<Notice status="warning" isDismissible={ false }>
							{ __( 'This account belongs to someone who can use the CRM.', 'stedica-crm' ) }
						</Notice>
					) }
					<p>{ __( 'Give access only if you are sure this account is this person’s. Whoever can sign in to it will see this contact’s quotes, invoices and shared files.', 'stedica-crm' ) }</p>
				</>
			) : (
				<p>
					{ sprintf(
						/* translators: %s: email address. */
						__( 'This makes a WordPress account for %s, and WordPress emails them a link to set their password. They then sign in to the client portal with it.', 'stedica-crm' ),
						contact.email
					) }
				</p>
			) }
			<div className="scrm-form__actions">
				<Button variant="tertiary" onClick={ onClose } __next40pxDefaultSize>
					{ __( 'Cancel', 'stedica-crm' ) }
				</Button>
				<Button variant="primary" onClick={ grant } isBusy={ busy } disabled={ busy } __next40pxDefaultSize>
					{ account ? __( 'Yes, give access', 'stedica-crm' ) : __( 'Make the account and email them', 'stedica-crm' ) }
				</Button>
			</div>
		</Modal>
	);
}

function ShareDialog( { contactId, maxSize, onClose, onDone } ) {
	const [ file, setFile ] = useState( null );
	const [ note, setNote ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( null );

	async function share() {
		setBusy( true );
		setError( null );
		try {
			const body = new window.FormData();
			body.append( 'file', file, file.name );
			body.append( 'note', note );
			onDone( await request( `/contacts/${ contactId }/files`, { method: 'POST', body } ) );
		} catch ( failure ) {
			setError( ( await normalizeError( failure ) ).message );
			setBusy( false );
		}
	}

	const tooBig = file && file.size > maxSize;
	return (
		<Modal title={ __( 'Share a file', 'stedica-crm' ) } onRequestClose={ onClose } size="medium">
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			<div className="scrm-form">
				<div className="scrm-portal-share__file">
					<FormFileUpload onChange={ ( event ) => setFile( event.target.files?.[ 0 ] || null ) } render={ ( { openFileDialog } ) => (
						<Button variant="secondary" icon={ uploadIcon } onClick={ openFileDialog } __next40pxDefaultSize>
							{ file ? __( 'Choose another file', 'stedica-crm' ) : __( 'Choose a file', 'stedica-crm' ) }
						</Button>
					) } />
					{ file && (
						<span>
							{ file.name } <span className="scrm-muted">{ formatBytes( file.size ) }</span>
						</span>
					) }
				</div>
				{ tooBig && (
					<Notice status="error" isDismissible={ false }>
						{ /* translators: %s: largest file size, e.g. 64 MB. */ sprintf( __( 'Files can be up to %s.', 'stedica-crm' ), formatBytes( maxSize ) ) }
					</Notice>
				) }
				<TextareaControl label={ __( 'Note for them (optional)', 'stedica-crm' ) } value={ note } onChange={ setNote } rows={ 2 } maxLength={ 500 } __nextHasNoMarginBottom />
				<p className="scrm-hint">{ __( 'Only this person, signed in to the client portal, and staff who can see this contact can download it.', 'stedica-crm' ) }</p>
			</div>
			<div className="scrm-form__actions">
				<Button variant="tertiary" onClick={ onClose } __next40pxDefaultSize>
					{ __( 'Cancel', 'stedica-crm' ) }
				</Button>
				<Button variant="primary" onClick={ share } isBusy={ busy } disabled={ busy || ! file || tooBig } __next40pxDefaultSize>
					{ __( 'Share', 'stedica-crm' ) }
				</Button>
			</div>
		</Modal>
	);
}

export default function PortalCard( { contact, onChanged } ) {
	const [ state, setState ] = useState( null );
	const [ error, setError ] = useState( null );
	const [ granting, setGranting ] = useState( null );
	const [ sharing, setSharing ] = useState( false );
	const [ busy, setBusy ] = useState( false );

	const load = useCallback(
		() =>
			request( `/contacts/${ contact.id }/portal` )
				.then( setState )
				.catch( async ( failure ) => setError( ( await normalizeError( failure ) ).message ) ),
		[ contact.id ]
	);
	useEffect( () => {
		load();
	}, [ load ] );

	async function act( promise, message ) {
		setBusy( true );
		try {
			setState( await promise );
			notify( message );
			onChanged?.();
		} catch ( failure ) {
			notify( ( await normalizeError( failure ) ).message );
		} finally {
			setBusy( false );
		}
	}

	async function copy() {
		try {
			await window.navigator.clipboard.writeText( state.page_url );
			notify( __( 'Link copied.', 'stedica-crm' ) );
		} catch {
			window.prompt( __( 'Copy this link:', 'stedica-crm' ), state.page_url ); // eslint-disable-line no-alert
		}
	}

	const editable = can( 'edit' );
	let body;
	if ( error ) {
		body = <p role="alert">{ error }</p>;
	} else if ( ! state ) {
		body = <Spinner />;
	} else {
		body = (
			<>
				{ ! state.page_url && (
					<Notice status="warning" isDismissible={ false }>
						{ __( 'There is no portal page yet. Add the “Stedica CRM client portal” block to a published page, and clients sign in there.', 'stedica-crm' ) }
					</Notice>
				) }
				{ state.access ? (
					<p>
						<span className="scrm-chip scrm-chip--doc-accepted">{ __( 'Has access', 'stedica-crm' ) }</span>{ ' ' }
						{ /* translators: %s: username of a WordPress account. */ sprintf( __( 'Signs in as %s.', 'stedica-crm' ), state.account?.login ) }
					</p>
				) : (
					<p className="scrm-muted">
						{ ! contact.email && __( 'Add an email address to give this person access to the client portal.', 'stedica-crm' ) }
						{ contact.email && state.account && /* translators: %s: username of a WordPress account. */ sprintf( __( 'No access yet. An account with this email address exists (%s).', 'stedica-crm' ), state.account.login ) }
						{ contact.email && ! state.account && __( 'No access yet. Giving access makes an account, and WordPress emails them a link to set their password.', 'stedica-crm' ) }
					</p>
				) }
				<div className="scrm-card__actions">
					{ editable && ! state.access && contact.email && (
						<Button variant="secondary" onClick={ () => setGranting( { account: state.account } ) } disabled={ busy } size="compact">
							{ __( 'Give access…', 'stedica-crm' ) }
						</Button>
					) }
					{ state.access && state.page_url && (
						<Button variant="secondary" onClick={ copy } size="compact">
							{ __( 'Copy portal link', 'stedica-crm' ) }
						</Button>
					) }
					{ editable && state.access && (
						<Button
							variant="tertiary"
							isDestructive
							disabled={ busy }
							size="compact"
							onClick={ () => {
								// eslint-disable-next-line no-alert
								if ( window.confirm( __( 'Remove their access to the client portal? Their account stays, and you can give access again.', 'stedica-crm' ) ) ) {
									act( request( `/contacts/${ contact.id }/portal`, { method: 'DELETE' } ), __( 'Portal access removed.', 'stedica-crm' ) );
								}
							} }
						>
							{ __( 'Remove access', 'stedica-crm' ) }
						</Button>
					) }
				</div>

				<div className="scrm-card__head scrm-portal-files__head">
					<h3 className="scrm-card__subtitle">{ __( 'Shared files', 'stedica-crm' ) }</h3>
					{ editable && (
						<Button variant="secondary" icon={ uploadIcon } onClick={ () => setSharing( true ) } size="compact">
							{ __( 'Share a file', 'stedica-crm' ) }
						</Button>
					) }
				</div>
				{ state.files.length === 0 ? (
					<p className="scrm-muted">{ __( 'Nothing shared yet. Files you share show in their client portal.', 'stedica-crm' ) }</p>
				) : (
					<ul className="scrm-portal-files">
						{ state.files.map( ( file ) => (
							<li key={ file.id }>
								<div>
									<a href={ file.url }>{ file.name }</a>
									<span className="scrm-muted">
										{ [
											formatBytes( file.size ),
											file.created_by
												? /* translators: 1: relative time, e.g. 3 days ago, 2: user name. */ sprintf( __( 'shared %1$s by %2$s', 'stedica-crm' ), timeAgo( file.created_at ), file.created_by )
												: /* translators: %s: relative time, e.g. 3 days ago. */ sprintf( __( 'shared %s', 'stedica-crm' ), timeAgo( file.created_at ) ),
											file.downloaded_at
												? /* translators: %s: relative time, e.g. 3 days ago. */ sprintf( __( 'downloaded %s', 'stedica-crm' ), timeAgo( file.downloaded_at ) )
												: __( 'not downloaded yet', 'stedica-crm' ),
										].join( listSeparator() ) }
									</span>
									{ file.note && <span>{ file.note }</span> }
								</div>
								{ editable && (
									<Button
										icon={ trash }
										label={ __( 'Stop sharing and delete', 'stedica-crm' ) }
										isDestructive
										size="small"
										disabled={ busy }
										onClick={ () => {
											// eslint-disable-next-line no-alert
											if ( window.confirm( sprintf( /* translators: %s: file name. */ __( 'Stop sharing %s and delete it?', 'stedica-crm' ), file.name ) ) ) {
												act( request( `/contacts/${ contact.id }/files/${ file.id }`, { method: 'DELETE' } ), __( 'File deleted.', 'stedica-crm' ) );
											}
										} }
									/>
								) }
							</li>
						) ) }
					</ul>
				) }
				{ state.files.length > 0 && ! state.access && <p className="scrm-hint">{ __( 'They see these files once they have portal access.', 'stedica-crm' ) }</p> }
			</>
		);
	}

	return (
		<section className="scrm-card scrm-portal-card">
			<h2 className="scrm-card__title">{ __( 'Client portal', 'stedica-crm' ) }</h2>
			{ body }
			{ granting && (
				<GrantDialog
					contact={ contact }
					account={ granting.account }
					onClose={ () => setGranting( null ) }
					onDone={ ( result, account ) => {
						if ( ! result ) {
							setGranting( { account } );
							return;
						}
						setGranting( null );
						setState( result );
						notify( result.created ? __( 'Account made. WordPress emailed them a link to set their password.', 'stedica-crm' ) : __( 'They can now sign in to the client portal.', 'stedica-crm' ) );
						onChanged?.();
					} }
				/>
			) }
			{ sharing && (
				<ShareDialog
					contactId={ contact.id }
					maxSize={ state?.max_size || 0 }
					onClose={ () => setSharing( false ) }
					onDone={ ( result ) => {
						setSharing( false );
						setState( result );
						notify( __( 'File shared.', 'stedica-crm' ) );
						onChanged?.();
					} }
				/>
			) }
		</section>
	);
}
