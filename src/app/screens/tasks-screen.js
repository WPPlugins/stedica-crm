/**
 * Tasks: overdue, today, upcoming, undated and done, for me or for everyone.
 */
import { Button, Spinner } from '@wordpress/components';
import { useCallback, useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { plus } from '@wordpress/icons';

import { list } from '../api';
import { TaskForm, TaskList } from '../components/tasks';
import { can } from '../data';
import { notify } from '../notices';

const BUCKETS = () => [
	{ value: 'overdue', label: __( 'Overdue', 'stedica-crm' ), query: { due: 'overdue', status: 'open', orderby: 'due_at', order: 'asc' } },
	{ value: 'today', label: __( 'Today', 'stedica-crm' ), query: { due: 'today', status: 'open', orderby: 'due_at', order: 'asc' } },
	{ value: 'upcoming', label: __( 'Upcoming', 'stedica-crm' ), query: { due: 'upcoming', status: 'open', orderby: 'due_at', order: 'asc' } },
	{ value: 'none', label: __( 'No date', 'stedica-crm' ), query: { due: 'none', status: 'open', orderby: 'created_at', order: 'desc' } },
	{ value: 'done', label: __( 'Done', 'stedica-crm' ), query: { status: 'done', orderby: 'completed_at', order: 'desc' } },
];

export default function TasksScreen() {
	const [ bucket, setBucket ] = useState( 'today' );
	const [ mine, setMine ] = useState( true );
	const [ tasks, setTasks ] = useState( null );
	const [ adding, setAdding ] = useState( false );
	const [ reloadKey, setReloadKey ] = useState( 0 );

	const load = useCallback( () => {
		const query = { ...BUCKETS().find( ( b ) => b.value === bucket ).query, per_page: 100 };
		if ( mine ) {
			query.owner = 'me';
		}
		setTasks( null );
		return list( 'tasks', query ).then( ( r ) => setTasks( r.items ) );
	}, [ bucket, mine ] );

	useEffect( () => {
		load().catch( () => setTasks( [] ) );
	}, [ load, reloadKey ] );

	return (
		<div className="scrm-tasks-screen">
			<div className="scrm-toolbar">
				{ can( 'edit' ) && (
					<Button variant="primary" icon={ plus } onClick={ () => setAdding( true ) } __next40pxDefaultSize>
						{ __( 'Add task', 'stedica-crm' ) }
					</Button>
				) }
				{ can( 'viewAll' ) && (
					<div className="scrm-segmented" role="radiogroup" aria-label={ __( 'Whose tasks', 'stedica-crm' ) }>
						{ [
							[ true, __( 'Mine', 'stedica-crm' ) ],
							[ false, __( 'Everyone', 'stedica-crm' ) ],
						].map( ( [ value, label ] ) => (
							<button key={ label } type="button" role="radio" aria-checked={ mine === value } className={ mine === value ? 'is-active' : '' } onClick={ () => setMine( value ) }>
								{ label }
							</button>
						) ) }
					</div>
				) }
			</div>
			<div className="scrm-segmented scrm-segmented--wide" role="tablist" aria-label={ __( 'When', 'stedica-crm' ) }>
				{ BUCKETS().map( ( b ) => (
					<button key={ b.value } type="button" role="tab" aria-selected={ bucket === b.value } className={ bucket === b.value ? 'is-active' : '' } onClick={ () => setBucket( b.value ) }>
						{ b.label }
					</button>
				) ) }
			</div>
			<section className="scrm-card" role="tabpanel">
				{ tasks === null ? (
					<Spinner />
				) : (
					<TaskList tasks={ tasks } onChanged={ () => setReloadKey( ( k ) => k + 1 ) } empty={ <p className="scrm-empty">{ __( 'Nothing here. Enjoy it.', 'stedica-crm' ) }</p> } />
				) }
			</section>
			{ adding && (
				<TaskForm
					onClose={ () => setAdding( false ) }
					onSaved={ () => {
						setAdding( false );
						notify( __( 'Task saved.', 'stedica-crm' ) );
						setReloadKey( ( k ) => k + 1 );
					} }
				/>
			) }
		</div>
	);
}
