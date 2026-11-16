/**
 * Contact field definitions shared by the list, the form and the details card.
 */
import { __ } from '@wordpress/i18n';

import { TagPicker } from '../components/pickers';

/**
 * Company options for pickers, with "No company" (0) first.
 *
 * @param {Array<{value: number, label: string}>} companies Companies.
 * @return {Array<{value: number, label: string}>} Options.
 */
export const companyOptions = ( companies ) => [ { value: 0, label: __( 'No company', 'stedica-crm' ) }, ...companies ];

/**
 * Core contact fields for DataViews and DataForm.
 *
 * @param {Object} options { stages, owners, companies }.
 * @return {Array<Object>} Fields.
 */
export function contactCoreFields( { stages, owners, companies } ) {
	return [
		{ id: 'first_name', label: __( 'First name', 'stedica-crm' ), type: 'text', filterBy: false },
		{ id: 'last_name', label: __( 'Last name', 'stedica-crm' ), type: 'text', filterBy: false },
		{ id: 'email', label: __( 'Email', 'stedica-crm' ), type: 'email', filterBy: false },
		{ id: 'phone', label: __( 'Phone', 'stedica-crm' ), type: 'telephone', enableSorting: false, filterBy: false },
		{ id: 'job_title', label: __( 'Job title', 'stedica-crm' ), type: 'text', enableSorting: false, filterBy: false },
		{
			id: 'company_id',
			label: __( 'Company', 'stedica-crm' ),
			type: 'integer',
			elements: companies,
			enableSorting: false,
			filterBy: false,
			getValue: ( { item } ) => item.company_id ?? 0,
			// Text, not a link: on phones the whole row is one button that opens the contact, and a
			// link inside it is a second control screen readers cannot reach properly.
			render: ( { item } ) => ( item.company_id ? item.company_name || '—' : '—' ),
		},
		{
			id: 'lifecycle_stage',
			label: __( 'Stage', 'stedica-crm' ),
			type: 'text',
			elements: stages,
			filterBy: { operators: [ 'isAny', 'isNone' ] },
			render: ( { item } ) => stages.find( ( s ) => s.value === item.lifecycle_stage )?.label ?? item.lifecycle_stage,
		},
		{
			id: 'owner_id',
			label: __( 'Owner', 'stedica-crm' ),
			type: 'integer',
			elements: owners,
			enableSorting: false,
			filterBy: { operators: [ 'isAny', 'isNone' ] },
			getValue: ( { item } ) => item.owner_id ?? 0,
			render: ( { item } ) => owners.find( ( o ) => o.value === ( item.owner_id ?? 0 ) )?.label ?? '—',
		},
	];
}

/**
 * The tag picker, for forms only (lists show tags through their own column).
 */
export const tagPickerField = {
	id: 'tag_picker',
	label: __( 'Tags', 'stedica-crm' ),
	type: 'array',
	enableSorting: false,
	filterBy: false,
	getValue: ( { item } ) => item.tag_ids ?? [],
	Edit: ( { data, onChange } ) => <TagPicker value={ data.tag_ids ?? [] } onChange={ ( ids ) => onChange( { tag_ids: ids } ) } />,
};

/**
 * The fields the contact form shows, in order: core fields, tags, then custom fields.
 *
 * @param {Array<Object>} customDefinitions Custom field definitions.
 * @return {Array<string>} Field ids.
 */
export function contactFormFields( customDefinitions ) {
	return [
		'first_name',
		'last_name',
		'email',
		'phone',
		'job_title',
		'company_id',
		'lifecycle_stage',
		'owner_id',
		'tag_picker',
		...customDefinitions.map( ( f ) => `cf:${ f.key }` ),
	];
}
