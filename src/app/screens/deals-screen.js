/**
 * Deals: the pipeline board (kanban on wide screens, a stage-grouped list on phones), the
 * accessible list view, the forecast bar and the attention panel. /deals/7 is a deal page.
 */
import { Button, SearchControl, SelectControl, Spinner } from '@wordpress/components';
import { lazy, Suspense, useCallback, useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { chartBar, funnel, payment, plus, trendingUp } from '@wordpress/icons';

import { list, normalizeError, request } from '../api';
import { formatDate, isLate, MoveDeal, outcomeLabel, QuickDealForm } from '../components/deals';
import Kpis from '../components/kpi';
import RecordList from '../components/record-list';
import { can } from '../data';
import { useIsPhone } from '../hooks';
import { formatMoney, formatMoneyShort, formatNumber, formatPercent } from '../money';
import { notify } from '../notices';
import { pipelinesResource, useOwnerOptions } from '../resources';
import { navigate } from '../router';
import { timeAgo } from '../i18n';

const DealDetail = lazy( () => import( /* webpackChunkName: "deal" */ './deal-detail' ) );

const REASONS = () => ( {
	stalled: __( 'Nothing logged lately', 'stedica-crm' ),
	past_close: __( 'Past its close date', 'stedica-crm' ),
	overdue_task: __( 'Overdue task', 'stedica-crm' ),
} );

function primaryContact( deal ) {
	return deal.contacts?.[ 0 ]?.name ?? '';
}

function Attention( { owner, reloadKey } ) {
	const isPhone = useIsPhone();
	const [ result, setResult ] = useState( null );
	const [ open, setOpen ] = useState( false );

	useEffect( () => {
		const query = { limit: 20 };
		if ( owner ) {
			query.owner = owner;
		}
		request( `/deals/attention?${ new URLSearchParams( query ) }` )
			.then( setResult )
			.catch( () => setResult( null ) );
	}, [ owner, reloadKey ] );

	if ( ! result || result.total === 0 ) {
		return null;
	}
	// On a phone the panel starts folded, so the pipeline stays on the first screen.
	const preview = isPhone ? 0 : 3;
	const shown = open ? result.items : result.items.slice( 0, preview );
	return (
		<section className="scrm-card scrm-attention" aria-label={ __( 'Deals that need attention', 'stedica-crm' ) }>
			<div className="scrm-card__head">
				<h2 className="scrm-card__title">
					{ sprintf( /* translators: %d: number of deals. */ _n( '%d deal needs attention', '%d deals need attention', result.total, 'stedica-crm' ), result.total ) }
				</h2>
				{ result.items.length > preview && (
					<Button variant="link" onClick={ () => setOpen( ! open ) } aria-expanded={ open }>
						{ open ? __( 'Show fewer', 'stedica-crm' ) : __( 'Show all', 'stedica-crm' ) }
					</Button>
				) }
			</div>
			{ shown.length > 0 && (
				<ul className="scrm-attention__list">
					{ shown.map( ( deal ) => (
						<li key={ deal.id }>
							<a href={ `#/deals/${ deal.id }` }>
								<strong>{ deal.name }</strong>
								<span className="scrm-attention__value">{ formatMoney( deal.value, deal.currency ) }</span>
							</a>
							<span className="scrm-chips">
								{ deal.reasons.map( ( reason ) => (
									<span key={ reason } className={ `scrm-chip scrm-chip--${ reason }` }>
										{ reason === 'stalled'
											? sprintf( /* translators: %d: number of days. */ _n( 'Nothing logged in %d day', 'Nothing logged in %d days', result.stalled_days, 'stedica-crm' ), result.stalled_days )
											: REASONS()[ reason ] }
									</span>
								) ) }
							</span>
						</li>
					) ) }
				</ul>
			) }
		</section>
	);
}

function DealCard( { deal, pipeline, onMoved, isPhone } ) {
	const contact = primaryContact( deal );
	return (
		<article
			className={ `scrm-deal-card${ isLate( deal ) ? ' is-late' : '' }` }
			data-deal-id={ deal.id }
			draggable={ ! isPhone && can( 'edit' ) }
			onDragStart={ ( event ) => {
				event.dataTransfer.setData( 'text/plain', String( deal.id ) );
				event.dataTransfer.effectAllowed = 'move';
			} }
		>
			<div className="scrm-deal-card__head">
				<a className="scrm-deal-card__name" href={ `#/deals/${ deal.id }` }>
					{ deal.name }
				</a>
				{ can( 'edit' ) && <MoveDeal deal={ deal } pipeline={ pipeline } onMoved={ onMoved } asSheet={ isPhone } /> }
			</div>
			<div className="scrm-deal-card__value">{ formatMoney( deal.value, deal.currency ) }</div>
			<div className="scrm-deal-card__meta">
				{ [ deal.company_name, contact ].filter( Boolean ).join( ' · ' ) }
			</div>
			{ deal.expected_close && (
				<div className="scrm-deal-card__close">
					{ isLate( deal )
						? sprintf( /* translators: %s: date. */ __( 'Was due to close %s', 'stedica-crm' ), formatDate( deal.expected_close ) )
						: sprintf( /* translators: %s: date. */ __( 'Closes %s', 'stedica-crm' ), formatDate( deal.expected_close ) ) }
				</div>
			) }
		</article>
	);
}

function Column( { stage, pipeline, onMoved, onDropDeal, onMore, isPhone } ) {
	const [ over, setOver ] = useState( false );
	const header = (
		<header className="scrm-column__head">
			<h3>{ stage.name }</h3>
			<span className="scrm-column__stats">
				{ sprintf( /* translators: 1: number of deals, 2: total value. */ _n( '%1$d deal · %2$s', '%1$d deals · %2$s', stage.count, 'stedica-crm' ), stage.count, formatMoneyShort( stage.value ) ) }
			</span>
			<span className="scrm-column__weighted">
				{ sprintf( /* translators: 1: win probability, 2: weighted value. */ __( '%1$d%% · %2$s weighted', 'stedica-crm' ), stage.probability, formatMoneyShort( stage.weighted ) ) }
			</span>
		</header>
	);
	return (
		<section
			className={ `scrm-column${ over ? ' is-over' : '' }` }
			aria-label={ stage.name }
			onDragOver={ ( event ) => {
				if ( ! isPhone ) {
					event.preventDefault();
					setOver( true );
				}
			} }
			onDragLeave={ () => setOver( false ) }
			onDrop={ ( event ) => {
				event.preventDefault();
				setOver( false );
				onDropDeal( Number( event.dataTransfer.getData( 'text/plain' ) ), stage.id );
			} }
		>
			{ header }
			<div className="scrm-column__cards">
				{ stage.deals.map( ( deal ) => (
					<DealCard key={ deal.id } deal={ deal } pipeline={ pipeline } onMoved={ onMoved } isPhone={ isPhone } />
				) ) }
				{ stage.count === 0 && <p className="scrm-column__empty">{ __( 'No deals here.', 'stedica-crm' ) }</p> }
				{ stage.deals.length < stage.count && (
					<Button variant="secondary" onClick={ () => onMore( stage ) } size="compact">
						{ sprintf( /* translators: %d: number of deals not shown. */ __( 'Show %d more', 'stedica-crm' ), stage.count - stage.deals.length ) }
					</Button>
				) }
			</div>
		</section>
	);
}

function Board( { pipeline, owner, search, reloadKey, onChanged } ) {
	const isPhone = useIsPhone();
	const [ board, setBoard ] = useState( null );
	const [ error, setError ] = useState( null );
	const boardRef = useRef( null );
	// The deal just moved from its menu, so keyboard users keep their place once it re-renders.
	const refocus = useRef( null );

	const load = useCallback( () => {
		const query = { pipeline_id: pipeline.id };
		if ( owner ) {
			query.owner = owner;
		}
		if ( search ) {
			query.search = search;
		}
		return request( `/deals/board?${ new URLSearchParams( query ) }` )
			.then( ( result ) => {
				setBoard( result );
				setError( null );
			} )
			.catch( async ( rejection ) => setError( ( await normalizeError( rejection ) ).message ) );
	}, [ pipeline.id, owner, search ] );

	useEffect( () => {
		load();
	}, [ load, reloadKey ] );

	const moved = ( saved ) => {
		refocus.current = saved?.id ?? null;
		load();
		onChanged();
	};

	useEffect( () => {
		if ( ! board || null === refocus.current ) {
			return;
		}
		const card = boardRef.current?.querySelector( `[data-deal-id="${ refocus.current }"]` );
		refocus.current = null;
		// Back on the moved card's menu in its new column; a deal won or lost has left the
		// board, so the board itself takes focus.
		( card?.querySelector( 'button[aria-haspopup]' ) || card?.querySelector( 'a' ) || boardRef.current )?.focus();
	}, [ board ] );

	async function dropDeal( dealId, stageId ) {
		const deal = board?.stages.flatMap( ( s ) => s.deals ).find( ( d ) => d.id === dealId );
		if ( ! deal || deal.stage_id === stageId ) {
			return;
		}
		// Show the move at once; the server's answer replaces it.
		setBoard( ( previous ) => ( {
			...previous,
			stages: previous.stages.map( ( s ) => {
				if ( s.id === deal.stage_id ) {
					return { ...s, count: s.count - 1, value: s.value - deal.value, deals: s.deals.filter( ( d ) => d.id !== dealId ) };
				}
				if ( s.id === stageId ) {
					return { ...s, count: s.count + 1, value: s.value + deal.value, deals: [ { ...deal, stage_id: stageId }, ...s.deals ] };
				}
				return s;
			} ),
		} ) );
		try {
			await request( `/deals/${ dealId }`, { method: 'PATCH', data: { stage_id: stageId, version: deal.version } } );
			notify( __( 'Deal moved.', 'stedica-crm' ) );
		} catch ( rejection ) {
			notify( ( await normalizeError( rejection ) ).message );
		}
		moved();
	}

	async function more( stage ) {
		try {
			const page = Math.floor( stage.deals.length / board.per_page ) + 1;
			const next = await list( 'deals', {
				pipeline_id: pipeline.id,
				stage_id: stage.id,
				outcome: 'open',
				status: 'active',
				orderby: 'stage_changed_at',
				order: 'desc',
				per_page: board.per_page,
				page,
				...( owner ? { owner } : {} ),
				...( search ? { search } : {} ),
			} );
			setBoard( ( previous ) => ( {
				...previous,
				stages: previous.stages.map( ( s ) => ( s.id === stage.id ? { ...s, deals: [ ...s.deals, ...next.items.filter( ( d ) => ! s.deals.some( ( x ) => x.id === d.id ) ) ] } : s ) ),
			} ) );
		} catch ( rejection ) {
			notify( ( await normalizeError( rejection ) ).message );
		}
	}

	if ( error ) {
		return <p role="alert">{ error }</p>;
	}
	if ( ! board ) {
		return <Spinner />;
	}
	return (
		<>
			<Kpis
				label={ __( 'Pipeline figures', 'stedica-crm' ) }
				tiles={ [
					{
						key: 'open',
						label: __( 'Open pipeline', 'stedica-crm' ),
						value: formatMoneyShort( board.totals.value ),
						title: formatMoney( board.totals.value ),
						note: __( 'Total value of the open deals', 'stedica-crm' ),
						icon: payment,
						tone: 'blue',
					},
					{
						key: 'weighted',
						label: __( 'Weighted forecast', 'stedica-crm' ),
						value: formatMoneyShort( board.totals.weighted ),
						title: formatMoney( board.totals.weighted ),
						note:
							board.totals.value > 0
								? /* translators: %s: a percentage, such as 45%. */ sprintf( __( '%s of the open value, by stage probability', 'stedica-crm' ), formatPercent( board.totals.weighted / board.totals.value ) )
								: __( 'Open value by stage probability', 'stedica-crm' ),
						icon: trendingUp,
						tone: 'green',
					},
					{
						key: 'count',
						label: __( 'Open deals', 'stedica-crm' ),
						value: formatNumber( board.totals.count ),
						note: /* translators: %d: number of stages. */ sprintf( _n( 'Across %d stage', 'Across %d stages', board.stages.length, 'stedica-crm' ), board.stages.length ),
						icon: funnel,
						tone: 'purple',
					},
					{
						key: 'average',
						label: __( 'Average deal', 'stedica-crm' ),
						value: formatMoneyShort( board.totals.count > 0 ? board.totals.value / board.totals.count : 0 ),
						title: formatMoney( board.totals.count > 0 ? board.totals.value / board.totals.count : 0 ),
						note: __( 'Open value per open deal', 'stedica-crm' ),
						icon: chartBar,
						tone: 'amber',
					},
				] }
			/>
			{ /* Cards give the keyboard a way in; an empty board that scrolls needs its own. */ }
			<div
				className={ isPhone ? 'scrm-stage-list' : 'scrm-board' }
				ref={ boardRef }
				role="group"
				aria-label={ __( 'Deals by stage', 'stedica-crm' ) }
				tabIndex={ ! isPhone && 0 === board.totals.count ? 0 : -1 }
			>
				{ board.stages.map( ( stage ) => (
					<Column key={ stage.id } stage={ stage } pipeline={ pipeline } onMoved={ moved } onDropDeal={ dropDeal } onMore={ more } isPhone={ isPhone } />
				) ) }
			</div>
		</>
	);
}

function DealsList( { pipeline, owners } ) {
	const fields = useMemo(
		() => [
			{
				id: 'name',
				label: __( 'Deal', 'stedica-crm' ),
				type: 'text',
				enableHiding: false,
				filterBy: false,
				render: ( { item } ) => <a href={ `#/deals/${ item.id }` }>{ item.name }</a>,
			},
			{
				id: 'stage_id',
				label: __( 'Stage', 'stedica-crm' ),
				type: 'integer',
				elements: pipeline.stages.map( ( s ) => ( { value: s.id, label: s.name } ) ),
				enableSorting: false,
				filterBy: { operators: [ 'is' ] },
				render: ( { item } ) => item.stage_name,
			},
			{
				id: 'outcome',
				label: __( 'Outcome', 'stedica-crm' ),
				type: 'text',
				elements: [ 'open', 'won', 'lost' ].map( ( value ) => ( { value, label: outcomeLabel( value ) } ) ),
				enableSorting: false,
				filterBy: { operators: [ 'is' ] },
				render: ( { item } ) => <span className={ `scrm-outcome is-${ item.outcome }` }>{ outcomeLabel( item.outcome ) }</span>,
			},
			{
				id: 'value',
				label: __( 'Value', 'stedica-crm' ),
				type: 'number',
				filterBy: false,
				render: ( { item } ) => formatMoney( item.value, item.currency ),
			},
			{
				id: 'weighted_value',
				label: __( 'Weighted', 'stedica-crm' ),
				type: 'number',
				enableSorting: false,
				filterBy: false,
				render: ( { item } ) => formatMoney( item.weighted_value, item.currency ),
			},
			{
				id: 'expected_close',
				label: __( 'Expected close', 'stedica-crm' ),
				type: 'date',
				filterBy: false,
				render: ( { item } ) => <span className={ isLate( item ) ? 'scrm-late' : '' }>{ formatDate( item.expected_close ) || '—' }</span>,
			},
			{
				id: 'company_name',
				label: __( 'Company', 'stedica-crm' ),
				type: 'text',
				enableSorting: false,
				filterBy: false,
				render: ( { item } ) => item.company_name || '—',
			},
			{
				id: 'contact',
				label: __( 'Contact', 'stedica-crm' ),
				type: 'text',
				enableSorting: false,
				filterBy: false,
				render: ( { item } ) => primaryContact( item ) || '—',
			},
			{
				id: 'owner_id',
				label: __( 'Owner', 'stedica-crm' ),
				type: 'integer',
				elements: owners,
				enableSorting: false,
				filterBy: { operators: [ 'is' ] },
				getValue: ( { item } ) => item.owner_id ?? 0,
				render: ( { item } ) => owners.find( ( o ) => o.value === ( item.owner_id ?? 0 ) )?.label ?? '—',
			},
			{
				id: 'updated_at',
				label: __( 'Updated', 'stedica-crm' ),
				type: 'datetime',
				filterBy: false,
				render: ( { item } ) => ( item.updated_at ? timeAgo( item.updated_at ) : '' ),
			},
		],
		[ pipeline, owners ]
	);
	const toQuery = useCallback(
		( view ) => {
			const query = { page: view.page || 1, per_page: view.perPage || 25, pipeline_id: pipeline.id };
			if ( view.search ) {
				query.search = view.search;
			}
			if ( view.sort?.field ) {
				query.orderby = view.sort.field;
				query.order = view.sort.direction === 'asc' ? 'asc' : 'desc';
			}
			for ( const filter of view.filters || [] ) {
				if ( filter.value === undefined || filter.value === '' ) {
					continue;
				}
				if ( filter.field === 'owner_id' ) {
					query.owner = String( filter.value );
				} else {
					query[ filter.field ] = filter.value;
				}
			}
			return query;
		},
		[ pipeline.id ]
	);
	return (
		<RecordList
			key={ pipeline.id }
			resource="deals"
			fields={ fields }
			toQuery={ toQuery }
			onOpen={ ( item ) => navigate( `/deals/${ item.id }` ) }
			initialView={ {
				type: 'table',
				search: '',
				filters: [ { field: 'outcome', operator: 'is', value: 'open' } ],
				page: 1,
				perPage: 25,
				sort: { field: 'value', direction: 'desc' },
				titleField: 'name',
				fields: [ 'stage_id', 'value', 'expected_close', 'company_name', 'outcome' ],
			} }
			empty={ <p className="scrm-empty">{ __( 'No deals match.', 'stedica-crm' ) }</p> }
		/>
	);
}

function DealsHome( { query } ) {
	const pipelines = pipelinesResource.use();
	const owners = useOwnerOptions( __( 'Unassigned', 'stedica-crm' ) );
	const [ pipelineId, setPipelineId ] = useState( Number( query.get( 'pipeline' ) ) || 0 );
	const [ layout, setLayout ] = useState( query.get( 'view' ) === 'list' ? 'list' : 'board' );
	const [ mine, setMine ] = useState( ! can( 'viewAll' ) );
	const [ search, setSearch ] = useState( '' );
	const [ debounced, setDebounced ] = useState( '' );
	const [ adding, setAdding ] = useState( query.get( 'new' ) === '1' );
	const [ reloadKey, setReloadKey ] = useState( 0 );

	useEffect( () => {
		const timer = setTimeout( () => setDebounced( search.trim() ), 300 );
		return () => clearTimeout( timer );
	}, [ search ] );

	const pipeline = pipelines.find( ( p ) => p.id === pipelineId ) ?? pipelines[ 0 ];
	if ( ! pipeline ) {
		return <Spinner />;
	}
	const owner = mine ? 'me' : '';

	return (
		<div className="scrm-deals">
			<div className="scrm-toolbar">
				{ can( 'edit' ) && (
					<Button variant="primary" icon={ plus } onClick={ () => setAdding( true ) } __next40pxDefaultSize>
						{ __( 'Add deal', 'stedica-crm' ) }
					</Button>
				) }
				{ pipelines.length > 1 && (
					<SelectControl
						label={ __( 'Pipeline', 'stedica-crm' ) }
						hideLabelFromVision
						value={ String( pipeline.id ) }
						options={ pipelines.map( ( p ) => ( { value: String( p.id ), label: p.name } ) ) }
						onChange={ ( v ) => setPipelineId( Number( v ) ) }
						__next40pxDefaultSize
						__nextHasNoMarginBottom
					/>
				) }
				<div className="scrm-segmented" role="radiogroup" aria-label={ __( 'View', 'stedica-crm' ) }>
					{ [
						[ 'board', __( 'Board', 'stedica-crm' ) ],
						[ 'list', __( 'List', 'stedica-crm' ) ],
					].map( ( [ value, label ] ) => (
						<button key={ value } type="button" role="radio" aria-checked={ layout === value } className={ layout === value ? 'is-active' : '' } onClick={ () => setLayout( value ) }>
							{ label }
						</button>
					) ) }
				</div>
				{ can( 'viewAll' ) && layout === 'board' && (
					<div className="scrm-segmented" role="radiogroup" aria-label={ __( 'Whose deals', 'stedica-crm' ) }>
						{ [
							[ false, __( 'Everyone', 'stedica-crm' ) ],
							[ true, __( 'Mine', 'stedica-crm' ) ],
						].map( ( [ value, label ] ) => (
							<button key={ label } type="button" role="radio" aria-checked={ mine === value } className={ mine === value ? 'is-active' : '' } onClick={ () => setMine( value ) }>
								{ label }
							</button>
						) ) }
					</div>
				) }
				{ layout === 'board' && (
					<SearchControl className="scrm-deals__search" label={ __( 'Search deals', 'stedica-crm' ) } value={ search } onChange={ setSearch } __nextHasNoMarginBottom />
				) }
			</div>
			<Attention owner={ owner } reloadKey={ reloadKey } />
			{ layout === 'board' ? (
				<Board pipeline={ pipeline } owner={ owner } search={ debounced } reloadKey={ reloadKey } onChanged={ () => setReloadKey( ( k ) => k + 1 ) } />
			) : (
				<DealsList pipeline={ pipeline } owners={ owners } />
			) }
			{ adding && (
				<QuickDealForm
					defaults={ { pipeline_id: pipeline.id } }
					onClose={ () => setAdding( false ) }
					onSaved={ ( deal ) => {
						setAdding( false );
						notify( __( 'Deal created.', 'stedica-crm' ) );
						navigate( `/deals/${ deal.id }` );
					} }
				/>
			) }
		</div>
	);
}

export default function DealsScreen( { rest, query } ) {
	const id = Number( rest[ 0 ] );
	if ( id > 0 ) {
		return (
			<Suspense fallback={ <Spinner /> }>
				<DealDetail id={ id } />
			</Suspense>
		);
	}
	return <DealsHome query={ query } />;
}
