/**
 * Companies: the list and, at /companies/7, the company page.
 */
import { Button, Spinner, TabPanel } from '@wordpress/components';
import { useCallback, useEffect, useMemo, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { chevronLeft, pencil, people, plus, trash } from '@wordpress/icons';

import { get, list, normalizeError, remove } from '../api';
import Avatar from '../components/avatar';
import ConfirmDelete from '../components/confirm-delete';
import { DealsCard } from '../components/deals';
import { DocumentsCard } from '../components/documents';
import RecordForm from '../components/record-form';
import RecordList from '../components/record-list';
import RegistryCard from '../components/registry';
import { TaskForm, TaskList } from '../components/tasks';
import Timeline from '../components/timeline';
import { ExtensionPanels, useListFields } from '../extensions';
import AiSummary from '../components/ai-summary';
import { customFieldDefs, displayValue } from '../custom-fields';
import data, { can } from '../data';
import { useIsPhone } from '../hooks';
import { notify } from '../notices';
import { companyFieldsResource, useOwnerOptions } from '../resources';
import { navigate } from '../router';
import { timeAgo } from '../i18n';
import { formatNumber } from '../money';

const FORM_FIELDS = [ 'name', 'domain', 'phone', 'industry', 'country', 'owner_id' ];

function useCompanyFields() {
	const owners = useOwnerOptions( __( 'Unassigned', 'stedica-crm' ) );
	const { fields: definitions } = companyFieldsResource.use();
	const fields = useMemo(
		() => [
			{
				id: 'name',
				label: __( 'Name', 'stedica-crm' ),
				type: 'text',
				enableHiding: false,
				filterBy: false,
				render: ( { item } ) => (
					<span className="scrm-name">
						<Avatar name={ item.name } size={ 28 } src={ item.logo_url } />
						<span>{ item.name }</span>
					</span>
				),
			},
			{
				id: 'domain',
				label: __( 'Website', 'stedica-crm' ),
				type: 'text',
				filterBy: false,
				description: __( 'For example example.com.', 'stedica-crm' ),
				render: ( { item } ) =>
					item.domain ? (
						<a href={ `https://${ item.domain }` } target="_blank" rel="noopener noreferrer" onClick={ ( event ) => event.stopPropagation() }>
							{ item.domain }
						</a>
					) : (
						''
					),
			},
			{ id: 'phone', label: __( 'Phone', 'stedica-crm' ), type: 'telephone', enableSorting: false, filterBy: false },
			{ id: 'industry', label: __( 'Industry', 'stedica-crm' ), type: 'text', filterBy: false },
			{ id: 'country', label: __( 'Country', 'stedica-crm' ), type: 'text', filterBy: false, description: __( 'Two-letter code, such as MX or US.', 'stedica-crm' ) },
			{
				id: 'owner_id',
				label: __( 'Owner', 'stedica-crm' ),
				type: 'integer',
				elements: owners,
				enableSorting: false,
				filterBy: { operators: [ 'isAny' ] },
				getValue: ( { item } ) => item.owner_id ?? 0,
				render: ( { item } ) => owners.find( ( o ) => o.value === ( item.owner_id ?? 0 ) )?.label ?? '—',
			},
			{
				id: 'contacts_count',
				label: __( 'Contacts', 'stedica-crm' ),
				type: 'integer',
				readOnly: true,
				enableSorting: false,
				filterBy: false,
				render: ( { item } ) =>
					item.contacts_count > 0 ? (
						<a href={ `#/contacts?company=${ item.id }` } onClick={ ( event ) => event.stopPropagation() }>
							{ formatNumber( item.contacts_count ) }
						</a>
					) : (
						<span className="scrm-muted">0</span>
					),
			},
			{
				id: 'open_deals',
				label: __( 'Open deals', 'stedica-crm' ),
				type: 'integer',
				readOnly: true,
				enableSorting: false,
				filterBy: false,
				render: ( { item } ) => ( item.open_deals > 0 ? <span className="scrm-count-pill">{ formatNumber( item.open_deals ) }</span> : <span className="scrm-muted">0</span> ),
			},
			{
				id: 'updated_at',
				label: __( 'Updated', 'stedica-crm' ),
				type: 'datetime',
				filterBy: false,
				render: ( { item } ) => ( item.updated_at ? timeAgo( item.updated_at ) : '' ),
			},
			...customFieldDefs( definitions ),
		],
		[ owners, definitions ]
	);
	return { fields, definitions, owners, formFields: [ ...FORM_FIELDS, ...definitions.map( ( f ) => `cf:${ f.key }` ) ] };
}

function CompaniesList( { query } ) {
	const { fields, formFields } = useCompanyFields();
	const extra = useListFields( 'companies' );
	// Columns an extension adds: shown in the list only, never in the form.
	const listFields = useMemo( () => [ ...fields, ...extra.map( ( item ) => ( { enableSorting: false, ...item.field, readOnly: true } ) ) ], [ fields, extra ] );
	const shown = useMemo( () => extra.filter( ( item ) => item.visible ).map( ( item ) => item.id ), [ extra ] );
	const [ reloadKey, setReloadKey ] = useState( 0 );
	const [ creating, setCreating ] = useState( query.get( 'new' ) === '1' );
	const actions = useMemo(
		() =>
			[
				can( 'delete' ) && {
					id: 'delete',
					label: __( 'Delete', 'stedica-crm' ),
					icon: trash,
					isDestructive: true,
					RenderModal: ( { items, closeModal } ) => (
						<ConfirmDelete resource="companies" items={ items } closeModal={ closeModal } onDeleted={ () => setReloadKey( ( key ) => key + 1 ) } />
					),
				},
			].filter( Boolean ),
		[]
	);

	return (
		<>
			{ can( 'edit' ) && (
				<div className="scrm-toolbar">
					<Button variant="primary" icon={ plus } onClick={ () => setCreating( true ) } __next40pxDefaultSize>
						{ __( 'Add company', 'stedica-crm' ) }
					</Button>
				</div>
			) }
			<RecordList
				resource="companies"
				fields={ listFields }
				params={ { owner_id: 'owner' } }
				reloadKey={ reloadKey }
				actions={ actions }
				onOpen={ ( item ) => navigate( `/companies/${ item.id }` ) }
				initialView={ {
					type: 'table',
					search: '',
					filters: [],
					page: 1,
					perPage: 25,
					sort: { field: 'name', direction: 'asc' },
					titleField: 'name',
					fields: [ 'domain', 'industry', 'country', 'contacts_count', 'open_deals', 'owner_id', ...shown, 'updated_at' ],
				} }
				empty={ <p className="scrm-empty">{ __( 'No companies match. Add one, or change the search or filters.', 'stedica-crm' ) }</p> }
			/>
			{ creating && (
				<RecordForm
					resource="companies"
					title={ __( 'Add company', 'stedica-crm' ) }
					record={ null }
					defaults={ { owner_id: data.user?.id ?? 0, fields: {} } }
					fields={ fields }
					formFields={ formFields }
					onClose={ () => setCreating( false ) }
					onSaved={ ( saved ) => {
						notify( __( 'Company saved.', 'stedica-crm' ) );
						navigate( `/companies/${ saved.id }` );
					} }
				/>
			) }
		</>
	);
}

function CompanyDetail( { id } ) {
	const isPhone = useIsPhone();
	const { fields, definitions, owners, formFields } = useCompanyFields();
	const [ company, setCompany ] = useState( null );
	const [ contacts, setContacts ] = useState( null );
	const [ tasks, setTasks ] = useState( null );
	const [ error, setError ] = useState( null );
	const [ editing, setEditing ] = useState( false );
	const [ addingTask, setAddingTask ] = useState( false );
	const [ reloadKey, setReloadKey ] = useState( 0 );
	const refresh = () => setReloadKey( ( key ) => key + 1 );

	const load = useCallback( () => {
		get( 'companies', id )
			.then( setCompany )
			.catch( async ( rejection ) => setError( ( await normalizeError( rejection ) ).message ) );
		list( 'contacts', { company_id: id, per_page: 50, orderby: 'last_name', order: 'asc' } )
			.then( ( r ) => setContacts( r ) )
			.catch( () => setContacts( { items: [], totalItems: 0 } ) );
		list( 'tasks', { company_id: id, status: 'open', orderby: 'due_at', order: 'asc', per_page: 50 } )
			.then( ( r ) => setTasks( r.items ) )
			.catch( () => setTasks( [] ) );
	}, [ id ] );
	useEffect( load, [ load, reloadKey ] );

	if ( error ) {
		return (
			<div className="scrm-card">
				<p role="alert">{ error }</p>
				<Button variant="secondary" icon={ chevronLeft } href="#/companies">{ __( 'Back to companies', 'stedica-crm' ) }</Button>
			</div>
		);
	}
	if ( ! company ) {
		return <Spinner />;
	}

	async function destroy() {
		// eslint-disable-next-line no-alert
		if ( ! window.confirm( __( 'Delete this company? Its contacts stay, without a company.', 'stedica-crm' ) ) ) {
			return;
		}
		try {
			await remove( 'companies', company.id );
			notify( __( 'Deleted.', 'stedica-crm' ) );
			navigate( '/companies' );
		} catch ( rejection ) {
			notify( ( await normalizeError( rejection ) ).message );
		}
	}

	const details = (
		<section className="scrm-card">
			<h2 className="scrm-card__title">{ __( 'Details', 'stedica-crm' ) }</h2>
			<dl className="scrm-details">
				{ [
					[ __( 'Website', 'stedica-crm' ), company.domain ? <a href={ `https://${ company.domain }` } target="_blank" rel="noopener noreferrer">{ company.domain }</a> : '—' ],
					[ __( 'Phone', 'stedica-crm' ), company.phone ? <a href={ `tel:${ company.phone }` }>{ company.phone }</a> : '—' ],
					[ __( 'Industry', 'stedica-crm' ), company.industry || '—' ],
					[ __( 'Country', 'stedica-crm' ), company.country || '—' ],
					[ __( 'Owner', 'stedica-crm' ), owners.find( ( o ) => o.value === ( company.owner_id ?? 0 ) )?.label ?? '—' ],
					...definitions.map( ( field ) => [ field.label, displayValue( field, company.fields?.[ field.key ] ) ] ),
				].map( ( [ label, value ] ) => (
					<div key={ label } className="scrm-details__row">
						<dt>{ label }</dt>
						<dd>{ value }</dd>
					</div>
				) ) }
			</dl>
		</section>
	);
	const registry = <RegistryCard company={ company } onChange={ ( next ) => setCompany( ( current ) => ( { ...current, registry: next } ) ) } />;
	const people_ = (
		<section className="scrm-card">
			<div className="scrm-card__head">
				<h2 className="scrm-card__title">{ __( 'Contacts', 'stedica-crm' ) }</h2>
				<Button variant="secondary" icon={ people } href={ `#/contacts?company=${ company.id }` } size="compact">
					{ __( 'Open in Contacts', 'stedica-crm' ) }
				</Button>
			</div>
			{ contacts === null ? (
				<Spinner />
			) : contacts.items.length ? (
				<ul className="scrm-recent">
					{ contacts.items.map( ( c ) => (
						<li key={ c.id }>
							<a href={ `#/contacts/${ c.id }` }>
								<Avatar name={ c.name } />
								<span className="scrm-recent__text">
									<strong>{ c.name }</strong>
									<span>{ c.job_title || c.email }</span>
								</span>
							</a>
						</li>
					) ) }
				</ul>
			) : (
				<p className="scrm-empty">{ __( 'No contacts at this company yet.', 'stedica-crm' ) }</p>
			) }
		</section>
	);
	const tasks_ = (
		<section className="scrm-card">
			<div className="scrm-card__head">
				<h2 className="scrm-card__title">{ __( 'Tasks', 'stedica-crm' ) }</h2>
				{ can( 'edit' ) && (
					<Button variant="secondary" icon={ plus } onClick={ () => setAddingTask( true ) } size="compact">
						{ __( 'Add task', 'stedica-crm' ) }
					</Button>
				) }
			</div>
			{ tasks === null ? <Spinner /> : <TaskList tasks={ tasks } onChanged={ refresh } empty={ <p className="scrm-empty">{ __( 'No open tasks.', 'stedica-crm' ) }</p> } /> }
		</section>
	);
	const deals = <DealsCard query={ { company_id: company.id } } defaults={ { company_id: company.id } } />;
	const documents = <DocumentsCard query={ { company_id: company.id } } defaults={ { company_id: company.id } } />;
	const summary = <AiSummary type="companies" id={ company.id } />;
	const timeline = (
		<section className="scrm-card">
			<h2 className="scrm-card__title">{ __( 'Timeline', 'stedica-crm' ) }</h2>
			<Timeline parent="companies" id={ company.id } reloadKey={ reloadKey } canLog={ can( 'edit' ) } />
		</section>
	);

	return (
		<div className="scrm-record">
			<header className="scrm-record__header">
				<a className="scrm-record__back" href="#/companies" aria-label={ __( 'Back to companies', 'stedica-crm' ) }>
					←
				</a>
				<Avatar name={ company.name } size={ 48 } src={ company.logo_url } />
				<div className="scrm-record__title">
					<h2>{ company.name }</h2>
					<p>{ [ company.industry, company.country ].filter( Boolean ).join( ' · ' ) }</p>
				</div>
			</header>
			<div className="scrm-quick-actions">
				{ can( 'edit' ) && (
					<Button variant="secondary" icon={ pencil } onClick={ () => setEditing( true ) } __next40pxDefaultSize>
						{ __( 'Edit', 'stedica-crm' ) }
					</Button>
				) }
				{ can( 'delete' ) && (
					<Button variant="tertiary" isDestructive icon={ trash } onClick={ destroy } __next40pxDefaultSize>
						{ __( 'Delete', 'stedica-crm' ) }
					</Button>
				) }
			</div>
			{ isPhone ? (
				<TabPanel
					className="scrm-tabs"
					tabs={ [
						{ name: 'contacts', title: __( 'Contacts', 'stedica-crm' ) },
						{ name: 'deals', title: __( 'Deals', 'stedica-crm' ) },
						{ name: 'timeline', title: __( 'Timeline', 'stedica-crm' ) },
						{ name: 'details', title: __( 'Details', 'stedica-crm' ) },
						{ name: 'tasks', title: __( 'Tasks', 'stedica-crm' ) },
					] }
				>
					{ ( tab ) =>
						( {
							contacts: people_,
							deals: (
								<>
									{ deals }
									{ documents }
								</>
							),
							timeline: (
								<>
									{ summary }
									{ timeline }
								</>
							),
							details: (
								<>
									{ details }
									{ registry }
									<ExtensionPanels object="company" record={ company } reloadKey={ reloadKey } onChanged={ refresh } />
								</>
							),
							tasks: tasks_,
						} )[ tab.name ]
					}
				</TabPanel>
			) : (
				<div className="scrm-record__columns">
					<div className="scrm-record__side">
						{ details }
						{ registry }
						<ExtensionPanels object="company" record={ company } reloadKey={ reloadKey } onChanged={ refresh } />
						{ deals }
						{ documents }
						{ tasks_ }
					</div>
					<div className="scrm-record__main">
						{ summary }
						{ people_ }
						{ timeline }
					</div>
				</div>
			) }
			{ editing && (
				<RecordForm
					resource="companies"
					title={ company.name }
					record={ company }
					fields={ fields }
					formFields={ formFields }
					onClose={ () => setEditing( false ) }
					onSaved={ ( saved ) => {
						setEditing( false );
						setCompany( saved );
						notify( __( 'Company saved.', 'stedica-crm' ) );
					} }
				/>
			) }
			{ addingTask && (
				<TaskForm
					defaults={ { company_id: company.id } }
					onClose={ () => setAddingTask( false ) }
					onSaved={ () => {
						setAddingTask( false );
						notify( __( 'Task saved.', 'stedica-crm' ) );
						refresh();
					} }
				/>
			) }
		</div>
	);
}

export default function CompaniesScreen( { rest, query } ) {
	const id = Number( rest[ 0 ] );
	return id > 0 ? <CompanyDetail id={ id } /> : <CompaniesList query={ query } />;
}
