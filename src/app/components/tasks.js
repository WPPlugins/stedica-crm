/**
 * Task list and task form. The list is plain markup, not DataViews, so the Today screen
 * stays light and every row is a large tap target on a phone.
 */
import { Button, Modal, Notice, SelectControl, TextareaControl, TextControl } from '@wordpress/components';
import { date, dateI18n, getDate, getSettings } from '@wordpress/date';
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

import { create, normalizeError, update } from '../api';
import data, { can } from '../data';
import { notify } from '../notices';
import { useOwnerOptions } from '../resources';
import { ContactPicker } from './pickers';

/**
 * An ISO time as the value of a datetime-local input, in the site's time zone: the same
 * clock the lists show, wherever the browser happens to be.
 *
 * @param {string|null} iso ISO 8601.
 * @return {string} YYYY-MM-DDTHH:MM or empty.
 */
const toSiteInput = ( iso ) => ( iso ? date( 'Y-m-d\\TH:i', iso ) : '' );

/**
 * Whether a task is overdue.
 *
 * @param {Object} task Task.
 * @return {boolean} Overdue.
 */
export const isOverdue = ( task ) => task.status === 'open' && task.due_at && new Date( task.due_at ) < new Date();

export function TaskForm( { task, defaults = {}, onClose, onSaved } ) {
	const owners = useOwnerOptions( __( 'Unassigned', 'stedica-crm' ) );
	const [ values, setValues ] = useState( {
		title: task?.title ?? '',
		due: toSiteInput( task?.due_at ?? defaults.due_at ?? null ),
		priority: task?.priority ?? 'normal',
		owner_id: task ? task.owner_id ?? 0 : data.user?.id ?? 0,
		contact_id: task?.contact_id ?? defaults.contact_id ?? null,
		notes: task?.notes ?? '',
	} );
	const [ saving, setSaving ] = useState( false );
	const [ error, setError ] = useState( null );
	const set = ( key ) => ( value ) => setValues( ( previous ) => ( { ...previous, [ key ]: value } ) );

	async function save( event ) {
		event.preventDefault();
		setSaving( true );
		setError( null );
		const payload = {
			title: values.title,
			due_at: values.due ? getDate( values.due ).toISOString() : null,
			priority: values.priority,
			owner_id: Number( values.owner_id ) || null,
			contact_id: values.contact_id || null,
			notes: values.notes,
		};
		if ( defaults.company_id && ! task ) {
			payload.company_id = defaults.company_id;
		}
		if ( defaults.deal_id && ! task ) {
			payload.deal_id = defaults.deal_id;
		}
		try {
			const saved = task ? await update( 'tasks', task.id, { ...payload, version: task.version } ) : await create( 'tasks', payload );
			onSaved( saved );
		} catch ( rejection ) {
			setError( ( await normalizeError( rejection ) ).message );
			setSaving( false );
		}
	}

	return (
		<Modal title={ task ? __( 'Edit task', 'stedica-crm' ) : __( 'Add task', 'stedica-crm' ) } onRequestClose={ onClose } size="medium">
			<form className="scrm-form" onSubmit={ save }>
				{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
				{ ( task?.deal_name || defaults.deal_name ) && (
					<p className="scrm-hint">
						{ /* translators: %s: deal name. */ sprintf( __( 'For the deal “%s”', 'stedica-crm' ), task?.deal_name || defaults.deal_name ) }
					</p>
				) }
				<TextControl label={ __( 'Task', 'stedica-crm' ) } value={ values.title } onChange={ set( 'title' ) } required __next40pxDefaultSize __nextHasNoMarginBottom />
				<TextControl label={ __( 'Due', 'stedica-crm' ) } type="datetime-local" value={ values.due } onChange={ set( 'due' ) } __next40pxDefaultSize __nextHasNoMarginBottom />
				<SelectControl
					label={ __( 'Priority', 'stedica-crm' ) }
					value={ values.priority }
					options={ [
						{ value: 'low', label: __( 'Low', 'stedica-crm' ) },
						{ value: 'normal', label: __( 'Normal', 'stedica-crm' ) },
						{ value: 'high', label: __( 'High', 'stedica-crm' ) },
					] }
					onChange={ set( 'priority' ) }
					__next40pxDefaultSize
					__nextHasNoMarginBottom
				/>
				<SelectControl
					label={ __( 'Assigned to', 'stedica-crm' ) }
					value={ String( values.owner_id ?? 0 ) }
					options={ owners.map( ( o ) => ( { value: String( o.value ), label: o.label } ) ) }
					onChange={ set( 'owner_id' ) }
					__next40pxDefaultSize
					__nextHasNoMarginBottom
				/>
				<ContactPicker value={ values.contact_id } valueLabel={ task?.contact_name || defaults.contact_name } onChange={ set( 'contact_id' ) } />
				<TextareaControl label={ __( 'Notes', 'stedica-crm' ) } value={ values.notes } onChange={ set( 'notes' ) } rows={ 3 } __nextHasNoMarginBottom />
				<div className="scrm-form__actions">
					<Button variant="tertiary" onClick={ onClose } __next40pxDefaultSize>{ __( 'Cancel', 'stedica-crm' ) }</Button>
					<Button variant="primary" type="submit" isBusy={ saving } disabled={ saving || ! values.title.trim() } __next40pxDefaultSize>
						{ task ? __( 'Save changes', 'stedica-crm' ) : __( 'Add task', 'stedica-crm' ) }
					</Button>
				</div>
			</form>
		</Modal>
	);
}

export function TaskList( { tasks, onChanged, showContact = true, empty } ) {
	const [ editing, setEditing ] = useState( null );

	async function toggle( task ) {
		try {
			await update( 'tasks', task.id, { status: task.status === 'done' ? 'open' : 'done', version: task.version } );
			notify( task.status === 'done' ? __( 'Task reopened.', 'stedica-crm' ) : __( 'Task done.', 'stedica-crm' ) );
			onChanged();
		} catch ( rejection ) {
			notify( ( await normalizeError( rejection ) ).message );
		}
	}

	if ( ! tasks.length ) {
		return empty ?? null;
	}

	return (
		<>
			<ul className="scrm-tasks">
				{ tasks.map( ( task ) => (
					<li key={ task.id } className={ `scrm-task${ task.status === 'done' ? ' is-done' : '' }${ isOverdue( task ) ? ' is-overdue' : '' }` }>
						<input
							type="checkbox"
							className="scrm-task__check"
							aria-label={ task.title }
							checked={ task.status === 'done' }
							onChange={ () => toggle( task ) }
							disabled={ ! can( 'edit' ) }
						/>
						<button type="button" className="scrm-task__main" onClick={ () => can( 'edit' ) && setEditing( task ) }>
							<span className="scrm-task__title">
								{ task.priority === 'high' && <span className="scrm-badge scrm-badge--high">{ __( 'High', 'stedica-crm' ) }</span> }
								{ task.title }
							</span>
							<span className="scrm-task__meta">
								{ task.due_at &&
									( isOverdue( task )
										? /* translators: %s: date. */ sprintf( __( 'Overdue since %s', 'stedica-crm' ), dateI18n( getSettings().formats.datetime, task.due_at ) )
										: dateI18n( getSettings().formats.datetime, task.due_at ) ) }
								{ showContact && task.contact_name && ` · ${ task.contact_name }` }
								{ task.deal_name && ` · ${ task.deal_name }` }
							</span>
						</button>
						{ showContact && task.contact_id && (
							<a className="scrm-task__link" href={ `#/contacts/${ task.contact_id }` } aria-label={ __( 'Open contact', 'stedica-crm' ) }>
								→
							</a>
						) }
					</li>
				) ) }
			</ul>
			{ editing && (
				<TaskForm
					task={ editing }
					onClose={ () => setEditing( null ) }
					onSaved={ () => {
						setEditing( null );
						notify( __( 'Task saved.', 'stedica-crm' ) );
						onChanged();
					} }
				/>
			) }
		</>
	);
}
