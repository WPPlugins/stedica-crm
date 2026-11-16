/**
 * The contact page's Consent card (current state per purpose, the ledger, and recording a
 * change by hand) and Website card (where they came from and what they looked at).
 */
import { Button, Modal, Notice, SelectControl, Spinner, TextareaControl } from '@wordpress/components';
import { dateI18n, getSettings } from '@wordpress/date';
import { useCallback, useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { plus } from '@wordpress/icons';

import { normalizeError, post, request } from '../api';
import { consentPurposes, consentSource, consentStatuses } from '../consent';
import { can } from '../data';
import { notify } from '../notices';
import { timeAgo } from '../i18n';

const when = ( iso ) => ( iso ? dateI18n( getSettings().formats.datetime, iso ) : '' );

function RecordConsent( { contactId, onClose } ) {
	const [ purpose, setPurpose ] = useState( 'email' );
	const [ status, setStatus ] = useState( 'granted' );
	const [ note, setNote ] = useState( '' );
	const [ wording, setWording ] = useState( '' );
	const [ error, setError ] = useState( null );
	const [ busy, setBusy ] = useState( false );

	async function save() {
		setBusy( true );
		setError( null );
		try {
			await post( `/contacts/${ contactId }/consents`, { purpose, status, note, wording } );
			onClose( true );
		} catch ( rejection ) {
			setError( ( await normalizeError( rejection ) ).message );
			setBusy( false );
		}
	}

	return (
		<Modal title={ __( 'Record a consent change', 'stedica-crm' ) } onRequestClose={ () => onClose( false ) }>
			<div className="scrm-form">
				{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
				<SelectControl
					label={ __( 'Purpose', 'stedica-crm' ) }
					value={ purpose }
					options={ Object.entries( consentPurposes() ).map( ( [ value, label ] ) => ( { value, label } ) ) }
					onChange={ setPurpose }
					__next40pxDefaultSize
					__nextHasNoMarginBottom
				/>
				<SelectControl
					label={ __( 'What they said', 'stedica-crm' ) }
					value={ status }
					options={ [
						{ value: 'granted', label: __( 'Gave consent', 'stedica-crm' ) },
						{ value: 'withdrawn', label: __( 'Withdrew consent', 'stedica-crm' ) },
						{ value: 'objected', label: __( 'Objected (stops every purpose)', 'stedica-crm' ) },
					] }
					onChange={ setStatus }
					__next40pxDefaultSize
					__nextHasNoMarginBottom
				/>
				<TextareaControl
					label={ __( 'How was this obtained?', 'stedica-crm' ) }
					help={ __( 'Required. For example: “Signed paper form at the trade show, 12 May.”', 'stedica-crm' ) }
					value={ note }
					onChange={ setNote }
					rows={ 2 }
					__nextHasNoMarginBottom
				/>
				{ status === 'granted' && (
					<TextareaControl
						label={ __( 'What they agreed to (optional)', 'stedica-crm' ) }
						help={ __( 'The exact statement they saw or heard. It is stored with the record as proof.', 'stedica-crm' ) }
						value={ wording }
						onChange={ setWording }
						rows={ 3 }
						__nextHasNoMarginBottom
					/>
				) }
				<p className="scrm-hint">{ __( 'Consent records are never edited or deleted. A new record replaces the current state and the old one stays in the history.', 'stedica-crm' ) }</p>
				<div className="scrm-form__actions">
					<Button variant="tertiary" onClick={ () => onClose( false ) }>{ __( 'Cancel', 'stedica-crm' ) }</Button>
					<Button variant="primary" onClick={ save } disabled={ busy || ! note.trim() } isBusy={ busy }>
						{ __( 'Record', 'stedica-crm' ) }
					</Button>
				</div>
			</div>
		</Modal>
	);
}

export function ConsentCard( { contactId, onChanged } ) {
	const [ consent, setConsent ] = useState( null );
	const [ recording, setRecording ] = useState( false );
	const load = useCallback(
		() =>
			request( `/contacts/${ contactId }/consents` )
				.then( setConsent )
				.catch( () => setConsent( { state: {}, objection: false, history: [] } ) ),
		[ contactId ]
	);
	useEffect( () => {
		load();
	}, [ load ] );

	const purposes = consentPurposes();
	const statuses = consentStatuses();

	return (
		<section className="scrm-card">
			<div className="scrm-card__head">
				<h2 className="scrm-card__title">{ __( 'Consent', 'stedica-crm' ) }</h2>
				{ can( 'edit' ) && (
					<Button variant="secondary" icon={ plus } onClick={ () => setRecording( true ) } size="compact">
						{ __( 'Record change', 'stedica-crm' ) }
					</Button>
				) }
			</div>
			{ consent === null ? (
				<Spinner />
			) : (
				<>
					{ consent.objection && (
						<Notice status="warning" isDismissible={ false }>
							{ __( 'This person objected. Nothing is used for marketing, profiling or sharing until they change their mind.', 'stedica-crm' ) }
						</Notice>
					) }
					<dl className="scrm-details">
						{ Object.entries( purposes ).map( ( [ key, label ] ) => {
							const current = consent.state?.[ key ];
							return (
								<div key={ key } className="scrm-details__row">
									<dt>{ label }</dt>
									<dd>
										{ current ? (
											<>
												<span className={ `scrm-chip scrm-chip--consent-${ current.status }` }>{ statuses[ current.status ] ?? current.status }</span>{ ' ' }
												<span className="scrm-muted">{ timeAgo( current.updated_at ) }</span>
											</>
										) : (
											<span className="scrm-muted">{ __( 'Not recorded', 'stedica-crm' ) }</span>
										) }
									</dd>
								</div>
							);
						} ) }
					</dl>
					{ consent.history.length > 0 && (
						<details className="scrm-disclosure">
							<summary>
								{ /* translators: %d: number of consent records. */ sprintf( _n( 'History (%d record)', 'History (%d records)', consent.history.length, 'stedica-crm' ), consent.history.length ) }
							</summary>
							<ul className="scrm-ledger">
								{ consent.history.map( ( row ) => (
									<li key={ row.id } className="scrm-ledger__row">
										<strong>
											{ purposes[ row.purpose ] ?? row.purpose } · { statuses[ row.status ] ?? row.status }
										</strong>
										<span>
											{ [ when( row.occurred_at ), row.form_name ? /* translators: %s: form name. */ sprintf( __( 'Form “%s”', 'stedica-crm' ), row.form_name ) : consentSource( row.source ), row.recorded_by ? /* translators: %s: user name. */ sprintf( __( 'recorded by %s', 'stedica-crm' ), row.recorded_by ) : '' ]
												.filter( Boolean )
												.join( ' · ' ) }
										</span>
										{ row.note && <span>{ row.note }</span> }
										{ row.wording && <q className="scrm-ledger__wording">{ row.wording }</q> }
										{ row.ip && (
											<span className="scrm-muted">
												{ /* translators: %s: IP address. */ sprintf( __( 'From IP address %s', 'stedica-crm' ), row.ip ) }
											</span>
										) }
									</li>
								) ) }
							</ul>
						</details>
					) }
				</>
			) }
			{ recording && (
				<RecordConsent
					contactId={ contactId }
					onClose={ ( saved ) => {
						setRecording( false );
						if ( saved ) {
							notify( __( 'Consent recorded.', 'stedica-crm' ) );
							load();
							onChanged?.();
						}
					} }
				/>
			) }
		</section>
	);
}

const channelLabel = ( channel ) =>
	( {
		paid_search: __( 'Paid search', 'stedica-crm' ),
		organic_search: __( 'Organic search', 'stedica-crm' ),
		social: __( 'Social', 'stedica-crm' ),
		email: __( 'Email', 'stedica-crm' ),
		campaign: __( 'Campaign', 'stedica-crm' ),
		referral: __( 'Referral', 'stedica-crm' ),
		direct: __( 'Direct', 'stedica-crm' ),
	} )[ channel ] ?? channel;

function Touch( { label, touch } ) {
	if ( ! touch ) {
		return null;
	}
	const source = touch.utm_source ? [ touch.utm_source, touch.utm_medium ].filter( Boolean ).join( ' / ' ) : touch.referrer;
	return (
		<div className="scrm-details__row">
			<dt>{ label }</dt>
			<dd>
				<strong>{ channelLabel( touch.channel ) }</strong>
				{ source && ` · ${ source }` }
				{ touch.utm_campaign && ` · ${ touch.utm_campaign }` }
				<br />
				<span className="scrm-muted">
					{ [ touch.landing_page, touch.at ? when( `${ touch.at.replace( ' ', 'T' ) }Z` ) : '' ].filter( Boolean ).join( ' · ' ) }
				</span>
			</dd>
		</div>
	);
}

export function WebsiteCard( { contactId } ) {
	const [ activity, setActivity ] = useState( null );
	useEffect( () => {
		let live = true;
		request( `/contacts/${ contactId }/website` )
			.then( ( result ) => live && setActivity( result ) )
			.catch( () => live && setActivity( false ) );
		return () => {
			live = false;
		};
	}, [ contactId ] );

	if ( activity === null ) {
		return (
			<section className="scrm-card">
				<h2 className="scrm-card__title">{ __( 'Website', 'stedica-crm' ) }</h2>
				<Spinner />
			</section>
		);
	}
	if ( activity === false ) {
		return null;
	}
	const empty = ! activity.page_views && ! activity.first_touch && ! activity.searches.length;

	return (
		<section className="scrm-card scrm-website">
			<h2 className="scrm-card__title">{ __( 'Website', 'stedica-crm' ) }</h2>
			{ empty ? (
				<p className="scrm-empty">
					{ activity.tracking_live
						? __( 'No website visits recorded yet. Visits are linked to this contact once they send a form from a browser that allows tracking.', 'stedica-crm' )
						: __( 'Website tracking is off. Turn it on in Settings, under Tracking & privacy, to see the pages contacts visit.', 'stedica-crm' ) }
				</p>
			) : (
				<>
					<div className="scrm-stats scrm-stats--compact">
						<div className="scrm-stat">
							<span className="scrm-stat__value">{ activity.page_views }</span>
							<span className="scrm-stat__label">{ _n( 'page view', 'page views', activity.page_views, 'stedica-crm' ) }</span>
						</div>
						<div className="scrm-stat">
							<span className="scrm-stat__value">{ activity.days_visited }</span>
							<span className="scrm-stat__label">{ _n( 'day visited', 'days visited', activity.days_visited, 'stedica-crm' ) }</span>
						</div>
					</div>
					<dl className="scrm-details">
						{ activity.source && (
							<div className="scrm-details__row">
								<dt>{ __( 'Source', 'stedica-crm' ) }</dt>
								<dd>{ activity.source }</dd>
							</div>
						) }
						<Touch label={ __( 'First visit from', 'stedica-crm' ) } touch={ activity.first_touch } />
						<Touch label={ __( 'Latest visit from', 'stedica-crm' ) } touch={ activity.last_touch } />
						{ activity.last_seen && (
							<div className="scrm-details__row">
								<dt>{ __( 'Last seen', 'stedica-crm' ) }</dt>
								<dd>{ timeAgo( activity.last_seen ) }</dd>
							</div>
						) }
					</dl>
					{ activity.page_groups.length > 0 && (
						<>
							<h3 className="scrm-website__heading">{ __( 'Page groups, last 90 days', 'stedica-crm' ) }</h3>
							<ul className="scrm-bars" aria-label={ __( 'Page groups, last 90 days', 'stedica-crm' ) }>
								{ activity.page_groups.map( ( group ) => (
									<li key={ group.key } className="scrm-bars__row">
										<span className="scrm-bars__label">{ group.name }</span>
										<span className="scrm-bars__track" aria-hidden="true">
											<span className="scrm-bars__bar is-value" style={ { width: `${ Math.max( 1, ( group.views / activity.page_groups[ 0 ].views ) * 100 ) }%` } } />
										</span>
										<span className="scrm-bars__text">
											{ /* translators: %d: number of page views. */ sprintf( _n( '%d view', '%d views', group.views, 'stedica-crm' ), group.views ) }
										</span>
									</li>
								) ) }
							</ul>
						</>
					) }
					{ activity.interests.length > 0 && (
						<>
							<h3 className="scrm-website__heading">{ __( 'Interested in', 'stedica-crm' ) }</h3>
							<div className="scrm-chips">
								{ activity.interests.map( ( interest ) => (
									<span key={ interest.name } className="scrm-chip">
										{ interest.name } · { interest.count }
									</span>
								) ) }
							</div>
						</>
					) }
					{ activity.searches.length > 0 && (
						<>
							<h3 className="scrm-website__heading">{ __( 'Searched for', 'stedica-crm' ) }</h3>
							<ul className="scrm-rows scrm-rows--dense">
								{ activity.searches.map( ( search ) => (
									<li key={ search.query } className="scrm-rows__row">
										<span className="scrm-rows__main">“{ search.query }”</span>
										<span className="scrm-rows__count">{ timeAgo( search.at ) }</span>
									</li>
								) ) }
							</ul>
						</>
					) }
					{ activity.recent_pages.length > 0 && (
						<details className="scrm-disclosure">
							<summary>{ __( 'Recent pages', 'stedica-crm' ) }</summary>
							<ul className="scrm-rows scrm-rows--dense">
								{ activity.recent_pages.map( ( page, index ) => (
									<li key={ index } className="scrm-rows__row">
										<span className="scrm-rows__main">
											<strong>{ page.title || page.path }</strong>
											<span>{ [ page.title ? page.path : '', page.group ].filter( Boolean ).join( ' · ' ) }</span>
										</span>
										<span className="scrm-rows__count">{ timeAgo( page.at ) }</span>
									</li>
								) ) }
							</ul>
						</details>
					) }
				</>
			) }
		</section>
	);
}
