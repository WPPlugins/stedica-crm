/**
 * One campaign. While it can change: its details, who gets it, a preview of the content
 * (written in the email editor), a test send and the send or schedule buttons. Once it goes
 * out: the report, with pause, resume and cancel while it sends.
 */
import { Button, Modal, Notice, SelectControl, Spinner, TextControl, ToggleControl } from '@wordpress/components';
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

import { get, list, normalizeError, post, remove, update } from '../api';
import AudiencePicker, { useAudienceCount } from '../components/audience-picker';
import data from '../data';
import { campaignStatuses, EDITABLE, editorUrl, emptyAudience, formatWhen, REPORTED, sendStatuses, share } from '../email';
import { ReportSections } from '../extensions';
import { notify } from '../notices';
import { campaignsResource } from '../resources';
import { navigate } from '../router';

const FIELDS = [ 'name', 'subject', 'subject_b', 'preheader', 'from_name', 'from_email', 'reply_to', 'audience' ];

/**
 * The rendered email in a sandboxed frame, at desktop or phone width.
 *
 * @param {Object} props
 * @param {Object} props.email Content, design, subject, preheader and type.
 */
export function EmailPreview( { email } ) {
	const [ html, setHtml ] = useState( null );
	const [ width, setWidth ] = useState( 'desktop' );
	const [ error, setError ] = useState( null );
	const key = JSON.stringify( [ email.content, email.design, email.subject, email.preheader ] );
	useEffect( () => {
		let live = true;
		post( '/campaigns/preview', { content: email.content || '', design: email.design || {}, subject: email.subject || '', preheader: email.preheader || '', type: email.type || 'campaign' } )
			.then( ( rendered ) => live && ( setHtml( rendered.html ), setError( null ) ) )
			.catch( async ( rejection ) => live && setError( ( await normalizeError( rejection ) ).message ) );
		return () => {
			live = false;
		};
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ key ] );
	return (
		<div className="scrm-preview">
			<div className="scrm-segmented" role="radiogroup" aria-label={ __( 'Preview width', 'stedica-crm' ) }>
				{ [
					[ 'desktop', __( 'Desktop', 'stedica-crm' ) ],
					[ 'phone', __( 'Phone', 'stedica-crm' ) ],
				].map( ( [ value, label ] ) => (
					<button key={ value } type="button" role="radio" aria-checked={ width === value } className={ width === value ? 'is-active' : '' } onClick={ () => setWidth( value ) }>
						{ label }
					</button>
				) ) }
			</div>
			{ error && <p role="alert">{ error }</p> }
			{ ! error && html === null && <Spinner /> }
			{ html !== null && <iframe className={ `scrm-preview__frame scrm-preview__frame--${ width }` } title={ __( 'Email preview', 'stedica-crm' ) } srcDoc={ html } sandbox="" /> }
		</div>
	);
}

function Details( { campaign, change, locked } ) {
	const [ ab, setAb ] = useState( !! campaign.subject_b );
	const text = ( key, label, extra = {} ) => (
		<TextControl label={ label } value={ campaign[ key ] || '' } onChange={ ( value ) => change( { [ key ]: value } ) } disabled={ locked } __next40pxDefaultSize __nextHasNoMarginBottom { ...extra } />
	);
	return (
		<section className="scrm-card scrm-form">
			<h2 className="scrm-card__title">{ __( 'Details', 'stedica-crm' ) }</h2>
			{ text( 'subject', __( 'Subject', 'stedica-crm' ), { help: __( 'Merge tags work here too, such as {{first_name|there}}.', 'stedica-crm' ) } ) }
			<ToggleControl
				label={ __( 'Test a second subject on half the audience', 'stedica-crm' ) }
				checked={ ab }
				disabled={ locked }
				onChange={ ( on ) => {
					setAb( on );
					if ( ! on ) {
						change( { subject_b: '' } );
					}
				} }
				__nextHasNoMarginBottom
			/>
			{ ab && text( 'subject_b', __( 'Second subject', 'stedica-crm' ), { help: __( 'Each contact gets one of the two subjects. The report shows opens and clicks for each.', 'stedica-crm' ) } ) }
			{ text( 'preheader', __( 'Preview text', 'stedica-crm' ), { help: __( 'Shows after the subject in most inboxes.', 'stedica-crm' ) } ) }
			<div className="scrm-form__grid">
				{ text( 'from_name', __( 'From name', 'stedica-crm' ), { placeholder: __( 'Site default', 'stedica-crm' ) } ) }
				{ text( 'from_email', __( 'From address', 'stedica-crm' ), { type: 'email', placeholder: __( 'Site default', 'stedica-crm' ) } ) }
				{ text( 'reply_to', __( 'Reply-to address', 'stedica-crm' ), { type: 'email', placeholder: __( 'Site default', 'stedica-crm' ) } ) }
			</div>
		</section>
	);
}

function TestSend( { campaign, dirty } ) {
	const [ email, setEmail ] = useState( data.user?.email || '' );
	const [ sending, setSending ] = useState( false );
	async function send() {
		setSending( true );
		try {
			await post( `/campaigns/${ campaign.id }/test`, { email: email.trim() } );
			/* translators: %s: email address. */
			notify( sprintf( __( 'Test sent to %s.', 'stedica-crm' ), email.trim() ) );
		} catch ( rejection ) {
			notify( ( await normalizeError( rejection ) ).message );
		} finally {
			setSending( false );
		}
	}
	return (
		<div className="scrm-inline-add">
			<TextControl label={ __( 'Send a test to', 'stedica-crm' ) } type="email" value={ email } onChange={ setEmail } __next40pxDefaultSize __nextHasNoMarginBottom />
			<Button variant="secondary" onClick={ send } isBusy={ sending } disabled={ sending || dirty || ! /\S+@\S+\.\S+/.test( email ) } __next40pxDefaultSize>
				{ __( 'Send test', 'stedica-crm' ) }
			</Button>
		</div>
	);
}

function SendNow( { campaign, onDone, onClose } ) {
	const { count } = useAudienceCount( campaign.audience );
	const [ when, setWhen ] = useState( 'now' );
	const [ at, setAt ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( null );

	async function go() {
		setBusy( true );
		setError( null );
		try {
			const result = when === 'now' ? await post( `/campaigns/${ campaign.id }/send` ) : await post( `/campaigns/${ campaign.id }/schedule`, { at } );
			onDone( result );
			notify( when === 'now' ? __( 'Sending started.', 'stedica-crm' ) : __( 'Campaign scheduled.', 'stedica-crm' ) );
			onClose();
		} catch ( rejection ) {
			setError( ( await normalizeError( rejection ) ).message );
			setBusy( false );
		}
	}

	return (
		<Modal title={ __( 'Send campaign', 'stedica-crm' ) } onRequestClose={ onClose } size="medium">
			{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
			<p>
				{ count === null ? (
					<Spinner />
				) : (
					/* translators: 1: campaign name, 2: number of contacts. */ sprintf( _n( '“%1$s” goes to %2$d contact.', '“%1$s” goes to %2$d contacts.', count, 'stedica-crm' ), campaign.name, count )
				) }
			</p>
			<SelectControl
				label={ __( 'When', 'stedica-crm' ) }
				value={ when }
				options={ [
					{ value: 'now', label: __( 'Now', 'stedica-crm' ) },
					{ value: 'later', label: __( 'Later', 'stedica-crm' ) },
				] }
				onChange={ setWhen }
				__next40pxDefaultSize
				__nextHasNoMarginBottom
			/>
			{ when === 'later' && (
				<TextControl
					label={ __( 'Date and time', 'stedica-crm' ) }
					help={ __( 'In your site’s time zone. The audience is counted again when it goes out.', 'stedica-crm' ) }
					type="datetime-local"
					value={ at }
					onChange={ setAt }
					__next40pxDefaultSize
					__nextHasNoMarginBottom
				/>
			) }
			<p className="scrm-hint">{ __( 'Emails go out in batches at the speed your connection allows. You can pause or cancel while they send; an email already sent cannot be taken back.', 'stedica-crm' ) }</p>
			<div className="scrm-form__actions">
				<Button variant="tertiary" onClick={ onClose }>
					{ __( 'Cancel', 'stedica-crm' ) }
				</Button>
				<Button variant="primary" onClick={ go } isBusy={ busy } disabled={ busy || ! count || ( when === 'later' && ! at ) } __next40pxDefaultSize>
					{ when === 'now' ? __( 'Send now', 'stedica-crm' ) : __( 'Schedule', 'stedica-crm' ) }
				</Button>
			</div>
		</Modal>
	);
}

function Stat( { value, label, detail } ) {
	return (
		<div className="scrm-stat">
			<span className="scrm-stat__value">{ value }</span>
			<span className="scrm-stat__label">{ label }</span>
			{ detail && <span className="scrm-stat__detail">{ detail }</span> }
		</div>
	);
}

function Recipients( { campaign } ) {
	const [ status, setStatus ] = useState( '' );
	const [ page, setPage ] = useState( 1 );
	const [ result, setResult ] = useState( null );
	useEffect( () => {
		let live = true;
		list( `campaigns/${ campaign.id }/recipients`, { page, ...( status ? { status } : {} ) } )
			.then( ( found ) => live && setResult( found ) )
			.catch( () => {} );
		return () => {
			live = false;
		};
	}, [ campaign.id, campaign.sent, campaign.failed, campaign.skipped, status, page ] );
	const statuses = sendStatuses();
	return (
		<section className="scrm-card">
			<div className="scrm-card__head">
				<h2 className="scrm-card__title">{ __( 'Recipients', 'stedica-crm' ) }</h2>
				<SelectControl
					label={ __( 'Status', 'stedica-crm' ) }
					hideLabelFromVision
					value={ status }
					options={ [ { value: '', label: __( 'All statuses', 'stedica-crm' ) }, ...Object.entries( statuses ).map( ( [ value, label ] ) => ( { value, label } ) ) ] }
					onChange={ ( value ) => ( setStatus( value ), setPage( 1 ) ) }
					__next40pxDefaultSize
					__nextHasNoMarginBottom
				/>
			</div>
			{ ! result && <Spinner /> }
			{ result && result.items.length === 0 && <p className="scrm-empty">{ __( 'Nobody yet.', 'stedica-crm' ) }</p> }
			{ result && result.items.length > 0 && (
				<ul className="scrm-rows scrm-rows--dense scrm-sends">
					{ result.items.map( ( send ) => (
						<li key={ send.id } className="scrm-rows__row scrm-send">
							<span className="scrm-rows__main">
								{ send.contact_id ? (
									<a href={ `#/contacts/${ send.contact_id }` }>
										<strong>{ send.email }</strong>
									</a>
								) : (
									<strong>{ send.email }</strong>
								) }
								<span>
									{ [ send.variant && /* translators: %s: A or B. */ sprintf( __( 'Subject %s', 'stedica-crm' ), send.variant.toUpperCase() ), send.opened_at && __( 'opened', 'stedica-crm' ), send.clicked_at && __( 'clicked', 'stedica-crm' ), send.unsubscribed_at && __( 'unsubscribed', 'stedica-crm' ), send.bounced_at && __( 'bounced', 'stedica-crm' ) ]
										.filter( Boolean )
										.join( ' · ' ) }
								</span>
								{ send.status !== 'sent' && send.reason_label && <span className="scrm-send__why">{ send.reason_label }</span> }
							</span>
							<span className={ `scrm-chip scrm-chip--send-${ send.status }` }>{ statuses[ send.status ] || send.status }</span>
						</li>
					) ) }
				</ul>
			) }
			{ result && result.totalPages > 1 && (
				<div className="scrm-pager">
					<Button variant="tertiary" onClick={ () => setPage( page - 1 ) } disabled={ page <= 1 }>
						{ __( 'Previous', 'stedica-crm' ) }
					</Button>
					<span className="scrm-muted">{ /* translators: 1: page number, 2: number of pages. */ sprintf( __( 'Page %1$d of %2$d', 'stedica-crm' ), page, result.totalPages ) }</span>
					<Button variant="tertiary" onClick={ () => setPage( page + 1 ) } disabled={ page >= result.totalPages }>
						{ __( 'Next', 'stedica-crm' ) }
					</Button>
				</div>
			) }
		</section>
	);
}

function Report( { campaign } ) {
	const [ report, setReport ] = useState( null );
	useEffect( () => {
		let live = true;
		get( 'campaigns', `${ campaign.id }/report` )
			.then( ( found ) => live && setReport( found ) )
			.catch( () => {} );
		return () => {
			live = false;
		};
	}, [ campaign.id, campaign.sent, campaign.clicks, campaign.opens, campaign.failed, campaign.skipped ] );
	if ( ! report ) {
		return <Spinner />;
	}
	const o = report.overall;
	const variants = Object.entries( report.variants || {} );
	const opensOn = o.opened > 0 || campaign.opens > 0;
	return (
		<>
			<div className="scrm-stats scrm-stats--report scrm-stats--row">
				<Stat value={ o.sent } label={ __( 'Sent', 'stedica-crm' ) } detail={ o.queued > 0 ? /* translators: %d: emails waiting. */ sprintf( __( '%d waiting', 'stedica-crm' ), o.queued ) : null } />
				<Stat value={ share( o.delivered, o.sent ) } label={ __( 'Delivered', 'stedica-crm' ) } detail={ /* translators: %d: number of bounces. */ sprintf( _n( '%d bounce', '%d bounces', o.bounced, 'stedica-crm' ), o.bounced ) } />
				<Stat value={ share( o.clicked, o.sent ) } label={ __( 'Clicked', 'stedica-crm' ) } detail={ /* translators: %d: number of people. */ sprintf( _n( '%d person', '%d people', o.clicked, 'stedica-crm' ), o.clicked ) } />
				{ opensOn && <Stat value={ share( o.opened, o.sent ) } label={ __( 'Opened (estimate)', 'stedica-crm' ) } detail={ __( 'Mail apps open some emails on their own.', 'stedica-crm' ) } /> }
				<Stat value={ o.unsubscribed } label={ __( 'Unsubscribed', 'stedica-crm' ) } detail={ o.complained > 0 ? /* translators: %d: spam complaints. */ sprintf( _n( '%d spam complaint', '%d spam complaints', o.complained, 'stedica-crm' ), o.complained ) : null } />
				<Stat value={ o.failed + o.skipped } label={ __( 'Not sent', 'stedica-crm' ) } detail={ /* translators: 1: failed count, 2: skipped count. */ sprintf( __( '%1$d failed · %2$d skipped', 'stedica-crm' ), o.failed, o.skipped ) } />
			</div>
			{ variants.length > 0 && (
				<section className="scrm-card">
					<h2 className="scrm-card__title">{ __( 'Subjects compared', 'stedica-crm' ) }</h2>
					<table className="scrm-table">
						<thead>
							<tr>
								<th scope="col">{ __( 'Subject', 'stedica-crm' ) }</th>
								<th scope="col">{ __( 'Sent', 'stedica-crm' ) }</th>
								{ opensOn && <th scope="col">{ __( 'Opened', 'stedica-crm' ) }</th> }
								<th scope="col">{ __( 'Clicked', 'stedica-crm' ) }</th>
							</tr>
						</thead>
						<tbody>
							{ variants.map( ( [ variant, figures ] ) => (
								<tr key={ variant }>
									<th scope="row">{ variant === 'b' ? campaign.subject_b : campaign.subject }</th>
									<td>{ figures.sent }</td>
									{ opensOn && <td>{ share( figures.opened, figures.sent ) }</td> }
									<td>{ share( figures.clicked, figures.sent ) }</td>
								</tr>
							) ) }
						</tbody>
					</table>
				</section>
			) }
			<ReportSections screen="campaign" campaign={ campaign } report={ report } />
			{ report.links.length > 0 && (
				<section className="scrm-card">
					<h2 className="scrm-card__title">{ __( 'Clicks per link', 'stedica-crm' ) }</h2>
					<table className="scrm-table scrm-links">
						<thead>
							<tr>
								<th scope="col">{ __( 'Link', 'stedica-crm' ) }</th>
								<th scope="col">{ __( 'People', 'stedica-crm' ) }</th>
								<th scope="col">{ __( 'Clicks', 'stedica-crm' ) }</th>
							</tr>
						</thead>
						<tbody>
							{ report.links.map( ( link ) => (
								<tr key={ link.url }>
									<th scope="row">
										<a href={ link.url } target="_blank" rel="noreferrer noopener">
											{ link.url }
										</a>
									</th>
									<td>{ link.people }</td>
									<td>{ link.clicks }</td>
								</tr>
							) ) }
						</tbody>
					</table>
				</section>
			) }
			<Recipients campaign={ campaign } />
		</>
	);
}

export default function CampaignDetail( { id } ) {
	const [ campaign, setCampaign ] = useState( null );
	const [ edits, setEdits ] = useState( {} );
	const [ error, setError ] = useState( null );
	const [ saving, setSaving ] = useState( false );
	const [ sending, setSending ] = useState( false );
	const editsRef = useRef( edits );
	editsRef.current = edits;

	const load = useCallback(
		() =>
			get( 'campaigns', id )
				.then( ( found ) => {
					setCampaign( found );
					setError( null );
				} )
				.catch( async ( rejection ) => setError( ( await normalizeError( rejection ) ).message ) ),
		[ id ]
	);
	useEffect( () => {
		load();
	}, [ load ] );

	// While it sends, push the queue along (sites whose cron waits for visitors) and refresh.
	const active = campaign && [ 'preparing', 'sending' ].includes( campaign.status );
	useEffect( () => {
		if ( ! active ) {
			return undefined;
		}
		const timer = window.setInterval( () => {
			post( '/campaigns/run' )
				.catch( () => {} )
				.then( load );
		}, 6000 );
		return () => window.clearInterval( timer );
	}, [ active, load ] );

	if ( error && ! campaign ) {
		return <p role="alert">{ error }</p>;
	}
	if ( ! campaign ) {
		return <Spinner />;
	}

	const view = { ...campaign, ...edits, audience: { ...emptyAudience(), ...( campaign.audience || {} ), ...( edits.audience || {} ) } };
	const dirty = Object.keys( edits ).length > 0;
	const editable = EDITABLE.includes( campaign.status );
	const audienceLocked = ! [ 'draft', 'scheduled' ].includes( campaign.status );
	const statuses = campaignStatuses();
	const change = ( patch ) => setEdits( ( previous ) => ( { ...previous, ...patch } ) );

	async function save() {
		setSaving( true );
		try {
			const body = Object.fromEntries( Object.entries( editsRef.current ).filter( ( [ key ] ) => FIELDS.includes( key ) ) );
			const saved = await update( 'campaigns', id, { ...body, version: campaign.version } );
			setCampaign( saved );
			setEdits( {} );
			campaignsResource.refresh();
			notify( __( 'Saved.', 'stedica-crm' ) );
		} catch ( rejection ) {
			notify( ( await normalizeError( rejection ) ).message );
		} finally {
			setSaving( false );
		}
	}

	async function act( action, message, confirmText ) {
		// eslint-disable-next-line no-alert
		if ( confirmText && ! window.confirm( confirmText ) ) {
			return;
		}
		try {
			const result = await post( `/campaigns/${ id }/${ action }` );
			if ( action === 'duplicate' ) {
				campaignsResource.refresh();
				navigate( `/email/campaigns/${ result.id }` );
			} else {
				setCampaign( result );
			}
			notify( message );
		} catch ( rejection ) {
			notify( ( await normalizeError( rejection ) ).message );
		}
	}

	async function destroy() {
		// eslint-disable-next-line no-alert
		if ( ! window.confirm( __( 'Delete this campaign? Its report and send log go too.', 'stedica-crm' ) ) ) {
			return;
		}
		try {
			await remove( 'campaigns', id );
			campaignsResource.refresh();
			notify( __( 'Deleted.', 'stedica-crm' ) );
			navigate( '/email' );
		} catch ( rejection ) {
			notify( ( await normalizeError( rejection ) ).message );
		}
	}

	return (
		<div className="scrm-record scrm-campaign">
			<header className="scrm-record__header">
				<a className="scrm-record__back" href="#/email" aria-label={ __( 'Back to campaigns', 'stedica-crm' ) }>
					←
				</a>
				<div className="scrm-record__title">
					{ editable ? (
						<TextControl label={ __( 'Campaign name', 'stedica-crm' ) } value={ view.name } onChange={ ( name ) => change( { name } ) } __next40pxDefaultSize __nextHasNoMarginBottom />
					) : (
						<h1>{ campaign.name }</h1>
					) }
					<p>
						<span className={ `scrm-chip scrm-chip--campaign-${ campaign.status }` }>{ statuses[ campaign.status ] }</span>{ ' ' }
						{ campaign.status === 'scheduled' && /* translators: %s: date and time. */ sprintf( __( 'Goes out %s', 'stedica-crm' ), formatWhen( campaign.scheduled_at ) ) }
						{ campaign.started_at && campaign.status !== 'scheduled' && /* translators: %s: date and time. */ sprintf( __( 'Started %s', 'stedica-crm' ), formatWhen( campaign.started_at ) ) }
					</p>
				</div>
			</header>
			<div className="scrm-quick-actions">
				{ editable && (
					<Button variant={ dirty ? 'primary' : 'secondary' } onClick={ save } isBusy={ saving } disabled={ saving || ! dirty || ! view.name.trim() } __next40pxDefaultSize>
						{ __( 'Save', 'stedica-crm' ) }
					</Button>
				) }
				{ campaign.status === 'draft' && (
					<Button variant="primary" onClick={ () => setSending( true ) } disabled={ dirty } __next40pxDefaultSize>
						{ __( 'Send or schedule…', 'stedica-crm' ) }
					</Button>
				) }
				{ campaign.status === 'scheduled' && (
					<Button variant="secondary" onClick={ () => act( 'unschedule', __( 'Back to draft.', 'stedica-crm' ) ) } __next40pxDefaultSize>
						{ __( 'Unschedule', 'stedica-crm' ) }
					</Button>
				) }
				{ [ 'preparing', 'sending' ].includes( campaign.status ) && (
					<Button variant="secondary" onClick={ () => act( 'pause', __( 'Paused.', 'stedica-crm' ) ) } __next40pxDefaultSize>
						{ __( 'Pause', 'stedica-crm' ) }
					</Button>
				) }
				{ campaign.status === 'paused' && (
					<Button variant="primary" onClick={ () => act( 'resume', __( 'Sending again.', 'stedica-crm' ) ) } disabled={ dirty } __next40pxDefaultSize>
						{ __( 'Resume', 'stedica-crm' ) }
					</Button>
				) }
				{ [ 'preparing', 'sending', 'paused', 'scheduled' ].includes( campaign.status ) && (
					<Button variant="tertiary" isDestructive onClick={ () => act( 'cancel', __( 'Cancelled.', 'stedica-crm' ), __( 'Cancel this campaign? Emails not yet sent will not go. This cannot be undone.', 'stedica-crm' ) ) } __next40pxDefaultSize>
						{ __( 'Cancel campaign', 'stedica-crm' ) }
					</Button>
				) }
				<Button variant="tertiary" onClick={ () => act( 'duplicate', __( 'Copied.', 'stedica-crm' ) ) } __next40pxDefaultSize>
					{ __( 'Duplicate', 'stedica-crm' ) }
				</Button>
				{ [ 'draft', 'sent', 'cancelled' ].includes( campaign.status ) && (
					<Button variant="tertiary" isDestructive onClick={ destroy } __next40pxDefaultSize>
						{ __( 'Delete', 'stedica-crm' ) }
					</Button>
				) }
			</div>
			{ REPORTED.includes( campaign.status ) && <Report campaign={ campaign } /> }
			{ editable && (
				<div className="scrm-record__columns">
					<div className="scrm-record__main">
						<Details campaign={ view } change={ change } locked={ false } />
						<section className="scrm-card">
							<h2 className="scrm-card__title">{ __( 'Audience', 'stedica-crm' ) }</h2>
							<AudiencePicker audience={ view.audience } onChange={ ( audience ) => change( { audience } ) } disabled={ audienceLocked } />
							{ audienceLocked && <p className="scrm-hint">{ __( 'The audience is fixed once a campaign starts. Resuming picks up people who joined it since.', 'stedica-crm' ) }</p> }
						</section>
					</div>
					<div className="scrm-record__side">
						<section className="scrm-card">
							<div className="scrm-card__head">
								<h2 className="scrm-card__title">{ __( 'Content', 'stedica-crm' ) }</h2>
								<Button variant="secondary" href={ editorUrl( 'campaign', campaign.id ) } disabled={ dirty } __next40pxDefaultSize>
									{ __( 'Edit content', 'stedica-crm' ) }
								</Button>
							</div>
							{ dirty && <p className="scrm-hint">{ __( 'Save your changes before you edit the content or send a test.', 'stedica-crm' ) }</p> }
							<EmailPreview email={ view } />
							<TestSend campaign={ campaign } dirty={ dirty } />
						</section>
					</div>
				</div>
			) }
			{ sending && <SendNow campaign={ view } onDone={ setCampaign } onClose={ () => setSending( false ) } /> }
		</div>
	);
}
