/**
 * The Reports screen: one tab per report, all over the same period. The pipeline report shows
 * the open pipeline and forecast, what closed in a period, win rate, time to win and why deals
 * were lost; its bars are horizontal, labelled with their values, and it downloads as CSV.
 * The other tabs live in reports-tabs.js. Scoring calibration stays on the Scoring screen,
 * linked from here.
 */
import { Button, SelectControl, Spinner, TabPanel } from '@wordpress/components';
import { dateI18n } from '@wordpress/date';
import { useEffect, useMemo, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { chartBar, check, download, payment, percent, plus, scheduled, trendingDown } from '@wordpress/icons';

import { normalizeError, request } from '../api';
import data from '../data';
import { formatMoney, formatMoneyShort, formatPercent } from '../money';
import { pipelinesResource } from '../resources';
import { QualityReport } from '../components/quality';
import { ActivityTab, AutomationsTab, DocumentsTab, EmailTab, PeriodPicker, SourcesTab, StoreTab, Tile, daysAgo, today } from './reports-tabs';

function bucketLabel( key ) {
	if ( key === 'overdue' ) {
		return __( 'Past due', 'stedica-crm' );
	}
	if ( key === 'later' ) {
		return __( 'Later', 'stedica-crm' );
	}
	if ( key === 'none' ) {
		return __( 'No close date', 'stedica-crm' );
	}
	return dateI18n( 'F Y', `${ key }-01T12:00:00` );
}

/**
 * Horizontal bars, one row per item, each bar labelled at its tip with its text.
 *
 * @param {Object}        props
 * @param {Array<Object>} props.rows   { key, label, bars: [{ value, series }], text }.
 * @param {number}        props.max    The value of a full-width bar.
 * @param {string}        props.label  Accessible name of the chart.
 */
function Bars( { rows, max, label } ) {
	return (
		<ul className="scrm-bars" aria-label={ label }>
			{ rows.map( ( row ) => (
				<li key={ row.key } className="scrm-bars__row" title={ `${ row.label }: ${ row.text }` }>
					<span className="scrm-bars__label">{ row.label }</span>
					<span className="scrm-bars__track" aria-hidden="true">
						{ row.bars.map( ( bar ) => (
							<span key={ bar.series } className={ `scrm-bars__bar is-${ bar.series }` } style={ { width: max > 0 ? `${ Math.max( bar.value > 0 ? 1 : 0, ( bar.value / max ) * 100 ) }%` : 0 } } />
						) ) }
					</span>
					<span className="scrm-bars__text">{ row.text }</span>
				</li>
			) ) }
		</ul>
	);
}

function csvCell( value ) {
	const text = String( value ?? '' );
	const safe = /^[=+\-@\t\r]/.test( text ) ? `'${ text }` : text;
	return /[",\n\r]/.test( safe ) ? `"${ safe.replace( /"/g, '""' ) }"` : safe;
}

function downloadCsv( report, pipelineName ) {
	const lines = [
		[ __( 'Pipeline report', 'stedica-crm' ), pipelineName, report.from, report.to ],
		[],
		[ __( 'Open deals', 'stedica-crm' ), report.open.count, report.open.value, report.open.weighted ],
		[ __( 'Won', 'stedica-crm' ), report.won.count, report.won.value ],
		[ __( 'Lost', 'stedica-crm' ), report.lost.count, report.lost.value ],
		[ __( 'Win rate', 'stedica-crm' ), report.win_rate ?? '' ],
		[ __( 'Average won deal', 'stedica-crm' ), report.average_won ?? '' ],
		[ __( 'Average days to win', 'stedica-crm' ), report.average_days_to_win ?? '' ],
		[ __( 'New deals', 'stedica-crm' ), report.created.count, report.created.value ],
		[],
		[ __( 'Expected close', 'stedica-crm' ), __( 'Deals', 'stedica-crm' ), __( 'Value', 'stedica-crm' ), __( 'Weighted', 'stedica-crm' ) ],
		...report.forecast.map( ( b ) => [ bucketLabel( b.key ), b.count, b.value, b.weighted ] ),
		[],
		[ __( 'Stage', 'stedica-crm' ), __( 'Deals', 'stedica-crm' ), __( 'Value', 'stedica-crm' ), __( 'Weighted', 'stedica-crm' ) ],
		...report.stages.map( ( s ) => [ s.name, s.count, s.value, s.weighted ] ),
		[],
		[ __( 'Lost reason', 'stedica-crm' ), __( 'Deals', 'stedica-crm' ), __( 'Value', 'stedica-crm' ) ],
		...report.lost_reasons.map( ( r ) => [ r.reason || __( 'No reason given', 'stedica-crm' ), r.count, r.value ] ),
	];
	const blob = new window.Blob( [ '﻿' + lines.map( ( l ) => l.map( csvCell ).join( ',' ) ).join( '\r\n' ) ], { type: 'text/csv;charset=utf-8' } );
	const link = document.createElement( 'a' );
	link.href = window.URL.createObjectURL( blob );
	link.download = `pipeline-report-${ report.from }-${ report.to }.csv`;
	link.click();
	window.URL.revokeObjectURL( link.href );
}

function PipelineReport( { range, onRange } ) {
	const { from, to } = range;
	const pipelines = pipelinesResource.use();
	const [ pipelineId, setPipelineId ] = useState( 0 );
	const [ report, setReport ] = useState( null );
	const [ error, setError ] = useState( null );

	useEffect( () => {
		let live = true;
		setReport( null );
		request( `/reports/pipeline?${ new URLSearchParams( { pipeline_id: pipelineId, from, to } ) }` )
			.then( ( result ) => {
				if ( live ) {
					setReport( result );
					setError( null );
				}
			} )
			.catch( async ( rejection ) => live && setError( ( await normalizeError( rejection ) ).message ) );
		return () => {
			live = false;
		};
	}, [ pipelineId, from, to ] );

	const pipelineName = pipelineId ? pipelines.find( ( p ) => p.id === pipelineId )?.name ?? '' : __( 'All pipelines', 'stedica-crm' );
	const forecastMax = report ? Math.max( 0, ...report.forecast.map( ( b ) => b.value ) ) : 0;
	const stageMax = report ? Math.max( 0, ...report.stages.map( ( s ) => s.value ) ) : 0;
	const reasonMax = report ? Math.max( 0, ...report.lost_reasons.map( ( r ) => r.count ) ) : 0;
	const deals = ( count ) => sprintf( /* translators: %d: number of deals. */ _n( '%d deal', '%d deals', count, 'stedica-crm' ), count );

	return (
		<div className="scrm-report">
			<div className="scrm-toolbar">
				<SelectControl
					label={ __( 'Pipeline', 'stedica-crm' ) }
					value={ String( pipelineId ) }
					options={ [ { value: '0', label: __( 'All pipelines', 'stedica-crm' ) }, ...pipelines.map( ( p ) => ( { value: String( p.id ), label: p.name } ) ) ] }
					onChange={ ( v ) => setPipelineId( Number( v ) ) }
					__next40pxDefaultSize
					__nextHasNoMarginBottom
				/>
				<PeriodPicker label={ __( 'Closed and created in', 'stedica-crm' ) } range={ range } onChange={ onRange } />
				<span className="scrm-toolbar__spacer" />
				<Button variant="secondary" icon={ download } disabled={ ! report } onClick={ () => downloadCsv( report, pipelineName ) } __next40pxDefaultSize>
					{ __( 'Download CSV', 'stedica-crm' ) }
				</Button>
			</div>
			{ error && <p role="alert">{ error }</p> }
			{ ! report && ! error && <Spinner /> }
			{ report && (
				<>
					<div className="scrm-stats scrm-stats--report">
						<Tile icon={ payment } tone="blue" label={ __( 'Open pipeline', 'stedica-crm' ) } value={ formatMoney( report.open.value, report.currency ) } detail={ sprintf( /* translators: 1: number of deals, 2: weighted value. */ __( '%1$s · %2$s weighted', 'stedica-crm' ), deals( report.open.count ), formatMoney( report.open.weighted, report.currency ) ) } />
						<Tile icon={ check } tone="green" label={ __( 'Won', 'stedica-crm' ) } value={ formatMoney( report.won.value, report.currency ) } detail={ deals( report.won.count ) } />
						<Tile icon={ trendingDown } tone="red" label={ __( 'Lost', 'stedica-crm' ) } value={ formatMoney( report.lost.value, report.currency ) } detail={ deals( report.lost.count ) } />
						<Tile icon={ percent } tone="purple" label={ __( 'Win rate', 'stedica-crm' ) } value={ report.win_rate === null ? '—' : formatPercent( report.win_rate ) } detail={ __( 'of deals closed in the period', 'stedica-crm' ) } />
						<Tile icon={ chartBar } tone="blue" label={ __( 'Average won deal', 'stedica-crm' ) } value={ report.average_won === null ? '—' : formatMoney( report.average_won, report.currency ) } />
						<Tile
							icon={ scheduled }
							tone="amber"
							label={ __( 'Time to win', 'stedica-crm' ) }
							value={
								report.average_days_to_win === null
									? '—'
									: sprintf( /* translators: %d: number of days. */ _n( '%d day', '%d days', Math.round( report.average_days_to_win ), 'stedica-crm' ), Math.round( report.average_days_to_win ) )
							}
							detail={ __( 'average, from created to won', 'stedica-crm' ) }
						/>
						<Tile icon={ plus } tone="green" label={ __( 'New deals', 'stedica-crm' ) } value={ String( report.created.count ) } detail={ formatMoney( report.created.value, report.currency ) } />
					</div>

					<section className="scrm-card">
						<div className="scrm-card__head">
							<h2 className="scrm-card__title">{ __( 'Forecast by expected close', 'stedica-crm' ) }</h2>
							<ul className="scrm-legend">
								<li>
									<span className="scrm-legend__swatch is-value" aria-hidden="true" />
									{ __( 'Open value', 'stedica-crm' ) }
								</li>
								<li>
									<span className="scrm-legend__swatch is-weighted" aria-hidden="true" />
									{ __( 'Weighted by stage', 'stedica-crm' ) }
								</li>
							</ul>
						</div>
						<Bars
							label={ __( 'Forecast by expected close', 'stedica-crm' ) }
							max={ forecastMax }
							rows={ report.forecast
								.filter( ( b ) => b.count > 0 || /^\d{4}-\d{2}$/.test( b.key ) )
								.map( ( b ) => ( {
									key: b.key,
									label: bucketLabel( b.key ),
									bars: [
										{ series: 'value', value: b.value },
										{ series: 'weighted', value: b.weighted },
									],
									text: b.count ? `${ formatMoneyShort( b.value, report.currency ) } · ${ formatMoneyShort( b.weighted, report.currency ) }` : '—',
								} ) ) }
						/>
					</section>

					<div className="scrm-two">
						<section className="scrm-card">
							<h2 className="scrm-card__title">{ __( 'Open deals by stage', 'stedica-crm' ) }</h2>
							{ report.stages.length === 0 ? (
								<p className="scrm-empty">{ __( 'No open deals.', 'stedica-crm' ) }</p>
							) : (
								<Bars
									label={ __( 'Open deals by stage', 'stedica-crm' ) }
									max={ stageMax }
									rows={ report.stages.map( ( s ) => ( {
										key: String( s.id ),
										label: `${ s.name } (${ s.probability }%)`,
										bars: [ { series: 'value', value: s.value } ],
										text: `${ deals( s.count ) } · ${ formatMoneyShort( s.value, report.currency ) }`,
									} ) ) }
								/>
							) }
						</section>
						<section className="scrm-card">
							<h2 className="scrm-card__title">{ __( 'Why deals were lost', 'stedica-crm' ) }</h2>
							{ report.lost_reasons.length === 0 ? (
								<p className="scrm-empty">{ __( 'No deals lost in this period.', 'stedica-crm' ) }</p>
							) : (
								<Bars
									label={ __( 'Why deals were lost', 'stedica-crm' ) }
									max={ reasonMax }
									rows={ report.lost_reasons.map( ( r ) => ( {
										key: r.reason || '-',
										label: r.reason || __( 'No reason given', 'stedica-crm' ),
										bars: [ { series: 'value', value: r.count } ],
										text: `${ deals( r.count ) } · ${ formatMoneyShort( r.value, report.currency ) }`,
									} ) ) }
								/>
							) }
						</section>
					</div>
				</>
			) }
		</div>
	);
}

export default function ReportsScreen( { rest = [] } ) {
	const [ range, setRange ] = useState( () => ( { period: '90', from: daysAgo( 89 ), to: today() } ) );
	const tabs = useMemo(
		() => [
			{ name: 'pipeline', title: __( 'Pipeline', 'stedica-crm' ), intro: __( 'Your open pipeline and forecast, what closed in the period, and why deals were lost.', 'stedica-crm' ) },
			{ name: 'activity', title: __( 'Activity', 'stedica-crm' ), intro: __( 'What your team logged and the tasks they finished, by person and over time.', 'stedica-crm' ) },
			{ name: 'sources', title: __( 'Sources', 'stedica-crm' ), intro: __( 'Where new contacts and won deals came from: sources, campaigns and forms.', 'stedica-crm' ) },
			{ name: 'email', title: __( 'Email', 'stedica-crm' ), intro: __( 'The emails sent in the period and how people responded, over time and email by email.', 'stedica-crm' ) },
			{ name: 'automations', title: __( 'Automations', 'stedica-crm' ), intro: __( 'What each automation did in the period.', 'stedica-crm' ) },
			...( data.woocommerce || data.edd ? [ { name: 'store', title: __( 'Store', 'stedica-crm' ), intro: __( 'Revenue, orders and customers from your store, and customers by RFM segment.', 'stedica-crm' ) } ] : [] ),
			{ name: 'documents', title: __( 'Quotes and invoices', 'stedica-crm' ), intro: __( 'Quotes sent and accepted, what you invoiced and what was collected.', 'stedica-crm' ) },
			{ name: 'quality', title: __( 'Data quality', 'stedica-crm' ), intro: __( 'How many contacts have each kind of data problem.', 'stedica-crm' ) },
		],
		[]
	);
	const initial = tabs.some( ( t ) => t.name === rest[ 0 ] ) ? rest[ 0 ] : 'pipeline';
	const props = { range, onRange: setRange };
	return (
		<>
			<TabPanel key={ initial } className="scrm-tabs" tabs={ tabs } initialTabName={ initial } onSelect={ ( name ) => window.history.replaceState( null, '', `#/reports${ name === 'pipeline' ? '' : `/${ name }` }` ) }>
				{ ( tab ) => (
					<>
						<p className="scrm-tab-intro">{ tabs.find( ( t ) => t.name === tab.name )?.intro }</p>
						{
							( {
								pipeline: <PipelineReport { ...props } />,
								activity: <ActivityTab { ...props } />,
								sources: <SourcesTab { ...props } />,
								email: <EmailTab { ...props } />,
								automations: <AutomationsTab { ...props } />,
								store: <StoreTab { ...props } />,
								documents: <DocumentsTab { ...props } />,
								quality: <QualityReport />,
							} )[ tab.name ]
						}
					</>
				) }
			</TabPanel>
			<p className="scrm-report-links">
				{ __( 'How well do lead scores predict customers?', 'stedica-crm' ) } <a href="#/scoring/calibration">{ __( 'Lead scoring calibration', 'stedica-crm' ) }</a>
			</p>
		</>
	);
}
