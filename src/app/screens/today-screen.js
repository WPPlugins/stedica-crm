/**
 * Today: the CRM's home page. A header with the day, what is due and the main actions, the
 * key figures, then the work itself: tasks, deals that need you and newly qualified leads,
 * beside the pipeline at a glance and the newest contacts. It uses the full width of the
 * screen and falls back to one column on narrow ones.
 */
import { Button, Spinner } from '@wordpress/components';
import { useCallback, useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Icon, check, funnel, mobile, people, plus, scheduled, starFilled, trendingUp, upload } from '@wordpress/icons';

import { list, normalizeError, request } from '../api';
import Avatar from '../components/avatar';
import { DealRows } from '../components/deals';
import { GradeBadge } from '../components/score-card';
import SetupCards from '../components/setup-card';
import { TaskForm, TaskList } from '../components/tasks';
import data, { can } from '../data';
import { formatDay, listSeparator, timeAgo } from '../i18n';
import { formatMoney, formatMoneyShort, formatNumber, formatPercent } from '../money';
import { notify } from '../notices';
import { navigate } from '../router';

function greeting() {
	const name = data.user?.name || '';
	const hour = new Date().getHours();
	if ( hour < 12 ) {
		/* translators: %s: the user's name. */
		return sprintf( __( 'Good morning, %s', 'stedica-crm' ), name );
	}
	if ( hour < 19 ) {
		/* translators: %s: the user's name. */
		return sprintf( __( 'Good afternoon, %s', 'stedica-crm' ), name );
	}
	/* translators: %s: the user's name. */
	return sprintf( __( 'Good evening, %s', 'stedica-crm' ), name );
}

/**
 * A date as YYYY-MM-DD, for report periods.
 *
 * @param {Date} date Date.
 * @return {string} Date.
 */
function isoDay( date ) {
	const pad = ( number ) => String( number ).padStart( 2, '0' );
	return `${ date.getFullYear() }-${ pad( date.getMonth() + 1 ) }-${ pad( date.getDate() ) }`;
}

/**
 * The header: the day, a greeting, what is due as status pills, and the main actions.
 *
 * @param {Object}   props         Props.
 * @param {Object}   props.summary Figures, once loaded.
 * @param {Function} props.onTask  Opens the task form.
 * @return {Element} Header.
 */
function Hero( { summary, onTask } ) {
	const pills = [];
	if ( summary ) {
		if ( summary.overdue > 0 ) {
			pills.push( {
				key: 'overdue',
				tone: 'alert',
				href: '#/tasks',
				/* translators: %s: number of tasks. */
				label: sprintf( _n( '%s overdue task', '%s overdue tasks', summary.overdue, 'stedica-crm' ), formatNumber( summary.overdue ) ),
			} );
		}
		if ( summary.dueToday > 0 ) {
			pills.push( {
				key: 'today',
				tone: 'info',
				href: '#/tasks',
				/* translators: %s: number of tasks. */
				label: sprintf( _n( '%s task due today', '%s tasks due today', summary.dueToday, 'stedica-crm' ), formatNumber( summary.dueToday ) ),
			} );
		}
		if ( summary.attention.total > 0 ) {
			pills.push( {
				key: 'deals',
				tone: 'warn',
				href: '#/deals',
				/* translators: %s: number of deals. */
				label: sprintf( _n( '%s deal needs you', '%s deals need you', summary.attention.total, 'stedica-crm' ), formatNumber( summary.attention.total ) ),
			} );
		}
		if ( pills.length === 0 ) {
			pills.push( { key: 'clear', tone: 'ok', label: __( 'You are all caught up', 'stedica-crm' ) } );
		}
	}

	return (
		<section className="scrm-hero" aria-labelledby="scrm-hero-title">
			<div className="scrm-hero__inner">
				<div className="scrm-hero__brand">
					<img className="scrm-hero__icon" src={ data.urls.icon } alt="" width="56" height="56" />
					<div>
						<p className="scrm-hero__eyebrow">{ __( 'WordPress plugin', 'stedica-crm' ) }</p>
						{ /* The product name, not a description: never translated. */ }
						<p className="scrm-hero__name">
							Stedica <span className="scrm-hero__red">CRM</span>
						</p>
						<p className="scrm-hero__version">
							{ /* translators: %s: version number. */ sprintf( __( 'Version %s', 'stedica-crm' ), data.version ) }
						</p>
					</div>
				</div>
				{ ( can( 'edit' ) || can( 'import' ) ) && (
					<div className="scrm-hero__actions">
						{ can( 'edit' ) && (
							<>
								<a className="scrm-hero__button scrm-hero__button--primary" href="#/contacts?new=1">
									<Icon icon={ plus } size={ 20 } />
									{ __( 'Add contact', 'stedica-crm' ) }
								</a>
								<a className="scrm-hero__button" href="#/deals?new=1">
									<Icon icon={ plus } size={ 20 } />
									{ __( 'Add deal', 'stedica-crm' ) }
								</a>
								<button type="button" className="scrm-hero__button" onClick={ onTask }>
									<Icon icon={ plus } size={ 20 } />
									{ __( 'Add task', 'stedica-crm' ) }
								</button>
								<a className="scrm-hero__button" href="#/companies?new=1">
									<Icon icon={ plus } size={ 20 } />
									{ __( 'Add company', 'stedica-crm' ) }
								</a>
							</>
						) }
						{ can( 'import' ) && (
							<a className="scrm-hero__button" href="#/import">
								<Icon icon={ upload } size={ 20 } />
								{ __( 'Import contacts', 'stedica-crm' ) }
							</a>
						) }
					</div>
				) }
			</div>
			<div className="scrm-hero__today">
				<div className="scrm-hero__greeting">
					<p className="scrm-hero__eyebrow">{ formatDay() }</p>
					<h2 id="scrm-hero-title" className="scrm-hero__title">
						{ greeting() }
					</h2>
				</div>
				{ pills.length > 0 && (
					<ul className="scrm-hero__pills">
						{ pills.map( ( pill ) => (
							<li key={ pill.key } className={ `is-${ pill.tone }` }>
								{ pill.href ? <a href={ pill.href }>{ pill.label }</a> : <span>{ pill.label }</span> }
							</li>
						) ) }
					</ul>
				) }
			</div>
		</section>
	);
}

/**
 * One key figure: an icon, a label, the value and a note. The whole tile is a link.
 *
 * @param {Object} props       Props.
 * @param {Object} props.tile  Tile.
 * @return {Element} Tile.
 */
function Tile( { tile } ) {
	return (
		<a className={ `scrm-kpi scrm-kpi--${ tile.tone }` } href={ tile.href }>
			<span className="scrm-kpi__icon" aria-hidden="true">
				<Icon icon={ tile.icon } size={ 22 } />
			</span>
			<span className="scrm-kpi__body">
				<span className="scrm-kpi__label">{ tile.label }</span>
				<span className="scrm-kpi__value" title={ tile.title }>
					{ tile.value }
				</span>
				{ tile.note && <span className="scrm-kpi__note">{ tile.note }</span> }
			</span>
		</a>
	);
}

/**
 * The key figures. Deal figures need the Reports capability; the rest everyone sees.
 *
 * @param {Object} props         Props.
 * @param {Object} props.summary Figures.
 * @return {Element} Tiles.
 */
function Tiles( { summary } ) {
	const pipeline = summary.pipeline;
	const tiles = [];
	if ( pipeline ) {
		tiles.push( {
			key: 'open',
			tone: 'navy',
			icon: funnel,
			href: '#/deals',
			label: __( 'Open pipeline', 'stedica-crm' ),
			value: formatMoneyShort( pipeline.open?.value, pipeline.currency || undefined ),
			title: formatMoney( pipeline.open?.value, pipeline.currency || undefined ),
			/* translators: %s: number of deals. */
			note: sprintf( _n( '%s open deal', '%s open deals', pipeline.open?.count || 0, 'stedica-crm' ), formatNumber( pipeline.open?.count ) ),
		} );
		tiles.push( {
			key: 'won',
			tone: 'green',
			icon: trendingUp,
			href: '#/reports',
			label: __( 'Won, last 30 days', 'stedica-crm' ),
			value: formatMoneyShort( pipeline.won?.value, pipeline.currency || undefined ),
			title: formatMoney( pipeline.won?.value, pipeline.currency || undefined ),
			note:
				null === pipeline.win_rate
					? /* translators: %s: number of deals. */ sprintf( _n( '%s deal won', '%s deals won', pipeline.won?.count || 0, 'stedica-crm' ), formatNumber( pipeline.won?.count ) )
					: /* translators: %s: a percentage, such as 42%. */ sprintf( __( 'Win rate %s', 'stedica-crm' ), formatPercent( pipeline.win_rate ) ),
		} );
	}
	tiles.push( {
		key: 'contacts',
		tone: 'blue',
		icon: people,
		href: '#/contacts',
		label: __( 'Contacts', 'stedica-crm' ),
		value: formatNumber( summary.contacts ),
		/* translators: %s: number of companies. */
		note: sprintf( _n( '%s company', '%s companies', summary.companies, 'stedica-crm' ), formatNumber( summary.companies ) ),
	} );
	tiles.push( {
		key: 'tasks',
		tone: summary.overdue > 0 ? 'red' : 'amber',
		icon: scheduled,
		href: '#/tasks',
		label: __( 'Your open tasks', 'stedica-crm' ),
		value: formatNumber( summary.openTasks ),
		note:
			summary.overdue > 0
				? /* translators: %s: number of tasks. */ sprintf( _n( '%s overdue', '%s overdue', summary.overdue, 'stedica-crm' ), formatNumber( summary.overdue ) )
				: __( 'None overdue', 'stedica-crm' ),
	} );
	if ( can( 'reports' ) ) {
		tiles.push( {
			key: 'qualified',
			tone: 'purple',
			icon: starFilled,
			href: '#/scoring',
			label: __( 'Newly qualified leads', 'stedica-crm' ),
			value: formatNumber( summary.qualified.length ),
			note: __( 'Last 14 days', 'stedica-crm' ),
		} );
	}

	return (
		<section className="scrm-kpis" aria-label={ __( 'Key figures', 'stedica-crm' ) }>
			{ tiles.map( ( tile ) => (
				<Tile key={ tile.key } tile={ tile } />
			) ) }
		</section>
	);
}

/**
 * Open deals by stage, as bars: how the pipeline is spread right now.
 *
 * @param {Object} props          Props.
 * @param {Object} props.pipeline The pipeline report.
 * @return {Element} Card.
 */
function PipelineCard( { pipeline } ) {
	const stages = ( pipeline.stages || [] ).filter( ( stage ) => stage.count > 0 );
	const byValue = stages.some( ( stage ) => stage.value > 0 );
	const most = Math.max( 1, ...stages.map( ( stage ) => ( byValue ? stage.value : stage.count ) ) );
	return (
		<section className="scrm-card scrm-home__card">
			<div className="scrm-card__head">
				<h2 className="scrm-card__title">{ __( 'Pipeline by stage', 'stedica-crm' ) }</h2>
				<a href="#/deals">{ __( 'Open the board', 'stedica-crm' ) }</a>
			</div>
			{ stages.length === 0 ? (
				<div className="scrm-home__empty">
					<p>{ __( 'No open deals yet.', 'stedica-crm' ) }</p>
					{ can( 'edit' ) && (
						<Button variant="secondary" icon={ plus } onClick={ () => navigate( '/deals?new=1' ) } __next40pxDefaultSize>
							{ __( 'Add deal', 'stedica-crm' ) }
						</Button>
					) }
				</div>
			) : (
				<ul className="scrm-stage-bars">
					{ stages.slice( 0, 8 ).map( ( stage ) => (
						<li key={ stage.id }>
							<div className="scrm-stage-bars__label">
								<span className="scrm-stage-bars__name">{ stage.name }</span>
								<span className="scrm-stage-bars__figure">
									{ byValue ? formatMoneyShort( stage.value, pipeline.currency || undefined ) : formatNumber( stage.count ) }
								</span>
							</div>
							<div className="scrm-stage-bars__track" aria-hidden="true">
								<span style={ { width: `${ Math.max( 2, Math.round( ( ( byValue ? stage.value : stage.count ) / most ) * 100 ) ) }%` } } />
							</div>
							<span className="scrm-stage-bars__count">
								{ /* translators: %s: number of deals. */ sprintf( _n( '%s deal', '%s deals', stage.count, 'stedica-crm' ), formatNumber( stage.count ) ) }
							</span>
						</li>
					) ) }
				</ul>
			) }
		</section>
	);
}

export default function TodayScreen() {
	const [ summary, setSummary ] = useState( null );
	const [ error, setError ] = useState( null );
	const [ adding, setAdding ] = useState( false );

	const load = useCallback( () => {
		const today = new Date();
		const from = new Date( today.getFullYear(), today.getMonth(), today.getDate() - 29 );
		return Promise.all( [
			list( 'contacts', { per_page: 6, orderby: 'created_at', order: 'desc' } ),
			list( 'companies', { per_page: 1 } ),
			list( 'tasks', { owner: 'me', status: 'open', due: 'overdue', orderby: 'due_at', order: 'asc', per_page: 20 } ),
			list( 'tasks', { owner: 'me', status: 'open', due: 'today', orderby: 'due_at', order: 'asc', per_page: 20 } ),
			list( 'tasks', { owner: 'me', status: 'open', per_page: 1 } ),
			request( '/deals/attention?owner=me&limit=5' ).catch( () => ( { items: [], total: 0 } ) ),
			request( '/scoring/qualified?days=14' ).catch( () => [] ),
			can( 'reports' ) ? request( `/reports/pipeline?${ new URLSearchParams( { from: isoDay( from ), to: isoDay( today ) } ) }` ).catch( () => null ) : Promise.resolve( null ),
		] )
			.then( ( [ contacts, companies, overdue, dueToday, open, attention, qualified, pipeline ] ) =>
				setSummary( {
					recent: contacts.items,
					contacts: contacts.totalItems,
					companies: companies.totalItems,
					tasks: [ ...overdue.items, ...dueToday.items ],
					overdue: overdue.totalItems,
					dueToday: dueToday.totalItems,
					openTasks: open.totalItems,
					attention,
					qualified: Array.isArray( qualified ) ? qualified : [],
					pipeline,
				} )
			)
			.catch( async ( failure ) => setError( ( await normalizeError( failure ) ).message ) );
	}, [] );

	useEffect( () => {
		load();
	}, [ load ] );

	const openTask = () => setAdding( true );

	return (
		<div className="scrm-home">
			<Hero summary={ summary } onTask={ openTask } />
			<SetupCards />
			{ error && (
				<p className="scrm-home__error" role="alert">
					{ error }
				</p>
			) }
			{ ! summary && ! error && (
				<div className="scrm-home__loading">
					<Spinner />
				</div>
			) }
			{ summary && (
				<>
					<Tiles summary={ summary } />
					<div className="scrm-home__grid">
						<div className="scrm-home__main">
							<section className="scrm-card scrm-home__card">
								<div className="scrm-card__head">
									<h2 className="scrm-card__title">
										{ summary.tasks.length
											? /* translators: %d: number of tasks. */ sprintf( _n( '%d task for today', '%d tasks for today', summary.tasks.length, 'stedica-crm' ), summary.tasks.length )
											: __( 'Your tasks', 'stedica-crm' ) }
									</h2>
									<div className="scrm-home__head-actions">
										{ can( 'edit' ) && (
											<Button variant="tertiary" icon={ plus } onClick={ openTask } size="compact">
												{ __( 'Add task', 'stedica-crm' ) }
											</Button>
										) }
										<a href="#/tasks">{ __( 'All tasks', 'stedica-crm' ) }</a>
									</div>
								</div>
								<TaskList
									tasks={ summary.tasks }
									onChanged={ load }
									empty={
										<div className="scrm-home__clear">
											<span className="scrm-home__clear-icon" aria-hidden="true">
												<Icon icon={ check } size={ 24 } />
											</span>
											<p>
												<strong>{ __( 'Nothing due today.', 'stedica-crm' ) }</strong>
												<span>{ __( 'Plan your next step with a contact, or enjoy the quiet.', 'stedica-crm' ) }</span>
											</p>
										</div>
									}
								/>
							</section>

							<section className="scrm-card scrm-home__card">
								<div className="scrm-card__head">
									<h2 className="scrm-card__title">
										{ summary.attention.total > 0
											? /* translators: %d: number of deals. */ sprintf( _n( '%d deal needs you', '%d deals need you', summary.attention.total, 'stedica-crm' ), summary.attention.total )
											: __( 'Deals that need you', 'stedica-crm' ) }
									</h2>
									<a href="#/deals">{ __( 'Pipeline', 'stedica-crm' ) }</a>
								</div>
								{ summary.attention.total > 0 ? (
									<DealRows
										deals={ summary.attention.items }
										extra={ ( deal ) =>
											` · ${ deal.reasons
												.map(
													( reason ) =>
														( {
															stalled: __( 'Nothing logged lately', 'stedica-crm' ),
															past_close: __( 'Past its close date', 'stedica-crm' ),
															overdue_task: __( 'Overdue task', 'stedica-crm' ),
														} )[ reason ]
												)
												.join( listSeparator() ) }`
										}
									/>
								) : (
									<div className="scrm-home__clear">
										<span className="scrm-home__clear-icon" aria-hidden="true">
											<Icon icon={ check } size={ 24 } />
										</span>
										<p>
											<strong>{ __( 'Your deals are on track.', 'stedica-crm' ) }</strong>
											<span>{ __( 'None of your open deals is stalled, late or waiting on an overdue task.', 'stedica-crm' ) }</span>
										</p>
									</div>
								) }
							</section>

							{ summary.qualified.length > 0 && (
								<section className="scrm-card scrm-home__card">
									<div className="scrm-card__head">
										<h2 className="scrm-card__title">
											{ /* translators: %d: number of contacts. */ sprintf( _n( '%d newly qualified lead', '%d newly qualified leads', summary.qualified.length, 'stedica-crm' ), summary.qualified.length ) }
										</h2>
										<a href="#/scoring">{ __( 'Scoring', 'stedica-crm' ) }</a>
									</div>
									<ul className="scrm-recent">
										{ summary.qualified.slice( 0, 5 ).map( ( lead ) => (
											<li key={ lead.contact_id }>
												<a href={ `#/contacts/${ lead.contact_id }` }>
													<Avatar name={ lead.name } />
													<span className="scrm-recent__text">
														<strong>
															{ lead.name } <GradeBadge grade={ lead.grade } />
														</strong>
														<span>{ lead.threshold }</span>
													</span>
													<span className="scrm-recent__when">{ timeAgo( lead.at ) }</span>
												</a>
											</li>
										) ) }
									</ul>
								</section>
							) }
						</div>

						<aside className="scrm-home__side" aria-label={ __( 'At a glance', 'stedica-crm' ) }>
							{ summary.pipeline && <PipelineCard pipeline={ summary.pipeline } /> }

							<section className="scrm-card scrm-home__card">
								<div className="scrm-card__head">
									<h2 className="scrm-card__title">{ __( 'Recently added', 'stedica-crm' ) }</h2>
									<a href="#/contacts">{ __( 'All contacts', 'stedica-crm' ) }</a>
								</div>
								{ summary.recent.length === 0 ? (
									<div className="scrm-home__empty">
										<p>{ __( 'No contacts yet. Add your first one to get started.', 'stedica-crm' ) }</p>
										<div className="scrm-home__empty-actions">
											{ can( 'edit' ) && (
												<Button variant="primary" icon={ plus } onClick={ () => navigate( '/contacts?new=1' ) } __next40pxDefaultSize>
													{ __( 'Add contact', 'stedica-crm' ) }
												</Button>
											) }
											{ can( 'import' ) && (
												<Button variant="secondary" icon={ upload } onClick={ () => navigate( '/import' ) } __next40pxDefaultSize>
													{ __( 'Import contacts', 'stedica-crm' ) }
												</Button>
											) }
										</div>
									</div>
								) : (
									<ul className="scrm-recent">
										{ summary.recent.map( ( contact ) => (
											<li key={ contact.id }>
												<a href={ `#/contacts/${ contact.id }` }>
													<Avatar name={ contact.name } />
													<span className="scrm-recent__text">
														<strong>{ contact.name }</strong>
														<span>{ contact.company_name || contact.email }</span>
													</span>
													<span className="scrm-recent__when">{ contact.created_at ? timeAgo( contact.created_at ) : '' }</span>
												</a>
											</li>
										) ) }
									</ul>
								) }
							</section>

							{ data.shell === 'admin' && data.urls.app && (
								<section className="scrm-card scrm-home__card scrm-home__app">
									<span className="scrm-home__app-icon" aria-hidden="true">
										<Icon icon={ mobile } size={ 24 } />
									</span>
									<div>
										<h2 className="scrm-card__title">{ __( 'Take the CRM with you', 'stedica-crm' ) }</h2>
										<p>{ __( 'Install the CRM on your phone: tasks, contacts and deals, with reminders, even without a connection.', 'stedica-crm' ) }</p>
										<a href={ data.urls.app }>{ __( 'Open the mobile app', 'stedica-crm' ) }</a>
									</div>
								</section>
							) }
						</aside>
					</div>
				</>
			) }
			{ data.shell === 'admin' && (
				<footer className="scrm-home__footer">
					<span className="scrm-home__footer-brand">
						<img src={ data.urls.icon } alt="" width="22" height="22" />
						<strong>Stedica CRM</strong>
						<span>{ /* translators: %s: version number. */ sprintf( __( 'Version %s', 'stedica-crm' ), data.version ) }</span>
					</span>
					<nav className="scrm-home__footer-links" aria-label={ __( 'Shortcuts', 'stedica-crm' ) }>
						<a href="#/contacts">{ __( 'Contacts', 'stedica-crm' ) }</a>
						<a href="#/deals">{ __( 'Deals', 'stedica-crm' ) }</a>
						<a href="#/tasks">{ __( 'Tasks', 'stedica-crm' ) }</a>
						{ can( 'reports' ) && <a href="#/reports">{ __( 'Reports', 'stedica-crm' ) }</a> }
						{ can( 'settings' ) && <a href="#/settings">{ __( 'Settings', 'stedica-crm' ) }</a> }
					</nav>
				</footer>
			) }
			{ adding && (
				<TaskForm
					onClose={ () => setAdding( false ) }
					onSaved={ () => {
						setAdding( false );
						notify( __( 'Task saved.', 'stedica-crm' ) );
						load();
					} }
				/>
			) }
		</div>
	);
}
