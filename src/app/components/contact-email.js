/**
 * A contact's email: what campaigns they got and did, whether their address is on the
 * do-not-email list, sign-ups waiting for confirmation, and a dialog to send them a
 * one-to-one email through the CRM (logged on the timeline).
 */
import { Button, ExternalLink, Modal, Notice, Spinner, TextareaControl, TextControl } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

import { normalizeError, post, request } from '../api';
import data, { can } from '../data';
import { formatWhen, sendKinds, sendStatuses } from '../email';
import { composerActions, ExtensionBoundary } from '../extensions';
import { suppressionLabel } from '../filters';
import { timeAgo } from '../i18n';
import { notify } from '../notices';

/**
 * The contact's email activity, or null for someone with nothing to show.
 *
 * @param {number} contactId Contact.
 * @param {number} reloadKey Changes to reload.
 * @return {Object|null|false} Data, null while loading, false on error.
 */
export function useContactEmail( contactId, reloadKey ) {
	const [ state, setState ] = useState( null );
	useEffect( () => {
		let live = true;
		request( `/contacts/${ contactId }/email` )
			.then( ( result ) => live && setState( result ) )
			.catch( () => live && setState( false ) );
		return () => {
			live = false;
		};
	}, [ contactId, reloadKey ] );
	return state;
}

export function EmailCard( { contactId, email, onChanged } ) {
	if ( ! email ) {
		return email === null ? (
			<section className="scrm-card">
				<Spinner />
			</section>
		) : null;
	}
	const { summary, recent, suppression, optins } = email;
	if ( ! summary.sent && ! recent.length && ! suppression && ! optins.length ) {
		return null;
	}
	const statuses = sendStatuses();
	const kinds = sendKinds();

	async function resend( optin ) {
		try {
			await post( `/contacts/${ contactId }/optins/${ optin.id }/resend` );
			notify( __( 'Confirmation email sent again.', 'stedica-crm' ) );
			onChanged();
		} catch ( rejection ) {
			notify( ( await normalizeError( rejection ) ).message );
		}
	}

	return (
		<section className="scrm-card scrm-contact-email">
			<h2 className="scrm-card__title">{ __( 'Email', 'stedica-crm' ) }</h2>
			{ suppression && (
				<Notice status="warning" isDismissible={ false }>
					{ /* translators: 1: reason, such as Bounced, 2: date. */ sprintf( __( 'On the do-not-email list: %1$s, %2$s.', 'stedica-crm' ), suppressionLabel( suppression.reason ), formatWhen( suppression.updated_at, false ) ) }
				</Notice>
			) }
			{ summary.sent > 0 && (
				<p className="scrm-muted">
					{ sprintf(
						/* translators: 1: campaigns received, 2: how many they clicked, 3: when the last one was sent. */
						_n( '%1$d campaign received, %2$d clicked. Last one %3$s.', '%1$d campaigns received, %2$d clicked. Last one %3$s.', summary.sent, 'stedica-crm' ),
						summary.sent,
						summary.clicked,
						timeAgo( summary.last_sent_at )
					) }
				</p>
			) }
			{ optins.map( ( optin ) => (
				<div key={ optin.id } className="scrm-optin">
					<p>{ /* translators: 1: list name, 2: how long ago they signed up. */ sprintf( __( 'Waiting to confirm “%1$s” (signed up %2$s).', 'stedica-crm' ), optin.list_name, timeAgo( optin.created_at ) ) }</p>
					{ can( 'edit' ) && (
						<Button variant="link" onClick={ () => resend( optin ) }>
							{ __( 'Send the confirmation again', 'stedica-crm' ) }
						</Button>
					) }
				</div>
			) ) }
			{ recent.length > 0 && (
				<ul className="scrm-rows scrm-rows--dense">
					{ recent.map( ( send ) => (
						<li key={ send.id } className="scrm-rows__row">
							<span className="scrm-rows__main">
								<strong>{ send.campaign_name || kinds[ send.kind ] || send.kind }</strong>
								<span>
									{ [ statuses[ send.status ], send.clicked_at && __( 'clicked', 'stedica-crm' ), send.status !== 'sent' && send.reason_label ].filter( Boolean ).join( ' · ' ) }
								</span>
							</span>
							<span className="scrm-rows__count scrm-muted">{ timeAgo( send.sent_at || send.queued_at ) }</span>
						</li>
					) ) }
				</ul>
			) }
		</section>
	);
}

/**
 * Writes and sends a one-to-one email. The contact sees the user's name and replies reach
 * the user.
 *
 * @param {Object}   props
 * @param {Object}   props.contact Contact.
 * @param {string}   props.mailto  A mailto: link, to use one's own mail app instead.
 * @param {Function} props.onClose Close; true when an email went.
 */
export function SendEmailDialog( { contact, mailto, onClose } ) {
	const [ subject, setSubject ] = useState( '' );
	const [ body, setBody ] = useState( '' );
	const [ sending, setSending ] = useState( false );
	const [ error, setError ] = useState( null );
	const [ brief, setBrief ] = useState( '' );
	const [ drafting, setDrafting ] = useState( false );
	const [ drafted, setDrafted ] = useState( false );
	const assist = !! data.ai && can( 'edit' );
	composerActions.useRevision();
	const actions = composerActions.all();
	const inline = actions.filter( ( action ) => action.inline );
	const buttons = actions.filter( ( action ) => ! action.inline );
	const [ open, setOpen ] = useState( '' );
	const shared = { contact, subject, body, setSubject, setBody, onClose: () => setOpen( '' ) };

	async function draft() {
		setDrafting( true );
		setError( null );
		try {
			const result = await post( '/ai/draft', { contact_id: contact.id, brief: brief.trim() } );
			setSubject( result.subject || '' );
			setBody( result.body || '' );
			setDrafted( true );
		} catch ( rejection ) {
			setError( ( await normalizeError( rejection ) ).message );
		} finally {
			setDrafting( false );
		}
	}

	async function send() {
		setSending( true );
		setError( null );
		try {
			await post( `/contacts/${ contact.id }/email`, { subject: subject.trim(), body, ai: drafted } );
			notify( __( 'Email sent and logged on the timeline.', 'stedica-crm' ) );
			onClose( true );
		} catch ( rejection ) {
			setError( ( await normalizeError( rejection ) ).message );
			setSending( false );
		}
	}

	return (
		<Modal title={ /* translators: %s: contact name or address. */ sprintf( __( 'Email %s', 'stedica-crm' ), contact.name || contact.email ) } onRequestClose={ () => onClose( false ) } size="medium">
			{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
			<p className="scrm-muted">{ /* translators: %s: email address. */ sprintf( __( 'To %s. Replies come to your own address.', 'stedica-crm' ), contact.email ) }</p>
			{ assist && (
				<div className="scrm-ai-draft">
					<TextControl
						label={ __( 'What should the email say?', 'stedica-crm' ) }
						placeholder={ __( 'For example: thank them for the call and suggest a demo next week', 'stedica-crm' ) }
						value={ brief }
						onChange={ setBrief }
						__next40pxDefaultSize
						__nextHasNoMarginBottom
					/>
					<Button variant="secondary" onClick={ draft } isBusy={ drafting } disabled={ drafting || brief.trim().length < 3 } __next40pxDefaultSize>
						{ __( 'Draft with AI', 'stedica-crm' ) }
					</Button>
				</div>
			) }
			<TextControl label={ __( 'Subject', 'stedica-crm' ) } value={ subject } onChange={ setSubject } __next40pxDefaultSize __nextHasNoMarginBottom />
			<TextareaControl label={ __( 'Message', 'stedica-crm' ) } value={ body } onChange={ setBody } rows={ 10 } __nextHasNoMarginBottom />
			{ buttons.length > 0 && (
				<div className="scrm-composer-actions">
					{ buttons.map( ( action ) => (
						<Button key={ action.id } variant="secondary" size="compact" onClick={ () => setOpen( open === action.id ? '' : action.id ) } aria-expanded={ open === action.id }>
							{ action.label }
						</Button>
					) ) }
				</div>
			) }
			{ buttons
				.filter( ( action ) => action.id === open )
				.map( ( action ) => {
					const Action = action.component;
					return (
						<ExtensionBoundary key={ action.id } name={ action.id }>
							<Action { ...shared } />
						</ExtensionBoundary>
					);
				} ) }
			{ drafted && <Notice status="warning" isDismissible={ false }>{ __( 'AI wrote this draft. Read it and correct it before you send it.', 'stedica-crm' ) }</Notice> }
			{ inline.length > 0 ? (
				inline.map( ( action ) => {
					const Action = action.component;
					return (
						<ExtensionBoundary key={ action.id } name={ action.id }>
							<Action { ...shared } />
						</ExtensionBoundary>
					);
				} )
			) : (
				<p className="scrm-hint">{ __( 'Sent as plain text through the transactional connection and kept on the contact’s timeline.', 'stedica-crm' ) }</p>
			) }
			<div className="scrm-form__actions">
				<ExternalLink href={ mailto }>{ __( 'Use my own email app instead', 'stedica-crm' ) }</ExternalLink>
				<Button variant="tertiary" onClick={ () => onClose( false ) }>
					{ __( 'Cancel', 'stedica-crm' ) }
				</Button>
				<Button variant="primary" onClick={ send } isBusy={ sending } disabled={ sending || ! subject.trim() || ! body.trim() } __next40pxDefaultSize>
					{ __( 'Send', 'stedica-crm' ) }
				</Button>
			</div>
		</Modal>
	);
}
