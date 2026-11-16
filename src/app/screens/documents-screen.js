/**
 * Quotes and invoices: one list per type, filtered by state. /documents/7 is the editor.
 */
import { Button, Spinner } from '@wordpress/components';
import { lazy, Suspense, useCallback, useEffect, useMemo, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { caution, check, page, payment, plus } from '@wordpress/icons';

import { request } from '../api';
import Facets, { useCounts } from '../components/facets';
import Kpis from '../components/kpi';

import { clientName, DOCUMENT_STATES, documentName, NewDocument, StateChip, stateLabel } from '../components/documents';
import { formatDate } from '../components/deals';
import RecordList from '../components/record-list';
import { can } from '../data';
import { formatMoney } from '../money';
import { useOwnerOptions } from '../resources';
import { navigate } from '../router';
import { timeAgo } from '../i18n';

const DocumentDetail = lazy( () => import( /* webpackChunkName: "document" */ './document-detail' ) );

/**
 * Quotes and invoices at a glance: what was quoted and accepted lately, and what is still owed.
 *
 * @return {Element|null} Figures.
 */
function DocumentFigures() {
	const [ report, setReport ] = useState( null );
	useEffect( () => {
		request( '/reports/documents' )
			.then( setReport )
			.catch( () => setReport( null ) );
	}, [] );
	if ( ! report?.has_documents ) {
		return null;
	}
	const { totals, currency } = report;
	return (
		<Kpis
			label={ __( 'Quotes and invoices figures', 'stedica-crm' ) }
			tiles={ [
				{
					key: 'quoted',
					label: __( 'Quoted', 'stedica-crm' ),
					value: formatMoney( totals.quoted, currency ),
					note: /* translators: %d: number of quotes. */ sprintf( _n( '%d quote in the last 90 days', '%d quotes in the last 90 days', totals.quotes, 'stedica-crm' ), totals.quotes ),
					icon: page,
					tone: 'blue',
				},
				{
					key: 'accepted',
					label: __( 'Accepted', 'stedica-crm' ),
					value: formatMoney( totals.accepted_value, currency ),
					note: /* translators: %d: number of quotes. */ sprintf( _n( '%d quote accepted in the last 90 days', '%d quotes accepted in the last 90 days', totals.accepted, 'stedica-crm' ), totals.accepted ),
					icon: check,
					tone: 'green',
				},
				{
					key: 'outstanding',
					label: __( 'Still owed', 'stedica-crm' ),
					value: formatMoney( totals.outstanding, currency ),
					note: /* translators: %d: number of invoices. */ sprintf( _n( '%d open invoice', '%d open invoices', totals.open_invoices, 'stedica-crm' ), totals.open_invoices ),
					icon: payment,
					tone: 'amber',
					href: '#/documents?type=invoice',
				},
				{
					key: 'overdue',
					label: __( 'Overdue', 'stedica-crm' ),
					value: formatMoney( totals.overdue, currency ),
					note: /* translators: %d: number of invoices. */ sprintf( _n( '%d invoice past its due date', '%d invoices past their due date', totals.overdue_invoices, 'stedica-crm' ), totals.overdue_invoices ),
					icon: caution,
					tone: totals.overdue_invoices > 0 ? 'red' : 'green',
					href: '#/documents?type=invoice&state=overdue',
				},
			] }
		/>
	);
}

function DocumentsList( { type, initialState = '' } ) {
	const [ state, setState ] = useState( DOCUMENT_STATES[ type ].includes( initialState ) ? initialState : '' );
	const counts = useCounts( 'documents', [ { value: '', query: { type } }, ...DOCUMENT_STATES[ type ].map( ( value ) => ( { value, query: { type, state: value } } ) ) ], type );
	const owners = useOwnerOptions( __( 'Unassigned', 'stedica-crm' ) );
	const fields = useMemo(
		() => [
			{
				id: 'number',
				label: type === 'invoice' ? __( 'Invoice', 'stedica-crm' ) : __( 'Quote', 'stedica-crm' ),
				type: 'text',
				enableHiding: false,
				filterBy: false,
				// The row itself opens the document: a link here would nest inside its button.
				render: ( { item } ) => item.number || documentName( item ),
			},
			{
				id: 'state',
				label: __( 'State', 'stedica-crm' ),
				type: 'text',
				elements: DOCUMENT_STATES[ type ].map( ( value ) => ( { value, label: stateLabel( value ) } ) ),
				enableSorting: false,
				// The state buttons above the list filter by state.
				filterBy: false,
				render: ( { item } ) => <StateChip state={ item.state } />,
			},
			{
				id: 'client',
				label: __( 'Client', 'stedica-crm' ),
				type: 'text',
				enableSorting: false,
				filterBy: false,
				render: ( { item } ) => clientName( item ) || '—',
			},
			{
				id: 'title',
				label: __( 'Title', 'stedica-crm' ),
				type: 'text',
				filterBy: false,
				render: ( { item } ) => item.title || '—',
			},
			{
				id: 'total',
				label: __( 'Total', 'stedica-crm' ),
				type: 'number',
				filterBy: false,
				render: ( { item } ) => formatMoney( item.total, item.currency ),
			},
			...( type === 'invoice'
				? [
						{
							id: 'balance',
							label: __( 'Balance due', 'stedica-crm' ),
							type: 'number',
							enableSorting: false,
							filterBy: false,
							render: ( { item } ) => ( [ 'issued', 'partial', 'overdue' ].includes( item.state ) ? formatMoney( item.balance, item.currency ) : '—' ),
						},
				  ]
				: [] ),
			{
				id: 'issue_date',
				label: __( 'Date', 'stedica-crm' ),
				type: 'date',
				filterBy: false,
				render: ( { item } ) => formatDate( item.issue_date ) || '—',
			},
			{
				id: 'due_date',
				label: type === 'invoice' ? __( 'Due', 'stedica-crm' ) : __( 'Valid until', 'stedica-crm' ),
				type: 'date',
				filterBy: false,
				render: ( { item } ) => <span className={ [ 'overdue', 'expired' ].includes( item.state ) ? 'scrm-late' : '' }>{ formatDate( item.due_date ) || '—' }</span>,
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
		[ type, owners ]
	);
	const toQuery = useCallback(
		( view ) => {
			const query = { page: view.page || 1, per_page: view.perPage || 25, type };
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
				query[ filter.field === 'owner_id' ? 'owner' : filter.field ] = String( filter.value );
			}
			if ( state ) {
				query.state = state;
			}
			return query;
		},
		[ type, state ]
	);
	return (
		<>
			<Facets
				label={ __( 'Filter by state', 'stedica-crm' ) }
				value={ state }
				onChange={ setState }
				items={ [ { value: '', label: type === 'invoice' ? __( 'All invoices', 'stedica-crm' ) : __( 'All quotes', 'stedica-crm' ), count: counts?.[ '' ] ?? undefined }, ...DOCUMENT_STATES[ type ].map( ( value ) => ( { value, label: stateLabel( value ), count: counts?.[ value ] ?? undefined } ) ) ] }
			/>
			<RecordList
				key={ type }
				resetPageKey={ state }
				resource="documents"
				fields={ fields }
				toQuery={ toQuery }
				onOpen={ ( item ) => navigate( `/documents/${ item.id }` ) }
				initialView={ {
					type: 'table',
					search: '',
					filters: [],
					page: 1,
					perPage: 25,
					sort: { field: 'updated_at', direction: 'desc' },
					titleField: 'number',
					fields: type === 'invoice' ? [ 'state', 'client', 'total', 'balance', 'due_date' ] : [ 'state', 'client', 'title', 'total', 'due_date' ],
				} }
				empty={
					<p className="scrm-empty">
						{ type === 'invoice' ? __( 'No invoices match.', 'stedica-crm' ) : __( 'No quotes match.', 'stedica-crm' ) }
					</p>
				}
			/>
		</>
	);
}

function DocumentsHome( { query } ) {
	const [ type, setType ] = useState( query.get( 'type' ) === 'invoice' ? 'invoice' : 'quote' );
	const [ adding, setAdding ] = useState( query.get( 'new' ) === '1' );

	const choose = ( next ) => {
		setType( next );
		window.history.replaceState( null, '', `#/documents${ next === 'invoice' ? '?type=invoice' : '' }` );
	};

	return (
		<div className="scrm-documents">
			<div className="scrm-toolbar">
				{ can( 'edit' ) && (
					<Button variant="primary" icon={ plus } onClick={ () => setAdding( true ) } __next40pxDefaultSize>
						{ type === 'invoice' ? __( 'New invoice', 'stedica-crm' ) : __( 'New quote', 'stedica-crm' ) }
					</Button>
				) }
				<div className="scrm-segmented" role="tablist" aria-label={ __( 'Quotes or invoices', 'stedica-crm' ) }>
					{ [
						[ 'quote', __( 'Quotes', 'stedica-crm' ) ],
						[ 'invoice', __( 'Invoices', 'stedica-crm' ) ],
					].map( ( [ value, label ] ) => (
						<button key={ value } type="button" role="tab" aria-selected={ type === value } className={ type === value ? 'is-active' : '' } onClick={ () => choose( value ) }>
							{ label }
						</button>
					) ) }
				</div>
			</div>
			{ can( 'reports' ) && <DocumentFigures /> }
			<DocumentsList key={ type } type={ type } initialState={ query.get( 'state' ) || '' } />
			{ adding && <NewDocument type={ type } onClose={ () => setAdding( false ) } /> }
		</div>
	);
}

export default function DocumentsScreen( { rest, query } ) {
	const id = Number( rest[ 0 ] );
	if ( id > 0 ) {
		return (
			<Suspense fallback={ <Spinner /> }>
				<DocumentDetail key={ id } id={ id } />
			</Suspense>
		);
	}
	// Keyed by the type in the address, so editing the address switches the list too.
	return <DocumentsHome key={ query.get( 'type' ) === 'invoice' ? 'invoice' : 'quote' } query={ query } />;
}
