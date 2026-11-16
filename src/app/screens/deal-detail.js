/**
 * One deal: stage and outcome, details, contacts with their roles, line items, tasks and
 * the timeline. Every change saves from the version the page loaded; a stale one reloads.
 */
import { Button, Notice, SelectControl, Spinner, TabPanel, TextControl } from '@wordpress/components';
import { dateI18n, getSettings } from '@wordpress/date';
import { useCallback, useEffect, useMemo, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { chevronLeft, close, pencil, plus, starEmpty, starFilled, trash } from '@wordpress/icons';

import { get, list, normalizeError, remove } from '../api';
import { formatDate, isLate, LostDialog, outcomeLabel, roleOptions, saveDeal } from '../components/deals';
import { DocumentsCard } from '../components/documents';
import { ContactPicker } from '../components/pickers';
import { ProductSearch } from '../components/products';
import RecordForm from '../components/record-form';
import { TaskForm, TaskList } from '../components/tasks';
import Timeline from '../components/timeline';
import { ExtensionPanels } from '../extensions';
import AiSummary from '../components/ai-summary';
import { customFieldDefs, displayValue } from '../custom-fields';
import data, { can } from '../data';
import { useCompanyOptions, useIsPhone } from '../hooks';
import { formatMoney } from '../money';
import { notify } from '../notices';
import { dealFieldsResource, pipelinesResource, useOwnerOptions } from '../resources';
import { navigate } from '../router';

function Contacts( { deal, onSaved } ) {
	const [ adding, setAdding ] = useState( null );
	const editable = can( 'edit' );

	async function save( contacts ) {
		try {
			onSaved( await saveDeal( deal, { contacts } ) );
		} catch ( rejection ) {
			notify( ( await normalizeError( rejection ) ).message );
			onSaved( null );
		}
	}
	const current = deal.contacts.map( ( c ) => ( { contact_id: c.contact_id, role: c.role, is_primary: c.is_primary } ) );

	return (
		<section className="scrm-card">
			<h2 className="scrm-card__title">{ __( 'Contacts', 'stedica-crm' ) }</h2>
			{ deal.contacts.length === 0 && <p className="scrm-empty">{ __( 'No contacts on this deal yet.', 'stedica-crm' ) }</p> }
			<ul className="scrm-deal-contacts">
				{ deal.contacts.map( ( contact ) => (
					<li key={ contact.contact_id }>
						<span className="scrm-deal-contacts__main">
							<a href={ `#/contacts/${ contact.contact_id }` }>{ contact.name }</a>
							<span>{ contact.email }</span>
						</span>
						{ editable ? (
							<>
								<SelectControl
									label={ sprintf( /* translators: %s: contact name. */ __( 'Role of %s', 'stedica-crm' ), contact.name ) }
									hideLabelFromVision
									value={ contact.role }
									options={ roleOptions() }
									onChange={ ( role ) => save( current.map( ( c ) => ( c.contact_id === contact.contact_id ? { ...c, role } : c ) ) ) }
									size="compact"
									__nextHasNoMarginBottom
								/>
								<Button
									icon={ contact.is_primary ? starFilled : starEmpty }
									label={ contact.is_primary ? __( 'Primary contact', 'stedica-crm' ) : __( 'Make primary', 'stedica-crm' ) }
									isPressed={ contact.is_primary }
									onClick={ () => ! contact.is_primary && save( current.map( ( c ) => ( { ...c, is_primary: c.contact_id === contact.contact_id } ) ) ) }
									size="small"
								/>
								<Button icon={ close } label={ __( 'Take off this deal', 'stedica-crm' ) } onClick={ () => save( current.filter( ( c ) => c.contact_id !== contact.contact_id ) ) } size="small" />
							</>
						) : (
							<span>{ roleOptions().find( ( r ) => r.value === contact.role )?.label }</span>
						) }
					</li>
				) ) }
			</ul>
			{ deal.hidden_contacts > 0 && (
				<p className="scrm-hint">
					{ sprintf(
						/* translators: %d: number of contacts. */
						_n( 'Plus %d contact you cannot see.', 'Plus %d contacts you cannot see.', deal.hidden_contacts, 'stedica-crm' ),
						deal.hidden_contacts
					) }
				</p>
			) }
			{ editable && (
				<div className="scrm-inline-add">
					<ContactPicker value={ adding } onChange={ setAdding } label={ __( 'Add a contact', 'stedica-crm' ) } />
					<Button
						variant="secondary"
						icon={ plus }
						disabled={ ! adding }
						onClick={ () => {
							save( [ ...current, { contact_id: adding, role: '', is_primary: current.length === 0 } ] );
							setAdding( null );
						} }
						__next40pxDefaultSize
					>
						{ __( 'Add', 'stedica-crm' ) }
					</Button>
				</div>
			) }
		</section>
	);
}

const lineTotal = ( item ) => Math.round( ( Number( item.quantity ) || 0 ) * ( Number( item.unit_price ) || 0 ) * ( 1 - ( Number( item.discount ) || 0 ) / 100 ) * 100 ) / 100;

function LineItems( { deal, onSaved } ) {
	const [ items, setItems ] = useState( deal.items );
	const [ saving, setSaving ] = useState( false );
	const [ error, setError ] = useState( null );
	const editable = can( 'edit' );
	const dirty = JSON.stringify( items ) !== JSON.stringify( deal.items );
	const total = items.reduce( ( sum, item ) => sum + lineTotal( item ), 0 );

	useEffect( () => setItems( deal.items ), [ deal.items ] );

	const set = ( index, key ) => ( value ) => setItems( items.map( ( item, i ) => ( i === index ? { ...item, [ key ]: value } : item ) ) );

	async function save() {
		setSaving( true );
		setError( null );
		try {
			onSaved(
				await saveDeal( deal, {
					items: items.map( ( item ) => ( {
						...item,
						quantity: Number( item.quantity ),
						unit_price: Number( item.unit_price ),
						discount: Number( item.discount ) || 0,
					} ) ),
				} )
			);
			notify( __( 'Line items saved.', 'stedica-crm' ) );
		} catch ( rejection ) {
			setError( ( await normalizeError( rejection ) ).message );
		} finally {
			setSaving( false );
		}
	}

	return (
		<section className="scrm-card">
			<h2 className="scrm-card__title">{ __( 'Line items', 'stedica-crm' ) }</h2>
			{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
			{ items.length === 0 ? (
				<p className="scrm-hint">{ __( 'Add products or services to work out the deal\'s value from them.', 'stedica-crm' ) }</p>
			) : (
				<div className="scrm-items" role="region" aria-label={ __( 'Line items', 'stedica-crm' ) } tabIndex={ 0 }>
					<table>
						<thead>
							<tr>
								<th scope="col">{ __( 'Item', 'stedica-crm' ) }</th>
								<th scope="col">{ __( 'Qty', 'stedica-crm' ) }</th>
								<th scope="col">{ __( 'Price', 'stedica-crm' ) }</th>
								<th scope="col">{ __( 'Discount %', 'stedica-crm' ) }</th>
								<th scope="col">{ __( 'Total', 'stedica-crm' ) }</th>
								{ editable && <th scope="col"><span className="screen-reader-text">{ __( 'Remove', 'stedica-crm' ) }</span></th> }
							</tr>
						</thead>
						<tbody>
							{ items.map( ( item, index ) => (
								<tr key={ index }>
									<td>
										{ editable ? (
											<TextControl label={ __( 'Item', 'stedica-crm' ) } hideLabelFromVision value={ item.name } onChange={ set( index, 'name' ) } __nextHasNoMarginBottom />
										) : (
											item.name
										) }
									</td>
									{ [ 'quantity', 'unit_price', 'discount' ].map( ( key ) => (
										<td key={ key }>
											{ editable ? (
												<TextControl
													label={ { quantity: __( 'Qty', 'stedica-crm' ), unit_price: __( 'Price', 'stedica-crm' ), discount: __( 'Discount %', 'stedica-crm' ) }[ key ] }
													hideLabelFromVision
													type="number"
													min="0"
													step={ key === 'quantity' ? '1' : '0.01' }
													value={ String( item[ key ] ) }
													onChange={ set( index, key ) }
													__nextHasNoMarginBottom
												/>
											) : (
												{ quantity: item.quantity, unit_price: formatMoney( item.unit_price, deal.currency ), discount: `${ item.discount }%` }[ key ]
											) }
										</td>
									) ) }
									<td className="scrm-items__total">{ formatMoney( lineTotal( item ), deal.currency ) }</td>
									{ editable && (
										<td>
											<Button icon={ trash } label={ __( 'Remove', 'stedica-crm' ) } isDestructive onClick={ () => setItems( items.filter( ( _, i ) => i !== index ) ) } size="small" />
										</td>
									) }
								</tr>
							) ) }
						</tbody>
						<tfoot>
							<tr>
								<th scope="row" colSpan={ 4 }>{ __( 'Total', 'stedica-crm' ) }</th>
								<td className="scrm-items__total">{ formatMoney( total, deal.currency ) }</td>
								{ editable && <td /> }
							</tr>
						</tfoot>
					</table>
				</div>
			) }
			{ editable && (
				<div className="scrm-items__add">
					<ProductSearch currency={ deal.currency } onPick={ ( item ) => setItems( [ ...items, item ] ) } />
					<Button variant="secondary" icon={ plus } onClick={ () => setItems( [ ...items, { product_id: null, source: '', name: '', sku: '', quantity: 1, unit_price: 0, discount: 0 } ] ) } __next40pxDefaultSize>
						{ __( 'Custom line', 'stedica-crm' ) }
					</Button>
				</div>
			) }
			{ dirty && (
				<div className="scrm-form__actions">
					<Button variant="tertiary" onClick={ () => setItems( deal.items ) }>{ __( 'Cancel', 'stedica-crm' ) }</Button>
					<Button variant="primary" onClick={ save } isBusy={ saving } disabled={ saving || items.some( ( item ) => ! item.name.trim() ) } __next40pxDefaultSize>
						{ __( 'Save line items', 'stedica-crm' ) }
					</Button>
				</div>
			) }
		</section>
	);
}

function useDealFields( deal ) {
	const owners = useOwnerOptions( __( 'Unassigned', 'stedica-crm' ) );
	const companies = useCompanyOptions();
	const pipelines = pipelinesResource.use();
	const { fields: definitions } = dealFieldsResource.use();
	const fields = useMemo(
		() => [
			{ id: 'name', label: __( 'Deal name', 'stedica-crm' ), type: 'text' },
			{
				id: 'pipeline_id',
				label: __( 'Pipeline', 'stedica-crm' ),
				type: 'integer',
				elements: pipelines.map( ( p ) => ( { value: p.id, label: p.name } ) ),
				description: __( 'Moving to another pipeline puts the deal in its first stage.', 'stedica-crm' ),
			},
			{
				id: 'value',
				label: sprintf( /* translators: %s: currency code. */ __( 'Value (%s)', 'stedica-crm' ), deal?.currency || data.currency ),
				type: 'number',
				readOnly: ( deal?.items?.length ?? 0 ) > 0,
				description: ( deal?.items?.length ?? 0 ) > 0 ? __( 'The total of the line items.', 'stedica-crm' ) : undefined,
			},
			{
				id: 'expected_close',
				label: __( 'Expected close', 'stedica-crm' ),
				type: 'text',
				// A plain date input: the list filter's picker offers past ranges and shifts
				// the day in time zones behind UTC.
				Edit: ( { data: item, field, onChange } ) => (
					<TextControl label={ field.label } type="date" value={ item.expected_close ?? '' } onChange={ ( value ) => onChange( { expected_close: value || null } ) } __next40pxDefaultSize __nextHasNoMarginBottom />
				),
			},
			{
				id: 'owner_id',
				label: __( 'Owner', 'stedica-crm' ),
				type: 'integer',
				elements: owners,
				getValue: ( { item } ) => item.owner_id ?? 0,
			},
			{
				id: 'company_id',
				label: __( 'Company', 'stedica-crm' ),
				type: 'integer',
				elements: [ { value: 0, label: __( 'No company', 'stedica-crm' ) }, ...companies ],
				getValue: ( { item } ) => item.company_id ?? 0,
			},
			...customFieldDefs( definitions ),
		],
		[ owners, companies, pipelines, definitions, deal?.currency, deal?.items?.length ]
	);
	const formFields = [ 'name', ...( pipelines.length > 1 ? [ 'pipeline_id' ] : [] ), ...( ( deal?.items?.length ?? 0 ) > 0 ? [] : [ 'value' ] ), 'expected_close', 'owner_id', 'company_id', ...definitions.map( ( f ) => `cf:${ f.key }` ) ];
	return { fields, formFields, definitions, owners, pipelines };
}

export default function DealDetail( { id } ) {
	const isPhone = useIsPhone();
	const [ deal, setDeal ] = useState( null );
	const [ tasks, setTasks ] = useState( null );
	const [ error, setError ] = useState( null );
	const [ editing, setEditing ] = useState( false );
	const [ losing, setLosing ] = useState( false );
	const [ addingTask, setAddingTask ] = useState( false );
	const [ reloadKey, setReloadKey ] = useState( 0 );
	const { fields, formFields, definitions, owners, pipelines } = useDealFields( deal );
	const refresh = () => setReloadKey( ( key ) => key + 1 );

	const load = useCallback( () => {
		get( 'deals', id )
			.then( setDeal )
			.catch( async ( rejection ) => setError( ( await normalizeError( rejection ) ).message ) );
		list( 'tasks', { deal_id: id, status: 'open', orderby: 'due_at', order: 'asc', per_page: 50 } )
			.then( ( r ) => setTasks( r.items ) )
			.catch( () => setTasks( [] ) );
	}, [ id ] );
	useEffect( load, [ load, reloadKey ] );

	// A saved deal replaces the page's copy; null means the save failed, so reload.
	const saved = ( next ) => {
		if ( next ) {
			setDeal( next );
		}
		refresh();
	};

	async function change( changes, message ) {
		try {
			saved( await saveDeal( deal, changes ) );
			notify( message );
		} catch ( rejection ) {
			notify( ( await normalizeError( rejection ) ).message );
			refresh();
		}
	}

	async function destroy() {
		// eslint-disable-next-line no-alert
		if ( ! window.confirm( __( 'Delete this deal with its line items and history? Its tasks stay, without the link. This cannot be undone.', 'stedica-crm' ) ) ) {
			return;
		}
		try {
			await remove( 'deals', deal.id );
			notify( __( 'Deleted.', 'stedica-crm' ) );
			navigate( '/deals' );
		} catch ( rejection ) {
			notify( ( await normalizeError( rejection ) ).message );
		}
	}

	if ( error ) {
		return (
			<div className="scrm-card">
				<p role="alert">{ error }</p>
				<Button variant="secondary" icon={ chevronLeft } href="#/deals">{ __( 'Back to deals', 'stedica-crm' ) }</Button>
			</div>
		);
	}
	if ( ! deal ) {
		return <Spinner />;
	}

	const pipeline = pipelines.find( ( p ) => p.id === deal.pipeline_id );
	const editable = can( 'edit' );

	const header = (
		<header className="scrm-record__header">
			<a className="scrm-record__back" href={ `#/deals?pipeline=${ deal.pipeline_id }` } aria-label={ __( 'Back to deals', 'stedica-crm' ) }>
				←
			</a>
			<div className="scrm-record__title">
				<h2>{ deal.name }</h2>
				<p>
					<span className="scrm-deal-value">{ formatMoney( deal.value, deal.currency ) }</span>
					{ ' · ' }
					<span className={ `scrm-outcome is-${ deal.outcome }` }>{ outcomeLabel( deal.outcome ) }</span>
					{ deal.outcome === 'lost' && deal.lost_reason && ` · ${ deal.lost_reason }` }
				</p>
			</div>
			{ deal.outcome === 'open' && (
				<SelectControl
					className="scrm-record__stage"
					label={ deal.pipeline_name }
					value={ String( deal.stage_id ) }
					options={ ( pipeline?.stages ?? [] ).map( ( s ) => ( { value: String( s.id ), label: `${ s.name } (${ s.probability }%)` } ) ) }
					onChange={ ( v ) => change( { stage_id: Number( v ) }, __( 'Deal moved.', 'stedica-crm' ) ) }
					disabled={ ! editable }
					__next40pxDefaultSize
					__nextHasNoMarginBottom
				/>
			) }
		</header>
	);

	const quick = editable && (
		<div className="scrm-quick-actions">
			{ deal.outcome === 'open' ? (
				<>
					<Button variant="primary" onClick={ () => change( { outcome: 'won' }, __( 'Deal won.', 'stedica-crm' ) ) } __next40pxDefaultSize>
						{ __( 'Won', 'stedica-crm' ) }
					</Button>
					<Button variant="secondary" isDestructive onClick={ () => setLosing( true ) } __next40pxDefaultSize>
						{ __( 'Lost…', 'stedica-crm' ) }
					</Button>
				</>
			) : (
				<Button variant="secondary" onClick={ () => change( { outcome: 'open' }, __( 'Deal reopened.', 'stedica-crm' ) ) } __next40pxDefaultSize>
					{ __( 'Reopen', 'stedica-crm' ) }
				</Button>
			) }
			<Button variant="secondary" icon={ pencil } onClick={ () => setEditing( true ) } __next40pxDefaultSize>
				{ __( 'Edit', 'stedica-crm' ) }
			</Button>
			{ can( 'delete' ) && (
				<Button variant="tertiary" isDestructive icon={ trash } onClick={ destroy } __next40pxDefaultSize>
					{ __( 'Delete', 'stedica-crm' ) }
				</Button>
			) }
		</div>
	);

	const details = (
		<section className="scrm-card">
			<h2 className="scrm-card__title">{ __( 'Details', 'stedica-crm' ) }</h2>
			<dl className="scrm-details">
				{ [
					[ __( 'Pipeline', 'stedica-crm' ), deal.pipeline_name ],
					[ __( 'Stage', 'stedica-crm' ), `${ deal.stage_name } (${ deal.probability }%)` ],
					[ __( 'Value', 'stedica-crm' ), formatMoney( deal.value, deal.currency ) ],
					[ __( 'Weighted', 'stedica-crm' ), formatMoney( deal.weighted_value, deal.currency ) ],
					[ __( 'Expected close', 'stedica-crm' ), deal.expected_close ? <span className={ isLate( deal ) ? 'scrm-late' : '' }>{ formatDate( deal.expected_close ) }</span> : '—' ],
					[ __( 'Owner', 'stedica-crm' ), owners.find( ( o ) => o.value === ( deal.owner_id ?? 0 ) )?.label ?? '—' ],
					[ __( 'Company', 'stedica-crm' ), deal.company_id ? <a href={ `#/companies/${ deal.company_id }` }>{ deal.company_name }</a> : '—' ],
					[ __( 'Created', 'stedica-crm' ), dateI18n( getSettings().formats.date, deal.created_at ) ],
					...( deal.closed_at ? [ [ __( 'Closed', 'stedica-crm' ), dateI18n( getSettings().formats.date, deal.closed_at ) ] ] : [] ),
					...definitions.map( ( field ) => [ field.label, displayValue( field, deal.fields?.[ field.key ] ) ] ),
				].map( ( [ label, value ] ) => (
					<div key={ label } className="scrm-details__row">
						<dt>{ label }</dt>
						<dd>{ value }</dd>
					</div>
				) ) }
			</dl>
		</section>
	);
	const contacts = <Contacts deal={ deal } onSaved={ saved } />;
	const items = <LineItems deal={ deal } onSaved={ saved } />;
	const documents = <DocumentsCard query={ { deal_id: deal.id } } dealId={ deal.id } />;
	const tasksCard = (
		<section className="scrm-card">
			<div className="scrm-card__head">
				<h2 className="scrm-card__title">{ __( 'Tasks', 'stedica-crm' ) }</h2>
				{ editable && (
					<Button variant="secondary" icon={ plus } onClick={ () => setAddingTask( true ) } size="compact">
						{ __( 'Add task', 'stedica-crm' ) }
					</Button>
				) }
			</div>
			{ tasks === null ? <Spinner /> : <TaskList tasks={ tasks } onChanged={ refresh } empty={ <p className="scrm-empty">{ __( 'No open tasks.', 'stedica-crm' ) }</p> } /> }
		</section>
	);
	const summary = <AiSummary type="deals" id={ deal.id } />;
	const timeline = (
		<section className="scrm-card">
			<h2 className="scrm-card__title">{ __( 'Timeline', 'stedica-crm' ) }</h2>
			<Timeline parent="deals" id={ deal.id } reloadKey={ reloadKey } canLog={ editable } />
		</section>
	);

	return (
		<div className="scrm-record">
			{ header }
			{ quick }
			{ isPhone ? (
				<TabPanel
					className="scrm-tabs"
					tabs={ [
						{ name: 'timeline', title: __( 'Timeline', 'stedica-crm' ) },
						{ name: 'details', title: __( 'Details', 'stedica-crm' ) },
						{ name: 'contacts', title: __( 'Contacts', 'stedica-crm' ) },
						{ name: 'items', title: __( 'Items', 'stedica-crm' ) },
						{ name: 'tasks', title: __( 'Tasks', 'stedica-crm' ) },
					] }
				>
					{ ( tab ) =>
						( {
							timeline: (
								<>
									{ summary }
									{ timeline }
								</>
							),
							details: (
								<>
									{ details }
									<ExtensionPanels object="deal" record={ deal } reloadKey={ reloadKey } onChanged={ refresh } />
								</>
							),
							contacts,
							items: (
								<>
									{ items }
									{ documents }
								</>
							),
							tasks: tasksCard,
						} )[ tab.name ]
					}
				</TabPanel>
			) : (
				<div className="scrm-record__columns">
					<div className="scrm-record__side">
						{ details }
						{ contacts }
						<ExtensionPanels object="deal" record={ deal } reloadKey={ reloadKey } onChanged={ refresh } />
						{ tasksCard }
					</div>
					<div className="scrm-record__main">
						{ summary }
						{ items }
						{ documents }
						{ timeline }
					</div>
				</div>
			) }
			{ editing && (
				<RecordForm
					resource="deals"
					title={ deal.name }
					record={ deal }
					fields={ fields }
					formFields={ formFields }
					onClose={ () => setEditing( false ) }
					onSaved={ ( next ) => {
						setEditing( false );
						saved( next );
						notify( __( 'Deal saved.', 'stedica-crm' ) );
					} }
				/>
			) }
			{ losing && (
				<LostDialog
					deal={ deal }
					onClose={ () => setLosing( false ) }
					onSaved={ ( next ) => {
						setLosing( false );
						saved( next );
						notify( __( 'Deal marked lost.', 'stedica-crm' ) );
					} }
				/>
			) }
			{ addingTask && (
				<TaskForm
					defaults={ { deal_id: deal.id, deal_name: deal.name, contact_id: deal.contacts[ 0 ]?.contact_id ?? null, contact_name: deal.contacts[ 0 ]?.name, company_id: deal.company_id } }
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
