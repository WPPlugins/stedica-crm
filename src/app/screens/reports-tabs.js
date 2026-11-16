/**
 * The Reports screen's tabs besides the pipeline: activity, sources, email, automations,
 * store and quotes and invoices, and the parts every tab shares (the period picker, figure tiles, tables with bars
 * and the CSV download). Every figure is in a table; bars only repeat a table's numbers, so
 * they are hidden from screen readers.
 */
import { Button, SelectControl, Spinner, TextControl } from '@wordpress/components';
import { dateI18n, getSettings } from '@wordpress/date';
import { useEffect, useState } from '@wordpress/element';
import { __, _n, _x, sprintf } from '@wordpress/i18n';
import { download, Icon } from '@wordpress/icons';

import { normalizeError, request } from '../api';
import { segmentLabel } from '../commerce';
import data, { can } from '../data';
import { formatMoney, formatPercent } from '../money';
import { notify } from '../notices';

export const today = () => dateI18n( 'Y-m-d', new Date() );
export const daysAgo = ( days ) => dateI18n( 'Y-m-d', new Date( Date.now() - days * 86400000 ) );

export const PERIODS = () => [
	{ value: '30', label: __( 'Last 30 days', 'stedica-crm' ), from: () => daysAgo( 29 ) },
	{ value: '90', label: __( 'Last 90 days', 'stedica-crm' ), from: () => daysAgo( 89 ) },
	{ value: '365', label: __( 'Last 12 months', 'stedica-crm' ), from: () => daysAgo( 364 ) },
	{ value: 'year', label: __( 'This year', 'stedica-crm' ), from: () => `${ today().slice( 0, 4 ) }-01-01` },
	{ value: 'custom', label: __( 'Custom dates', 'stedica-crm' ) },
];

/**
 * The period every tab reports on: a preset, or custom dates.
 *
 * @param {Object}   props
 * @param {string}   props.label    Label of the period list.
 * @param {Object}   props.range    { period, from, to }.
 * @param {Function} props.onChange Called with a new range.
 */
export function PeriodPicker( { label, range, onChange } ) {
	function choose( value ) {
		const preset = PERIODS().find( ( p ) => p.value === value );
		onChange( preset?.from ? { period: value, from: preset.from(), to: today() } : { ...range, period: value } );
	}
	return (
		<>
			<SelectControl label={ label } value={ range.period } options={ PERIODS().map( ( p ) => ( { value: p.value, label: p.label } ) ) } onChange={ choose } __next40pxDefaultSize __nextHasNoMarginBottom />
			{ range.period === 'custom' && (
				<>
					<TextControl label={ __( 'From', 'stedica-crm' ) } type="date" value={ range.from } max={ range.to } onChange={ ( from ) => onChange( { ...range, from } ) } __next40pxDefaultSize __nextHasNoMarginBottom />
					<TextControl label={ __( 'To', 'stedica-crm' ) } type="date" value={ range.to } min={ range.from } onChange={ ( to ) => onChange( { ...range, to } ) } __next40pxDefaultSize __nextHasNoMarginBottom />
				</>
			) }
		</>
	);
}

/**
 * One figure of a report.
 *
 * @param {Object} props          Props.
 * @param {string} props.label    What it counts.
 * @param {string} props.value    The figure.
 * @param {string} [props.detail] A line under it.
 * @param {Object} [props.icon]   Icon.
 * @param {string} [props.tone]   Colour of the icon: blue, green, amber, red or purple.
 * @return {Element} Tile.
 */
export function Tile( { label, value, detail, icon, tone } ) {
	return (
		<div className={ `scrm-stat${ tone ? ` scrm-stat--${ tone }` : '' }` }>
			{ icon && (
				<span className="scrm-stat__icon" aria-hidden="true">
					<Icon icon={ icon } size={ 20 } />
				</span>
			) }
			<span className="scrm-stat__label">{ label }</span>
			<span className="scrm-stat__value">{ value }</span>
			{ detail && <span className="scrm-stat__detail">{ detail }</span> }
		</div>
	);
}

const locale = () => getSettings().l10n?.locale?.replace( '_', '-' ) || undefined;

/**
 * A count in the user's number format.
 *
 * @param {number} value Count.
 * @return {string} Text.
 */
export const formatCount = ( value ) => new Intl.NumberFormat( locale() ).format( Number( value ) || 0 );

const asDate = ( ymd ) => new Date( `${ ymd }T12:00:00` );

const lastDay = ( ymd ) => {
	const [ year, month ] = ymd.split( '-' ).map( Number );
	return Number( ymd.slice( 8 ) ) === new Date( year, month, 0 ).getDate();
};

/**
 * A period bucket's name: a day, a range of days, a month or a year, in the user's language.
 *
 * @param {Object} row      { start, end } as site-time dates.
 * @param {Object} report   The report, for its interval and whether it spans years.
 * @return {string} Name.
 */
export function periodLabel( row, report ) {
	const years = report.from.slice( 0, 4 ) !== report.to.slice( 0, 4 );
	const days = { day: 'numeric', month: 'short', ...( years ? { year: 'numeric' } : {} ) };
	try {
		if ( report.interval === 'year' && row.start.endsWith( '-01-01' ) && row.end.endsWith( '-12-31' ) ) {
			return new Intl.DateTimeFormat( locale(), { year: 'numeric' } ).format( asDate( row.start ) );
		}
		if ( report.interval === 'month' && row.start.endsWith( '-01' ) && lastDay( row.end ) ) {
			return new Intl.DateTimeFormat( locale(), { month: 'long', year: 'numeric' } ).format( asDate( row.start ) );
		}
		const format = new Intl.DateTimeFormat( locale(), { ...days, ...( report.interval === 'year' ? { year: 'numeric' } : {} ) } );
		return row.start === row.end ? format.format( asDate( row.start ) ) : format.formatRange( asDate( row.start ), asDate( row.end ) );
	} catch {
		return row.start;
	}
}

/**
 * A table of figures. The first column names each row; one column can also show a bar.
 *
 * @param {Object}        props
 * @param {string}        props.label    Accessible name of the table.
 * @param {string}        props.head     Heading of the first column.
 * @param {Array<Object>} props.columns  { key, label, money }.
 * @param {Array<Object>} props.rows     { key, label, href, …figures }.
 * @param {Object}        [props.total]  Figures for a total row.
 * @param {string}        [props.bar]    Key of the column that shows a bar.
 * @param {string}        [props.currency] Currency of money columns.
 */
export function ReportTable( { label, head, columns, rows, total, bar, currency } ) {
	const max = bar ? Math.max( 0, ...rows.map( ( row ) => Number( row[ bar ] ) || 0 ) ) : 0;
	const cell = ( row, column ) => ( column.money ? formatMoney( row[ column.key ], currency ) : formatCount( row[ column.key ] ) );
	return (
		<div className="scrm-report-scroll">
			<table className="scrm-table scrm-report-table" aria-label={ label }>
				<thead>
					<tr>
						<th scope="col">{ head }</th>
						{ columns.map( ( column ) => (
							<th key={ column.key } scope="col">
								{ column.label }
							</th>
						) ) }
					</tr>
				</thead>
				<tbody>
					{ rows.map( ( row ) => (
						<tr key={ row.key }>
							<th scope="row">{ row.href ? <a href={ row.href }>{ row.label }</a> : row.label }</th>
							{ columns.map( ( column ) => (
								<td key={ column.key }>
									{ column.key === bar && (
										<span className="scrm-cellbar" aria-hidden="true">
											<span style={ { width: max > 0 ? `${ Math.max( row[ bar ] > 0 ? 2 : 0, ( row[ bar ] / max ) * 100 ) }%` : 0 } } />
										</span>
									) }
									{ cell( row, column ) }
								</td>
							) ) }
						</tr>
					) ) }
				</tbody>
				{ total && (
					<tfoot>
						<tr>
							<th scope="row">{ __( 'Total', 'stedica-crm' ) }</th>
							{ columns.map( ( column ) => (
								<td key={ column.key }>{ cell( total, column ) }</td>
							) ) }
						</tr>
					</tfoot>
				) }
			</table>
		</div>
	);
}

/**
 * Downloads a report as a CSV file the server builds, so its cells are made safe for
 * spreadsheets the same way as every other export.
 *
 * @param {Object} props
 * @param {string} props.name    Report.
 * @param {Object} [props.range] { from, to }; none for a report of how things stand now.
 */
export function CsvButton( { name, range } ) {
	const [ busy, setBusy ] = useState( false );
	async function save() {
		setBusy( true );
		try {
			const file = await request( `/reports/${ name }?${ new URLSearchParams( { ...( range ? { from: range.from, to: range.to } : {} ), format: 'csv' } ) }` );
			const link = document.createElement( 'a' );
			link.href = window.URL.createObjectURL( new window.Blob( [ file.csv ], { type: 'text/csv;charset=utf-8' } ) );
			link.download = file.filename;
			link.click();
			window.URL.revokeObjectURL( link.href );
		} catch ( rejection ) {
			notify( ( await normalizeError( rejection ) ).message );
		}
		setBusy( false );
	}
	return (
		<Button variant="secondary" icon={ download } isBusy={ busy } disabled={ busy } accessibleWhenDisabled onClick={ save } __next40pxDefaultSize>
			{ __( 'Download CSV', 'stedica-crm' ) }
		</Button>
	);
}

/**
 * Fetches a report for a period.
 *
 * @param {string} name  Report.
 * @param {Object} range { from, to }.
 * @return {{report: Object|null, error: string|null}} State.
 */
function useReport( name, range ) {
	const [ state, setState ] = useState( { report: null, error: null } );
	useEffect( () => {
		let live = true;
		setState( { report: null, error: null } );
		request( `/reports/${ name }?${ new URLSearchParams( { from: range.from, to: range.to } ) }` )
			.then( ( report ) => live && setState( { report, error: null } ) )
			.catch( async ( rejection ) => live && setState( { report: null, error: ( await normalizeError( rejection ) ).message } ) );
		return () => {
			live = false;
		};
	}, [ name, range.from, range.to ] );
	return state;
}

/**
 * A tab's frame: the period, the CSV button, then the figures once they arrive.
 *
 * @param {Object}   props
 * @param {string}   props.name     Report.
 * @param {Object}   props.range    { period, from, to }.
 * @param {Function} props.onRange  Changes the period.
 * @param {Function} props.children Renders the report.
 */
function ReportFrame( { name, range, onRange, children } ) {
	const { report, error } = useReport( name, range );
	return (
		<div className="scrm-report">
			<div className="scrm-toolbar">
				<PeriodPicker label={ __( 'Period', 'stedica-crm' ) } range={ range } onChange={ onRange } />
				<span className="scrm-toolbar__spacer" />
				<CsvButton name={ name } range={ range } />
			</div>
			{ error && <p role="alert">{ error }</p> }
			{ ! report && ! error && <Spinner /> }
			{ report && children( report ) }
		</div>
	);
}

const activityColumns = () => [
	{ key: 'call', label: __( 'Calls', 'stedica-crm' ) },
	{ key: 'meeting', label: __( 'Meetings', 'stedica-crm' ) },
	{ key: 'note', label: __( 'Notes', 'stedica-crm' ) },
	{ key: 'email', label: __( 'Emails', 'stedica-crm' ) },
	{ key: 'task', label: __( 'Tasks done', 'stedica-crm' ) },
	{ key: 'total', label: __( 'Total', 'stedica-crm' ) },
];

export function ActivityTab( props ) {
	return (
		<ReportFrame name="activity" { ...props }>
			{ ( report ) => {
				const columns = activityColumns();
				return (
					<>
						<div className="scrm-stats scrm-stats--report">
							{ columns.map( ( column ) => (
								<Tile key={ column.key } label={ column.label } value={ formatCount( report.totals[ column.key ] ) } />
							) ) }
						</div>
						{ report.totals.total === 0 ? (
							<p className="scrm-empty">{ __( 'Nothing was logged and no task was done in this period.', 'stedica-crm' ) }</p>
						) : (
							<>
								<section className="scrm-card">
									<h2 className="scrm-card__title">{ __( 'By person', 'stedica-crm' ) }</h2>
									<ReportTable
										label={ __( 'By person', 'stedica-crm' ) }
										head={ __( 'Person', 'stedica-crm' ) }
										columns={ columns }
										rows={ report.people.map( ( person ) => ( { ...person, key: String( person.user_id ), label: person.name } ) ) }
										total={ report.totals }
										bar="total"
									/>
								</section>
								<section className="scrm-card">
									<h2 className="scrm-card__title">{ __( 'Over time', 'stedica-crm' ) }</h2>
									<ReportTable
										label={ __( 'Over time', 'stedica-crm' ) }
										head={ __( 'Period', 'stedica-crm' ) }
										columns={ columns }
										rows={ report.periods.map( ( row ) => ( { ...row, key: row.start, label: periodLabel( row, report ) } ) ) }
										bar="total"
									/>
								</section>
							</>
						) }
						<p className="scrm-hint">{ __( 'Calls, meetings, notes and emails count for the person who logged them, on the day they happened; tasks for their owner, on the day they were done.', 'stedica-crm' ) }</p>
					</>
				);
			} }
		</ReportFrame>
	);
}

const sourceColumns = () => [
	{ key: 'contacts', label: __( 'New contacts', 'stedica-crm' ) },
	{ key: 'deals', label: __( 'Won deals', 'stedica-crm' ) },
	{ key: 'value', label: __( 'Won value', 'stedica-crm' ), money: true },
];

export function SourcesTab( props ) {
	return (
		<ReportFrame name="sources" { ...props }>
			{ ( report ) => {
				const columns = sourceColumns();
				const tables = [
					{ key: 'source', title: __( 'By source', 'stedica-crm' ), head: __( 'Source', 'stedica-crm' ) },
					{ key: 'campaign', title: __( 'By campaign', 'stedica-crm' ), head: __( 'Campaign', 'stedica-crm' ) },
					{ key: 'form', title: __( 'By form', 'stedica-crm' ), head: __( 'Form', 'stedica-crm' ) },
				];
				return (
					<>
						<div className="scrm-stats scrm-stats--report">
							<Tile label={ __( 'New contacts', 'stedica-crm' ) } value={ formatCount( report.totals.contacts ) } />
							<Tile label={ __( 'Won deals', 'stedica-crm' ) } value={ formatCount( report.totals.deals ) } />
							<Tile label={ __( 'Won value', 'stedica-crm' ) } value={ formatMoney( report.totals.value, report.currency ) } />
						</div>
						{ report.totals.contacts === 0 && report.totals.deals === 0 ? (
							<p className="scrm-empty">{ __( 'No new contacts and no won deals in this period.', 'stedica-crm' ) }</p>
						) : (
							tables.map( ( table ) => (
								<section key={ table.key } className="scrm-card">
									<h2 className="scrm-card__title">{ table.title }</h2>
									<ReportTable label={ table.title } head={ table.head } columns={ columns } rows={ report[ table.key ] } bar="contacts" currency={ report.currency } />
								</section>
							) )
						) }
						<p className="scrm-hint">{ __( 'Each contact counts once, by their first visit with a known source and campaign, and by the first form they sent. Won deals count by their main contact.', 'stedica-crm' ) }</p>
					</>
				);
			} }
		</ReportFrame>
	);
}

const emailColumns = () => [
	{ key: 'sent', label: _x( 'Sent', 'email report column', 'stedica-crm' ) },
	{ key: 'delivered', label: _x( 'Delivered', 'email report column', 'stedica-crm' ) },
	{ key: 'opened', label: _x( 'Opened', 'email report column', 'stedica-crm' ) },
	{ key: 'clicked', label: _x( 'Clicked', 'email report column', 'stedica-crm' ) },
	{ key: 'unsubscribed', label: _x( 'Unsubscribed', 'email report column', 'stedica-crm' ) },
	{ key: 'bounced', label: _x( 'Bounced', 'email report column', 'stedica-crm' ) },
	{ key: 'complained', label: _x( 'Complained', 'email report column', 'stedica-crm' ) },
];

const emailKinds = () => ( {
	campaign: __( 'Campaign', 'stedica-crm' ),
	recovery: __( 'Cart recovery', 'stedica-crm' ),
	automation: __( 'Automation', 'stedica-crm' ),
} );

export function EmailTab( props ) {
	return (
		<ReportFrame name="email" { ...props }>
			{ ( report ) => {
				const columns = emailColumns();
				const kinds = emailKinds();
				const rate = ( key ) => ( report.totals.sent ? formatPercent( report.totals[ key ] / report.totals.sent ) : '—' );
				return (
					<>
						<div className="scrm-stats scrm-stats--report">
							<Tile label={ columns[ 0 ].label } value={ formatCount( report.totals.sent ) } />
							{ [ 'delivered', 'opened', 'clicked' ].map( ( key ) => (
								<Tile key={ key } label={ columns.find( ( c ) => c.key === key ).label } value={ rate( key ) } detail={ formatCount( report.totals[ key ] ) } />
							) ) }
							{ [ 'unsubscribed', 'bounced', 'complained' ].map( ( key ) => (
								<Tile key={ key } label={ columns.find( ( c ) => c.key === key ).label } value={ formatCount( report.totals[ key ] ) } />
							) ) }
						</div>
						{ report.totals.sent === 0 ? (
							<p className="scrm-empty">{ __( 'No email was sent in this period.', 'stedica-crm' ) }</p>
						) : (
							<>
								<section className="scrm-card">
									<h2 className="scrm-card__title">{ __( 'Over time', 'stedica-crm' ) }</h2>
									<ReportTable
										label={ __( 'Over time', 'stedica-crm' ) }
										head={ __( 'Period', 'stedica-crm' ) }
										columns={ columns }
										rows={ report.periods.map( ( row ) => ( { ...row, key: row.start, label: periodLabel( row, report ) } ) ) }
										total={ report.totals }
										bar="sent"
									/>
								</section>
								<section className="scrm-card">
									<h2 className="scrm-card__title">{ __( 'By email', 'stedica-crm' ) }</h2>
									<ReportTable
										label={ __( 'By email', 'stedica-crm' ) }
										head={ __( 'Email', 'stedica-crm' ) }
										columns={ columns }
										rows={ report.emails.map( ( row ) => ( {
											...row,
											key: String( row.id ),
											label: row.name
												? sprintf( /* translators: 1: email name, 2: what kind of email it is (campaign, automation, cart recovery). */ __( '%1$s (%2$s)', 'stedica-crm' ), row.name, kinds[ row.kind ] ?? row.kind )
												: __( 'Deleted email', 'stedica-crm' ),
											href: row.kind === 'campaign' && row.name && can( 'email' ) ? `#/email/campaigns/${ row.id }` : null,
										} ) ) }
										bar="sent"
									/>
								</section>
							</>
						) }
						<p className="scrm-hint">{ __( 'Campaigns, automation emails and cart reminders count by the day they were sent, with what their recipients did since. Delivered is sent less bounced.', 'stedica-crm' ) }</p>
						<p className="scrm-hint">{ __( 'Mail apps open some emails on their own.', 'stedica-crm' ) }</p>
					</>
				);
			} }
		</ReportFrame>
	);
}

const runColumns = () => [
	{ key: 'started', label: _x( 'Started', 'automation runs', 'stedica-crm' ) },
	{ key: 'finished', label: _x( 'Finished', 'automation runs', 'stedica-crm' ) },
	{ key: 'stopped', label: _x( 'Stopped', 'automation runs', 'stedica-crm' ) },
	{ key: 'failed', label: _x( 'Failed', 'automation runs', 'stedica-crm' ) },
];

export function AutomationsTab( props ) {
	return (
		<ReportFrame name="automations" { ...props }>
			{ ( report ) => {
				const columns = runColumns();
				return (
					<>
						<div className="scrm-stats scrm-stats--report">
							{ columns.map( ( column ) => (
								<Tile key={ column.key } label={ column.label } value={ formatCount( report.totals[ column.key ] ) } />
							) ) }
						</div>
						{ report.automations.length === 0 ? (
							<p className="scrm-empty">{ __( 'No automation ran in this period.', 'stedica-crm' ) }</p>
						) : (
							<section className="scrm-card">
								<h2 className="scrm-card__title">{ __( 'By automation', 'stedica-crm' ) }</h2>
								<ReportTable
									label={ __( 'By automation', 'stedica-crm' ) }
									head={ __( 'Automation', 'stedica-crm' ) }
									columns={ columns }
									rows={ report.automations.map( ( row ) => ( {
										...row,
										key: String( row.id ),
										label: row.name || __( 'Deleted automation', 'stedica-crm' ),
										href: row.name && can( 'automate' ) ? `#/automations/${ row.id }` : null,
									} ) ) }
									total={ report.totals }
									bar="started"
								/>
							</section>
						) }
						<p className="scrm-hint">{ __( 'Started counts the people who entered an automation in the period; finished, stopped and failed count the runs that ended in it.', 'stedica-crm' ) }</p>
					</>
				);
			} }
		</ReportFrame>
	);
}

const storeColumns = () => [
	{ key: 'revenue', label: __( 'Revenue', 'stedica-crm' ), money: true },
	{ key: 'orders', label: __( 'Orders', 'stedica-crm' ) },
	{ key: 'customers', label: __( 'Customers', 'stedica-crm' ) },
];

export function StoreTab( props ) {
	return (
		<ReportFrame name="store" { ...props }>
			{ ( report ) => {
				const columns = storeColumns();
				if ( ! report.has_orders ) {
					return (
						<div className="scrm-empty scrm-report-empty">
							<p>{ __( 'No orders yet. Once your store’s orders reach the CRM, this tab shows revenue, orders and customers by RFM segment and by your saved segments.', 'stedica-crm' ) }</p>
							{ data.woocommerce && can( 'settings' ) && <a href="#/store">{ __( 'Turn on the WooCommerce sync on the Store screen.', 'stedica-crm' ) }</a> }
						</div>
					);
				}
				return (
					<>
						<div className="scrm-stats scrm-stats--report">
							<Tile label={ __( 'Revenue', 'stedica-crm' ) } value={ formatMoney( report.totals.revenue, report.currency ) } />
							<Tile label={ __( 'Orders', 'stedica-crm' ) } value={ formatCount( report.totals.orders ) } />
							<Tile label={ __( 'Customers', 'stedica-crm' ) } value={ formatCount( report.totals.customers ) } />
						</div>
						{ report.totals.orders === 0 && <p className="scrm-empty">{ __( 'No paid orders in this period.', 'stedica-crm' ) }</p> }
						<section className="scrm-card">
							<h2 className="scrm-card__title">{ __( 'By RFM segment', 'stedica-crm' ) }</h2>
							<ReportTable
								label={ __( 'By RFM segment', 'stedica-crm' ) }
								head={ __( 'RFM segment', 'stedica-crm' ) }
								columns={ columns }
								rows={ report.rfm.map( ( row ) => ( { ...row, key: row.key || '-', label: row.key ? segmentLabel( row.key ) : __( 'Not scored yet', 'stedica-crm' ) } ) ) }
								total={ report.totals }
								bar="revenue"
								currency={ report.currency }
							/>
						</section>
						{ report.segments.length > 0 && (
							<section className="scrm-card">
								<h2 className="scrm-card__title">{ __( 'By saved segment', 'stedica-crm' ) }</h2>
								<ReportTable
									label={ __( 'By saved segment', 'stedica-crm' ) }
									head={ __( 'Saved segment', 'stedica-crm' ) }
									columns={ columns }
									rows={ report.segments.map( ( row ) => ( { ...row, key: String( row.id ), label: row.name } ) ) }
									bar="revenue"
									currency={ report.currency }
								/>
								<p className="scrm-hint">{ __( 'A customer can be in several saved segments, so these rows do not add up to the total.', 'stedica-crm' ) }</p>
							</section>
						) }
						{ report.hidden_segments > 0 && <p className="scrm-hint">{ __( 'Segments that filter on fields marked sensitive are shown only to administrators.', 'stedica-crm' ) }</p> }
						<p className="scrm-hint">{ __( 'Paid orders by the day they were placed; revenue is less refunds. Segments are each customer’s segment today.', 'stedica-crm' ) }</p>
					</>
				);
			} }
		</ReportFrame>
	);
}

const documentColumns = () => [
	{ key: 'quotes', label: __( 'Quotes sent', 'stedica-crm' ) },
	{ key: 'accepted', label: __( 'Quotes accepted', 'stedica-crm' ) },
	{ key: 'accepted_value', label: __( 'Accepted value', 'stedica-crm' ), money: true },
	{ key: 'invoices', label: __( 'Invoices issued', 'stedica-crm' ) },
	{ key: 'invoiced', label: __( 'Invoiced', 'stedica-crm' ), money: true },
	{ key: 'collected', label: __( 'Collected', 'stedica-crm' ), money: true },
];

export function DocumentsTab( props ) {
	return (
		<ReportFrame name="documents" { ...props }>
			{ ( report ) => {
				if ( ! report.has_documents ) {
					return (
						<div className="scrm-empty scrm-report-empty">
							<p>{ __( 'No quotes or invoices yet. Once you send some, this tab shows what you quoted, what was accepted, what you invoiced and what came in.', 'stedica-crm' ) }</p>
							<a href="#/documents">{ __( 'Go to Quotes and invoices', 'stedica-crm' ) }</a>
						</div>
					);
				}
				const { totals, currency } = report;
				const money = ( value ) => formatMoney( value, currency );
				const invoices = ( count ) => sprintf( /* translators: %s: number of invoices. */ _n( '%s invoice', '%s invoices', count, 'stedica-crm' ), formatCount( count ) );
				const answered = totals.accepted + totals.declined;
				return (
					<>
						<div className="scrm-stats scrm-stats--report">
							<Tile
								label={ __( 'Quotes sent', 'stedica-crm' ) }
								value={ formatCount( totals.quotes ) }
								detail={ sprintf( /* translators: %s: a total value. */ __( 'worth %s', 'stedica-crm' ), money( totals.quoted ) ) }
							/>
							<Tile
								label={ __( 'Quotes accepted', 'stedica-crm' ) }
								value={ formatCount( totals.accepted ) }
								detail={ sprintf( /* translators: %s: a total value. */ __( 'worth %s', 'stedica-crm' ), money( totals.accepted_value ) ) }
							/>
							<Tile
								label={ __( 'Acceptance rate', 'stedica-crm' ) }
								value={ answered ? formatPercent( totals.accepted / answered ) : '—' }
								detail={ sprintf( /* translators: %s: number of quotes declined. */ _n( '%s declined', '%s declined', totals.declined, 'stedica-crm' ), formatCount( totals.declined ) ) }
							/>
							<Tile label={ __( 'Invoiced', 'stedica-crm' ) } value={ money( totals.invoiced ) } detail={ invoices( totals.invoices ) } />
							<Tile label={ __( 'Collected', 'stedica-crm' ) } value={ money( totals.collected ) } />
							<Tile label={ __( 'Outstanding today', 'stedica-crm' ) } value={ money( totals.outstanding ) } detail={ invoices( totals.open_invoices ) } />
							<Tile label={ __( 'Overdue today', 'stedica-crm' ) } value={ money( totals.overdue ) } detail={ invoices( totals.overdue_invoices ) } />
						</div>
						<section className="scrm-card">
							<h2 className="scrm-card__title">{ __( 'Over time', 'stedica-crm' ) }</h2>
							<ReportTable
								label={ __( 'Over time', 'stedica-crm' ) }
								head={ __( 'Period', 'stedica-crm' ) }
								columns={ documentColumns() }
								rows={ report.periods.map( ( row ) => ( { ...row, key: row.start, label: periodLabel( row, report ) } ) ) }
								total={ totals }
								bar="invoiced"
								currency={ currency }
							/>
						</section>
						{ report.others.length > 0 && (
							<section className="scrm-card">
								<h2 className="scrm-card__title">{ __( 'Other currencies', 'stedica-crm' ) }</h2>
								{ report.others.map( ( other ) => (
									<ReportTable
										key={ other.currency }
										label={ other.currency }
										head={ __( 'Currency', 'stedica-crm' ) }
										columns={ [ ...documentColumns(), { key: 'outstanding', label: __( 'Outstanding today', 'stedica-crm' ), money: true } ] }
										rows={ [ { ...other, key: other.currency, label: other.currency } ] }
										currency={ other.currency }
									/>
								) ) }
							</section>
						) }
						<p className="scrm-hint">{ __( 'Quotes and invoices count by their date, and accepted counts the quotes from the period that the client has accepted so far. Collected counts payments by the day they were received. Outstanding and overdue are what is owed today.', 'stedica-crm' ) }</p>
					</>
				);
			} }
		</ReportFrame>
	);
}
