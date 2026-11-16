/**
 * Email: campaigns, saved templates, the send log and the do-not-email list.
 * /email/campaigns/12 opens one campaign.
 */
import { Button, Modal, Notice, SelectControl, Spinner, TabPanel, TextControl } from '@wordpress/components';
import { useCallback, useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { cancelCircleFilled, plus, seen, send, link as linkIcon } from '@wordpress/icons';

import { create, list, normalizeError, post, remove, request } from '../api';
import Facets, { useCounts } from '../components/facets';
import Kpis from '../components/kpi';
import { can } from '../data';
import { formatNumber } from '../money';
import { campaignStatuses, editorUrl, formatWhen, sendKinds, sendStatuses, share } from '../email';
import { suppressionLabel, suppressionReasons } from '../filters';
import { timeAgo } from '../i18n';
import { notify } from '../notices';
import { ExtensionBoundary, useListFields } from '../extensions';
import { campaignsResource } from '../resources';
import { navigate } from '../router';
import CampaignDetail from './campaign-detail';

function Pager( { page, pages, onPage } ) {
	if ( pages <= 1 ) {
		return null;
	}
	return (
		<div className="scrm-pager">
			<Button variant="tertiary" onClick={ () => onPage( page - 1 ) } disabled={ page <= 1 }>
				{ __( 'Newer', 'stedica-crm' ) }
			</Button>
			<span className="scrm-muted">{ /* translators: 1: page number, 2: number of pages. */ sprintf( __( 'Page %1$d of %2$d', 'stedica-crm' ), page, pages ) }</span>
			<Button variant="tertiary" onClick={ () => onPage( page + 1 ) } disabled={ page >= pages }>
				{ __( 'Older', 'stedica-crm' ) }
			</Button>
		</div>
	);
}

/**
 * Warnings that stop or spoil sending, from the server.
 */
function Warnings() {
	const [ overview, setOverview ] = useState( null );
	useEffect( () => {
		request( '/email/overview' )
			.then( setOverview )
			.catch( () => {} );
	}, [] );
	if ( ! overview?.warnings?.length ) {
		return null;
	}
	return (
		<Notice status="warning" isDismissible={ false }>
			<ul className="scrm-warnings">
				{ overview.warnings.map( ( warning ) => (
					<li key={ warning.code }>{ warning.message }</li>
				) ) }
			</ul>
			{ can( 'settings' ) && (
				<Button variant="link" onClick={ () => navigate( '/settings/email' ) }>
					{ __( 'Open the email settings', 'stedica-crm' ) }
				</Button>
			) }
		</Notice>
	);
}

/**
 * Starts a campaign or template from a starter or a saved template.
 *
 * @param {Object}   props
 * @param {string}   props.kind    campaign or template.
 * @param {Function} props.onClose Close.
 */
export function NewEmail( { kind, onClose } ) {
	const [ name, setName ] = useState( '' );
	const [ starters, setStarters ] = useState( null );
	const [ templates, setTemplates ] = useState( [] );
	const [ choice, setChoice ] = useState( 'starter:blank' );
	const [ saving, setSaving ] = useState( false );
	const [ error, setError ] = useState( null );

	useEffect( () => {
		Promise.all( [ request( '/email-templates/starters' ), kind === 'campaign' ? list( 'email-templates', { per_page: 100, orderby: 'name', order: 'asc' } ) : Promise.resolve( { items: [] } ) ] )
			.then( ( [ found, saved ] ) => {
				setStarters( found );
				setTemplates( saved.items );
			} )
			.catch( async ( rejection ) => setError( ( await normalizeError( rejection ) ).message ) );
	}, [ kind ] );

	async function start() {
		setSaving( true );
		setError( null );
		const [ source, key ] = choice.split( ':' );
		const from = source === 'template' ? templates.find( ( t ) => String( t.id ) === key ) : starters.find( ( s ) => s.key === key );
		const body = { name: name.trim(), subject: from?.subject || '', preheader: from?.preheader || '', content: from?.content || '', design: from?.design || {} };
		try {
			const record = await create( kind === 'campaign' ? 'campaigns' : 'email-templates', kind === 'campaign' ? { ...body, type: 'campaign' } : body );
			if ( kind === 'campaign' ) {
				campaignsResource.refresh();
				navigate( `/email/campaigns/${ record.id }` );
				onClose();
			} else {
				window.location.assign( editorUrl( 'template', record.id ) );
			}
		} catch ( rejection ) {
			setError( ( await normalizeError( rejection ) ).message );
			setSaving( false );
		}
	}

	const options = [
		...( starters || [] ).map( ( s ) => ( { value: `starter:${ s.key }`, label: s.name, description: s.description } ) ),
		...templates.map( ( t ) => ( { value: `template:${ t.id }`, label: t.name, description: __( 'Saved template', 'stedica-crm' ) } ) ),
	];

	return (
		<Modal title={ kind === 'campaign' ? __( 'New campaign', 'stedica-crm' ) : __( 'New template', 'stedica-crm' ) } onRequestClose={ onClose } size="medium">
			{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
			<TextControl
				label={ __( 'Name', 'stedica-crm' ) }
				help={ __( 'Only you and your team see it.', 'stedica-crm' ) }
				value={ name }
				onChange={ setName }
				placeholder={ kind === 'campaign' ? __( 'For example: November newsletter', 'stedica-crm' ) : __( 'For example: Monthly news', 'stedica-crm' ) }
				__next40pxDefaultSize
				__nextHasNoMarginBottom
			/>
			{ starters === null ? (
				<Spinner />
			) : (
				<fieldset className="scrm-starters">
					<legend>{ __( 'Start from', 'stedica-crm' ) }</legend>
					{ options.map( ( option ) => (
						<label key={ option.value } className={ `scrm-starters__option${ choice === option.value ? ' is-selected' : '' }` }>
							<input type="radio" name="scrm-starter" value={ option.value } checked={ choice === option.value } onChange={ () => setChoice( option.value ) } />
							<strong>{ option.label }</strong>
							<span className="scrm-muted">{ option.description }</span>
						</label>
					) ) }
				</fieldset>
			) }
			<div className="scrm-form__actions">
				<Button variant="tertiary" onClick={ onClose }>
					{ __( 'Cancel', 'stedica-crm' ) }
				</Button>
				<Button variant="primary" onClick={ start } isBusy={ saving } disabled={ saving || ! name.trim() || starters === null } __next40pxDefaultSize>
					{ kind === 'campaign' ? __( 'Create campaign', 'stedica-crm' ) : __( 'Create and edit', 'stedica-crm' ) }
				</Button>
			</div>
		</Modal>
	);
}

/**
 * Email at a glance: the last 90 days of sending, from the email report.
 *
 * @return {Element|null} Figures.
 */
function EmailFigures() {
	const [ report, setReport ] = useState( null );
	useEffect( () => {
		request( '/reports/email' )
			.then( setReport )
			.catch( () => setReport( null ) );
	}, [] );
	const totals = report?.totals;
	if ( ! totals?.sent ) {
		return null;
	}
	return (
		<Kpis
			label={ __( 'Email figures', 'stedica-crm' ) }
			tiles={ [
				{ key: 'sent', label: __( 'Emails sent', 'stedica-crm' ), value: formatNumber( totals.sent ), note: __( 'In the last 90 days', 'stedica-crm' ), icon: send, tone: 'blue', href: '#/reports/email' },
				{ key: 'opened', label: __( 'Opened', 'stedica-crm' ), value: share( totals.opened, totals.delivered ), note: __( 'Of the emails delivered', 'stedica-crm' ), icon: seen, tone: 'purple', href: '#/reports/email' },
				{ key: 'clicked', label: __( 'Clicked', 'stedica-crm' ), value: share( totals.clicked, totals.delivered ), note: __( 'Of the emails delivered', 'stedica-crm' ), icon: linkIcon, tone: 'green', href: '#/reports/email' },
				{
					key: 'lost',
					label: __( 'Unsubscribed or bounced', 'stedica-crm' ),
					value: formatNumber( totals.unsubscribed + totals.bounced + totals.complained ),
					note: /* translators: 1: unsubscribes, 2: bounces, 3: spam complaints. */ sprintf( __( '%1$s unsubscribed · %2$s bounced · %3$s spam reports', 'stedica-crm' ), formatNumber( totals.unsubscribed ), formatNumber( totals.bounced ), formatNumber( totals.complained ) ),
					icon: cancelCircleFilled,
					tone: totals.unsubscribed + totals.bounced + totals.complained > 0 ? 'red' : 'green',
					href: '#/email/suppressions',
				},
			] }
		/>
	);
}

function Campaigns() {
	const [ status, setStatus ] = useState( '' );
	const [ page, setPage ] = useState( 1 );
	const [ result, setResult ] = useState( null );
	const [ error, setError ] = useState( null );
	const [ adding, setAdding ] = useState( false );
	const extra = useListFields( 'campaigns' );

	useEffect( () => {
		let live = true;
		list( 'campaigns', { type: 'campaign', page, per_page: 25, orderby: 'updated_at', order: 'desc', ...( status ? { status } : {} ) } )
			.then( ( found ) => live && ( setResult( found ), setError( null ) ) )
			.catch( async ( rejection ) => live && setError( ( await normalizeError( rejection ) ).message ) );
		return () => {
			live = false;
		};
	}, [ status, page ] );

	const statuses = campaignStatuses();
	const counts = useCounts( 'campaigns', [ { value: '', query: { type: 'campaign' } }, ...Object.keys( statuses ).map( ( value ) => ( { value, query: { type: 'campaign', status: value } } ) ) ], 'campaign' );
	return (
		<>
		{ can( 'reports' ) && <EmailFigures /> }
		<section className="scrm-card">
			<div className="scrm-card__head">
				<h2 className="scrm-card__title">{ __( 'Campaigns', 'stedica-crm' ) }</h2>
				<div className="scrm-toolbar">
					<Button variant="primary" icon={ plus } onClick={ () => setAdding( true ) } __next40pxDefaultSize>
						{ __( 'New campaign', 'stedica-crm' ) }
					</Button>
				</div>
			</div>
			<Facets
				label={ __( 'Filter by status', 'stedica-crm' ) }
				value={ status }
				onChange={ ( value ) => ( setStatus( value ), setPage( 1 ) ) }
				items={ [ { value: '', label: __( 'All campaigns', 'stedica-crm' ), count: counts?.[ '' ] ?? undefined }, ...Object.entries( statuses ).map( ( [ value, label ] ) => ( { value, label, count: counts?.[ value ] ?? undefined } ) ) ] }
			/>
			{ error && <p role="alert">{ error }</p> }
			{ ! error && ! result && <Spinner /> }
			{ result && result.items.length === 0 && (
				<p className="scrm-empty">{ status ? __( 'No campaigns with this status.', 'stedica-crm' ) : __( 'No campaigns yet. Create one, choose who gets it, write it in the editor and send it now or later.', 'stedica-crm' ) }</p>
			) }
			{ result && result.items.length > 0 && (
				<ul className="scrm-rows scrm-campaigns">
					{ result.items.map( ( campaign ) => (
						<li key={ campaign.id } className="scrm-rows__row">
							<span className="scrm-rows__main">
								<a href={ `#/email/campaigns/${ campaign.id }` }>
									<strong>{ campaign.name }</strong>
								</a>
								<span>
									{ campaign.status === 'scheduled'
										? /* translators: %s: date and time. */ sprintf( __( 'Goes out %s', 'stedica-crm' ), formatWhen( campaign.scheduled_at ) )
										: campaign.started_at
										? /* translators: %s: date and time. */ sprintf( __( 'Started %s', 'stedica-crm' ), formatWhen( campaign.started_at ) )
										: /* translators: %s: how long ago, e.g. "2 hours ago". */ sprintf( __( 'Edited %s', 'stedica-crm' ), timeAgo( campaign.updated_at ) ) }
								</span>
							</span>
							<span className={ `scrm-chip scrm-chip--campaign-${ campaign.status }` }>{ statuses[ campaign.status ] }</span>
							{ campaign.sent > 0 && (
								<span className="scrm-rows__count">
									{ /* translators: %d: number of emails sent. */ sprintf( _n( '%d sent', '%d sent', campaign.sent, 'stedica-crm' ), campaign.sent ) }
									<span className="scrm-muted">
										{ ' · ' }
										{ /* translators: %s: percentage of recipients who clicked. */ sprintf( __( '%s clicked', 'stedica-crm' ), share( campaign.clicks, campaign.sent ) ) }
									</span>
								</span>
							) }
							{ extra.map( ( item ) => (
								<ExtensionBoundary key={ item.id } name={ item.id }>
									<span className="scrm-rows__count" data-extension={ item.id }>
										{ item.field.render ? item.field.render( { item: campaign } ) : item.field.getValue?.( { item: campaign } ) }
									</span>
								</ExtensionBoundary>
							) ) }
						</li>
					) ) }
				</ul>
			) }
			{ result && <Pager page={ page } pages={ result.totalPages } onPage={ setPage } /> }
			{ adding && <NewEmail kind="campaign" onClose={ () => setAdding( false ) } /> }
		</section>
		</>
	);
}

function Templates() {
	const [ templates, setTemplates ] = useState( null );
	const [ error, setError ] = useState( null );
	const [ adding, setAdding ] = useState( false );

	const load = useCallback(
		() =>
			list( 'email-templates', { per_page: 100, orderby: 'name', order: 'asc' } )
				.then( ( found ) => ( setTemplates( found.items ), setError( null ) ) )
				.catch( async ( rejection ) => setError( ( await normalizeError( rejection ) ).message ) ),
		[]
	);
	useEffect( () => {
		load();
	}, [ load ] );

	async function use( template ) {
		try {
			const record = await create( 'campaigns', { type: 'campaign', name: template.name, subject: template.subject, preheader: template.preheader, content: template.content, design: template.design } );
			campaignsResource.refresh();
			navigate( `/email/campaigns/${ record.id }` );
		} catch ( rejection ) {
			notify( ( await normalizeError( rejection ) ).message );
		}
	}

	async function destroy( template ) {
		// eslint-disable-next-line no-alert
		if ( ! window.confirm( sprintf( /* translators: %s: template name. */ __( 'Delete the template “%s”? Campaigns made from it stay as they are.', 'stedica-crm' ), template.name ) ) ) {
			return;
		}
		try {
			await remove( 'email-templates', template.id );
			notify( __( 'Deleted.', 'stedica-crm' ) );
			load();
		} catch ( rejection ) {
			notify( ( await normalizeError( rejection ) ).message );
		}
	}

	return (
		<section className="scrm-card">
			<div className="scrm-card__head">
				<h2 className="scrm-card__title">{ __( 'Templates', 'stedica-crm' ) }</h2>
				<Button variant="secondary" icon={ plus } onClick={ () => setAdding( true ) } __next40pxDefaultSize>
					{ __( 'New template', 'stedica-crm' ) }
				</Button>
			</div>
			<p className="scrm-muted">{ __( 'A template is a design you reuse: your logo, colours and the layout you send most. A new campaign can start from one; changing a template later does not change campaigns already made from it.', 'stedica-crm' ) }</p>
			{ error && <p role="alert">{ error }</p> }
			{ ! error && templates === null && <Spinner /> }
			{ templates && templates.length === 0 && <p className="scrm-empty">{ __( 'No saved templates yet.', 'stedica-crm' ) }</p> }
			{ templates && templates.length > 0 && (
				<ul className="scrm-rows">
					{ templates.map( ( template ) => (
						<li key={ template.id } className="scrm-rows__row">
							<span className="scrm-rows__main">
								<a href={ editorUrl( 'template', template.id ) }>
									<strong>{ template.name }</strong>
								</a>
								<span>{ /* translators: %s: how long ago, e.g. "2 hours ago". */ sprintf( __( 'Edited %s', 'stedica-crm' ), timeAgo( template.updated_at ) ) }</span>
							</span>
							<Button variant="secondary" onClick={ () => use( template ) } __next40pxDefaultSize>
								{ __( 'Use for a campaign', 'stedica-crm' ) }
							</Button>
							<Button variant="tertiary" isDestructive onClick={ () => destroy( template ) } __next40pxDefaultSize>
								{ __( 'Delete', 'stedica-crm' ) }
							</Button>
						</li>
					) ) }
				</ul>
			) }
			{ adding && <NewEmail kind="template" onClose={ () => setAdding( false ) } /> }
		</section>
	);
}

/**
 * One send as a line: who, what, its status and, when it did not go, why.
 *
 * @param {Object}  props
 * @param {Object}  props.send     Send.
 * @param {boolean} props.showWhat Show which email it was.
 */
export function SendRow( { send, showWhat = true } ) {
	const statuses = sendStatuses();
	const what = send.campaign_name || sendKinds()[ send.kind ] || send.kind;
	const events = [ send.opened_at && __( 'opened', 'stedica-crm' ), send.clicked_at && __( 'clicked', 'stedica-crm' ), send.unsubscribed_at && __( 'unsubscribed', 'stedica-crm' ), send.bounced_at && ( send.bounce_type === 'blocked' ? __( 'not delivered', 'stedica-crm' ) : __( 'bounced', 'stedica-crm' ) ), send.complained_at && __( 'marked as spam', 'stedica-crm' ) ].filter( Boolean );
	return (
		<li className="scrm-rows__row scrm-send">
			<span className="scrm-rows__main">
				{ send.contact_id ? (
					<a href={ `#/contacts/${ send.contact_id }` }>
						<strong>{ send.email }</strong>
					</a>
				) : (
					<strong>{ send.email }</strong>
				) }
				<span>
					{ showWhat ? what : null }
					{ showWhat && events.length ? ' · ' : null }
					{ events.join( ' · ' ) }
				</span>
				{ ( send.status !== 'sent' || send.bounce_type === 'blocked' ) && ( send.reason_label || send.detail ) && <span className="scrm-send__why">{ [ send.reason_label, send.detail ].filter( Boolean ).join( ' ' ) }</span> }
			</span>
			<span className={ `scrm-chip scrm-chip--send-${ send.status }` }>{ statuses[ send.status ] || send.status }</span>
			<span className="scrm-rows__count scrm-muted">
				<time dateTime={ send.sent_at || send.queued_at } title={ formatWhen( send.sent_at || send.queued_at ) }>
					{ timeAgo( send.sent_at || send.queued_at ) }
				</time>
			</span>
		</li>
	);
}

function Log() {
	const [ filters, setFilters ] = useState( { status: '', kind: '', search: '' } );
	const [ search, setSearch ] = useState( '' );
	const [ page, setPage ] = useState( 1 );
	const [ result, setResult ] = useState( null );
	const [ error, setError ] = useState( null );

	useEffect( () => {
		const timer = window.setTimeout( () => {
			setFilters( ( previous ) => ( previous.search === search ? previous : { ...previous, search } ) );
			setPage( 1 );
		}, 400 );
		return () => window.clearTimeout( timer );
	}, [ search ] );

	useEffect( () => {
		let live = true;
		const query = Object.fromEntries( Object.entries( { ...filters, page } ).filter( ( [ , value ] ) => value !== '' ) );
		list( 'email/sends', query )
			.then( ( found ) => live && ( setResult( found ), setError( null ) ) )
			.catch( async ( rejection ) => live && setError( ( await normalizeError( rejection ) ).message ) );
		return () => {
			live = false;
		};
	}, [ filters, page ] );

	const set = ( key ) => ( value ) => {
		setFilters( ( previous ) => ( { ...previous, [ key ]: value } ) );
		setPage( 1 );
	};

	return (
		<section className="scrm-card">
			<div className="scrm-card__head">
				<h2 className="scrm-card__title">{ __( 'Send log', 'stedica-crm' ) }</h2>
			</div>
			<div className="scrm-toolbar">
				<TextControl className="scrm-toolbar__search" label={ __( 'Search by email address', 'stedica-crm' ) } hideLabelFromVision placeholder={ __( 'Search by email address', 'stedica-crm' ) } type="search" value={ search } onChange={ setSearch } __next40pxDefaultSize __nextHasNoMarginBottom />
				<SelectControl
					label={ __( 'Status', 'stedica-crm' ) }
					hideLabelFromVision
					value={ filters.status }
					options={ [ { value: '', label: __( 'All statuses', 'stedica-crm' ) }, ...Object.entries( sendStatuses() ).map( ( [ value, label ] ) => ( { value, label } ) ) ] }
					onChange={ set( 'status' ) }
					__next40pxDefaultSize
					__nextHasNoMarginBottom
				/>
				<SelectControl
					label={ __( 'Kind', 'stedica-crm' ) }
					hideLabelFromVision
					value={ filters.kind }
					options={ [ { value: '', label: __( 'All kinds', 'stedica-crm' ) }, ...Object.entries( sendKinds() ).map( ( [ value, label ] ) => ( { value, label } ) ) ] }
					onChange={ set( 'kind' ) }
					__next40pxDefaultSize
					__nextHasNoMarginBottom
				/>
			</div>
			{ error && <p role="alert">{ error }</p> }
			{ ! error && ! result && <Spinner /> }
			{ result && result.items.length === 0 && <p className="scrm-empty">{ __( 'No emails match.', 'stedica-crm' ) }</p> }
			{ result && result.items.length > 0 && (
				<ul className="scrm-rows scrm-rows--dense scrm-sends">
					{ result.items.map( ( send ) => (
						<SendRow key={ send.id } send={ send } />
					) ) }
				</ul>
			) }
			{ result && <Pager page={ page } pages={ result.totalPages } onPage={ setPage } /> }
		</section>
	);
}

function Suppressions() {
	const [ reason, setReason ] = useState( '' );
	const [ search, setSearch ] = useState( '' );
	const [ query, setQuery ] = useState( '' );
	const [ page, setPage ] = useState( 1 );
	const [ result, setResult ] = useState( null );
	const [ error, setError ] = useState( null );
	const [ email, setEmail ] = useState( '' );
	const [ note, setNote ] = useState( '' );
	const [ revision, setRevision ] = useState( 0 );

	useEffect( () => {
		const timer = window.setTimeout( () => ( setQuery( search ), setPage( 1 ) ), 400 );
		return () => window.clearTimeout( timer );
	}, [ search ] );

	useEffect( () => {
		let live = true;
		list( 'email/suppressions', { page, ...( reason ? { reason } : {} ), ...( query ? { search: query } : {} ) } )
			.then( ( found ) => live && ( setResult( found ), setError( null ) ) )
			.catch( async ( rejection ) => live && setError( ( await normalizeError( rejection ) ).message ) );
		return () => {
			live = false;
		};
	}, [ reason, query, page, revision ] );

	async function add() {
		try {
			await post( '/email/suppressions', { email: email.trim(), detail: note.trim() } );
			setEmail( '' );
			setNote( '' );
			setRevision( ( n ) => n + 1 );
			notify( __( 'Added to the do-not-email list.', 'stedica-crm' ) );
		} catch ( rejection ) {
			notify( ( await normalizeError( rejection ) ).message );
		}
	}

	async function release( row ) {
		const warning =
			row.reason === 'complaint' || row.reason === 'bounce'
				? __( 'This address bounced or marked an email as spam. Sending to it again can get your connection suspended. Remove it only if you know the problem is fixed.', 'stedica-crm' )
				: __( 'Remove this address from the do-not-email list? It can receive campaigns again if it is subscribed or has consent.', 'stedica-crm' );
		// eslint-disable-next-line no-alert
		if ( ! window.confirm( warning ) ) {
			return;
		}
		try {
			await request( `/email/suppressions/${ row.id }`, { method: 'DELETE' } );
			setRevision( ( n ) => n + 1 );
			notify( __( 'Removed.', 'stedica-crm' ) );
		} catch ( rejection ) {
			notify( ( await normalizeError( rejection ) ).message );
		}
	}

	return (
		<section className="scrm-card">
			<div className="scrm-card__head">
				<h2 className="scrm-card__title">{ __( 'Do-not-email list', 'stedica-crm' ) }</h2>
				{ result && <span className="scrm-muted">{ /* translators: %d: number of addresses. */ sprintf( _n( '%d address', '%d addresses', result.totalItems, 'stedica-crm' ), result.totalItems ) }</span> }
			</div>
			<p className="scrm-muted">{ __( 'Addresses here never get marketing email, whatever lists they are on. Bounces and spam complaints also stop one-to-one and confirmation emails. Addresses are added for you when an email bounces, is marked as spam or someone unsubscribes.', 'stedica-crm' ) }</p>
			<div className="scrm-inline-add">
				<TextControl label={ __( 'Email address', 'stedica-crm' ) } hideLabelFromVision placeholder={ __( 'Email address', 'stedica-crm' ) } type="email" value={ email } onChange={ setEmail } __next40pxDefaultSize __nextHasNoMarginBottom />
				<TextControl label={ __( 'Note (optional)', 'stedica-crm' ) } hideLabelFromVision placeholder={ __( 'Note (optional)', 'stedica-crm' ) } value={ note } onChange={ setNote } __next40pxDefaultSize __nextHasNoMarginBottom />
				<Button variant="secondary" icon={ plus } disabled={ ! /\S+@\S+\.\S+/.test( email ) } onClick={ add } __next40pxDefaultSize>
					{ __( 'Add', 'stedica-crm' ) }
				</Button>
			</div>
			<div className="scrm-toolbar">
				<TextControl className="scrm-toolbar__search" label={ __( 'Search by email address', 'stedica-crm' ) } hideLabelFromVision placeholder={ __( 'Search by email address', 'stedica-crm' ) } type="search" value={ search } onChange={ setSearch } __next40pxDefaultSize __nextHasNoMarginBottom />
				<SelectControl
					label={ __( 'Reason', 'stedica-crm' ) }
					hideLabelFromVision
					value={ reason }
					options={ [ { value: '', label: __( 'All reasons', 'stedica-crm' ) }, ...suppressionReasons() ] }
					onChange={ ( value ) => ( setReason( value ), setPage( 1 ) ) }
					__next40pxDefaultSize
					__nextHasNoMarginBottom
				/>
			</div>
			{ error && <p role="alert">{ error }</p> }
			{ ! error && ! result && <Spinner /> }
			{ result && result.items.length === 0 && <p className="scrm-empty">{ __( 'Nobody is on the list.', 'stedica-crm' ) }</p> }
			{ result && result.items.length > 0 && (
				<ul className="scrm-rows scrm-rows--dense">
					{ result.items.map( ( row ) => (
						<li key={ row.id } className="scrm-rows__row">
							<span className="scrm-rows__main">
								<strong>{ row.email }</strong>
								<span>{ [ suppressionLabel( row.reason ), row.detail, timeAgo( row.updated_at ) ].filter( Boolean ).join( ' · ' ) }</span>
							</span>
							{ can( 'settings' ) && (
								<Button variant="tertiary" isDestructive onClick={ () => release( row ) } __next40pxDefaultSize>
									{ __( 'Remove', 'stedica-crm' ) }
								</Button>
							) }
						</li>
					) ) }
				</ul>
			) }
			{ result && <Pager page={ page } pages={ result.totalPages } onPage={ setPage } /> }
		</section>
	);
}

export default function EmailScreen( { rest } ) {
	if ( rest[ 0 ] === 'campaigns' && Number( rest[ 1 ] ) > 0 ) {
		return <CampaignDetail key={ rest[ 1 ] } id={ Number( rest[ 1 ] ) } />;
	}
	const tabs = [
		{ name: 'campaigns', title: __( 'Campaigns', 'stedica-crm' ) },
		{ name: 'templates', title: __( 'Templates', 'stedica-crm' ) },
		{ name: 'log', title: __( 'Send log', 'stedica-crm' ) },
		{ name: 'suppressions', title: __( 'Do-not-email list', 'stedica-crm' ) },
	];
	const initial = tabs.some( ( t ) => t.name === rest[ 0 ] ) ? rest[ 0 ] : 'campaigns';
	return (
		<div className="scrm-email">
			<Warnings />
			<TabPanel key={ initial } className="scrm-tabs" tabs={ tabs } initialTabName={ initial } onSelect={ ( name ) => window.history.replaceState( null, '', `#/email${ name === 'campaigns' ? '' : `/${ name }` }` ) }>
				{ ( tab ) =>
					( {
						campaigns: <Campaigns />,
						templates: <Templates />,
						log: <Log />,
						suppressions: <Suppressions />,
					} )[ tab.name ]
				}
			</TabPanel>
		</div>
	);
}
