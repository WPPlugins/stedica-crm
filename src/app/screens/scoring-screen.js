/**
 * Scoring: the grade matrix, fit and engagement rules with a simulator before saving,
 * thresholds, templates and the calibration report. On a phone the matrix comes first.
 */
import { Button, CheckboxControl, Modal, Notice, SelectControl, Spinner, TabPanel, TextControl, ToggleControl, VisuallyHidden } from '@wordpress/components';
import { useCallback, useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf, _x } from '@wordpress/i18n';
import { arrowDown, arrowUp, close, pencil, plus } from '@wordpress/icons';

import { normalizeError, post, request } from '../api';
import { GradeBadge } from '../components/score-card';
import { Conditions, useFilterCatalog } from '../components/segment-builder';
import { consentPurposes } from '../consent';
import appData, { can } from '../data';
import { builderToDefinition, NO_VALUE } from '../filters';
import { notify } from '../notices';
import { listsResource, pageGroupsResource, storeProductsResource, tagsResource, useStages } from '../resources';
import { navigate } from '../router';
import { listSeparator, timeAgo } from '../i18n';

// Offered only while a store is connected (carts: WooCommerce only); rules that already use
// them keep working.
const STORE_SIGNALS = [ 'order_placed', 'cart_abandoned' ];
const storeSignal = ( key ) => appData.woocommerce || ( appData.orders && key === 'order_placed' ) || ! STORE_SIGNALS.includes( key );
const LETTERS = [ 'A', 'B', 'C', 'D' ];
const LEVELS = [ 1, 2, 3, 4 ];
const signed = ( n ) => ( n > 0 ? `+${ n }` : String( n ) );
const percent = ( part, whole ) => ( whole > 0 ? Math.round( ( part / whole ) * 100 ) : 0 );

const letterHelp = () => ( {
	A: __( 'Fit 75 or more', 'stedica-crm' ),
	B: __( 'Fit 50 to 74', 'stedica-crm' ),
	C: __( 'Fit 25 to 49', 'stedica-crm' ),
	D: __( 'Fit under 25', 'stedica-crm' ),
} );
const levelHelp = () => ( {
	1: __( 'Engagement 75 or more', 'stedica-crm' ),
	2: __( 'Engagement 50 to 74', 'stedica-crm' ),
	3: __( 'Engagement 25 to 49', 'stedica-crm' ),
	4: __( 'Engagement under 25', 'stedica-crm' ),
} );
const activityTypes = () => [
	{ value: 'call', label: __( 'Call', 'stedica-crm' ) },
	{ value: 'meeting', label: __( 'Meeting', 'stedica-crm' ) },
	{ value: 'email', label: __( 'Email', 'stedica-crm' ) },
	{ value: 'note', label: __( 'Note', 'stedica-crm' ) },
];
const capText = ( rule ) =>
	rule.cap_points
		? {
				/* translators: %d: points. */
				day: sprintf( __( 'at most %d a day', 'stedica-crm' ), rule.cap_points ),
				/* translators: %d: points. */
				week: sprintf( __( 'at most %d a week', 'stedica-crm' ), rule.cap_points ),
				/* translators: %d: points. */
				month: sprintf( __( 'at most %d a month', 'stedica-crm' ), rule.cap_points ),
				/* translators: %d: points. */
				ever: sprintf( __( 'at most %d in total', 'stedica-crm' ), rule.cap_points ),
		  }[ rule.cap_period ]
		: '';

/**
 * The purpose statement every scoring screen repeats.
 */
function Purpose() {
	return (
		<p className="scrm-hint">
			{ __( 'Scores put leads in the order to follow them up. Never use them for prices, eligibility, credit, insurance, hiring or any decision with legal or similarly significant effects.', 'stedica-crm' ) }
		</p>
	);
}

/**
 * The grade matrix: fit letters down, engagement levels across, as a heatmap. A cell opens
 * the contact list filtered to that grade.
 *
 * @param {Object}  props
 * @param {Object}  props.counts  Contacts by grade.
 * @param {boolean} props.compact Smaller, without links (simulation).
 * @param {string}  props.caption Accessible caption.
 * @param {number}  props.scale   Count of the darkest cell, so two matrices share one scale.
 */
function Matrix( { counts, compact = false, caption, scale = 0 } ) {
	const max = Math.max( 1, scale, ...Object.values( counts || {} ) );
	const step = ( n ) => ( n <= 0 ? 0 : Math.min( 6, Math.ceil( ( n / max ) * 6 ) ) );
	return (
		<table className={ `scrm-matrix${ compact ? ' is-compact' : '' }` }>
			<caption className={ compact ? '' : 'scrm-sr-only' }>{ caption }</caption>
			<thead>
				<tr>
					<td />
					{ LEVELS.map( ( level ) => (
						<th key={ level } scope="col" title={ levelHelp()[ level ] }>
							{ level }
						</th>
					) ) }
				</tr>
			</thead>
			<tbody>
				{ LETTERS.map( ( letter ) => (
					<tr key={ letter }>
						<th scope="row" title={ letterHelp()[ letter ] }>
							{ letter }
						</th>
						{ LEVELS.map( ( level ) => {
							const grade = `${ letter }${ level }`;
							const n = counts?.[ grade ] ?? 0;
							/* translators: 1: grade such as A1, 2: number of contacts. */
							const label = sprintf( _n( '%1$s: %2$d contact', '%1$s: %2$d contacts', n, 'stedica-crm' ), grade, n );
							return (
								<td key={ grade } className={ `scrm-matrix__cell is-s${ step( n ) }` }>
									{ compact || n === 0 ? (
										<span title={ label }>{ n }</span>
									) : (
										<a href={ `#/contacts?grade=${ grade }` } aria-label={ label } title={ label }>
											{ n }
										</a>
									) }
								</td>
							);
						} ) }
					</tr>
				) ) }
			</tbody>
		</table>
	);
}

function useScoring() {
	const [ data, setData ] = useState( null );
	const [ error, setError ] = useState( null );
	const load = useCallback(
		() =>
			request( '/scoring' )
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

	// While a re-score runs, push it along (settings managers) or just watch it.
	const running = data?.job?.running;
	useEffect( () => {
		if ( ! running ) {
			return undefined;
		}
		const timer = window.setInterval( () => {
			( can( 'settings' ) ? post( '/scoring/run' ) : Promise.resolve() ).then( load ).catch( () => {} );
		}, 3000 );
		return () => window.clearInterval( timer );
	}, [ running, load ] );

	return { data, error, load, setData };
}

function JobProgress( { job } ) {
	if ( ! job?.running ) {
		return null;
	}
	const share = job.total > 0 ? Math.min( 100, Math.round( ( job.done / job.total ) * 100 ) ) : 0;
	return (
		<Notice status="info" isDismissible={ false }>
			{ /* translators: 1: contacts scored, 2: total contacts. */ sprintf( __( 'Scoring contacts with the new rules: %1$d of %2$d.', 'stedica-crm' ), job.done, job.total ) }
			<span className="scrm-progress" aria-hidden="true">
				<span style={ { width: `${ share }%` } } />
			</span>
		</Notice>
	);
}

function Overview( { data } ) {
	const [ qualified, setQualified ] = useState( null );
	useEffect( () => {
		request( '/scoring/qualified?days=14' )
			.then( setQualified )
			.catch( () => setQualified( [] ) );
	}, [] );
	const configured = data.fit.length > 0 || data.engagement.length > 0;
	const graded = Object.values( data.matrix ).reduce( ( a, b ) => a + b, 0 );
	return (
		<div className="scrm-scoring">
			<JobProgress job={ data.job } />
			{ ! configured ? (
				<section className="scrm-card">
					<h2 className="scrm-card__title">{ __( 'Score your leads', 'stedica-crm' ) }</h2>
					<p>{ __( 'Every contact gets two scores. Fit (A to D) says whether they are the kind of customer you want. Engagement (1 to 4) says how much interest they have shown lately. Together they make a grade: A1 is a great fit and very engaged.', 'stedica-crm' ) }</p>
					<Purpose />
					{ can( 'settings' ) && (
						<Button variant="primary" onClick={ () => navigate( '/scoring/templates' ) } __next40pxDefaultSize>
							{ __( 'Start from a template', 'stedica-crm' ) }
						</Button>
					) }
				</section>
			) : (
				<section className="scrm-card">
					<div className="scrm-card__head">
						<h2 className="scrm-card__title">{ __( 'Grade matrix', 'stedica-crm' ) }</h2>
						<span className="scrm-muted">
							{ /* translators: 1: graded contacts, 2: all contacts. */ sprintf( __( '%1$d of %2$d contacts graded', 'stedica-crm' ), graded, data.contacts ) }
						</span>
					</div>
					{ data.fit.length === 0 || data.engagement.length === 0 ? (
						<p className="scrm-empty">{ __( 'Grades need rules in both models. Add fit and engagement rules, or start from a template.', 'stedica-crm' ) }</p>
					) : (
						<>
							<p className="scrm-muted">{ __( 'Rows: fit, A is the best fit. Columns: engagement, 1 is the most engaged. Select a number to see those contacts.', 'stedica-crm' ) }</p>
							<Matrix counts={ data.matrix } caption={ __( 'Contacts by grade: fit letter down, engagement level across', 'stedica-crm' ) } />
							<p className="scrm-hint">{ __( 'Call the top-left corner first. A3 and A4 are the right people, not ready yet: nurture them. D1 and D2 are very engaged but a poor fit, often students, job seekers or competitors.', 'stedica-crm' ) }</p>
						</>
					) }
				</section>
			) }
			{ configured && (
				<section className="scrm-card">
					<h2 className="scrm-card__title">{ __( 'Newly qualified, last 14 days', 'stedica-crm' ) }</h2>
					{ qualified === null && <Spinner /> }
					{ qualified?.length === 0 && <p className="scrm-empty">{ __( 'Nobody has reached a threshold in the last 14 days.', 'stedica-crm' ) }</p> }
					{ qualified?.length > 0 && (
						<ul className="scrm-rows scrm-rows--dense">
							{ qualified.map( ( lead ) => (
								<li key={ lead.contact_id } className="scrm-rows__row">
									<span className="scrm-rows__main">
										<a href={ `#/contacts/${ lead.contact_id }` }>
											<strong>{ lead.name }</strong>
										</a>
										<span>{ lead.threshold }</span>
									</span>
									<GradeBadge grade={ lead.grade } />
									<span className="scrm-rows__count">{ timeAgo( lead.at ) }</span>
								</li>
							) ) }
						</ul>
					) }
				</section>
			) }
		</div>
	);
}

/**
 * Adds a simulation part to the running totals.
 *
 * @param {Object|null} totals Totals so far.
 * @param {Object}      part   One call's result.
 * @return {Object} Totals.
 */
function addUp( totals, part ) {
	if ( ! totals ) {
		return { ...part };
	}
	const sum = { ...totals, next: part.next, done: part.done };
	for ( const key of [ 'processed', 'changed', 'fit_up', 'fit_down', 'engagement_up', 'engagement_down', 'grade_changed' ] ) {
		sum[ key ] = totals[ key ] + part[ key ];
	}
	for ( const key of [ 'before', 'after', 'qualified' ] ) {
		sum[ key ] = { ...totals[ key ] };
		for ( const [ name, n ] of Object.entries( part[ key ] ) ) {
			sum[ key ][ name ] = ( sum[ key ][ name ] ?? 0 ) + n;
		}
	}
	sum.examples = [ ...totals.examples, ...part.examples ].sort( ( a, b ) => Math.abs( b.gain ) - Math.abs( a.gain ) ).slice( 0, 5 );
	return sum;
}

/**
 * Runs the simulator over every contact and shows what would change.
 *
 * @param {Object}   props
 * @param {Object}   props.proposal Rules or settings to try.
 * @param {number}   props.total    Contacts, for progress.
 * @param {Function} props.onClose  Closes the panel.
 */
function Simulation( { proposal, total, onClose } ) {
	const [ totals, setTotals ] = useState( null );
	const [ error, setError ] = useState( null );
	const cancelled = useRef( false );
	const panel = useRef( null );

	useEffect( () => {
		panel.current?.scrollIntoView?.( { block: 'nearest' } );
	}, [] );

	useEffect( () => {
		cancelled.current = false;
		( async () => {
			let after = 0;
			let sum = null;
			try {
				for ( let i = 0; i < 1000 && ! cancelled.current; i++ ) {
					const part = await post( '/scoring/simulate', { ...proposal, after } );
					sum = addUp( sum, part );
					setTotals( sum );
					after = part.next;
					if ( part.done ) {
						break;
					}
				}
			} catch ( rejection ) {
				setError( ( await normalizeError( rejection ) ).message );
			}
		} )();
		return () => {
			cancelled.current = true;
		};
	}, [ proposal ] );

	return (
		<section className="scrm-card scrm-simulation" aria-live="polite" ref={ panel }>
			<div className="scrm-card__head">
				<h2 className="scrm-card__title">{ __( 'What would change', 'stedica-crm' ) }</h2>
				<Button icon={ close } label={ __( 'Close', 'stedica-crm' ) } onClick={ onClose } />
			</div>
			{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
			{ ! error && ( ! totals || ! totals.done ) && (
				<p>
					<Spinner /> { /* translators: 1: contacts checked, 2: total contacts. */ sprintf( __( 'Trying the rules on your contacts: %1$d of about %2$d…', 'stedica-crm' ), totals?.processed ?? 0, total ) }
				</p>
			) }
			{ totals?.done && (
				<>
					<p className="scrm-simulation__lead">
						{ /* translators: 1: contacts that would change, 2: contacts checked. */ sprintf( _n( '%1$d of %2$d contact would get a different score.', '%1$d of %2$d contacts would get a different score.', totals.processed, 'stedica-crm' ), totals.changed, totals.processed ) }
					</p>
					<ul className="scrm-simulation__facts">
						<li>{ /* translators: 1: contacts going up, 2: contacts going down. */ sprintf( __( 'Fit: %1$d up, %2$d down', 'stedica-crm' ), totals.fit_up, totals.fit_down ) }</li>
						<li>{ /* translators: 1: contacts going up, 2: contacts going down. */ sprintf( __( 'Engagement: %1$d up, %2$d down', 'stedica-crm' ), totals.engagement_up, totals.engagement_down ) }</li>
						<li>{ /* translators: %d: number of contacts. */ sprintf( _n( '%d contact would change grade', '%d contacts would change grade', totals.grade_changed, 'stedica-crm' ), totals.grade_changed ) }</li>
						{ Object.entries( totals.qualified ).map( ( [ key, n ] ) => (
							<li key={ key }>
								<strong>
									{ /* translators: 1: number of contacts, 2: threshold name. */ sprintf( _n( '%1$d would reach “%2$s”', '%1$d would reach “%2$s”', n, 'stedica-crm' ), n, totals.names?.[ key ] ?? key ) }
								</strong>
							</li>
						) ) }
					</ul>
					<div className="scrm-simulation__matrices">
						<Matrix counts={ totals.before } compact caption={ __( 'Now', 'stedica-crm' ) } scale={ Math.max( 0, ...Object.values( totals.after ) ) } />
						<Matrix counts={ totals.after } compact caption={ __( 'With these rules', 'stedica-crm' ) } scale={ Math.max( 0, ...Object.values( totals.before ) ) } />
					</div>
					{ totals.examples.length > 0 && (
						<>
							<h3 className="scrm-website__heading">{ __( 'Biggest changes', 'stedica-crm' ) }</h3>
							<ul className="scrm-rows scrm-rows--dense">
								{ totals.examples.map( ( example ) => (
									<li key={ example.id } className="scrm-rows__row">
										<span className="scrm-rows__main">
											<a href={ `#/contacts/${ example.id }` }>{ example.name || `#${ example.id }` }</a>
										</span>
										<span className="scrm-rows__count">
											{ [
												`${ example.before[ 0 ] || '—' } → ${ example.after[ 0 ] || '—' }`,
												/* translators: 1: fit before, 2: fit after. */
												example.before[ 1 ] !== example.after[ 1 ] ? sprintf( __( 'fit %1$d → %2$d', 'stedica-crm' ), example.before[ 1 ], example.after[ 1 ] ) : '',
												/* translators: 1: engagement before, 2: engagement after. */
												example.before[ 2 ] !== example.after[ 2 ] ? sprintf( __( 'engagement %1$d → %2$d', 'stedica-crm' ), example.before[ 2 ], example.after[ 2 ] ) : '',
											]
												.filter( Boolean )
												.join( ' · ' ) }
										</span>
									</li>
								) ) }
							</ul>
						</>
					) }
				</>
			) }
		</section>
	);
}

/**
 * A fit rule's conditions in words.
 *
 * @param {Array<Object>} catalog Filter catalogue.
 * @param {Object}        rule    Rule.
 * @return {string} Summary.
 */
function describeFit( catalog, rule ) {
	const definition = rule.params?.definition;
	if ( ! definition ) {
		return '';
	}
	// "Job title contains director, manager, head" rather than the field repeated each time.
	const groups = [];
	for ( const condition of definition.conditions || [] ) {
		const field = catalog.find( ( f ) => f.id === condition.field );
		const values = NO_VALUE.includes( condition.op ) ? [] : ( Array.isArray( condition.value ) ? condition.value : [ condition.value ] ).map( ( v ) => field?.options?.find( ( o ) => String( o.value ) === String( v ) )?.label ?? v );
		const last = groups[ groups.length - 1 ];
		if ( definition.match === 'any' && last && last.field === condition.field && last.op === condition.op ) {
			last.values.push( ...values );
		} else {
			groups.push( { field: condition.field, op: condition.op, label: field?.label ?? condition.field, opLabel: field?.ops.find( ( o ) => o.value === condition.op )?.label ?? condition.op, values } );
		}
	}
	// Patterns rather than words joined with spaces, so each language can order the parts.
	const describe = ( group ) =>
		group.values.length
			? /* translators: A filter condition. 1: field name, 2: comparison such as "contains", 3: the value or values. */ sprintf( _x( '%1$s %2$s %3$s', 'filter condition', 'stedica-crm' ), group.label, group.opLabel, group.values.join( listSeparator() ) )
			: /* translators: A filter condition with no value. 1: field name, 2: comparison such as "is empty". */ sprintf( _x( '%1$s %2$s', 'filter condition', 'stedica-crm' ), group.label, group.opLabel );
	const join = ( text, next ) =>
		definition.match === 'any'
			? /* translators: Filter conditions where either may match. 1: the conditions so far, 2: the next one. */ sprintf( __( '%1$s or %2$s', 'stedica-crm' ), text, next )
			: /* translators: Filter conditions that must all match. 1: the conditions so far, 2: the next one. */ sprintf( __( '%1$s and %2$s', 'stedica-crm' ), text, next );
	return groups.length ? groups.map( describe ).reduce( join ) : '';
}

function FitRuleEditor( { rule, catalog, onSave, onClose } ) {
	const [ name, setName ] = useState( rule?.name ?? '' );
	const [ points, setPoints ] = useState( String( rule?.points ?? 10 ) );
	const [ block, setBlock ] = useState( () => {
		const definition = rule?.params?.definition;
		return { match: definition?.match ?? 'all', conditions: definition?.conditions?.length ? definition.conditions : [ { field: '', op: '', value: '' } ] };
	} );
	const definition = builderToDefinition( { ...block, exclude: { conditions: [] } } );
	const valid = name.trim() && Number( points ) !== 0 && Math.abs( Number( points ) ) <= 100 && definition;
	return (
		<Modal title={ rule ? __( 'Edit fit rule', 'stedica-crm' ) : __( 'Add fit rule', 'stedica-crm' ) } onRequestClose={ onClose } size="large">
			<div className="scrm-form">
				<div className="scrm-form__row">
					<TextControl label={ __( 'Name', 'stedica-crm' ) } value={ name } onChange={ setName } placeholder={ __( 'For example: Works at a company', 'stedica-crm' ) } __next40pxDefaultSize __nextHasNoMarginBottom />
					<TextControl label={ __( 'Points', 'stedica-crm' ) } type="number" min={ -100 } max={ 100 } value={ points } onChange={ setPoints } help={ __( 'Negative points lower the fit.', 'stedica-crm' ) } __next40pxDefaultSize __nextHasNoMarginBottom />
				</div>
				<Conditions title={ __( 'Contacts who match', 'stedica-crm' ) } block={ block } catalog={ catalog } onChange={ setBlock } />
				<p className="scrm-hint">{ __( 'Fields marked sensitive cannot be used for scoring.', 'stedica-crm' ) }</p>
				<div className="scrm-form__actions">
					<Button variant="tertiary" onClick={ onClose }>
						{ __( 'Cancel', 'stedica-crm' ) }
					</Button>
					<Button variant="primary" disabled={ ! valid } onClick={ () => onSave( { ...( rule ?? { enabled: true } ), name: name.trim(), points: Number( points ), params: { definition } } ) }>
						{ __( 'Done', 'stedica-crm' ) }
					</Button>
				</div>
			</div>
		</Modal>
	);
}

/**
 * Choices for an engagement rule's narrowing value.
 *
 * @param {string} param  Param kind.
 * @param {Object} lookup Live data.
 * @return {Array<{value: string, label: string}>|null} Options, or null for free text.
 */
function paramOptions( param, lookup ) {
	switch ( param ) {
		case 'page_group':
			return lookup.pageGroups.map( ( g ) => ( { value: g.key, label: g.name } ) );
		case 'form':
			return lookup.forms;
		case 'list':
			return lookup.lists.map( ( l ) => ( { value: String( l.id ), label: l.name } ) );
		case 'tag':
			return lookup.tags.map( ( t ) => ( { value: String( t.id ), label: t.name } ) );
		case 'activity_type':
			return activityTypes();
		case 'purpose':
			return Object.entries( consentPurposes() ).map( ( [ value, label ] ) => ( { value, label } ) );
		case 'product':
			return lookup.products;
		default:
			return null;
	}
}

function EngagementRuleEditor( { rule, signals, lookup, onSave, onClose } ) {
	const [ name, setName ] = useState( rule?.name ?? '' );
	const [ signal, setSignal ] = useState( rule?.signal ?? signals[ 0 ]?.key ?? '' );
	const [ value, setValue ] = useState( rule?.params?.value ?? '' );
	const [ points, setPoints ] = useState( String( rule?.points ?? 5 ) );
	const [ limited, setLimited ] = useState( !! rule?.cap_points );
	const [ cap, setCap ] = useState( String( rule?.cap_points ?? 10 ) );
	const [ period, setPeriod ] = useState( rule?.cap_period || 'day' );
	const definition = signals.find( ( s ) => s.key === signal );
	const options = definition ? paramOptions( definition.param, lookup ) : null;
	const valid = name.trim() && Number( points ) !== 0 && Math.abs( Number( points ) ) <= 100 && ( ! limited || Number( cap ) >= 1 );

	return (
		<Modal title={ rule ? __( 'Edit engagement rule', 'stedica-crm' ) : __( 'Add engagement rule', 'stedica-crm' ) } onRequestClose={ onClose }>
			<div className="scrm-form">
				<TextControl label={ __( 'Name', 'stedica-crm' ) } value={ name } onChange={ setName } placeholder={ __( 'For example: Viewed pricing', 'stedica-crm' ) } __next40pxDefaultSize __nextHasNoMarginBottom />
				<SelectControl
					label={ __( 'Points for', 'stedica-crm' ) }
					value={ signal }
					options={ signals.map( ( s ) => ( { value: s.key, label: s.label } ) ) }
					onChange={ ( next ) => {
						setSignal( next );
						setValue( '' );
					} }
					__next40pxDefaultSize
					__nextHasNoMarginBottom
				/>
				{ definition?.param && options && (
					<SelectControl
						label={ __( 'Which one', 'stedica-crm' ) }
						value={ value }
						options={ [ { value: '', label: __( 'Any', 'stedica-crm' ) }, ...options ] }
						onChange={ setValue }
						help={ definition.param === 'page_group' && options.length === 0 ? __( 'Create page groups in Settings, under Tracking & privacy, to score visits to pages such as Pricing.', 'stedica-crm' ) : undefined }
						__next40pxDefaultSize
						__nextHasNoMarginBottom
					/>
				) }
				{ definition?.param === 'text' && (
					<TextControl label={ __( 'Containing (leave empty for any search)', 'stedica-crm' ) } value={ value } onChange={ setValue } __next40pxDefaultSize __nextHasNoMarginBottom />
				) }
				{ definition?.param === 'name' && (
					<TextControl label={ __( 'Name containing (leave empty for any)', 'stedica-crm' ) } help={ __( 'Part of the course, plan, service, ticket, survey or event name.', 'stedica-crm' ) } value={ value } onChange={ setValue } __next40pxDefaultSize __nextHasNoMarginBottom />
				) }
				<TextControl label={ __( 'Points each time', 'stedica-crm' ) } type="number" min={ -100 } max={ 100 } value={ points } onChange={ setPoints } help={ __( 'Negative points for signs of low interest, such as unsubscribing.', 'stedica-crm' ) } __next40pxDefaultSize __nextHasNoMarginBottom />
				<CheckboxControl label={ __( 'Limit the points', 'stedica-crm' ) } help={ __( 'So an open tab or a bot cannot make a lead look hot.', 'stedica-crm' ) } checked={ limited } onChange={ setLimited } __nextHasNoMarginBottom />
				{ limited && (
					<div className="scrm-form__row">
						<TextControl label={ __( 'At most (points)', 'stedica-crm' ) } type="number" min={ 1 } value={ cap } onChange={ setCap } __next40pxDefaultSize __nextHasNoMarginBottom />
						<SelectControl
							label={ __( 'Per', 'stedica-crm' ) }
							value={ period }
							options={ [
								{ value: 'day', label: __( 'Day', 'stedica-crm' ) },
								{ value: 'week', label: __( 'Week', 'stedica-crm' ) },
								{ value: 'month', label: __( 'Month', 'stedica-crm' ) },
								{ value: 'ever', label: __( 'Ever', 'stedica-crm' ) },
							] }
							onChange={ setPeriod }
							__next40pxDefaultSize
							__nextHasNoMarginBottom
						/>
					</div>
				) }
				<div className="scrm-form__actions">
					<Button variant="tertiary" onClick={ onClose }>
						{ __( 'Cancel', 'stedica-crm' ) }
					</Button>
					<Button
						variant="primary"
						disabled={ ! valid }
						onClick={ () =>
							onSave( {
								...( rule ?? { enabled: true } ),
								name: name.trim(),
								signal,
								params: value ? { value } : {},
								points: Number( points ),
								cap_points: limited ? Number( cap ) : null,
								cap_period: limited ? period : '',
							} )
						}
					>
						{ __( 'Done', 'stedica-crm' ) }
					</Button>
				</div>
			</div>
		</Modal>
	);
}

function RulesTab( { kind, data, onSaved, save: saveRules = null, simulate = true } ) {
	const catalog = useFilterCatalog( true );
	const lookup = {
		pageGroups: pageGroupsResource.use(),
		lists: listsResource.use(),
		tags: tagsResource.use(),
		forms: data.forms,
		products: storeProductsResource.use().products,
	};
	const [ draft, setDraft ] = useState( null );
	const [ editing, setEditing ] = useState( null );
	const [ simulating, setSimulating ] = useState( null );
	const [ saving, setSaving ] = useState( false );
	const [ error, setError ] = useState( null );
	const rules = draft ?? data[ kind ];
	const editable = can( 'settings' );
	const set = ( next ) => {
		setDraft( next );
		setSimulating( null );
	};
	const move = ( index, delta ) => {
		const next = [ ...rules ];
		next.splice( index + delta, 0, next.splice( index, 1 )[ 0 ] );
		set( next );
	};

	function describe( rule ) {
		if ( kind === 'fit' ) {
			return describeFit( catalog, rule );
		}
		const signal = data.signals.find( ( s ) => s.key === rule.signal );
		const value = rule.params?.value;
		let narrowed = '';
		if ( value ) {
			const options = signal ? paramOptions( signal.param, lookup ) : null;
			narrowed = options ? options.find( ( o ) => String( o.value ) === String( value ) )?.label ?? value : `“${ value }”`;
		}
		return [ signal ? signal.label + ( narrowed ? `: ${ narrowed }` : '' ) : rule.signal, capText( rule ) ].filter( Boolean ).join( ' · ' );
	}

	async function save() {
		setSaving( true );
		setError( null );
		try {
			const saved = saveRules ? await saveRules( rules ) : await request( `/scoring/rules/${ kind }`, { method: 'PUT', data: { rules } } );
			setDraft( null );
			setSimulating( null );
			if ( ! saveRules ) {
				notify( __( 'Rules saved. Contacts are being scored again.', 'stedica-crm' ) );
			}
			onSaved( saved );
		} catch ( rejection ) {
			setError( ( await normalizeError( rejection ) ).message );
		} finally {
			setSaving( false );
		}
	}

	return (
		<div className="scrm-scoring">
			<JobProgress job={ data.job } />
			<section className="scrm-card">
				<div className="scrm-card__head">
					<h2 className="scrm-card__title">{ kind === 'fit' ? __( 'Fit rules: who they are', 'stedica-crm' ) : __( 'Engagement rules: what they do', 'stedica-crm' ) }</h2>
					{ editable && (
						<Button variant="secondary" icon={ plus } onClick={ () => setEditing( 'new' ) } __next40pxDefaultSize>
							{ __( 'Add rule', 'stedica-crm' ) }
						</Button>
					) }
				</div>
				<p className="scrm-hint">
					{ kind === 'fit'
						? __( 'Each rule gives points to contacts who match it. The total, from 0 to 100, is the fit: A from 75, B from 50, C from 25, otherwise D. Fit does not fade.', 'stedica-crm' )
						: /* translators: %d: number of days. */ sprintf( __( 'Each rule gives points every time a contact does something, up to its limit. Points halve every %d days, and the total, from 0 to 100, is the engagement: level 1 from 75, 2 from 50, 3 from 25, otherwise 4.', 'stedica-crm' ), data.half_life_days ) }
				</p>
				{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
				{ rules.length === 0 ? (
					<p className="scrm-empty">{ __( 'No rules yet. Add one, or start from a template.', 'stedica-crm' ) }</p>
				) : (
					<ul className="scrm-rows">
						{ rules.map( ( rule, index ) => (
							<li key={ rule.id || `new-${ index }` } className={ `scrm-rows__row${ rule.enabled ? '' : ' is-off' }` }>
								<span className={ `scrm-points${ rule.points < 0 ? ' is-negative' : '' }` }>{ signed( rule.points ) }</span>
								<span className="scrm-rows__main">
									<strong>{ rule.name }</strong>
									<span>{ describe( rule ) }</span>
									{ rule.broken && <span className="scrm-warning">{ __( 'This rule uses a field or list that no longer exists, so it matches nobody.', 'stedica-crm' ) }</span> }
								</span>
								{ editable && (
									<>
										<ToggleControl
											label={
												<>
													<VisuallyHidden>{ rule.name }: </VisuallyHidden>
													{ rule.enabled ? __( 'On', 'stedica-crm' ) : __( 'Off', 'stedica-crm' ) }
												</>
											}
											checked={ rule.enabled }
											onChange={ ( enabled ) => set( rules.map( ( r, i ) => ( i === index ? { ...r, enabled } : r ) ) ) }
											__nextHasNoMarginBottom
										/>
										<Button icon={ arrowUp } label={ __( 'Move up', 'stedica-crm' ) } onClick={ () => move( index, -1 ) } disabled={ index === 0 } />
										<Button icon={ arrowDown } label={ __( 'Move down', 'stedica-crm' ) } onClick={ () => move( index, 1 ) } disabled={ index === rules.length - 1 } />
										<Button icon={ pencil } label={ __( 'Edit', 'stedica-crm' ) } onClick={ () => setEditing( index ) } />
										<Button icon={ close } label={ __( 'Remove', 'stedica-crm' ) } onClick={ () => set( rules.filter( ( _, i ) => i !== index ) ) } />
									</>
								) }
							</li>
						) ) }
					</ul>
				) }
				{ draft && (
					<div className="scrm-form__actions">
						<Button variant="tertiary" onClick={ () => set( null ) }>
							{ __( 'Discard changes', 'stedica-crm' ) }
						</Button>
						{ simulate && (
							<Button variant="secondary" onClick={ () => setSimulating( { [ kind ]: rules } ) } disabled={ !! simulating }>
								{ __( 'Preview the impact', 'stedica-crm' ) }
							</Button>
						) }
						<Button variant="primary" onClick={ save } isBusy={ saving } disabled={ saving }>
							{ __( 'Save and re-score', 'stedica-crm' ) }
						</Button>
					</div>
				) }
			</section>
			{ simulating && <Simulation proposal={ simulating } total={ data.contacts } onClose={ () => setSimulating( null ) } /> }
			{ editing !== null && kind === 'fit' && (
				<FitRuleEditor
					rule={ editing === 'new' ? null : rules[ editing ] }
					catalog={ catalog }
					onClose={ () => setEditing( null ) }
					onSave={ ( rule ) => {
						set( editing === 'new' ? [ ...rules, rule ] : rules.map( ( r, i ) => ( i === editing ? rule : r ) ) );
						setEditing( null );
					} }
				/>
			) }
			{ editing !== null && kind === 'engagement' && (
				<EngagementRuleEditor
					rule={ editing === 'new' ? null : rules[ editing ] }
					signals={ data.signals.filter( ( s ) => storeSignal( s.key ) || ( editing !== 'new' && s.key === rules[ editing ]?.signal ) ) }
					lookup={ lookup }
					onClose={ () => setEditing( null ) }
					onSave={ ( rule ) => {
						set( editing === 'new' ? [ ...rules, rule ] : rules.map( ( r, i ) => ( i === editing ? rule : r ) ) );
						setEditing( null );
					} }
				/>
			) }
		</div>
	);
}

function ThresholdsTab( { data, onSaved } ) {
	const stages = useStages();
	const [ halfLife, setHalfLife ] = useState( String( data.half_life_days ) );
	const [ thresholds, setThresholds ] = useState( data.thresholds );
	const [ consentOnly, setConsentOnly ] = useState( data.consent_only );
	const [ notifyEmail, setNotifyEmail ] = useState( data.notify_email );
	const [ simulating, setSimulating ] = useState( null );
	const [ error, setError ] = useState( null );
	const [ saving, setSaving ] = useState( false );
	const editable = can( 'settings' );
	const set = ( index, changes ) => {
		setThresholds( thresholds.map( ( t, i ) => ( i === index ? { ...t, ...changes } : t ) ) );
		setSimulating( null );
	};
	const payload = { half_life_days: Number( halfLife ), thresholds, consent_only: consentOnly, notify_email: notifyEmail };

	async function save() {
		setSaving( true );
		setError( null );
		try {
			const saved = await request( '/scoring/settings', { method: 'PUT', data: payload } );
			notify( __( 'Scoring settings saved. Contacts are being scored again.', 'stedica-crm' ) );
			onSaved( saved );
		} catch ( rejection ) {
			setError( ( await normalizeError( rejection ) ).message );
		} finally {
			setSaving( false );
		}
	}

	return (
		<div className="scrm-scoring">
			<section className="scrm-card">
				<h2 className="scrm-card__title">{ __( 'Thresholds', 'stedica-crm' ) }</h2>
				<p className="scrm-hint">{ __( 'When a contact reaches a threshold, the CRM can move them to the next stage, and shows them on the owner’s Today screen. A contact someone moves back stays there until their score drops below the line and crosses it again.', 'stedica-crm' ) }</p>
				{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
				{ thresholds.length === 0 && <p className="scrm-empty">{ __( 'No thresholds yet.', 'stedica-crm' ) }</p> }
				<ul className="scrm-form-fields">
					{ thresholds.map( ( threshold, index ) => (
						<li key={ threshold.key || `new-${ index }` } className="scrm-form-fields__row">
							<TextControl label={ __( 'Name', 'stedica-crm' ) } value={ threshold.name } onChange={ ( name ) => set( index, { name } ) } disabled={ ! editable } __next40pxDefaultSize __nextHasNoMarginBottom />
							<div className="scrm-form__row">
								<SelectControl
									label={ __( 'Fit at least', 'stedica-crm' ) }
									value={ threshold.min_grade }
									options={ [ { value: '', label: __( 'Any fit', 'stedica-crm' ) }, ...LETTERS.map( ( l ) => ( { value: l, label: `${ l } · ${ letterHelp()[ l ] }` } ) ) ] }
									onChange={ ( grade ) => set( index, { min_grade: grade } ) }
									disabled={ ! editable }
									__next40pxDefaultSize
									__nextHasNoMarginBottom
								/>
								<TextControl
									label={ __( 'Engagement at least', 'stedica-crm' ) }
									type="number"
									min={ 0 }
									max={ 100 }
									value={ String( threshold.min_engagement ) }
									onChange={ ( v ) => set( index, { min_engagement: Number( v ) } ) }
									disabled={ ! editable }
									__next40pxDefaultSize
									__nextHasNoMarginBottom
								/>
							</div>
							<SelectControl
								label={ __( 'Then move them to', 'stedica-crm' ) }
								value={ threshold.to_stage }
								options={ [ { value: '', label: __( 'Do not move them; only tell the owner', 'stedica-crm' ) }, ...stages ] }
								onChange={ ( to ) => set( index, { to_stage: to, from_stages: to ? threshold.from_stages.filter( ( s ) => s !== to ) : [] } ) }
								disabled={ ! editable }
								__next40pxDefaultSize
								__nextHasNoMarginBottom
							/>
							{ threshold.to_stage && (
								<fieldset className="scrm-fieldset">
									<legend>{ __( 'Only from these stages', 'stedica-crm' ) }</legend>
									{ stages
										.filter( ( s ) => s.value !== threshold.to_stage )
										.map( ( s ) => (
											<CheckboxControl
												key={ s.value }
												label={ s.label }
												checked={ threshold.from_stages.includes( s.value ) }
												onChange={ ( on ) => set( index, { from_stages: on ? [ ...threshold.from_stages, s.value ] : threshold.from_stages.filter( ( v ) => v !== s.value ) } ) }
												disabled={ ! editable }
												__nextHasNoMarginBottom
											/>
										) ) }
								</fieldset>
							) }
							<CheckboxControl
								label={ __( 'Email the owner', 'stedica-crm' ) }
								help={ notifyEmail ? undefined : __( 'Only once owner emails are switched on under Options. Owners see newly qualified leads on Today either way.', 'stedica-crm' ) }
								checked={ threshold.notify }
								onChange={ ( notifyOwner ) => set( index, { notify: notifyOwner } ) }
								disabled={ ! editable }
								__nextHasNoMarginBottom
							/>
							{ editable && (
								<div className="scrm-form-fields__tools">
									<Button icon={ close } label={ __( 'Remove', 'stedica-crm' ) } onClick={ () => setThresholds( thresholds.filter( ( _, i ) => i !== index ) ) } />
								</div>
							) }
						</li>
					) ) }
				</ul>
				{ editable && thresholds.length < 10 && (
					<Button
						variant="secondary"
						icon={ plus }
						onClick={ () => setThresholds( [ ...thresholds, { key: '', name: '', min_grade: 'B', min_engagement: 50, from_stages: [ 'subscriber', 'lead' ].filter( ( s ) => stages.some( ( st ) => st.value === s ) ), to_stage: stages.some( ( s ) => s.value === 'mql' ) ? 'mql' : '', notify: true } ] ) }
					>
						{ __( 'Add threshold', 'stedica-crm' ) }
					</Button>
				) }
			</section>
			<section className="scrm-card">
				<h2 className="scrm-card__title">{ __( 'Options', 'stedica-crm' ) }</h2>
				<div className="scrm-form">
					<TextControl
						label={ __( 'Engagement half-life (days)', 'stedica-crm' ) }
						type="number"
						min={ 1 }
						max={ 365 }
						value={ halfLife }
						onChange={ setHalfLife }
						help={ __( 'Engagement points halve after this many days. Use fewer days for short sales cycles.', 'stedica-crm' ) }
						disabled={ ! editable }
						__next40pxDefaultSize
						__nextHasNoMarginBottom
					/>
					<CheckboxControl
						label={ __( 'Score only contacts who agreed to profiling', 'stedica-crm' ) }
						help={ __( 'For sites that rely on consent rather than legitimate interest. Everyone else stays unscored. Contacts who object are never scored either way.', 'stedica-crm' ) }
						checked={ consentOnly }
						onChange={ setConsentOnly }
						disabled={ ! editable }
						__nextHasNoMarginBottom
					/>
					<CheckboxControl
						label={ __( 'Also email the owner when a contact reaches a threshold', 'stedica-crm' ) }
						help={ __( 'Owners always see newly qualified leads on their Today screen.', 'stedica-crm' ) }
						checked={ notifyEmail }
						onChange={ setNotifyEmail }
						disabled={ ! editable }
						__nextHasNoMarginBottom
					/>
					<Purpose />
				</div>
				{ editable && (
					<div className="scrm-form__actions">
						<Button variant="secondary" onClick={ () => setSimulating( { half_life_days: payload.half_life_days, thresholds } ) } disabled={ !! simulating }>
							{ __( 'Preview the impact', 'stedica-crm' ) }
						</Button>
						<Button variant="primary" onClick={ save } isBusy={ saving } disabled={ saving }>
							{ __( 'Save and re-score', 'stedica-crm' ) }
						</Button>
					</div>
				) }
			</section>
			{ simulating && <Simulation proposal={ simulating } total={ data.contacts } onClose={ () => setSimulating( null ) } /> }
		</div>
	);
}

function TemplatesTab( { data, onApplied } ) {
	const [ templates, setTemplates ] = useState( null );
	const [ simulating, setSimulating ] = useState( null );
	const [ applying, setApplying ] = useState( '' );
	useEffect( () => {
		request( '/scoring/templates' )
			.then( setTemplates )
			.catch( () => setTemplates( [] ) );
	}, [] );

	async function apply( template ) {
		const replaces = data.fit.length + data.engagement.length > 0;
		// eslint-disable-next-line no-alert
		if ( replaces && ! window.confirm( __( 'Replace your current fit rules, engagement rules and thresholds with this template?', 'stedica-crm' ) ) ) {
			return;
		}
		setApplying( template.key );
		try {
			const saved = await post( `/scoring/templates/${ template.key }` );
			notify( __( 'Template applied. Contacts are being scored.', 'stedica-crm' ) );
			onApplied( saved );
			navigate( '/scoring' );
		} catch ( rejection ) {
			notify( ( await normalizeError( rejection ) ).message );
			setApplying( '' );
		}
	}

	if ( templates === null ) {
		return <Spinner />;
	}
	return (
		<div className="scrm-scoring">
			<div className="scrm-templates">
				{ templates.map( ( template ) => (
					<section key={ template.key } className="scrm-card scrm-template">
						<h2 className="scrm-card__title">{ template.name }</h2>
						<p>{ template.description }</p>
						<p className="scrm-muted">
							{ [
								/* translators: %d: number of rules. */
								sprintf( _n( '%d fit rule', '%d fit rules', template.fit.length, 'stedica-crm' ), template.fit.length ),
								/* translators: %d: number of rules. */
								sprintf( _n( '%d engagement rule', '%d engagement rules', template.engagement.length, 'stedica-crm' ), template.engagement.length ),
								/* translators: %d: number of days. */
								sprintf( _n( 'half-life %d day', 'half-life %d days', template.half_life_days, 'stedica-crm' ), template.half_life_days ),
							].join( ' · ' ) }
						</p>
						{ template.new_groups.length > 0 && (
							<p className="scrm-muted">
								{ /* translators: %s: comma-separated page group names. */ sprintf( __( 'Adds page groups: %s.', 'stedica-crm' ), template.new_groups.join( listSeparator() ) ) }
							</p>
						) }
						<div className="scrm-form__actions">
							<Button variant="secondary" onClick={ () => setSimulating( template ) } disabled={ simulating?.key === template.key }>
								{ __( 'Preview the impact', 'stedica-crm' ) }
							</Button>
							<Button variant="primary" onClick={ () => apply( template ) } isBusy={ applying === template.key } disabled={ !! applying }>
								{ __( 'Use this template', 'stedica-crm' ) }
							</Button>
						</div>
					</section>
				) ) }
			</div>
			{ simulating && (
				<Simulation
					key={ simulating.key }
					proposal={ { fit: simulating.fit, engagement: simulating.engagement, half_life_days: simulating.half_life_days, thresholds: simulating.thresholds } }
					total={ data.contacts }
					onClose={ () => setSimulating( null ) }
				/>
			) }
		</div>
	);
}

function Bars( { rows, label } ) {
	const max = Math.max( 1, ...rows.map( ( r ) => r.rate ) );
	return (
		<ul className="scrm-bars" aria-label={ label }>
			{ rows.map( ( row ) => (
				<li key={ row.key } className="scrm-bars__row" title={ `${ row.label }: ${ row.text }` }>
					<span className="scrm-bars__label">{ row.label }</span>
					<span className="scrm-bars__track" aria-hidden="true">
						<span className="scrm-bars__bar is-value" style={ { width: `${ row.rate > 0 ? Math.max( 1, ( row.rate / max ) * 100 ) : 0 }%` } } />
					</span>
					<span className="scrm-bars__text">{ row.text }</span>
				</li>
			) ) }
		</ul>
	);
}

function CalibrationTab() {
	const [ days, setDays ] = useState( '90' );
	const [ report, setReport ] = useState( null );
	useEffect( () => {
		setReport( null );
		request( `/reports/scoring?days=${ days }` )
			.then( setReport )
			.catch( () => setReport( false ) );
	}, [ days ] );

	const rows = ( groups, labels ) =>
		Object.entries( groups ).map( ( [ key, group ] ) => {
			const rate = percent( group.converted, group.total );
			return {
				key,
				label: labels[ key ],
				rate,
				/* translators: 1: conversion percentage, 2: converted contacts, 3: contacts in the group. */
				text: sprintf( __( '%1$d%% (%2$d of %3$d)', 'stedica-crm' ), rate, group.converted, group.total ),
			};
		} );

	if ( report === false ) {
		return <p role="alert">{ __( 'The report could not be loaded.', 'stedica-crm' ) }</p>;
	}
	if ( ! report ) {
		return <Spinner />;
	}
	const q = report.qualified;
	const decided = q.accepted + q.rejected;
	const rateA = percent( report.letters.A.converted, report.letters.A.total );
	const rateC = percent( report.letters.C.converted, report.letters.C.total );
	return (
		<div className="scrm-scoring">
			<section className="scrm-card">
				<div className="scrm-card__head">
					<h2 className="scrm-card__title">{ __( 'Do the scores predict sales?', 'stedica-crm' ) }</h2>
					<SelectControl
						label={ __( 'Qualified in the last', 'stedica-crm' ) }
						value={ days }
						options={ [ 30, 90, 180, 365 ].map( ( d ) => ( { value: String( d ), label: /* translators: %d: number of days. */ sprintf( _n( '%d day', '%d days', d, 'stedica-crm' ), d ) } ) ) }
						onChange={ setDays }
						__next40pxDefaultSize
						__nextHasNoMarginBottom
					/>
				</div>
				<div className="scrm-stats">
					<div className="scrm-stat">
						<span className="scrm-stat__value">{ report.graded }</span>
						<span className="scrm-stat__label">{ __( 'graded contacts', 'stedica-crm' ) }</span>
					</div>
					<div className="scrm-stat">
						<span className="scrm-stat__value">{ q.total }</span>
						<span className="scrm-stat__label">{ __( 'reached a threshold', 'stedica-crm' ) }</span>
					</div>
					<div className="scrm-stat">
						<span className="scrm-stat__value">{ decided > 0 ? `${ percent( q.accepted, decided ) }%` : '—' }</span>
						<span className="scrm-stat__label">{ __( 'accepted by sales', 'stedica-crm' ) }</span>
					</div>
					<div className="scrm-stat">
						<span className="scrm-stat__value">{ q.pending }</span>
						<span className="scrm-stat__label">{ __( 'waiting for sales', 'stedica-crm' ) }</span>
					</div>
				</div>
				<p className="scrm-hint">
					{ __( 'Accepted: moved on to a later stage, or on a deal. Rejected: moved back to an earlier stage. A contact converts when they reach the customer stage or win a deal.', 'stedica-crm' ) }
				</p>
			</section>
			<section className="scrm-card">
				<h2 className="scrm-card__title">{ __( 'Conversion by fit', 'stedica-crm' ) }</h2>
				{ report.graded === 0 ? (
					<p className="scrm-empty">{ __( 'No graded contacts yet.', 'stedica-crm' ) }</p>
				) : (
					<>
						<Bars rows={ rows( report.letters, Object.fromEntries( LETTERS.map( ( l ) => [ l, `${ l } · ${ letterHelp()[ l ] }` ] ) ) ) } label={ __( 'Conversion by fit', 'stedica-crm' ) } />
						{ report.letters.A.total >= 10 && report.letters.C.total >= 10 && rateA <= rateC && (
							<Notice status="warning" isDismissible={ false }>
								{ __( 'Grade A converts no better than C. Review the fit rules: they may reward the wrong things.', 'stedica-crm' ) }
							</Notice>
						) }
					</>
				) }
			</section>
			<section className="scrm-card">
				<h2 className="scrm-card__title">{ __( 'Conversion by engagement', 'stedica-crm' ) }</h2>
				{ report.graded > 0 && <Bars rows={ rows( report.levels, levelHelp() ) } label={ __( 'Conversion by engagement', 'stedica-crm' ) } /> }
				{ report.graded > 0 && (
					<details className="scrm-disclosure">
						<summary>{ __( 'Every grade', 'stedica-crm' ) }</summary>
						<table className="scrm-table">
							<thead>
								<tr>
									<th scope="col">{ __( 'Grade', 'stedica-crm' ) }</th>
									<th scope="col">{ __( 'Contacts', 'stedica-crm' ) }</th>
									<th scope="col">{ __( 'Converted', 'stedica-crm' ) }</th>
								</tr>
							</thead>
							<tbody>
								{ report.grades.map( ( g ) => (
									<tr key={ g.grade }>
										<th scope="row">{ g.grade }</th>
										<td>{ g.total }</td>
										<td>{ g.total ? `${ percent( g.converted, g.total ) }%` : '—' }</td>
									</tr>
								) ) }
							</tbody>
						</table>
					</details>
				) }
			</section>
		</div>
	);
}

/**
 * The rule editor for an extension's own model, saved by the extension. `data` is what
 * GET /scoring returns, with the model's own rules under `fit` and `engagement` and its
 * `half_life_days`; `save( rules )` resolves to the saved rules, and `onSaved` receives them.
 *
 * @param {Object}   props
 * @param {string}   props.kind    fit or engagement.
 * @param {Object}   props.data    Signals, forms and the model's rules.
 * @param {Function} props.save    Saves the rules.
 * @param {Function} props.onSaved Called with the saved rules.
 */
export function ScoringRules( { kind, data, save, onSaved } ) {
	return <RulesTab kind={ kind } data={ { ...data, job: null } } save={ save } onSaved={ onSaved } simulate={ false } />;
}

export default function ScoringScreen( { rest } ) {
	const { data, error, setData } = useScoring();
	const tabs = useMemo(
		() => [
			{ name: 'overview', title: __( 'Overview', 'stedica-crm' ) },
			{ name: 'fit', title: __( 'Fit rules', 'stedica-crm' ) },
			{ name: 'engagement', title: __( 'Engagement rules', 'stedica-crm' ) },
			{ name: 'thresholds', title: __( 'Thresholds', 'stedica-crm' ) },
			...( can( 'settings' ) ? [ { name: 'templates', title: __( 'Templates', 'stedica-crm' ) } ] : [] ),
			{ name: 'calibration', title: __( 'Calibration', 'stedica-crm' ) },
		],
		[]
	);
	if ( error ) {
		return <p role="alert">{ error }</p>;
	}
	if ( ! data ) {
		return <Spinner />;
	}
	const initial = tabs.some( ( t ) => t.name === rest[ 0 ] ) ? rest[ 0 ] : 'overview';
	return (
		<TabPanel key={ initial } className="scrm-tabs" tabs={ tabs } initialTabName={ initial } onSelect={ ( name ) => window.history.replaceState( null, '', `#/scoring${ name === 'overview' ? '' : `/${ name }` }` ) }>
			{ ( tab ) =>
				( {
					overview: <Overview data={ data } />,
					fit: <RulesTab key="fit" kind="fit" data={ data } onSaved={ setData } />,
					engagement: <RulesTab key="engagement" kind="engagement" data={ data } onSaved={ setData } />,
					thresholds: <ThresholdsTab key={ JSON.stringify( data.thresholds ) + data.half_life_days } data={ data } onSaved={ setData } />,
					templates: <TemplatesTab data={ data } onApplied={ setData } />,
					calibration: <CalibrationTab />,
				} )[ tab.name ]
			}
		</TabPanel>
	);
}
