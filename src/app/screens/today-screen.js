/**
 * Today: what to do now. Overdue and today's tasks first, newly qualified leads and deals
 * that need attention, then counts, quick actions and the most recent contacts.
 */
import { Button, Spinner } from '@wordpress/components';
import { useCallback, useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { plus } from '@wordpress/icons';

import { list, normalizeError, request } from '../api';
import Avatar from '../components/avatar';
import Banner from '../components/banner';
import { DealRows } from '../components/deals';
import { GradeBadge } from '../components/score-card';
import SetupCards from '../components/setup-card';
import { TaskForm, TaskList } from '../components/tasks';
import data, { can } from '../data';
import { notify } from '../notices';
import { navigate } from '../router';
import { listSeparator, timeAgo } from '../i18n';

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

export default function TodayScreen() {
	const [ summary, setSummary ] = useState( null );
	const [ error, setError ] = useState( null );
	const [ adding, setAdding ] = useState( false );

	const load = useCallback(
		() =>
			Promise.all( [
				list( 'contacts', { per_page: 5, orderby: 'created_at', order: 'desc' } ),
				list( 'companies', { per_page: 1 } ),
				list( 'tasks', { owner: 'me', status: 'open', due: 'overdue', orderby: 'due_at', order: 'asc', per_page: 20 } ),
				list( 'tasks', { owner: 'me', status: 'open', due: 'today', orderby: 'due_at', order: 'asc', per_page: 20 } ),
				request( '/deals/attention?owner=me&limit=5' ).catch( () => ( { items: [], total: 0 } ) ),
				request( '/scoring/qualified?days=14' ).catch( () => [] ),
			] )
				.then( ( [ contacts, companies, overdue, today, attention, qualified ] ) =>
					setSummary( {
						recent: contacts.items,
						contacts: contacts.totalItems,
						companies: companies.totalItems,
						tasks: [ ...overdue.items, ...today.items ],
						attention,
						qualified,
					} )
				)
				.catch( async ( failure ) => setError( ( await normalizeError( failure ) ).message ) ),
		[]
	);

	useEffect( () => {
		load();
	}, [ load ] );

	return (
		<div className="scrm-today">
			<SetupCards />
			{ data.shell === 'admin' && <Banner /> }
			<p className="scrm-today__greeting">{ greeting() }</p>
			{ error && <p role="alert">{ error }</p> }
			{ ! summary && ! error && <Spinner /> }
			{ summary && (
				<>
					<section className="scrm-card">
						<div className="scrm-card__head">
							<h2 className="scrm-card__title">
								{ summary.tasks.length
									? /* translators: %d: number of tasks. */ sprintf( _n( '%d task for today', '%d tasks for today', summary.tasks.length, 'stedica-crm' ), summary.tasks.length )
									: __( 'Your tasks', 'stedica-crm' ) }
							</h2>
							<a href="#/tasks">{ __( 'All tasks', 'stedica-crm' ) }</a>
						</div>
						<TaskList tasks={ summary.tasks } onChanged={ load } empty={ <p className="scrm-empty">{ __( 'Nothing due today.', 'stedica-crm' ) }</p> } />
					</section>
					{ summary.qualified.length > 0 && (
						<section className="scrm-card">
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
					{ summary.attention.total > 0 && (
						<section className="scrm-card">
							<div className="scrm-card__head">
								<h2 className="scrm-card__title">
									{ /* translators: %d: number of deals. */ sprintf( _n( '%d deal needs you', '%d deals need you', summary.attention.total, 'stedica-crm' ), summary.attention.total ) }
								</h2>
								<a href="#/deals">{ __( 'Pipeline', 'stedica-crm' ) }</a>
							</div>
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
						</section>
					) }
					{ can( 'edit' ) && (
						<div className="scrm-quick">
							<Button variant="primary" icon={ plus } onClick={ () => navigate( '/contacts?new=1' ) } __next40pxDefaultSize>
								{ __( 'Add contact', 'stedica-crm' ) }
							</Button>
							<Button variant="secondary" icon={ plus } onClick={ () => setAdding( true ) } __next40pxDefaultSize>
								{ __( 'Add task', 'stedica-crm' ) }
							</Button>
							<Button variant="secondary" icon={ plus } onClick={ () => navigate( '/deals?new=1' ) } __next40pxDefaultSize>
								{ __( 'Add deal', 'stedica-crm' ) }
							</Button>
							<Button variant="secondary" icon={ plus } onClick={ () => navigate( '/companies?new=1' ) } __next40pxDefaultSize>
								{ __( 'Add company', 'stedica-crm' ) }
							</Button>
						</div>
					) }
					<div className="scrm-stats">
						<a className="scrm-stat" href="#/contacts">
							<span className="scrm-stat__value">{ summary.contacts }</span>
							<span className="scrm-stat__label">{ _n( 'contact', 'contacts', summary.contacts, 'stedica-crm' ) }</span>
						</a>
						<a className="scrm-stat" href="#/companies">
							<span className="scrm-stat__value">{ summary.companies }</span>
							<span className="scrm-stat__label">{ _n( 'company', 'companies', summary.companies, 'stedica-crm' ) }</span>
						</a>
					</div>
					<section className="scrm-card">
						<h2 className="scrm-card__title">{ __( 'Recently added', 'stedica-crm' ) }</h2>
						{ summary.recent.length === 0 ? (
							<p className="scrm-empty">{ __( 'No contacts yet. Add your first one to get started.', 'stedica-crm' ) }</p>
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
				</>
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
