/**
 * Filters: the catalogue the advanced builder offers, and the translation of DataViews'
 * quick filters into segment conditions. The server compiles both; nothing is filtered in
 * the browser.
 */
import { __ } from '@wordpress/i18n';

import { rfmSegments } from './commerce';
import { qualityOptions } from './components/quality';
import { consentPurposes } from './consent';
import data from './data';
import { filterFields, suppressionReasonTypes } from './extensions';

const TEXT_OPS = () => [
	{ value: 'contains', label: __( 'contains', 'stedica-crm' ) },
	{ value: 'not_contains', label: __( 'does not contain', 'stedica-crm' ) },
	{ value: 'is', label: __( 'is', 'stedica-crm' ) },
	{ value: 'is_not', label: __( 'is not', 'stedica-crm' ) },
	{ value: 'starts_with', label: __( 'starts with', 'stedica-crm' ) },
	{ value: 'is_empty', label: __( 'is empty', 'stedica-crm' ) },
	{ value: 'is_not_empty', label: __( 'is not empty', 'stedica-crm' ) },
];

const CHOICE_OPS = () => [
	{ value: 'in', label: __( 'is any of', 'stedica-crm' ) },
	{ value: 'not_in', label: __( 'is none of', 'stedica-crm' ) },
];

const DATE_OPS = () => [
	{ value: 'in_last_days', label: __( 'in the last N days', 'stedica-crm' ) },
	{ value: 'not_in_last_days', label: __( 'not in the last N days', 'stedica-crm' ) },
	{ value: 'before', label: __( 'before', 'stedica-crm' ) },
	{ value: 'after', label: __( 'after', 'stedica-crm' ) },
];

/** Every grade, best first. */
export const GRADES = [ 'A', 'B', 'C', 'D' ].flatMap( ( letter ) => [ 1, 2, 3, 4 ].map( ( level ) => `${ letter }${ level }` ) );

/**
 * Email address types, as the CRM sorts them.
 *
 * @return {Array<{value: string, label: string}>} Types.
 */
export const emailTypes = () => [
	{ value: 'business', label: __( 'Business', 'stedica-crm' ) },
	{ value: 'free', label: __( 'Free (Gmail, Outlook…)', 'stedica-crm' ) },
	{ value: 'role', label: __( 'Shared mailbox (info@, sales@)', 'stedica-crm' ) },
	{ value: 'disposable', label: __( 'Disposable', 'stedica-crm' ) },
];

/** Operators that take no value. */
export const NO_VALUE = [ 'is_empty', 'is_not_empty', 'is_true', 'is_false', 'has_open', 'has_overdue', 'has_none_open', 'clicked_7', 'clicked_30', 'clicked_90', 'not_clicked_90' ];

/**
 * Everything the advanced builder can filter on.
 *
 * @param {Object}  sources               Live data: stages, owners, tags, lists, fields, pageGroups, store, campaigns, automations.
 * @param {boolean} [sources.forScoring]  Leave out sensitive custom fields (scoring may not use them).
 * @return {Array<Object>} Fields: { id, label, group, ops, input, options? }.
 */
export function filterCatalog( { stages, owners, tags, lists, fields, pageGroups = [], store = { products: [], categories: [] }, campaigns = [], automations = [], forScoring = false } ) {
	const contact = __( 'Contact', 'stedica-crm' );
	const company = __( 'Company', 'stedica-crm' );
	const activity = __( 'Activity', 'stedica-crm' );
	const website = __( 'Website and consent', 'stedica-crm' );
	const scoring = __( 'Score', 'stedica-crm' );
	const scoreOps = () => [
		{ value: 'gte', label: '≥' },
		{ value: 'gt', label: '>' },
		{ value: 'lte', label: '≤' },
		{ value: 'lt', label: '<' },
		{ value: 'eq', label: '=' },
	];
	const custom = __( 'Custom fields', 'stedica-crm' );
	const text = ( id, label, group = contact ) => ( { id, label, group, ops: TEXT_OPS(), input: 'text' } );

	const catalog = [
		text( 'first_name', __( 'First name', 'stedica-crm' ) ),
		text( 'last_name', __( 'Last name', 'stedica-crm' ) ),
		text( 'email', __( 'Email', 'stedica-crm' ) ),
		text( 'phone', __( 'Phone', 'stedica-crm' ) ),
		text( 'job_title', __( 'Job title', 'stedica-crm' ) ),
		{ id: 'lifecycle_stage', label: __( 'Stage', 'stedica-crm' ), group: contact, ops: CHOICE_OPS(), input: 'multi', options: stages },
		{
			id: 'owner_id',
			label: __( 'Owner', 'stedica-crm' ),
			group: contact,
			ops: [
				{ value: 'is', label: __( 'is any of', 'stedica-crm' ) },
				{ value: 'is_not', label: __( 'is none of', 'stedica-crm' ) },
				{ value: 'is_empty', label: __( 'is unassigned', 'stedica-crm' ) },
			],
			input: 'multi',
			options: owners.map( ( o ) => ( { value: o.id, label: o.name } ) ),
		},
		{ id: 'created_at', label: __( 'Created', 'stedica-crm' ), group: contact, ops: DATE_OPS(), input: 'date' },
		{ id: 'updated_at', label: __( 'Updated', 'stedica-crm' ), group: contact, ops: DATE_OPS(), input: 'date' },
		{
			id: 'tag',
			label: __( 'Tags', 'stedica-crm' ),
			group: contact,
			ops: [
				{ value: 'has_any', label: __( 'has any of', 'stedica-crm' ) },
				{ value: 'has_all', label: __( 'has all of', 'stedica-crm' ) },
				{ value: 'has_none', label: __( 'has none of', 'stedica-crm' ) },
			],
			input: 'multi',
			options: tags.map( ( t ) => ( { value: t.id, label: t.name } ) ),
		},
		{
			id: 'list',
			label: __( 'List', 'stedica-crm' ),
			group: contact,
			ops: [
				{ value: 'in_list', label: __( 'is subscribed to', 'stedica-crm' ) },
				{ value: 'not_in_list', label: __( 'is not subscribed to', 'stedica-crm' ) },
				{ value: 'unsubscribed', label: __( 'unsubscribed from', 'stedica-crm' ) },
				{ value: 'pending', label: __( 'is waiting to confirm', 'stedica-crm' ) },
			],
			input: 'single',
			options: lists.map( ( l ) => ( { value: l.id, label: l.name } ) ),
		},
		{
			id: 'task',
			label: __( 'Tasks', 'stedica-crm' ),
			group: activity,
			ops: [
				{ value: 'has_open', label: __( 'has an open task', 'stedica-crm' ) },
				{ value: 'has_overdue', label: __( 'has an overdue task', 'stedica-crm' ) },
				{ value: 'has_none_open', label: __( 'has no open task', 'stedica-crm' ) },
			],
			input: 'none',
		},
		{
			id: 'deal',
			label: __( 'Deals', 'stedica-crm' ),
			group: activity,
			ops: [
				{ value: 'has_open', label: __( 'is on an open deal', 'stedica-crm' ) },
				{ value: 'has_won', label: __( 'is on a won deal', 'stedica-crm' ) },
				{ value: 'has_lost', label: __( 'is on a lost deal', 'stedica-crm' ) },
				{ value: 'has_none', label: __( 'is on no deal', 'stedica-crm' ) },
			],
			input: 'none',
		},
		{
			id: 'consent',
			label: __( 'Consent', 'stedica-crm' ),
			group: website,
			ops: [
				{ value: 'granted', label: __( 'was given for', 'stedica-crm' ) },
				{ value: 'withdrawn', label: __( 'was withdrawn for', 'stedica-crm' ) },
				{ value: 'objected', label: __( 'was objected to for', 'stedica-crm' ) },
				{ value: 'none', label: __( 'was never recorded for', 'stedica-crm' ) },
			],
			input: 'single',
			options: Object.entries( consentPurposes() ).map( ( [ value, label ] ) => ( { value, label } ) ),
		},
		text( 'source', __( 'Source', 'stedica-crm' ), website ),
		{ id: 'last_seen_at', label: __( 'Last seen on the website', 'stedica-crm' ), group: website, ops: DATE_OPS(), input: 'date' },
		{
			id: 'page_group',
			label: __( 'Page group', 'stedica-crm' ),
			group: website,
			ops: [
				{ value: 'visited_7', label: __( 'visited in the last 7 days', 'stedica-crm' ) },
				{ value: 'visited_30', label: __( 'visited in the last 30 days', 'stedica-crm' ) },
				{ value: 'visited_90', label: __( 'visited in the last 90 days', 'stedica-crm' ) },
				{ value: 'not_visited_30', label: __( 'not visited in the last 30 days', 'stedica-crm' ) },
			],
			input: 'single',
			options: pageGroups.map( ( g ) => ( { value: g.key, label: g.name } ) ),
		},
		{ id: 'searched', label: __( 'Searched the site for', 'stedica-crm' ), group: website, ops: [ { value: 'contains', label: __( 'contains', 'stedica-crm' ) } ], input: 'text' },
		{
			id: 'email_type',
			label: __( 'Email address type', 'stedica-crm' ),
			group: contact,
			ops: CHOICE_OPS(),
			input: 'multi',
			options: emailTypes(),
		},
		{
			id: 'quality',
			label: __( 'Data quality', 'stedica-crm' ),
			group: contact,
			ops: [
				{ value: 'in', label: __( 'has any of', 'stedica-crm' ) },
				{ value: 'not_in', label: __( 'has none of', 'stedica-crm' ) },
				{ value: 'is_not_empty', label: __( 'has any issue', 'stedica-crm' ) },
				{ value: 'is_empty', label: __( 'has no issue', 'stedica-crm' ) },
			],
			input: 'multi',
			options: qualityOptions(),
		},
		...( forScoring
			? []
			: [
					{ id: 'grade', label: __( 'Grade', 'stedica-crm' ), group: scoring, ops: CHOICE_OPS(), input: 'multi', options: GRADES.map( ( g ) => ( { value: g, label: g } ) ) },
					{ id: 'fit_score', label: __( 'Fit score', 'stedica-crm' ), group: scoring, ops: scoreOps(), input: 'number' },
					{ id: 'engagement_score', label: __( 'Engagement score', 'stedica-crm' ), group: scoring, ops: scoreOps(), input: 'number' },
			  ] ),
		...emailFilters( campaigns ),
		...( forScoring ? [] : automationFilters( automations ) ),
		...( data.orders ? storeFilters( store, scoreOps ) : [] ),
		text( 'company_name', __( 'Company name', 'stedica-crm' ), company ),
		text( 'company_country', __( 'Company country', 'stedica-crm' ), company ),
		text( 'company_industry', __( 'Company industry', 'stedica-crm' ), company ),
	];

	for ( const field of fields ) {
		if ( forScoring && field.is_sensitive ) {
			continue;
		}
		const id = `cf:${ field.key }`;
		switch ( field.type ) {
			case 'number':
				catalog.push( {
					id,
					label: field.label,
					group: custom,
					input: 'number',
					ops: [
						{ value: 'eq', label: '=' },
						{ value: 'gt', label: '>' },
						{ value: 'gte', label: '≥' },
						{ value: 'lt', label: '<' },
						{ value: 'lte', label: '≤' },
						{ value: 'is_empty', label: __( 'is empty', 'stedica-crm' ) },
						{ value: 'is_not_empty', label: __( 'is not empty', 'stedica-crm' ) },
					],
				} );
				break;
			case 'date':
				catalog.push( {
					id,
					label: field.label,
					group: custom,
					input: 'date',
					ops: [
						{ value: 'on', label: __( 'on', 'stedica-crm' ) },
						{ value: 'before', label: __( 'before', 'stedica-crm' ) },
						{ value: 'after', label: __( 'after', 'stedica-crm' ) },
						{ value: 'in_next_days', label: __( 'in the next N days', 'stedica-crm' ) },
						{ value: 'in_last_days', label: __( 'in the last N days', 'stedica-crm' ) },
						{ value: 'is_empty', label: __( 'is empty', 'stedica-crm' ) },
					],
				} );
				break;
			case 'select':
				catalog.push( { id, label: field.label, group: custom, input: 'multi', options: field.options, ops: [ ...CHOICE_OPS(), { value: 'is_empty', label: __( 'is empty', 'stedica-crm' ) } ] } );
				break;
			case 'multiselect':
				catalog.push( {
					id,
					label: field.label,
					group: custom,
					input: 'multi',
					options: field.options,
					ops: [
						{ value: 'has_any', label: __( 'has any of', 'stedica-crm' ) },
						{ value: 'has_all', label: __( 'has all of', 'stedica-crm' ) },
						{ value: 'has_none', label: __( 'has none of', 'stedica-crm' ) },
					],
				} );
				break;
			case 'checkbox':
				catalog.push( {
					id,
					label: field.label,
					group: custom,
					input: 'none',
					ops: [
						{ value: 'is_true', label: __( 'is yes', 'stedica-crm' ) },
						{ value: 'is_false', label: __( 'is no', 'stedica-crm' ) },
						{ value: 'is_empty', label: __( 'is not set', 'stedica-crm' ) },
					],
				} );
				break;
			default:
				catalog.push( text( id, field.label, custom ) );
		}
	}
	const known = new Set( catalog.map( ( field ) => field.id ) );
	for ( const field of filterFields.all() ) {
		if ( ! known.has( field.id ) && ( ! forScoring || false !== field.forScoring ) ) {
			catalog.push( field );
		}
	}
	return catalog;
}

/**
 * Filters on products and categories bought: only this site's own store has a list to choose from.
 *
 * @param {string} group Group label.
 * @param {Object} store Products and categories.
 * @return {Array<Object>} Fields.
 */
function boughtFilters( group, store ) {
	const ops = () => [
		{ value: 'has_any', label: __( 'has bought any of', 'stedica-crm' ) },
		{ value: 'has_none', label: __( 'has bought none of', 'stedica-crm' ) },
	];
	return [
		{ id: 'bought', label: __( 'Products', 'stedica-crm' ), group, ops: ops(), input: 'multi', options: store.products },
		{ id: 'bought_category', label: __( 'Product categories', 'stedica-crm' ), group, ops: ops(), input: 'multi', options: store.categories },
	];
}

/**
 * What customers bought and how they buy, from the WooCommerce sync.
 *
 * @param {Object}   store    Products and categories from /store/products.
 * @param {Function} scoreOps Number comparisons.
 * @return {Array<Object>} Fields.
 */
function storeFilters( store, scoreOps ) {
	const group = __( 'Store', 'stedica-crm' );
	return [
		{ id: 'total_spent', label: __( 'Lifetime value', 'stedica-crm' ), group, ops: scoreOps(), input: 'number' },
		{ id: 'orders_count', label: __( 'Paid orders', 'stedica-crm' ), group, ops: scoreOps(), input: 'number' },
		{ id: 'first_order_at', label: __( 'First order', 'stedica-crm' ), group, ops: DATE_OPS(), input: 'date' },
		{ id: 'last_order_at', label: __( 'Last order', 'stedica-crm' ), group, ops: DATE_OPS(), input: 'date' },
		...( data.woocommerce || data.edd ? boughtFilters( group, store ) : [] ),
		{ id: 'rfm_segment', label: __( 'RFM segment', 'stedica-crm' ), group, ops: CHOICE_OPS(), input: 'multi', options: rfmSegments().map( ( { value, label } ) => ( { value, label } ) ) },
		{ id: 'rfm_r', label: __( 'Recency score (1–5)', 'stedica-crm' ), group, ops: scoreOps(), input: 'number' },
		{ id: 'rfm_f', label: __( 'Frequency score (1–5)', 'stedica-crm' ), group, ops: scoreOps(), input: 'number' },
		{ id: 'rfm_m', label: __( 'Spend score (1–5)', 'stedica-crm' ), group, ops: scoreOps(), input: 'number' },
	];
}

/**
 * Filters on email activity. Campaign choices need the campaigns, which only people who send
 * email can read.
 *
 * @param {Array<Object>} campaigns Campaigns.
 * @return {Array<Object>} Fields.
 */
function emailFilters( campaigns ) {
	const group = __( 'Email', 'stedica-crm' );
	const sent = ( Array.isArray( campaigns ) ? campaigns : [] ).filter( ( c ) => c.type === 'campaign' && [ 'sending', 'paused', 'sent', 'cancelled' ].includes( c.status ) );
	return [
		...( sent.length
			? [
					{
						id: 'campaign',
						label: __( 'Campaign', 'stedica-crm' ),
						group,
						ops: [
							{ value: 'received', label: __( 'received', 'stedica-crm' ) },
							{ value: 'not_received', label: __( 'did not receive', 'stedica-crm' ) },
							{ value: 'opened', label: __( 'opened (estimate)', 'stedica-crm' ) },
							{ value: 'clicked', label: __( 'clicked a link in', 'stedica-crm' ) },
							{ value: 'not_clicked', label: __( 'received but did not click', 'stedica-crm' ) },
						],
						input: 'single',
						options: sent.map( ( c ) => ( { value: c.id, label: c.name } ) ),
					},
			  ]
			: [] ),
		{
			id: 'email_clicked',
			label: __( 'Email clicks', 'stedica-crm' ),
			group,
			ops: [
				{ value: 'clicked_7', label: __( 'clicked in the last 7 days', 'stedica-crm' ) },
				{ value: 'clicked_30', label: __( 'clicked in the last 30 days', 'stedica-crm' ) },
				{ value: 'clicked_90', label: __( 'clicked in the last 90 days', 'stedica-crm' ) },
				{ value: 'not_clicked_90', label: __( 'no clicks in the last 90 days', 'stedica-crm' ) },
			],
			input: 'none',
		},
		{
			id: 'email_suppressed',
			label: __( 'Do-not-email list', 'stedica-crm' ),
			group,
			ops: [
				{ value: 'is', label: __( 'is on it for', 'stedica-crm' ) },
				{ value: 'is_not', label: __( 'is not on it for', 'stedica-crm' ) },
			],
			input: 'single',
			options: suppressionReasons( true ),
		},
	];
}

/**
 * Who is in, or went through, an automation. Only people who build automations can read
 * them; scoring leaves this out, so a score can never depend on an automation it starts.
 *
 * @param {Array<Object>} automations Automations.
 * @return {Array<Object>} Fields.
 */
function automationFilters( automations ) {
	const started = ( Array.isArray( automations ) ? automations : [] ).filter( ( a ) => a.live_version_id );
	if ( ! started.length ) {
		return [];
	}
	return [
		{
			id: 'automation',
			label: __( 'Automation', 'stedica-crm' ),
			group: __( 'Automations', 'stedica-crm' ),
			ops: [
				{ value: 'in', label: __( 'is in it now', 'stedica-crm' ) },
				{ value: 'not_in', label: __( 'is not in it now', 'stedica-crm' ) },
				{ value: 'entered', label: __( 'has ever entered', 'stedica-crm' ) },
				{ value: 'finished', label: __( 'has finished', 'stedica-crm' ) },
			],
			input: 'single',
			options: started.map( ( a ) => ( { value: a.id, label: a.name } ) ),
		},
	];
}

/**
 * Why an address is on the do-not-email list.
 *
 * @param {boolean} [withAny] Start with "Any reason".
 * @return {Array<{value: string, label: string}>} Reasons.
 */
export function suppressionReasons( withAny = false ) {
	const reasons = [
		{ value: 'bounce', label: __( 'Bounced', 'stedica-crm' ) },
		{ value: 'complaint', label: __( 'Marked as spam', 'stedica-crm' ) },
		{ value: 'unsubscribe', label: __( 'Unsubscribed', 'stedica-crm' ) },
		{ value: 'manual', label: __( 'Added by hand', 'stedica-crm' ) },
	];
	const added = suppressionReasonTypes
		.all()
		.filter( ( type ) => ! reasons.some( ( reason ) => reason.value === type.id ) )
		.map( ( type ) => ( { value: type.id, label: type.label } ) );
	return [ ...( withAny ? [ { value: 'any', label: __( 'Any reason', 'stedica-crm' ) } ] : [] ), ...reasons, ...added ];
}

/**
 * The label for a stored do-not-email reason. An address can keep a reason whose extension has
 * since gone, and that reason's code means nothing to a reader.
 *
 * @param {string} reason Stored reason.
 * @return {string} Label.
 */
export function suppressionLabel( reason ) {
	return suppressionReasons().find( ( { value } ) => value === reason )?.label || __( 'Other reason', 'stedica-crm' );
}

/**
 * Builder conditions → a server definition. Drops incomplete rows.
 *
 * @param {Object} builder { match, conditions: [{field, op, value}], exclude: same }.
 * @return {Object|null} Definition, or null when empty.
 */
export function builderToDefinition( builder ) {
	const clean = ( conditions ) =>
		conditions
			.filter( ( c ) => c.field && c.op && ( NO_VALUE.includes( c.op ) || ( Array.isArray( c.value ) ? c.value.length : c.value !== '' && c.value !== undefined ) ) )
			.map( ( c ) => ( { field: c.field, op: c.op, value: c.value } ) );
	const conditions = clean( builder.conditions || [] );
	const exclude = clean( builder.exclude?.conditions || [] );
	if ( ! conditions.length && ! exclude.length ) {
		return null;
	}
	const definition = { match: builder.match || 'all', conditions };
	if ( exclude.length ) {
		definition.exclude = { match: builder.exclude.match || 'any', conditions: exclude };
	}
	return definition;
}

/**
 * DataViews quick filters → a server definition.
 *
 * @param {Array<Object>} filters view.filters.
 * @return {Object|null} Definition, or null when there are none.
 */
export function quickFiltersToDefinition( filters = [] ) {
	const conditions = [];
	for ( const { field, operator, value } of filters ) {
		const values = Array.isArray( value ) ? value : [ value ];
		if ( value === undefined || value === null || ! values.length ) {
			continue;
		}
		const negative = operator === 'isNone' || operator === 'isNot';
		if ( field === 'tag_ids' ) {
			const op = { isAny: 'has_any', isAll: 'has_all', isNone: 'has_none' }[ operator ] || 'has_any';
			conditions.push( { field: 'tag', op, value: values } );
		} else if ( field === 'lists' ) {
			const group = values.map( ( id ) => ( { field: 'list', op: negative ? 'not_in_list' : 'in_list', value: id } ) );
			conditions.push( { group: { match: negative ? 'all' : 'any', conditions: group } } );
		} else if ( field === 'owner_id' ) {
			const ids = values.filter( ( id ) => Number( id ) > 0 );
			const parts = [];
			if ( ids.length ) {
				parts.push( { field: 'owner_id', op: negative ? 'is_not' : 'is', value: ids } );
			}
			if ( ids.length !== values.length ) {
				parts.push( { field: 'owner_id', op: negative ? 'is_not_empty' : 'is_empty' } );
			}
			conditions.push( { group: { match: negative ? 'all' : 'any', conditions: parts } } );
		} else {
			conditions.push( { field, op: negative ? 'not_in' : 'in', value: values } );
		}
	}
	return conditions.length ? { match: 'all', conditions } : null;
}
