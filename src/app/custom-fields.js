/**
 * Custom fields as DataViews/DataForm fields. Values live under `item.fields[key]`; edits
 * come back as `{ fields: { key: value } }` and are merged by mergeEdits().
 */
import { dateI18n, getSettings } from '@wordpress/date';
import { __ } from '@wordpress/i18n';
import { listSeparator } from './i18n';

const DATAVIEWS_TYPES = {
	text: 'text',
	textarea: 'text',
	number: 'number',
	date: 'date',
	select: 'text',
	multiselect: 'array',
	checkbox: 'boolean',
	url: 'url',
	email: 'email',
	phone: 'telephone',
};

const EMPTY = { multiselect: [], checkbox: false };

/**
 * One DataViews field per custom field.
 *
 * @param {Array<Object>} definitions Field definitions from /fields.
 * @return {Array<Object>} DataViews fields with ids `cf:<key>`.
 */
export function customFieldDefs( definitions ) {
	return definitions.map( ( field ) => {
		const def = {
			id: `cf:${ field.key }`,
			label: field.label,
			type: DATAVIEWS_TYPES[ field.type ] || 'text',
			enableSorting: false,
			enableHiding: true,
			filterBy: false,
			getValue: ( { item } ) => item.fields?.[ field.key ] ?? EMPTY[ field.type ] ?? '',
			setValue: ( { value } ) => ( { fields: { [ field.key ]: value } } ),
			render: ( { item } ) => displayValue( field, item.fields?.[ field.key ] ),
		};
		if ( field.type === 'textarea' ) {
			def.Edit = 'textarea';
		}
		if ( field.type === 'select' || field.type === 'multiselect' ) {
			def.elements = field.options;
			def.filterBy = field.type === 'select' ? { operators: [ 'isAny', 'isNone' ] } : false;
		}
		return def;
	} );
}

/**
 * A stored value as text for lists and the details card.
 *
 * @param {Object} field Field definition.
 * @param {*}      value Value.
 * @return {string} Text.
 */
export function displayValue( field, value ) {
	if ( value === null || value === undefined || value === '' ) {
		return '—';
	}
	const label = ( v ) => field.options?.find( ( option ) => option.value === v )?.label ?? v;
	switch ( field.type ) {
		case 'checkbox':
			return value ? __( 'Yes', 'stedica-crm' ) : __( 'No', 'stedica-crm' );
		case 'select':
			return label( value );
		case 'multiselect':
			return value.length ? value.map( label ).join( listSeparator() ) : '—';
		case 'number':
			return Number.isFinite( Number( value ) ) ? Number( value ).toLocaleString( getSettings().l10n.locale?.replace( '_', '-' ) || undefined ) : String( value );
		case 'date':
			// Noon keeps the calendar day the same in every time zone.
			return dateI18n( getSettings().formats.date, `${ value }T12:00:00` );
		default:
			return String( value );
	}
}

/**
 * Merges form edits, combining custom field changes instead of replacing them.
 *
 * @param {Object} previous Edits so far.
 * @param {Object} changes  New edits.
 * @return {Object} Merged edits.
 */
export function mergeEdits( previous, changes ) {
	const merged = { ...previous, ...changes };
	if ( changes.fields ) {
		merged.fields = { ...( previous.fields || {} ), ...changes.fields };
	}
	return merged;
}
