/**
 * Store: WooCommerce customers by recency and frequency, abandoned carts, and the sync
 * settings. Registered only while WooCommerce is active.
 */
import { Button, Notice, SelectControl, Spinner, TabPanel, TextControl, ToggleControl } from '@wordpress/components';
import { DataForm } from '@wordpress/dataviews/wp';
import { useCallback, useEffect, useMemo, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

import { normalizeError, post, request, update } from '../api';
import { cartStatuses, cartStatusLabel, cartSummary, rfmSegments, segmentLabel, segmentOf } from '../commerce';
import { can } from '../data';
import { editorUrl, share } from '../email';
import { formatMoney, formatPercent } from '../money';
import { notify } from '../notices';
import { pipelinesResource } from '../resources';
import { navigate } from '../router';
import { timeAgo } from '../i18n';

const SCORES = [ 1, 2, 3, 4, 5 ];

function useStore() {
	const [ data, setData ] = useState( null );
	const [ error, setError ] = useState( null );
	const load = useCallback(
		() =>
			request( '/store' )
				.then( ( result ) => {
					setData( result );
					setError( null );
				} )
				.catch( async ( rejection ) => setError( ( await normalizeError( rejection ) ).message ) ),
		[]
	);
	useEffect( () => {
		load();
	}, [ load ] );

	// While past orders import, push it along (settings managers) or just watch it.
	const wooRunning = !! data?.import?.running;
	const eddRunning = !! data?.edd_import?.running;
	useEffect( () => {
		if ( ! wooRunning && ! eddRunning ) {
			return undefined;
		}
		const timer = window.setInterval( () => {
			const pushes = can( 'settings' ) ? [ ...( wooRunning ? [ post( '/store/run' ) ] : [] ), ...( eddRunning ? [ post( '/integrations/edd/run' ) ] : [] ) ] : [];
			Promise.all( pushes ).then( load ).catch( () => {} );
		}, 3000 );
		return () => window.clearInterval( timer );
	}, [ wooRunning, eddRunning, load ] );

	return { data, error, load, setData };
}

function ImportProgress( { job } ) {
	if ( ! job?.running ) {
		return null;
	}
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

/**
 * Customers by recency (across, 5 is the most recent) and frequency (down, 5 is the most
 * frequent) as a heatmap. A cell opens the contact list filtered to it.
 *
 * @param {Object} props
 * @param {Object} props.grid Customers keyed by recency then frequency digit, such as "52".
 */
function RfmMatrix( { grid } ) {
	const max = Math.max( 1, ...Object.values( grid || {} ) );
	const step = ( n ) => ( n <= 0 ? 0 : Math.min( 6, Math.ceil( ( n / max ) * 6 ) ) );
	return (
		<div className="scrm-rfm">
			<span className="scrm-rfm__axis is-y" aria-hidden="true">
				{ __( 'Frequency', 'stedica-crm' ) }
			</span>
			<table className="scrm-matrix scrm-matrix--rfm">
				<caption className="scrm-sr-only">{ __( 'Customers by recency across and frequency down; 5 is the most recent and the most frequent', 'stedica-crm' ) }</caption>
				<tbody>
					{ [ ...SCORES ].reverse().map( ( f ) => (
						<tr key={ f }>
							<th scope="row">{ f }</th>
							{ SCORES.map( ( r ) => {
								const n = grid?.[ `${ r }${ f }` ] ?? 0;
								/* translators: 1: recency score, 2: frequency score, 3: number of customers, 4: segment name. */
								const label = sprintf( _n( 'Recency %1$d, frequency %2$d: %3$d customer (%4$s)', 'Recency %1$d, frequency %2$d: %3$d customers (%4$s)', n, 'stedica-crm' ), r, f, n, segmentLabel( segmentOf( r, f ) ) );
								return (
									<td key={ r } className={ `scrm-matrix__cell is-s${ step( n ) }` }>
										{ n === 0 ? (
											<span title={ label }>{ n }</span>
										) : (
											<a href={ `#/contacts?rf=${ r }${ f }` } aria-label={ label } title={ label }>
												{ n }
											</a>
										) }
									</td>
								);
							} ) }
						</tr>
					) ) }
				</tbody>
				<tfoot>
					<tr>
						<td />
						{ SCORES.map( ( r ) => (
							<th key={ r } scope="col">
								{ r }
							</th>
						) ) }
					</tr>
				</tfoot>
			</table>
			<span className="scrm-rfm__axis is-x" aria-hidden="true">
				{ __( 'Recency', 'stedica-crm' ) }
			</span>
		</div>
	);
}

function Segments( { segments } ) {
	const rows = rfmSegments().map( ( segment ) => ( { ...segment, ...( segments?.[ segment.value ] || { customers: 0, revenue: 0 } ) } ) );
	const max = Math.max( 1, ...rows.map( ( row ) => row.customers ) );
	return (
		<ul className="scrm-bars scrm-segments">
			{ rows.map( ( row ) => (
				<li key={ row.value } className="scrm-bars__row">
					<span className="scrm-bars__label">
						{ row.customers > 0 ? <a href={ `#/contacts?rfm=${ row.value }` }>{ row.label }</a> : row.label }
						<span className="scrm-segments__help">{ row.help }</span>
					</span>
					<span className="scrm-bars__track">
						<span className="scrm-bars__bar is-value" style={ { width: `${ ( row.customers / max ) * 100 }%` } } />
					</span>
					<span className="scrm-bars__text">
						{ /* translators: 1: number of customers, 2: money amount. */ sprintf( _n( '%1$d customer · %2$s', '%1$d customers · %2$s', row.customers, 'stedica-crm' ), row.customers, formatMoney( row.revenue ) ) }
					</span>
				</li>
			) ) }
		</ul>
	);
}

function Customers( { data } ) {
	const { totals, settings } = data;
	const customers = Object.values( data.grid || {} ).reduce( ( a, b ) => a + b, 0 );
	return (
		<div className="scrm-store">
			<ImportProgress job={ data.import } />
			<ImportProgress job={ data.edd_import } />
			{ data.active && ! settings.woo_sync && (
				<section className="scrm-card">
					<h2 className="scrm-card__title">{ __( 'Connect your store', 'stedica-crm' ) }</h2>
					<p>{ __( 'Turn on the sync and every WooCommerce order adds or updates the buyer’s contact, with their orders, lifetime value and RFM segment. Import past orders to fill in the history.', 'stedica-crm' ) }</p>
					{ can( 'settings' ) && (
						<Button variant="primary" onClick={ () => navigate( '/store/settings' ) } __next40pxDefaultSize>
							{ __( 'Open the store settings', 'stedica-crm' ) }
						</Button>
					) }
				</section>
			) }
			<div className="scrm-stats scrm-stats--report">
				<div className="scrm-stat">
					<span className="scrm-stat__value">{ totals.customers }</span>
					<span className="scrm-stat__label">{ __( 'Customers', 'stedica-crm' ) }</span>
				</div>
				<div className="scrm-stat">
					<span className="scrm-stat__value">{ totals.orders }</span>
					<span className="scrm-stat__label">{ __( 'Paid orders', 'stedica-crm' ) }</span>
				</div>
				<div className="scrm-stat">
					<span className="scrm-stat__value">{ formatMoney( totals.revenue, data.currency ) }</span>
					<span className="scrm-stat__label">{ __( 'Revenue, less refunds', 'stedica-crm' ) }</span>
				</div>
				<div className="scrm-stat">
					<span className="scrm-stat__value">{ formatMoney( totals.orders > 0 ? totals.revenue / totals.orders : 0, data.currency ) }</span>
					<span className="scrm-stat__label">{ __( 'Average order', 'stedica-crm' ) }</span>
				</div>
			</div>
			<section className="scrm-card">
				<div className="scrm-card__head">
					<h2 className="scrm-card__title">{ __( 'Customers by recency and frequency', 'stedica-crm' ) }</h2>
					<span className="scrm-muted">
						{ /* translators: %d: number of customers. */ sprintf( _n( '%d customer', '%d customers', customers, 'stedica-crm' ), customers ) }
					</span>
				</div>
				{ customers === 0 ? (
					<p className="scrm-empty">{ __( 'No customers yet. They appear here after their first paid order.', 'stedica-crm' ) }</p>
				) : (
					<>
						<p className="scrm-muted">{ __( 'Each customer gets a score from 1 to 5 for how recently they bought, how often, and how much, compared with your other customers. Select a number to see those contacts.', 'stedica-crm' ) }</p>
						<RfmMatrix grid={ data.grid } />
						<p className="scrm-hint">{ __( 'Top right are your champions. Top left bought often but not lately: win them back before they go. Bottom right are new customers worth a second order.', 'stedica-crm' ) }</p>
					</>
				) }
			</section>
			{ customers > 0 && (
				<section className="scrm-card">
					<h2 className="scrm-card__title">{ __( 'Segments', 'stedica-crm' ) }</h2>
					<Segments segments={ data.segments } />
				</section>
			) }
		</div>
	);
}

/**
 * The cart recovery series: up to three emails after a cart is abandoned, each turned on or
 * off with its own delay, and what they brought back in the last 30 days.
 *
 * @param {Object} props
 * @param {Object} props.data Store data.
 */
function Recovery( { data } ) {
	const [ series, setSeries ] = useState( null );
	const [ error, setError ] = useState( null );
	const load = useCallback(
		() =>
			request( '/campaigns/recovery' )
				.then( ( found ) => ( setSeries( found ), setError( null ) ) )
				.catch( async ( rejection ) => setError( ( await normalizeError( rejection ) ).message ) ),
		[]
	);
	useEffect( () => {
		load();
	}, [ load ] );

	async function change( email, settings ) {
		try {
			await update( 'campaigns', email.id, { settings: { ...email.settings, ...settings }, version: email.version } );
			load();
		} catch ( rejection ) {
			notify( ( await normalizeError( rejection ) ).message );
			load();
		}
	}

	if ( error ) {
		return <p role="alert">{ error }</p>;
	}
	if ( ! series ) {
		return <Spinner />;
	}
	const { stats } = series;
	return (
		<section className="scrm-card scrm-recovery">
			<div className="scrm-card__head">
				<h2 className="scrm-card__title">{ __( 'Recovery emails', 'stedica-crm' ) }</h2>
				<span className={ `scrm-chip${ series.on ? ' scrm-chip--cart-recovered' : '' }` }>{ series.on ? __( 'On', 'stedica-crm' ) : __( 'Off', 'stedica-crm' ) }</span>
			</div>
			{ ! series.on && (
				<p className="scrm-muted">
					{ data.settings.carts_enabled ? __( 'Turn on recovery emails in the store settings to remind shoppers about the cart they left.', 'stedica-crm' ) : __( 'Turn on cart saving and recovery emails in the store settings to remind shoppers about the cart they left.', 'stedica-crm' ) }
				</p>
			) }
			<div className="scrm-stats scrm-stats--compact scrm-stats--row">
				<div className="scrm-stat">
					<span className="scrm-stat__value">{ stats.sent }</span>
					<span className="scrm-stat__label">{ __( 'Sent in 30 days', 'stedica-crm' ) }</span>
				</div>
				<div className="scrm-stat">
					<span className="scrm-stat__value">{ share( stats.clicked, stats.sent ) }</span>
					<span className="scrm-stat__label">{ __( 'Clicked', 'stedica-crm' ) }</span>
				</div>
				<div className="scrm-stat">
					<span className="scrm-stat__value">{ stats.recovered }</span>
					<span className="scrm-stat__label">{ __( 'Carts bought after an email', 'stedica-crm' ) }</span>
					<span className="scrm-stat__detail">{ formatMoney( stats.revenue, data.currency ) }</span>
				</div>
			</div>
			<ol className="scrm-rows scrm-recovery__series">
				{ series.emails.map( ( email ) => (
					<li key={ email.id } className="scrm-rows__row">
						<span className="scrm-rows__main">
							<strong>{ email.name }</strong>
							<span>{ email.subject }</span>
						</span>
						<TextControl
							label={ __( 'Send after (hours)', 'stedica-crm' ) }
							type="number"
							min={ 1 }
							max={ 336 }
							value={ String( email.settings.delay_hours ) }
							onChange={ ( value ) => setSeries( { ...series, emails: series.emails.map( ( e ) => ( e.id === email.id ? { ...e, settings: { ...e.settings, delay_hours: Number( value ) } } : e ) ) } ) }
							onBlur={ () => change( email, { delay_hours: Math.max( 1, Math.min( 336, Number( email.settings.delay_hours ) || 1 ) ) } ) }
							disabled={ ! can( 'email' ) }
							__next40pxDefaultSize
							__nextHasNoMarginBottom
						/>
						<ToggleControl
							label={ __( 'Active', 'stedica-crm' ) }
							checked={ email.settings.enabled }
							onChange={ ( enabled ) => change( email, { enabled } ) }
							disabled={ ! can( 'email' ) }
							__nextHasNoMarginBottom
						/>
						{ can( 'email' ) && (
							<Button variant="secondary" href={ editorUrl( 'campaign', email.id ) } __next40pxDefaultSize>
								{ __( 'Edit email', 'stedica-crm' ) }
							</Button>
						) }
					</li>
				) ) }
			</ol>
			<p className="scrm-hint">{ __( 'Each email goes only if the cart is still abandoned, the shopper has not unsubscribed or objected, and the address has not bounced. Shoppers who chose “Do not save it” at checkout never get one. Carts abandoned more than a day before an email is due are skipped.', 'stedica-crm' ) }</p>
		</section>
	);
}

function Carts( { data } ) {
	const [ status, setStatus ] = useState( '' );
	const [ days, setDays ] = useState( 30 );
	const [ page, setPage ] = useState( 1 );
	const [ result, setResult ] = useState( null );
	const [ error, setError ] = useState( null );

	useEffect( () => {
		let live = true;
		request( `/store/carts?status=${ status }&page=${ page }&days=${ days }` )
			.then( ( response ) => live && ( setResult( response ), setError( null ) ) )
			.catch( async ( rejection ) => live && setError( ( await normalizeError( rejection ) ).message ) );
		return () => {
			live = false;
		};
	}, [ status, page, days ] );

	if ( error ) {
		return <p role="alert">{ error }</p>;
	}
	if ( ! result ) {
		return <Spinner />;
	}
	const { stats } = result;
	const pages = Math.max( 1, Math.ceil( result.total / 25 ) );
	return (
		<div className="scrm-store">
			{ ! data.settings.carts_enabled && (
				<Notice status="info" isDismissible={ false }>
					{ __( 'Cart saving is off. Turn it on in the store settings to see who leaves the checkout without buying.', 'stedica-crm' ) }
				</Notice>
			) }
			{ can( 'email' ) && <Recovery data={ data } /> }
			<div className="scrm-toolbar">
				<SelectControl
					label={ __( 'Period', 'stedica-crm' ) }
					value={ String( days ) }
					options={ [ 7, 30, 90 ].map( ( n ) => ( { value: String( n ), label: /* translators: %d: number of days. */ sprintf( _n( 'Last %d day', 'Last %d days', n, 'stedica-crm' ), n ) } ) ) }
					onChange={ ( value ) => setDays( Number( value ) ) }
					__next40pxDefaultSize
					__nextHasNoMarginBottom
				/>
			</div>
			<div className="scrm-stats scrm-stats--report">
				<div className="scrm-stat">
					<span className="scrm-stat__value">{ stats.abandoned.count }</span>
					<span className="scrm-stat__label">{ __( 'Abandoned', 'stedica-crm' ) }</span>
					<span className="scrm-stat__detail">{ formatMoney( stats.abandoned.value, data.currency ) }</span>
				</div>
				<div className="scrm-stat">
					<span className="scrm-stat__value">{ stats.recovered.count }</span>
					<span className="scrm-stat__label">{ __( 'Recovered', 'stedica-crm' ) }</span>
					<span className="scrm-stat__detail">{ formatMoney( stats.recovered.value, data.currency ) }</span>
				</div>
				<div className="scrm-stat">
					<span className="scrm-stat__value">{ formatPercent( stats.rate ) }</span>
					<span className="scrm-stat__label">{ __( 'Recovery rate', 'stedica-crm' ) }</span>
				</div>
				<div className="scrm-stat">
					<span className="scrm-stat__value">{ stats.recoverable.count }</span>
					<span className="scrm-stat__label">{ __( 'Waiting to be recovered', 'stedica-crm' ) }</span>
					<span className="scrm-stat__detail">{ formatMoney( stats.recoverable.value, data.currency ) }</span>
				</div>
			</div>
			<section className="scrm-card">
				<div className="scrm-card__head">
					<h2 className="scrm-card__title">{ __( 'Saved carts', 'stedica-crm' ) }</h2>
					<SelectControl
						label={ __( 'Status', 'stedica-crm' ) }
						hideLabelFromVision
						value={ status }
						options={ [ { value: '', label: __( 'All statuses', 'stedica-crm' ) }, ...cartStatuses() ] }
						onChange={ ( value ) => ( setStatus( value ), setPage( 1 ) ) }
						__next40pxDefaultSize
						__nextHasNoMarginBottom
					/>
				</div>
				{ result.items.length === 0 ? (
					<p className="scrm-empty">{ __( 'No saved carts.', 'stedica-crm' ) }</p>
				) : (
					<ul className="scrm-rows scrm-rows--dense scrm-carts">
						{ result.items.map( ( cart ) => (
							<li key={ cart.id } className="scrm-rows__row">
								<span className="scrm-rows__main">
									{ cart.contact_id ? (
										<a href={ `#/contacts/${ cart.contact_id }` }>
											<strong>{ cart.email }</strong>
										</a>
									) : (
										<strong>{ cart.email }</strong>
									) }
									<span>{ cartSummary( cart.items ) }</span>
								</span>
								<span className={ `scrm-chip scrm-chip--cart-${ cart.status }` }>{ cartStatusLabel( cart.status ) }</span>
								<span className="scrm-rows__count">
									{ formatMoney( cart.total, cart.currency || data.currency ) }
									<span className="scrm-muted"> · { timeAgo( cart.closed_at || cart.abandoned_at || cart.updated_at ) }</span>
								</span>
							</li>
						) ) }
					</ul>
				) }
				{ pages > 1 && (
					<div className="scrm-pager">
						<Button variant="tertiary" onClick={ () => setPage( page - 1 ) } disabled={ page <= 1 }>
							{ __( 'Newer', 'stedica-crm' ) }
						</Button>
						<span className="scrm-muted">
							{ /* translators: 1: page number, 2: number of pages. */ sprintf( __( 'Page %1$d of %2$d', 'stedica-crm' ), page, pages ) }
						</span>
						<Button variant="tertiary" onClick={ () => setPage( page + 1 ) } disabled={ page >= pages }>
							{ __( 'Older', 'stedica-crm' ) }
						</Button>
					</div>
				) }
			</section>
		</div>
	);
}

function Settings( { data, onSaved } ) {
	const pipelines = pipelinesResource.use();
	const [ edits, setEdits ] = useState( {} );
	const [ saving, setSaving ] = useState( false );
	const [ importing, setImporting ] = useState( false );
	const [ error, setError ] = useState( null );
	const values = { ...data.settings, ...edits };

	const syncFields = useMemo(
		() => [
			{
				id: 'woo_sync',
				label: __( 'Sync orders from WooCommerce', 'stedica-crm' ),
				type: 'boolean',
				description: __( 'Each order adds or updates the buyer’s contact, matched by billing email, with their orders, lifetime value and RFM segment. Orders stay in WooCommerce; the CRM keeps a copy of the figures.', 'stedica-crm' ),
			},
			{ id: 'woo_customer_stage', label: __( 'Move buyers to the Customer stage after their first paid order', 'stedica-crm' ), type: 'boolean' },
			{ id: 'woo_deals', label: __( 'Add a won deal for each new paid order', 'stedica-crm' ), type: 'boolean', description: __( 'So store sales count in the deal reports. Imported past orders do not add deals.', 'stedica-crm' ) },
			{
				id: 'woo_deal_pipeline',
				label: __( 'Pipeline for those deals', 'stedica-crm' ),
				type: 'integer',
				elements: [ { value: 0, label: __( 'The first pipeline', 'stedica-crm' ) }, ...pipelines.map( ( p ) => ( { value: p.id, label: p.name } ) ) ],
				isVisible: ( item ) => !! item.woo_deals,
			},
		],
		[ pipelines ]
	);
	const cartFields = useMemo(
		() => [
			{
				id: 'carts_enabled',
				label: __( 'Save carts at checkout', 'stedica-crm' ),
				type: 'boolean',
				description: __( 'Once a shopper types their email at checkout, their cart is saved. If they leave without buying, it counts as abandoned and they are added as a contact.', 'stedica-crm' ),
			},
			{
				id: 'carts_consent',
				label: __( 'Ask before saving', 'stedica-crm' ),
				type: 'text',
				Edit: 'radio',
				elements: [
					{ value: 'ask_eu', label: __( 'Ask shoppers in the EU, the UK and unknown countries; tell everyone else', 'stedica-crm' ) },
					{ value: 'ask', label: __( 'Ask every shopper (a box to tick)', 'stedica-crm' ) },
					{ value: 'notice', label: __( 'Tell every shopper, with a button to stop it', 'stedica-crm' ) },
				],
				description: __( 'Browsers that send Global Privacy Control are always asked. Check with your adviser which rules apply to your shop.', 'stedica-crm' ),
				isVisible: ( item ) => !! item.carts_enabled,
			},
			{ id: 'carts_abandon_minutes', label: __( 'Abandoned after (minutes without activity)', 'stedica-crm' ), type: 'integer', isValid: { min: 15, max: 1440 }, isVisible: ( item ) => !! item.carts_enabled },
			{ id: 'carts_lost_days', label: __( 'Lost after (days)', 'stedica-crm' ), type: 'integer', isValid: { min: 1, max: 30 }, isVisible: ( item ) => !! item.carts_enabled },
			{ id: 'carts_retention_days', label: __( 'Delete saved carts after (days)', 'stedica-crm' ), type: 'integer', isValid: { min: 30, max: 365 }, isVisible: ( item ) => !! item.carts_enabled },
			{ id: 'carts_create_contacts', label: __( 'Add shoppers who abandon a cart as contacts', 'stedica-crm' ), type: 'boolean', isVisible: ( item ) => !! item.carts_enabled },
			{
				id: 'carts_recovery',
				label: __( 'Send recovery emails', 'stedica-crm' ),
				type: 'boolean',
				description: __( 'Up to three reminders with the cart’s contents and a link that refills it. Edit them under Abandoned carts. They go through the marketing connection.', 'stedica-crm' ),
				isVisible: ( item ) => !! item.carts_enabled,
			},
		],
		[]
	);

	async function save( event ) {
		event.preventDefault();
		setSaving( true );
		setError( null );
		try {
			onSaved( await request( '/store/settings', { method: 'PUT', data: edits } ) );
			setEdits( {} );
			notify( __( 'Settings saved.', 'stedica-crm' ) );
		} catch ( failure ) {
			setError( ( await normalizeError( failure ) ).message );
		} finally {
			setSaving( false );
		}
	}

	async function startImport() {
		setImporting( true );
		setError( null );
		try {
			await post( '/store/import' );
			onSaved( await request( '/store' ) );
		} catch ( failure ) {
			setError( ( await normalizeError( failure ) ).message );
		} finally {
			setImporting( false );
		}
	}

	const form = ( fields ) => <DataForm data={ values } fields={ fields } form={ { layout: { type: 'regular' }, fields: fields.map( ( f ) => f.id ) } } onChange={ ( changes ) => setEdits( ( previous ) => ( { ...previous, ...changes } ) ) } />;
	// Without WooCommerce (an Easy Digital Downloads store), only the settings every store shares.
	const orderFields = data.active ? syncFields : syncFields.filter( ( field ) => field.id !== 'woo_sync' );
	const job = data.import;
	return (
		<form className="scrm-store" onSubmit={ save } noValidate>
			{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
			<section className="scrm-card scrm-settings">
				<h2 className="scrm-card__title">{ __( 'Orders', 'stedica-crm' ) }</h2>
				{ form( orderFields ) }
				{ data.edd && <p className="scrm-hint">{ __( 'Easy Digital Downloads orders sync while its integration is on. Import its past orders in Settings, under Integrations.', 'stedica-crm' ) }</p> }
				{ data.active && <div className="scrm-store__import">
					<ImportProgress job={ job } />
					{ ! job.running && (
						<>
							<Button variant="secondary" onClick={ startImport } isBusy={ importing } disabled={ importing || ! data.settings.woo_sync } __next40pxDefaultSize>
								{ __( 'Import past orders', 'stedica-crm' ) }
							</Button>
							<p className="scrm-hint">
								{ ! data.settings.woo_sync
									? __( 'Turn on the sync and save first.', 'stedica-crm' )
									: job.finished_at
									? /* translators: %d: number of orders. */ sprintf( _n( 'Last import: %d order.', 'Last import: %d orders.', job.done, 'stedica-crm' ), job.done )
									: __( 'Reads every past order in the background, oldest first. Safe to run again: orders already copied are updated, not doubled.', 'stedica-crm' ) }
							</p>
						</>
					) }
				</div> }
			</section>
			{ data.active && (
				<section className="scrm-card scrm-settings">
					<h2 className="scrm-card__title">{ __( 'Abandoned carts', 'stedica-crm' ) }</h2>
					{ form( cartFields ) }
				</section>
			) }
			<div className="scrm-form__actions">
				<Button variant="primary" type="submit" isBusy={ saving } disabled={ saving || Object.keys( edits ).length === 0 } __next40pxDefaultSize>
					{ __( 'Save settings', 'stedica-crm' ) }
				</Button>
			</div>
		</form>
	);
}

export default function StoreScreen( { rest } ) {
	const { data, error, setData } = useStore();
	const tabs = useMemo(
		() => [
			{ name: 'customers', title: __( 'Customers', 'stedica-crm' ) },
			...( data?.active && can( 'viewAll' ) ? [ { name: 'carts', title: __( 'Abandoned carts', 'stedica-crm' ) } ] : [] ),
			...( can( 'settings' ) ? [ { name: 'settings', title: __( 'Settings', 'stedica-crm' ) } ] : [] ),
		],
		[ data?.active ]
	);
	if ( error ) {
		return <p role="alert">{ error }</p>;
	}
	if ( ! data ) {
		return <Spinner />;
	}
	const initial = tabs.some( ( t ) => t.name === rest[ 0 ] ) ? rest[ 0 ] : 'customers';
	return (
		<TabPanel key={ initial } className="scrm-tabs" tabs={ tabs } initialTabName={ initial } onSelect={ ( name ) => window.history.replaceState( null, '', `#/store${ name === 'customers' ? '' : `/${ name }` }` ) }>
			{ ( tab ) =>
				( {
					customers: <Customers data={ data } />,
					carts: <Carts data={ data } />,
					settings: <Settings data={ data } onSaved={ setData } />,
				} )[ tab.name ]
			}
		</TabPanel>
	);
}
