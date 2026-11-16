/**
 * The contact page: header with one-tap actions, details, consent, deals, tasks, website
 * activity and the timeline. On a phone the sections become tabs; on a wide screen, details
 * sit beside the timeline.
 */
import { Button, DropdownMenu, MenuGroup, MenuItem, Modal, SelectControl, Spinner, TabPanel } from '@wordpress/components';
import { useCallback, useEffect, useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { chevronLeft, envelope, moreVertical, pencil, plus } from '@wordpress/icons';

import { get, list, normalizeError, post, remove, update } from '../api';
import { ContactAutomationsCard } from '../components/automation-runs';
import Avatar from '../components/avatar';
import { EmailCard, SendEmailDialog, useContactEmail } from '../components/contact-email';
import { ConsentCard, WebsiteCard } from '../components/contact-privacy';
import ScoreCard, { GradeBadge } from '../components/score-card';
import { DealsCard } from '../components/deals';
import { DocumentsCard } from '../components/documents';
import OrdersCard from '../components/orders-card';
import PortalCard from '../components/portal-card';
import AiSummary from '../components/ai-summary';
import { ContactPicker } from '../components/pickers';
import RecordForm from '../components/record-form';
import { TaskForm, TaskList } from '../components/tasks';
import Timeline from '../components/timeline';
import { ExtensionPanels } from '../extensions';
import { DuplicateNote, QualityChips } from '../components/quality';
import { customFieldDefs, displayValue } from '../custom-fields';
import data, { can } from '../data';
import { useCompanyOptions, useIsPhone } from '../hooks';
import { notify } from '../notices';
import { contactFieldsResource, tagsResource, useOwnerOptions, useStages } from '../resources';
import { navigate } from '../router';
import { companyOptions, contactCoreFields, contactFormFields, tagPickerField } from './contact-fields';

/**
 * A mailto: link for an address. Encoded, so an address like a?bcc=x@y.test (which email
 * validation allows) cannot add hidden recipients or a subject.
 *
 * @param {string} email Address.
 * @return {string} Link.
 */
function mailto( email ) {
	const at = email.lastIndexOf( '@' );
	return `mailto:${ encodeURIComponent( email.slice( 0, at ) ) }@${ encodeURIComponent( email.slice( at + 1 ) ) }`;
}

function Details( { contact, definitions, owners } ) {
	const rows = [
		[ __( 'Email', 'stedica-crm' ), contact.email ? <a href={ mailto( contact.email ) }>{ contact.email }</a> : '—' ],
		[ __( 'Phone', 'stedica-crm' ), contact.phone ? <a href={ `tel:${ contact.phone }` }>{ contact.phone }</a> : '—' ],
		[ __( 'Job title', 'stedica-crm' ), contact.job_title || '—' ],
		[ __( 'Company', 'stedica-crm' ), contact.company_id ? <a href={ `#/companies/${ contact.company_id }` }>{ contact.company_name }</a> : '—' ],
		[ __( 'Owner', 'stedica-crm' ), owners.find( ( o ) => o.value === ( contact.owner_id ?? 0 ) )?.label ?? '—' ],
		[
			__( 'Lists', 'stedica-crm' ),
			contact.lists?.length
				? contact.lists.map( ( m ) => (
						<span key={ m.id } className={ `scrm-chip scrm-chip--${ m.status }` }>
							{ m.status === 'unsubscribed'
								? /* translators: %s: list name. */ sprintf( __( '%s (unsubscribed)', 'stedica-crm' ), m.name )
								: m.status === 'pending'
								? /* translators: %s: list name. */ sprintf( __( '%s (waiting for confirmation)', 'stedica-crm' ), m.name )
								: m.name }
						</span>
				  ) )
				: '—',
		],
		...definitions.map( ( field ) => [ field.label, displayValue( field, contact.fields?.[ field.key ] ) ] ),
	];
	return (
		<dl className="scrm-details">
			{ rows.map( ( [ label, value ] ) => (
				<div key={ label } className="scrm-details__row">
					<dt>{ label }</dt>
					<dd>{ value }</dd>
				</div>
			) ) }
		</dl>
	);
}

function Tasks( { contact } ) {
	const [ tasks, setTasks ] = useState( null );
	const [ adding, setAdding ] = useState( false );
	const load = useCallback(
		() =>
			Promise.all( [
				list( 'tasks', { contact_id: contact.id, status: 'open', orderby: 'due_at', order: 'asc', per_page: 50 } ),
				list( 'tasks', { contact_id: contact.id, status: 'done', orderby: 'completed_at', order: 'desc', per_page: 10 } ),
			] ).then( ( [ open, done ] ) => setTasks( [ ...open.items, ...done.items ] ) ),
		[ contact.id ]
	);
	useEffect( () => {
		load().catch( () => setTasks( [] ) );
	}, [ load ] );

	return (
		<section className="scrm-card">
			<div className="scrm-card__head">
				<h2 className="scrm-card__title">{ __( 'Tasks', 'stedica-crm' ) }</h2>
				{ can( 'edit' ) && (
					<Button variant="secondary" icon={ plus } onClick={ () => setAdding( true ) } size="compact">
						{ __( 'Add task', 'stedica-crm' ) }
					</Button>
				) }
			</div>
			{ tasks === null ? (
				<Spinner />
			) : (
				<TaskList tasks={ tasks } onChanged={ load } showContact={ false } empty={ <p className="scrm-empty">{ __( 'No tasks.', 'stedica-crm' ) }</p> } />
			) }
			{ adding && (
				<TaskForm
					defaults={ { contact_id: contact.id, contact_name: contact.name } }
					onClose={ () => setAdding( false ) }
					onSaved={ () => {
						setAdding( false );
						notify( __( 'Task saved.', 'stedica-crm' ) );
						load();
					} }
				/>
			) }
		</section>
	);
}

function MergeDialog( { contact, onClose } ) {
	const [ other, setOther ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	async function merge() {
		setBusy( true );
		try {
			await post( `/contacts/${ contact.id }/merge`, { merge_id: other } );
			notify( __( 'Contacts merged.', 'stedica-crm' ) );
			onClose( true );
		} catch ( rejection ) {
			notify( ( await normalizeError( rejection ) ).message );
			setBusy( false );
		}
	}
	return (
		<Modal title={ __( 'Merge a duplicate into this contact', 'stedica-crm' ) } onRequestClose={ () => onClose( false ) }>
			<div className="scrm-form">
				<p>
					{ /* translators: %s: contact name. */ sprintf( __( '%s keeps every value it already has. Empty values, tags, lists, history and tasks come over from the duplicate, which is then deleted. If either contact unsubscribed from a list, the result stays unsubscribed.', 'stedica-crm' ), contact.name ) }
				</p>
				<ContactPicker label={ __( 'Duplicate contact', 'stedica-crm' ) } value={ other } onChange={ setOther } excludeId={ contact.id } />
				<div className="scrm-form__actions">
					<Button variant="tertiary" onClick={ () => onClose( false ) }>{ __( 'Cancel', 'stedica-crm' ) }</Button>
					<Button variant="primary" isDestructive onClick={ merge } disabled={ ! other || busy } isBusy={ busy }>
						{ __( 'Merge', 'stedica-crm' ) }
					</Button>
				</div>
			</div>
		</Modal>
	);
}

export default function ContactDetail( { id } ) {
	const isPhone = useIsPhone();
	const stages = useStages();
	const owners = useOwnerOptions( __( 'Unassigned', 'stedica-crm' ) );
	const { fields: definitions } = contactFieldsResource.use();
	const companies = useCompanyOptions();
	const [ contact, setContact ] = useState( null );
	const [ error, setError ] = useState( null );
	const [ editing, setEditing ] = useState( false );
	const [ merging, setMerging ] = useState( false );
	const [ emailing, setEmailing ] = useState( false );
	const [ reloadKey, setReloadKey ] = useState( 0 );
	const emailData = useContactEmail( id, reloadKey );

	const load = useCallback(
		() =>
			get( 'contacts', id )
				.then( ( record ) => {
					setContact( record );
					setError( null );
				} )
				.catch( async ( rejection ) => setError( ( await normalizeError( rejection ) ).message ) ),
		[ id ]
	);
	useEffect( () => {
		load();
	}, [ load, reloadKey ] );

	const formFields = useMemo(
		() => [ ...contactCoreFields( { stages, owners, companies: companyOptions( companies ) } ), tagPickerField, ...customFieldDefs( definitions ) ],
		[ stages, owners, companies, definitions ]
	);

	if ( error ) {
		return (
			<div className="scrm-card">
				<p role="alert">{ error }</p>
				<Button variant="secondary" icon={ chevronLeft } href="#/contacts">{ __( 'Back to contacts', 'stedica-crm' ) }</Button>
			</div>
		);
	}
	if ( ! contact ) {
		return <Spinner />;
	}

	const digits = ( contact.phone || '' ).replace( /\D/g, '' );
	const refresh = () => setReloadKey( ( key ) => key + 1 );

	async function changeStage( stage ) {
		try {
			setContact( await update( 'contacts', contact.id, { lifecycle_stage: stage, version: contact.version } ) );
			refresh();
		} catch ( rejection ) {
			notify( ( await normalizeError( rejection ) ).message );
			refresh();
		}
	}

	async function destroy() {
		// eslint-disable-next-line no-alert
		if ( ! window.confirm( __( 'Delete this contact, with its notes, tasks and history? This cannot be undone.', 'stedica-crm' ) ) ) {
			return;
		}
		try {
			await remove( 'contacts', contact.id );
			notify( __( 'Deleted.', 'stedica-crm' ) );
			navigate( '/contacts' );
		} catch ( rejection ) {
			notify( ( await normalizeError( rejection ) ).message );
		}
	}

	const header = (
		<header className="scrm-record__header">
			<a className="scrm-record__back" href="#/contacts" aria-label={ __( 'Back to contacts', 'stedica-crm' ) }>
				←
			</a>
			<Avatar name={ contact.name } size={ 48 } />
			<div className="scrm-record__title">
				<h2>
					{ contact.name || __( '(no name)', 'stedica-crm' ) } <GradeBadge grade={ contact.grade } />
				</h2>
				<p>{ [ contact.job_title, contact.company_name ].filter( Boolean ).join( ' · ' ) }</p>
				<div className="scrm-chips">
					{ ( contact.tags || [] ).map( ( t ) => (
						<span key={ t.id } className="scrm-chip">{ t.name }</span>
					) ) }
					<QualityChips flags={ contact.quality } />
				</div>
			</div>
			<SelectControl
				className="scrm-record__stage"
				label={ __( 'Stage', 'stedica-crm' ) }
				value={ contact.lifecycle_stage }
				options={ stages }
				onChange={ changeStage }
				disabled={ ! can( 'edit' ) }
				__next40pxDefaultSize
				__nextHasNoMarginBottom
			/>
		</header>
	);

	const quick = (
		<div className="scrm-quick-actions">
			{ contact.phone && (
				<Button variant="secondary" href={ `tel:${ contact.phone }` } __next40pxDefaultSize>
					{ __( 'Call', 'stedica-crm' ) }
				</Button>
			) }
			{ contact.email &&
				( emailData?.can_send ? (
					<Button variant="secondary" icon={ envelope } onClick={ () => setEmailing( true ) } __next40pxDefaultSize>
						{ __( 'Email', 'stedica-crm' ) }
					</Button>
				) : (
					<Button variant="secondary" icon={ envelope } href={ mailto( contact.email ) } __next40pxDefaultSize>
						{ __( 'Email', 'stedica-crm' ) }
					</Button>
				) ) }
			{ digits.length >= 8 && (
				<Button variant="secondary" href={ `https://wa.me/${ digits }` } target="_blank" rel="noopener noreferrer" __next40pxDefaultSize>
					{ __( 'WhatsApp', 'stedica-crm' ) }
				</Button>
			) }
			{ can( 'edit' ) && (
				<Button variant="secondary" icon={ pencil } onClick={ () => setEditing( true ) } __next40pxDefaultSize>
					{ __( 'Edit', 'stedica-crm' ) }
				</Button>
			) }
			{ can( 'delete' ) && (
				<DropdownMenu icon={ moreVertical } label={ __( 'More actions', 'stedica-crm' ) }>
					{ ( { onClose } ) => (
						<MenuGroup>
							<MenuItem
								onClick={ () => {
									onClose();
									setMerging( true );
								} }
							>
								{ __( 'Merge a duplicate…', 'stedica-crm' ) }
							</MenuItem>
							<MenuItem
								isDestructive
								onClick={ () => {
									onClose();
									destroy();
								} }
							>
								{ __( 'Delete contact', 'stedica-crm' ) }
							</MenuItem>
						</MenuGroup>
					) }
				</DropdownMenu>
			) }
		</div>
	);

	const details = (
		<section className="scrm-card">
			<h2 className="scrm-card__title">{ __( 'Details', 'stedica-crm' ) }</h2>
			<Details contact={ contact } definitions={ definitions } owners={ owners } />
		</section>
	);
	const timeline = (
		<section className="scrm-card">
			<h2 className="scrm-card__title">{ __( 'Timeline', 'stedica-crm' ) }</h2>
			<Timeline parent="contacts" id={ contact.id } reloadKey={ reloadKey } canLog={ can( 'edit' ) } />
		</section>
	);
	const tasks = <Tasks contact={ contact } />;
	const consent = <ConsentCard contactId={ contact.id } onChanged={ refresh } />;
	const score = <ScoreCard contactId={ contact.id } reloadKey={ reloadKey } />;
	const website = <WebsiteCard contactId={ contact.id } />;
	const email = <EmailCard contactId={ contact.id } email={ emailData } onChanged={ refresh } />;
	const automations = <ContactAutomationsCard contactId={ contact.id } reloadKey={ reloadKey } />;
	const orders = data.woocommerce || data.edd || contact.orders_count > 0 ? <OrdersCard contactId={ contact.id } reloadKey={ reloadKey } /> : null;
	const deals = <DealsCard query={ { contact_id: contact.id } } defaults={ { contact_id: contact.id, contact_name: contact.name, company_id: contact.company_id ?? 0 } } />;
	const documents = <DocumentsCard query={ { contact_id: contact.id } } defaults={ { contact_id: contact.id, company_id: contact.company_id || null } } />;
	const portal = <PortalCard contact={ contact } onChanged={ refresh } />;
	const summary = <AiSummary type="contacts" id={ contact.id } />;
	const extensions = <ExtensionPanels object="contact" record={ contact } reloadKey={ reloadKey } onChanged={ refresh } />;

	return (
		<div className="scrm-record">
			{ header }
			<DuplicateNote contact={ contact } onMerged={ ( kept ) => ( kept === contact.id ? refresh() : navigate( `/contacts/${ kept }` ) ) } />
			{ quick }
			{ isPhone ? (
				<TabPanel
					className="scrm-tabs"
					tabs={ [
						{ name: 'timeline', title: __( 'Timeline', 'stedica-crm' ) },
						{ name: 'details', title: __( 'Details', 'stedica-crm' ) },
						{ name: 'deals', title: __( 'Deals', 'stedica-crm' ) },
						{ name: 'tasks', title: __( 'Tasks', 'stedica-crm' ) },
						{ name: 'website', title: __( 'Website', 'stedica-crm' ) },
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
									{ score }
									{ orders }
									{ details }
									{ email }
									{ automations }
									{ extensions }
									{ consent }
								</>
							),
							deals: (
								<>
									{ deals }
									{ documents }
									{ portal }
								</>
							),
							tasks,
							website,
						} )[ tab.name ]
					}
				</TabPanel>
			) : (
				<div className="scrm-record__columns">
					<div className="scrm-record__side">
						{ score }
						{ details }
						{ orders }
						{ email }
						{ automations }
						{ extensions }
						{ consent }
						{ deals }
						{ documents }
						{ portal }
						{ tasks }
					</div>
					<div className="scrm-record__main">
						{ summary }
						{ website }
						{ timeline }
					</div>
				</div>
			) }
			{ editing && (
				<RecordForm
					resource="contacts"
					title={ contact.name }
					record={ contact }
					fields={ formFields }
					formFields={ contactFormFields( definitions ) }
					onClose={ () => setEditing( false ) }
					onSaved={ ( saved ) => {
						setEditing( false );
						setContact( saved );
						tagsResource.refresh();
						notify( __( 'Contact saved.', 'stedica-crm' ) );
						refresh();
					} }
				/>
			) }
			{ emailing && (
				<SendEmailDialog
					contact={ contact }
					mailto={ mailto( contact.email ) }
					onClose={ ( sent ) => {
						setEmailing( false );
						if ( sent ) {
							refresh();
						}
					} }
				/>
			) }
			{ merging && (
				<MergeDialog
					contact={ contact }
					onClose={ ( merged ) => {
						setMerging( false );
						if ( merged ) {
							refresh();
						}
					} }
				/>
			) }
		</div>
	);
}
