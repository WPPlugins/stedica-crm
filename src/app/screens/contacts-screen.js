/**
 * Contacts: the list (quick filters, saved segments, the advanced filter, bulk actions,
 * export) and, at /contacts/12, the contact page.
 */
import { Button, SelectControl, VisuallyHidden } from '@wordpress/components';
import { useCallback, useEffect, useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { download, funnel, plus, upload } from '@wordpress/icons';
import { addQueryArgs } from '@wordpress/url';

import { list } from '../api';

import Avatar from '../components/avatar';
import Facets from '../components/facets';
import { GradeBadge } from '../components/score-card';
import { bulkActions } from '../components/bulk';
import RecordForm from '../components/record-form';
import RecordList, { viewToQuery } from '../components/record-list';
import SegmentBuilder, { mayChangeSegment, SegmentActions } from '../components/segment-builder';
import { DuplicatesView } from '../components/quality';
import { customFieldDefs } from '../custom-fields';
import data, { can } from '../data';
import { segmentLabel } from '../commerce';
import { builderToDefinition, quickFiltersToDefinition } from '../filters';
import { formatMoney } from '../money';
import { notify } from '../notices';
import { companyOptions, contactCoreFields, contactFormFields, tagPickerField } from './contact-fields';
import ContactDetail from './contact-detail';
import { contactFieldsResource, listsResource, segmentsResource, tagsResource, useOwnerOptions, useStages } from '../resources';
import { useCompanyOptions } from '../hooks';
import { navigate } from '../router';
import { useListFields } from '../extensions';
import { listSeparator, timeAgo } from '../i18n';

const PARAMS = { name: 'last_name' };

/**
 * The filter definition for one lifecycle stage.
 *
 * @param {string} stage Stage key.
 * @return {Object} Definition.
 */
const stageDefinition = ( stage ) => ( { match: 'all', conditions: [ { field: 'lifecycle_stage', op: 'in', value: [ stage ] } ] } );

/**
 * How many contacts each stage holds within the other filters, as one-click filters.
 *
 * @param {Object}   props          Props.
 * @param {Object[]} props.stages   Stages: { value, label }.
 * @param {string}   props.stage    The chosen stage, or ''.
 * @param {Function} props.onChange Called with a stage key, or ''.
 * @param {Object}   props.base     Query of the other filters.
 * @param {number}   props.reload   Reload key.
 * @return {Element} Stage filters.
 */
function StageFacets( { stages, stage, onChange, base, reload } ) {
	const [ counts, setCounts ] = useState( null );
	const key = JSON.stringify( base );

	useEffect( () => {
		let live = true;
		const query = JSON.parse( key );
		const other = query.filter ? JSON.parse( query.filter ) : [];
		const count = ( extra ) => {
			const filters = extra ? [ ...other, extra ] : other;
			return list( 'contacts', { ...query, filter: filters.length ? JSON.stringify( filters ) : undefined, per_page: 1, _fields: 'id' } )
				.then( ( result ) => result.totalItems )
				.catch( () => null );
		};
		Promise.all( [ count( null ), ...stages.map( ( s ) => count( stageDefinition( s.value ) ) ) ] ).then( ( [ all, ...each ] ) => {
			if ( live ) {
				setCounts( { all, ...Object.fromEntries( stages.map( ( s, i ) => [ s.value, each[ i ] ] ) ) } );
			}
		} );
		return () => {
			live = false;
		};
	}, [ key, reload, stages ] );

	if ( stages.length < 2 ) {
		return null;
	}
	const items = [ { value: '', label: __( 'All contacts', 'stedica-crm' ), count: counts?.all }, ...stages.map( ( s ) => ( { ...s, count: counts?.[ s.value ] } ) ) ];
	return <Facets items={ items } value={ stage } onChange={ onChange } label={ __( 'Filter by stage', 'stedica-crm' ) } />;
}
const TAGS_SHOWN = 2;

/**
 * Filter conditions carried by a link into the list.
 *
 * @param {URLSearchParams} query Route query.
 * @return {Array<Object>} Conditions.
 */
function linkConditions( query ) {
	if ( query.get( 'grade' ) ) {
		return [ { field: 'grade', op: 'in', value: [ query.get( 'grade' ) ] } ];
	}
	const rf = /^([1-5])([1-5])$/.exec( query.get( 'rf' ) || '' );
	if ( rf ) {
		return [
			{ field: 'rfm_r', op: 'eq', value: Number( rf[ 1 ] ) },
			{ field: 'rfm_f', op: 'eq', value: Number( rf[ 2 ] ) },
		];
	}
	if ( query.get( 'rfm' ) ) {
		return [ { field: 'rfm_segment', op: 'in', value: [ query.get( 'rfm' ) ] } ];
	}
	if ( query.get( 'quality' ) === 'any' ) {
		return [ { field: 'quality', op: 'is_not_empty', value: '' } ];
	}
	if ( query.get( 'quality' ) ) {
		return [ { field: 'quality', op: 'in', value: [ query.get( 'quality' ) ] } ];
	}
	return [];
}

function ContactsList( { query } ) {
	const stages = useStages();
	const owners = useOwnerOptions( __( 'Unassigned', 'stedica-crm' ) );
	const tags = tagsResource.use();
	const lists = listsResource.use();
	const segments = segmentsResource.use();
	const { fields: customDefinitions } = contactFieldsResource.use();
	const [ reloadKey, setReloadKey ] = useState( 0 );
	const companies = useCompanyOptions( reloadKey );
	const [ segment, setSegment ] = useState( Number( query.get( 'segment' ) ) || 0 );
	const [ stage, setStage ] = useState( query.get( 'stage' ) || '' );
	// Links from the grade matrix (?grade=A1) and the Store screen (?rf=52, ?rfm=champions)
	// open the list filtered.
	const [ advanced, setAdvanced ] = useState( () => {
		const conditions = linkConditions( query );
		return conditions.length ? { match: 'all', conditions, exclude: { match: 'any', conditions: [] } } : null;
	} );
	const [ builderOpen, setBuilderOpen ] = useState( false );
	const [ editingSegment, setEditingSegment ] = useState( false );
	const chosenSegment = segments.find( ( s ) => s.id === segment ) || null;
	const [ creating, setCreating ] = useState( query.get( 'new' ) === '1' );
	const [ currentQuery, setCurrentQuery ] = useState( {} );
	const companyFilter = Number( query.get( 'company' ) ) || 0;
	const extra = useListFields( 'contacts' );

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
						<Avatar name={ item.name } size={ 28 } />
						<span>{ item.name || __( '(no name)', 'stedica-crm' ) }</span>
					</span>
				),
			},
			...contactCoreFields( { stages, owners, companies: companyOptions( companies ) } ),
			{
				id: 'tag_ids',
				label: __( 'Tags', 'stedica-crm' ),
				type: 'array',
				elements: tags.map( ( t ) => ( { value: t.id, label: t.name } ) ),
				enableSorting: false,
				filterBy: { operators: [ 'isAny', 'isAll', 'isNone' ] },
				// Two tags per row; the rest are counted, with their names on hover.
				render: ( { item } ) => {
					const all = item.tags || [];
					const rest = all.slice( TAGS_SHOWN );
					return (
						<span className="scrm-chips">
							{ all.slice( 0, TAGS_SHOWN ).map( ( t ) => (
								<span key={ t.id } className="scrm-chip">{ t.name }</span>
							) ) }
							{ rest.length > 0 && (
								<span className="scrm-chip" title={ rest.map( ( t ) => t.name ).join( listSeparator() ) }>
									<span aria-hidden="true">+{ rest.length }</span>
									<VisuallyHidden>{ rest.map( ( t ) => t.name ).join( listSeparator() ) }</VisuallyHidden>
								</span>
							) }
						</span>
					);
				},
			},
			{
				id: 'lists',
				label: __( 'Lists', 'stedica-crm' ),
				type: 'array',
				elements: lists.map( ( l ) => ( { value: l.id, label: l.name } ) ),
				enableSorting: false,
				filterBy: { operators: [ 'isAny', 'isNone' ] },
				getValue: ( { item } ) => ( item.lists || [] ).filter( ( m ) => m.status === 'subscribed' ).map( ( m ) => m.id ),
				render: ( { item } ) => ( item.lists || [] ).filter( ( m ) => m.status === 'subscribed' ).map( ( m ) => m.name ).join( listSeparator() ) || '—',
			},
			{
				id: 'updated_at',
				label: __( 'Updated', 'stedica-crm' ),
				type: 'datetime',
				filterBy: false,
				render: ( { item } ) => ( item.updated_at ? timeAgo( item.updated_at ) : '' ),
			},
			{
				id: 'grade',
				label: __( 'Grade', 'stedica-crm' ),
				type: 'text',
				filterBy: false,
				render: ( { item } ) => ( item.grade ? <GradeBadge grade={ item.grade } /> : '—' ),
			},
			{
				id: 'engagement_score',
				label: __( 'Engagement', 'stedica-crm' ),
				type: 'integer',
				filterBy: false,
				render: ( { item } ) => item.engagement_score,
			},
			{
				id: 'source',
				label: __( 'Source', 'stedica-crm' ),
				type: 'text',
				enableSorting: false,
				filterBy: false,
				render: ( { item } ) => item.source || '—',
			},
			{
				id: 'last_seen_at',
				label: __( 'Last seen', 'stedica-crm' ),
				type: 'datetime',
				filterBy: false,
				render: ( { item } ) => ( item.last_seen_at ? timeAgo( item.last_seen_at ) : '—' ),
			},
			...( data.woocommerce || data.edd
				? [
						{
							id: 'total_spent',
							label: __( 'Lifetime value', 'stedica-crm' ),
							type: 'number',
							filterBy: false,
							render: ( { item } ) => ( item.orders_count > 0 ? formatMoney( item.total_spent ) : '—' ),
						},
						{
							id: 'orders_count',
							label: __( 'Orders', 'stedica-crm' ),
							type: 'integer',
							filterBy: false,
							render: ( { item } ) => item.orders_count,
						},
						{
							id: 'last_order_at',
							label: __( 'Last order', 'stedica-crm' ),
							type: 'datetime',
							filterBy: false,
							render: ( { item } ) => ( item.last_order_at ? timeAgo( item.last_order_at ) : '—' ),
						},
						{
							id: 'rfm_segment',
							label: __( 'RFM segment', 'stedica-crm' ),
							type: 'text',
							enableSorting: false,
							filterBy: false,
							render: ( { item } ) => segmentLabel( item.rfm_segment ) || '—',
						},
				  ]
				: [] ),
			...customFieldDefs( customDefinitions ),
			// Fields an extension added: shown and filtered, never edited here.
			...extra.map( ( item ) => ( { enableSorting: false, ...item.field, readOnly: true } ) ),
		],
		[ stages, owners, companies, tags, lists, customDefinitions, extra ]
	);
	const shown = useMemo( () => extra.filter( ( item ) => item.visible ).map( ( item ) => item.id ), [ extra ] );

	// Saved segment, quick filters, the advanced filter and a company link combine: all must match.
	const toQuery = useCallback(
		( view, params ) => {
			const base = viewToQuery( { ...view, filters: [] }, params );
			const definitions = [ quickFiltersToDefinition( view.filters ), advanced ? builderToDefinition( advanced ) : null, stage ? stageDefinition( stage ) : null ].filter( Boolean );
			if ( segment ) {
				base.segment = segment;
			}
			if ( definitions.length ) {
				base.filter = JSON.stringify( definitions );
			}
			if ( companyFilter ) {
				base.company_id = companyFilter;
			}
			return base;
		},
		[ segment, advanced, companyFilter, stage ]
	);

	// The stage tiles count within every other filter, so they leave their own one out.
	const facetBase = useMemo( () => {
		const own = stage ? JSON.stringify( stageDefinition( stage ) ) : null;
		const other = ( currentQuery.filter ? JSON.parse( currentQuery.filter ) : [] ).filter( ( d ) => JSON.stringify( d ) !== own );
		const base = { segment: currentQuery.segment, company_id: currentQuery.company_id, search: currentQuery.search };
		if ( other.length ) {
			base.filter = JSON.stringify( other );
		}
		return Object.fromEntries( Object.entries( base ).filter( ( [ , v ] ) => v !== undefined && v !== '' ) );
	}, [ currentQuery, stage ] );

	const reload = () => setReloadKey( ( key ) => key + 1 );
	const actions = useMemo(
		() => [
			...bulkActions( { edit: can( 'edit' ), delete: can( 'delete' ), automate: can( 'automate' ) }, () => {
				reload();
				tagsResource.refresh();
				listsResource.refresh();
			} ),
			...( can( 'export' )
				? [
						{
							id: 'export_selected',
							label: __( 'Export selected', 'stedica-crm' ),
							supportsBulk: true,
							callback: ( items ) => {
								window.location.href = addQueryArgs( data.urls.export, { ids: items.map( ( i ) => i.id ).join( ',' ) } );
							},
						},
				  ]
				: [] ),
		],
		[]
	);

	const exportUrl = addQueryArgs( data.urls.export, {
		segment: currentQuery.segment,
		filter: currentQuery.filter,
		search: currentQuery.search,
	} );
	const activeConditions = advanced ? builderToDefinition( advanced )?.conditions?.length ?? 0 : 0;

	return (
		<>
			<div className="scrm-toolbar">
				{ can( 'edit' ) && (
					<Button variant="primary" icon={ plus } onClick={ () => setCreating( true ) } __next40pxDefaultSize>
						{ __( 'Add contact', 'stedica-crm' ) }
					</Button>
				) }
				<SelectControl
					label={ __( 'Segment', 'stedica-crm' ) }
					hideLabelFromVision
					value={ String( segment ) }
					options={ [ { value: '0', label: __( 'All contacts', 'stedica-crm' ) }, ...segments.map( ( s ) => ( { value: String( s.id ), label: s.name } ) ) ] }
					onChange={ ( value ) => setSegment( Number( value ) ) }
					__next40pxDefaultSize
					__nextHasNoMarginBottom
				/>
				{ mayChangeSegment( chosenSegment ) && <SegmentActions segment={ chosenSegment } onEditFilter={ () => setEditingSegment( true ) } onDeleted={ () => setSegment( 0 ) } /> }
				<Button variant={ advanced ? 'primary' : 'secondary' } icon={ funnel } onClick={ () => setBuilderOpen( true ) } __next40pxDefaultSize>
					{ advanced
						? /* translators: %d: number of conditions. */ sprintf( __( 'Advanced filter (%d)', 'stedica-crm' ), activeConditions )
						: __( 'Advanced filter', 'stedica-crm' ) }
				</Button>
				<span className="scrm-toolbar__spacer" />
				<Button variant="tertiary" href="#/contacts/duplicates" __next40pxDefaultSize>
					{ __( 'Possible duplicates', 'stedica-crm' ) }
				</Button>
				{ can( 'import' ) && (
					<Button variant="tertiary" icon={ upload } href="#/import" __next40pxDefaultSize>
						{ __( 'Import', 'stedica-crm' ) }
					</Button>
				) }
				{ can( 'export' ) && (
					<Button variant="tertiary" icon={ download } href={ exportUrl } __next40pxDefaultSize>
						{ __( 'Export', 'stedica-crm' ) }
					</Button>
				) }
			</div>
			{ companyFilter > 0 && (
				<p className="scrm-filter-note">
					{ __( 'Showing the contacts of one company.', 'stedica-crm' ) }{ ' ' }
					<a href="#/contacts">{ __( 'Show all', 'stedica-crm' ) }</a>
				</p>
			) }
			<StageFacets stages={ stages } stage={ stage } onChange={ setStage } base={ facetBase } reload={ reloadKey } />
			<RecordList
				resource="contacts"
				fields={ fields }
				params={ PARAMS }
				reloadKey={ reloadKey }
				resetPageKey={ `${ segment }:${ stage }:${ JSON.stringify( advanced ) }` }
				actions={ actions }
				toQuery={ toQuery }
				onQueryChange={ setCurrentQuery }
				onOpen={ ( item ) => navigate( `/contacts/${ item.id }` ) }
				initialView={ {
					type: 'table',
					search: '',
					filters: [],
					page: 1,
					perPage: 25,
					sort: { field: 'updated_at', direction: 'desc' },
					titleField: 'name',
					fields: [ 'email', 'company_id', 'lifecycle_stage', 'grade', ...( data.woocommerce || data.edd ? [ 'total_spent' ] : [] ), 'tag_ids', ...shown ],
				} }
				empty={ <p className="scrm-empty">{ __( 'No contacts match. Add one, import a file, or change the filters.', 'stedica-crm' ) }</p> }
			/>
			{ builderOpen && (
				<SegmentBuilder
					initial={ advanced }
					onClose={ () => setBuilderOpen( false ) }
					onApply={ ( builder, savedSegment ) => {
						setAdvanced( builder );
						if ( savedSegment ) {
							setSegment( savedSegment );
							setAdvanced( null );
						}
						setBuilderOpen( false );
					} }
				/>
			) }
			{ editingSegment && chosenSegment && (
				<SegmentBuilder
					segment={ chosenSegment }
					onClose={ () => setEditingSegment( false ) }
					onApply={ ( builder ) => {
						setEditingSegment( false );
						if ( builder ) {
							setAdvanced( builder );
						}
						setReloadKey( ( key ) => key + 1 );
					} }
				/>
			) }
			{ creating && (
				<RecordForm
					resource="contacts"
					title={ __( 'Add contact', 'stedica-crm' ) }
					record={ null }
					defaults={ { lifecycle_stage: stages.find( ( s ) => s.value === 'lead' ) ? 'lead' : stages[ 0 ]?.value, owner_id: data.user?.id ?? 0, company_id: companyFilter, tag_ids: [], fields: {} } }
					fields={ [ ...fields, tagPickerField ] }
					formFields={ contactFormFields( customDefinitions ) }
					onClose={ () => setCreating( false ) }
					onSaved={ ( saved ) => {
						notify( __( 'Contact saved.', 'stedica-crm' ) );
						tagsResource.refresh();
						navigate( `/contacts/${ saved.id }` );
					} }
				/>
			) }
		</>
	);
}

export default function ContactsScreen( { rest, query } ) {
	if ( rest[ 0 ] === 'duplicates' ) {
		return <DuplicatesView />;
	}
	const id = Number( rest[ 0 ] );
	return id > 0 ? <ContactDetail id={ id } /> : <ContactsList query={ query } />;
}
