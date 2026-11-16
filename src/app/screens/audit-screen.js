/**
 * Activity log: who changed what, read-only. Entries name records by type and number only.
 */
import { dateI18n, getSettings } from '@wordpress/date';
import { useCallback, useMemo, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

import Facets, { useCounts } from '../components/facets';
import RecordList from '../components/record-list';
import { useIsPhone } from '../hooks';
import { listSeparator, timeAgo } from '../i18n';
import { companyFieldsResource, contactFieldsResource, dealFieldsResource } from '../resources';

const ROUTES = { contact: '/contacts/', company: '/companies/', deal: '/deals/', form: '/forms/', campaign: '/email/campaigns/', automation: '/automations/', document: '/documents/' };

function actionLabel( action ) {
	return (
		{
			created: __( 'Created', 'stedica-crm' ),
			updated: __( 'Updated', 'stedica-crm' ),
			deleted: __( 'Deleted', 'stedica-crm' ),
			settings_updated: __( 'Changed settings', 'stedica-crm' ),
			merged: __( 'Merged', 'stedica-crm' ),
			imported: __( 'Imported', 'stedica-crm' ),
			exported: __( 'Exported', 'stedica-crm' ),
			stages_updated: __( 'Changed stages', 'stedica-crm' ),
			consent_recorded: __( 'Recorded consent', 'stedica-crm' ),
			activated: __( 'Turned on', 'stedica-crm' ),
			resumed: __( 'Turned back on', 'stedica-crm' ),
			paused: __( 'Paused', 'stedica-crm' ),
			document_sent: __( 'Sent', 'stedica-crm' ),
			document_send_failed: __( 'Could not be emailed', 'stedica-crm' ),
			document_issued: __( 'Issued', 'stedica-crm' ),
			document_accepted: __( 'Accepted by the client', 'stedica-crm' ),
			document_declined: __( 'Declined by the client', 'stedica-crm' ),
			document_voided: __( 'Voided', 'stedica-crm' ),
			document_payment_added: __( 'Recorded a payment', 'stedica-crm' ),
			document_payment_removed: __( 'Removed a payment', 'stedica-crm' ),
			portal_granted: __( 'Gave client portal access', 'stedica-crm' ),
			portal_revoked: __( 'Removed client portal access', 'stedica-crm' ),
			portal_file_added: __( 'Shared a file', 'stedica-crm' ),
			portal_file_deleted: __( 'Deleted a shared file', 'stedica-crm' ),
		}[ action ] ?? action
	);
}

// Housekeeping columns that change with every save.
const HIDDEN_FIELDS = [ 'updated_at', 'version', 'stage_changed_at' ];

/**
 * A changed field or setting by its label, as the screens show it. Custom fields ("cf:key")
 * use their own names; anything unknown shows its key.
 *
 * @param {string} key    Recorded key.
 * @param {Object} custom Custom field labels by key.
 * @return {string} Label.
 */
function fieldLabel( key, custom ) {
	if ( key.startsWith( 'cf:' ) ) {
		return custom[ key.slice( 3 ) ] ?? key.slice( 3 );
	}
	return (
		{
			first_name: __( 'First name', 'stedica-crm' ),
			last_name: __( 'Last name', 'stedica-crm' ),
			email: __( 'Email', 'stedica-crm' ),
			phone: __( 'Phone', 'stedica-crm' ),
			job_title: __( 'Job title', 'stedica-crm' ),
			company_id: __( 'Company', 'stedica-crm' ),
			owner_id: __( 'Owner', 'stedica-crm' ),
			lifecycle_stage: __( 'Stage', 'stedica-crm' ),
			status: __( 'Status', 'stedica-crm' ),
			tags: __( 'Tags', 'stedica-crm' ),
			email_type: __( 'Email address type', 'stedica-crm' ),
			name: __( 'Name', 'stedica-crm' ),
			website: __( 'Website', 'stedica-crm' ),
			industry: __( 'Industry', 'stedica-crm' ),
			country: __( 'Country', 'stedica-crm' ),
			value: __( 'Value', 'stedica-crm' ),
			pipeline_id: __( 'Pipeline', 'stedica-crm' ),
			stage_id: __( 'Stage', 'stedica-crm' ),
			expected_close: __( 'Expected close', 'stedica-crm' ),
			outcome: __( 'Outcome', 'stedica-crm' ),
			lost_reason: __( 'Lost reason', 'stedica-crm' ),
			closed_at: __( 'Closed', 'stedica-crm' ),
			contacts: __( 'Contacts', 'stedica-crm' ),
			items: __( 'Line items', 'stedica-crm' ),
			title: __( 'Task', 'stedica-crm' ),
			due_at: __( 'Due', 'stedica-crm' ),
			priority: __( 'Priority', 'stedica-crm' ),
			completed_at: __( 'Completed', 'stedica-crm' ),
			notes: __( 'Notes', 'stedica-crm' ),
			position: __( 'Order', 'stedica-crm' ),
			enabled: __( 'On', 'stedica-crm' ),
			settings: __( 'Settings', 'stedica-crm' ),
			description: __( 'Description', 'stedica-crm' ),
			label: __( 'Label', 'stedica-crm' ),
			type: __( 'Type', 'stedica-crm' ),
			options: __( 'Options', 'stedica-crm' ),
			is_sensitive: __( 'Sensitive information', 'stedica-crm' ),
			app_slug: __( 'App address', 'stedica-crm' ),
			sales_sees_own_only: __( 'Sales users see only their own and unassigned records', 'stedica-crm' ),
			delete_data_on_uninstall: __( 'Delete all CRM data when the plugin is deleted', 'stedica-crm' ),
			audit_retention_days: __( 'Keep the activity log for (days)', 'stedica-crm' ),
			currency: __( 'Currency', 'stedica-crm' ),
			deal_stalled_days: __( 'A deal needs attention after (days)', 'stedica-crm' ),
			lost_reasons: __( 'Reasons a deal is lost, one per line', 'stedica-crm' ),
			tracking_enabled: __( 'Track page visits and site searches', 'stedica-crm' ),
			tracking_uk_exemption: __( 'Track UK visitors without asking first', 'stedica-crm' ),
			tracking_anonymous_days: __( 'Keep visits of unknown visitors for (days)', 'stedica-crm' ),
			tracking_identified_days: __( 'Keep visits of contacts for (days)', 'stedica-crm' ),
			score_consent_only: __( 'Score only contacts who agreed to profiling', 'stedica-crm' ),
			score_notify_email: __( 'Also email the owner when a contact reaches a threshold', 'stedica-crm' ),
			woo_sync: __( 'Sync orders from WooCommerce', 'stedica-crm' ),
			woo_customer_stage: __( 'Move buyers to the Customer stage after their first paid order', 'stedica-crm' ),
			woo_deals: __( 'Add a won deal for each new paid order', 'stedica-crm' ),
			woo_deal_pipeline: __( 'Pipeline for those deals', 'stedica-crm' ),
			carts_enabled: __( 'Save carts at checkout', 'stedica-crm' ),
			carts_consent: __( 'Ask before saving', 'stedica-crm' ),
			carts_abandon_minutes: __( 'Abandoned after (minutes without activity)', 'stedica-crm' ),
			carts_lost_days: __( 'Lost after (days)', 'stedica-crm' ),
			carts_retention_days: __( 'Delete saved carts after (days)', 'stedica-crm' ),
			carts_create_contacts: __( 'Add shoppers who abandon a cart as contacts', 'stedica-crm' ),
			page_groups: __( 'Page groups', 'stedica-crm' ),
			integrations: __( 'Integrations', 'stedica-crm' ),
			abilities: __( 'Abilities for AI assistants', 'stedica-crm' ),
			ai_assist: __( 'Turn on AI assist', 'stedica-crm' ),
		}[ key ] ?? key
	);
}

function typeLabel( type ) {
	return (
		{
			contact: __( 'Contact', 'stedica-crm' ),
			company: __( 'Company', 'stedica-crm' ),
			settings: __( 'Settings', 'stedica-crm' ),
			field: __( 'Custom field', 'stedica-crm' ),
			tag: __( 'Tag', 'stedica-crm' ),
			list: __( 'List', 'stedica-crm' ),
			segment: __( 'Segment', 'stedica-crm' ),
			import: __( 'Import', 'stedica-crm' ),
			deal: __( 'Deal', 'stedica-crm' ),
			pipeline: __( 'Pipeline', 'stedica-crm' ),
			product: __( 'Product', 'stedica-crm' ),
			task: __( 'Task', 'stedica-crm' ),
			form: __( 'Form', 'stedica-crm' ),
			scoring: __( 'Scoring', 'stedica-crm' ),
			campaign: __( 'Email', 'stedica-crm' ),
			suppression: __( 'Do-not-email list', 'stedica-crm' ),
			automation: __( 'Automation', 'stedica-crm' ),
			document: __( 'Quote or invoice', 'stedica-crm' ),
		}[ type ] ?? type
	);
}

// The record types people look for most, as filters above the log.
const TYPE_FILTERS = [ 'contact', 'company', 'deal', 'document', 'campaign', 'automation', 'form', 'settings' ];

export default function AuditScreen() {
	const [ type, setType ] = useState( '' );
	const counts = useCounts( 'audit', [ { value: '', query: {} }, ...TYPE_FILTERS.map( ( value ) => ( { value, query: { object_type: value } } ) ) ], 'audit' );
	const toQuery = useCallback( ( view ) => ( { page: view.page || 1, per_page: view.perPage || 50, ...( type ? { object_type: type } : {} ) } ), [ type ] );
	const contactFields = contactFieldsResource.use();
	const companyFields = companyFieldsResource.use();
	const dealFields = dealFieldsResource.use();
	// Custom field names by key, for the "cf:" entries.
	const custom = useMemo(
		() => Object.fromEntries( [ ...dealFields.fields, ...companyFields.fields, ...contactFields.fields ].map( ( field ) => [ field.key, field.label ] ) ),
		[ contactFields, companyFields, dealFields ]
	);
	const isPhone = useIsPhone();
	const fields = useMemo(
		() => [
			{
				id: 'occurred_at',
				label: __( 'When', 'stedica-crm' ),
				type: 'datetime',
				enableHiding: false,
				enableSorting: false,
				filterBy: false,
				render: ( { item } ) => (
					<time
						dateTime={ item.occurred_at }
						title={ dateI18n( getSettings().formats.datetime, item.occurred_at ) }
					>
						{ timeAgo( item.occurred_at ) }
					</time>
				),
			},
			{
				id: 'user_name',
				label: __( 'Who', 'stedica-crm' ),
				enableSorting: false,
				filterBy: false,
				render: ( { item } ) => item.user_name || __( 'System', 'stedica-crm' ),
			},
			{
				id: 'action',
				label: __( 'What', 'stedica-crm' ),
				enableSorting: false,
				filterBy: false,
				render: ( { item } ) => actionLabel( item.action ),
			},
			{
				id: 'object',
				label: __( 'Record', 'stedica-crm' ),
				enableSorting: false,
				filterBy: false,
				render: ( { item } ) => {
					const label = item.object_id
						? `${ typeLabel( item.object_type ) } #${ item.object_id }`
						: typeLabel( item.object_type );
					const route = ROUTES[ item.object_type ];
					if ( ! route || ! item.object_id || item.action === 'deleted' ) {
						return label;
					}
					const link = <a href={ `#${ route }${ item.object_id }` }>{ label }</a>;
					// The phone's list is a grid, where a link has to sit in a cell of its own.
					return isPhone ? <span role="gridcell">{ link }</span> : link;
				},
			},
			{
				id: 'fields',
				label: __( 'Fields', 'stedica-crm' ),
				enableSorting: false,
				filterBy: false,
				render: ( { item } ) => {
					const names = item.meta?.fields ?? item.meta?.keys;
					return Array.isArray( names )
						? names
								.filter( ( name ) => ! HIDDEN_FIELDS.includes( name ) )
								.map( ( name ) => fieldLabel( name, custom ) )
								.join( listSeparator() )
						: '';
				},
			},
		],
		[ custom, isPhone ]
	);

	return (
		<>
		<Facets
			label={ __( 'Filter by record', 'stedica-crm' ) }
			value={ type }
			onChange={ setType }
			items={ [ { value: '', label: __( 'Everything', 'stedica-crm' ), count: counts?.[ '' ] ?? undefined }, ...TYPE_FILTERS.map( ( value ) => ( { value, label: typeLabel( value ), count: counts?.[ value ] ?? undefined } ) ) ] }
		/>
		<RecordList
			resource="audit"
			resetPageKey={ type }
			toQuery={ toQuery }
			fields={ fields }
			search={ false }
			initialView={ {
				type: 'table',
				filters: [],
				page: 1,
				perPage: 50,
				titleField: 'occurred_at',
				fields: [ 'user_name', 'action', 'object', 'fields' ],
			} }
			empty={ <p className="scrm-empty">{ type ? __( 'Nothing recorded for this kind of record yet.', 'stedica-crm' ) : __( 'Nothing has happened yet.', 'stedica-crm' ) }</p> }
		/>
		</>
	);
}
