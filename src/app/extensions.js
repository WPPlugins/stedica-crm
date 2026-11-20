/**
 * Extension points beside the screen registry: panels on record screens, sections on
 * reports, actions in the email composer and timeline entry types. An extension registers them through
 * `window.stedicaCRM` from a script that depends on the `stedica-crm-app` handle. Each
 * registration is checked and a bad one is refused with a console error, and each panel or
 * action renders inside an error boundary, so an extension's bug never breaks a free screen.
 */
import { Component, useSyncExternalStore } from '@wordpress/element';

import { can } from './data';

/**
 * A small registry with a revision counter, so components re-render when an extension
 * registers late.
 *
 * @param {string}   name     Name for error messages.
 * @param {Function} validate Returns an error message, or '' when the item is fine.
 * @return {Object} { register, all, useRevision }.
 */
function registry( name, validate ) {
	const items = new Map();
	const listeners = new Set();
	let revision = 0;
	const subscribe = ( listener ) => {
		listeners.add( listener );
		return () => listeners.delete( listener );
	};
	return {
		register( item ) {
			const problem = validate( item );
			if ( problem ) {
				// eslint-disable-next-line no-console
				console.error( `Stedica CRM: ${ name } refused: ${ problem }`, item );
				return;
			}
			items.set( item.id, { order: 50, ...item } );
			revision++;
			listeners.forEach( ( listener ) => listener() );
		},
		all() {
			return [ ...items.values() ]
				.filter( ( item ) => ! item.cap || can( item.cap ) )
				.sort( ( a, b ) => a.order - b.order );
		},
		useRevision() {
			return useSyncExternalStore( subscribe, () => revision );
		},
	};
}

const OBJECTS = [ 'contact', 'company', 'deal' ];

/**
 * Sections an extension adds to the Manual pop-up of a page it adds to.
 *
 * Shape: { id, manual, section, order?, cap? }. `manual` is the manual's key, such as "contacts"
 * or "contacts:record", and `section` returns { title, text?, items?, steps? }, translated, with
 * UI labels in <b></b>. A section that fails or has no title is left out; the manual still opens.
 */
export const manualSections = registry( 'manual section', ( item ) => {
	if ( ! item?.id || typeof item.manual !== 'string' || typeof item.section !== 'function' ) {
		return 'it needs an id, a manual key and a section function.';
	}
	return '';
} );

/**
 * The sections extensions add to one manual.
 *
 * @param {string} key Manual key.
 * @return {Object[]} Sections.
 */
export function extraManualSections( key ) {
	return manualSections
		.all()
		.filter( ( item ) => item.manual === key )
		.map( ( item ) => {
			try {
				return item.section();
			} catch ( error ) {
				// eslint-disable-next-line no-console
				console.error( `Stedica CRM: manual section ${ item.id } failed.`, error );
				return null;
			}
		} )
		.filter( ( section ) => section?.title );
}

/**
 * Panels on the contact, company and deal screens.
 *
 * Shape: { id, title, objects: [ 'contact' | 'company' | 'deal' ], component, order?, cap? }.
 * The component receives { object, record, reloadKey, onChanged }. Panels sit in the side
 * column, and in the Details tab on a phone.
 */
export const panels = registry( 'panel', ( panel ) => {
	if ( ! panel?.id || ! panel?.title || typeof panel.component !== 'function' ) {
		return 'a panel needs an id, a title and a component';
	}
	if ( ! Array.isArray( panel.objects ) || ! panel.objects.length || panel.objects.some( ( o ) => ! OBJECTS.includes( o ) ) ) {
		return 'objects must list contact, company or deal';
	}
	return '';
} );

const REPORT_SCREENS = [ 'campaign', 'automation' ];

/**
 * Sections on a report: a campaign's report, or an automation's "Totals and versions" tab.
 *
 * Shape: { id, title, screen: 'campaign' | 'automation', component, when?, order?, cap? }. On
 * a campaign the component receives { campaign, report }; on an automation it receives
 * { automation, report, dirty, onChanged }, where `report.steps` has each step's counts, with
 * `paths` counting the branch or path each contact took, `dirty` says the flow has changes not
 * saved yet, and `onChanged()` reloads the automation after the section saved a change to it.
 * `when( props )`, if given, is called with the same props and the section shows only when it
 * returns true. A section sits after the built-in figures.
 */
export const reportSections = registry( 'report section', ( section ) => {
	if ( ! section?.id || ! section?.title || typeof section.component !== 'function' ) {
		return 'a section needs an id, a title and a component';
	}
	if ( ! REPORT_SCREENS.includes( section.screen ) ) {
		return 'screen must be campaign or automation';
	}
	if ( section.when !== undefined && typeof section.when !== 'function' ) {
		return 'when must be a function';
	}
	return '';
} );

/**
 * Actions in the one-to-one email composer.
 *
 * Shape: { id, component, label?, inline?, order?, cap? }. An inline action's component
 * renders under the message all the time (for a note such as "Sent from your Gmail"); it
 * replaces the composer's own note about how the email is sent. Any other action shows a
 * button with its label, and its component renders when the button is pressed. The
 * component receives { contact, subject, body, setSubject, setBody, onClose }.
 */
export const composerActions = registry( 'composer action', ( action ) => {
	if ( ! action?.id || typeof action.component !== 'function' ) {
		return 'an action needs an id and a component';
	}
	if ( ! action.inline && ! action.label ) {
		return 'a button action needs a label';
	}
	return '';
} );

/**
 * Inputs for automation settings (since 1.17.0). A trigger's or step's field names one with
 * `input` on the server; the builder draws it instead of the kind's own input, and the value is
 * still cleaned by the field's kind.
 *
 * Shape: { id, component, describe? }. `id`: lowercase letters, digits and hyphens. The component
 * receives { field, value, onChange, settings, readOnly, context }: `settings` holds the other
 * settings of the same trigger or step, and `context.meta` the builder's metadata. `describe`
 * receives ( value, context ) and returns the value in words for the flow's step summaries, or ''
 * to use the default; registering the input again redraws the summaries, so it can fill names in
 * once it has loaded them.
 */
export const automationInputs = registry( 'automation input', ( input ) => {
	if ( ! input?.id || ! /^[a-z][a-z0-9-]{1,39}$/.test( input.id ) || typeof input.component !== 'function' ) {
		return 'an input needs an id (lowercase, hyphens) and a component';
	}
	if ( input.describe !== undefined && typeof input.describe !== 'function' ) {
		return 'describe must be a function';
	}
	return '';
} );

/**
 * Field types an extension adds to the built-in form, beside the form's own six. The server
 * side comes from the `stedica_crm_form_field_types` filter; this gives the form editor the
 * type's name and, optionally, a component for the field's own settings (`config`).
 *
 * Shape: { id, label, settings?, defaults?, target?, order?, cap? }. `settings` receives
 * { field, onChange( config ) }; `defaults` is the config a field starts with; `target` is where
 * the field saves when someone picks the type (such as 'none'), instead of keeping the old one.
 */
export const formFieldTypes = registry( 'form field type', ( type ) => {
	if ( ! type?.id || ! /^[a-z0-9_]{1,30}$/.test( type.id ) || ! type.label ) {
		return 'a field type needs an id (a–z, 0–9, underscores) and a label';
	}
	if ( [ 'text', 'email', 'phone', 'textarea', 'select', 'checkbox' ].includes( type.id ) ) {
		return 'that type is one of the form’s own';
	}
	if ( type.settings !== undefined && typeof type.settings !== 'function' ) {
		return 'settings must be a component';
	}
	if ( type.target !== undefined && typeof type.target !== 'string' ) {
		return 'target must be a string';
	}
	return '';
} );

/**
 * Ways to start a form besides a blank one, shown beside "New form".
 *
 * Shape: { id, label, href, order?, cap? }. `label` is translated; `href` is an app address
 * such as "#/zoom-wizard".
 */
export const formTemplates = registry( 'form template', ( template ) =>
	template?.id && template.label && typeof template.href === 'string' && template.href.startsWith( '#/' ) ? '' : 'a form template needs an id, a label and an app address (#/…)'
);

/**
 * The automation input registered for an id, or null.
 *
 * @param {string} id Input id.
 * @return {Object|null} The input.
 */
export function automationInput( id ) {
	return ( id && automationInputs.all().find( ( input ) => input.id === id ) ) || null;
}

/**
 * Timeline entry types that free does not know.
 *
 * Shape: { id, describe, icon? }. `id` is the activity type; describe( activity ) returns the
 * translated sentence shown for the entry.
 */
export const timelineTypes = registry( 'timeline type', ( type ) => {
	if ( ! type?.id || ! /^[a-z][a-z0-9_]{1,29}$/.test( type.id ) || typeof type.describe !== 'function' ) {
		return 'a type needs an id (lowercase, at most 30 characters) and a describe function';
	}
	return '';
} );

/**
 * Tabs on the Settings screen, after the built-in ones.
 *
 * Shape: { id, title, component, order?, cap?, group?, description? }. `id` is the tab's
 * address (#/settings/<id>): lowercase letters, digits and hyphens. The Settings screen itself
 * needs the `settings` capability; `cap` can narrow a tab further. `group` places it in the
 * menu: workspace, contacts, sales, email or connect (anything else goes under More).
 * `description` is one line shown under the section's title.
 */
const BUILT_IN_TABS = [ 'general', 'fields', 'stages', 'pipelines', 'products', 'documents', 'labels', 'email', 'mailboxes', 'integrations', 'companydata', 'tracking' ];
export const settingsTabs = registry( 'settings tab', ( tab ) => {
	if ( ! tab?.id || ! /^[a-z][a-z0-9-]{1,39}$/.test( tab.id ) || ! tab.title || typeof tab.component !== 'function' ) {
		return 'a tab needs an id (lowercase letters, digits and hyphens), a title and a component';
	}
	if ( BUILT_IN_TABS.includes( tab.id ) ) {
		return 'that id is a built-in tab';
	}
	return '';
} );

/**
 * Fields the advanced filter builder offers, for conditions an extension compiles with the
 * `stedica_crm_segment_condition` filter.
 *
 * Shape: { id, label, group, ops: [ { value, label } ], input, options?, forScoring?, order?, cap? }.
 * `input` is what the built-in fields use: 'text', 'number', 'date', 'multi', 'single' or 'none'. A field
 * with `forScoring: false` is left out of fit-scoring rules. A built-in field with the same id wins.
 */
export const filterFields = registry( 'filter field', ( field ) => {
	if ( ! field?.id || ! /^[a-z][a-z0-9_]{1,39}$/.test( field.id ) || ! field.label || ! field.group ) {
		return 'a field needs an id (lowercase letters, digits and underscores), a label and a group';
	}
	if ( ! Array.isArray( field.ops ) || ! field.ops.length ) {
		return 'a field needs its operators';
	}
	return '';
} );

/**
 * Reasons for being on the do-not-email list that only an extension records. They are offered
 * in the list's filters, and give the reason its label wherever it shows.
 *
 * Shape: { id, label, order?, cap? }. `id` is the stored reason. A built-in reason with the same id wins.
 */
export const suppressionReasonTypes = registry( 'do-not-email reason', ( reason ) => ( reason?.id && reason?.label ? '' : 'a reason needs an id and a label' ) );

/**
 * Columns and filters an extension adds to a record list.
 *
 * Shape: { id, resource: 'companies', field, visible?, order?, cap? }. `field` is a DataViews field
 * whose `id` is the same as the registration's; its value comes from the record's `extensions`
 * property, which the extension fills with the `stedica_crm_rest_record_values` filter. A filter
 * on the field is sent as a request parameter named after the field, which the extension declares
 * with `stedica_crm_rest_list_params`. `visible` shows the column until the person hides it.
 *
 * The campaigns list is a list of rows, not a table: there, each field's `render( { item } )`
 * shows at the end of every campaign's row, and filters, sorting and `visible` do not apply.
 */
const LIST_RESOURCES = [ 'campaigns', 'companies', 'contacts' ];
export const listFields = registry( 'list field', ( item ) => {
	if ( ! item?.id || ! /^[a-z][a-z0-9_]{1,39}$/.test( item.id ) || ! LIST_RESOURCES.includes( item.resource ) ) {
		return 'a list field needs an id (lowercase letters, digits and underscores) and a resource: campaigns, companies or contacts';
	}
	if ( ! item.field || item.field.id !== item.id || ! item.field.label ) {
		return 'the field needs the same id and a label';
	}
	return '';
} );

/**
 * The fields extensions added to a list, re-rendering when one registers late.
 *
 * @param {string} resource REST resource, such as 'companies'.
 * @return {Array} Registrations.
 */
export function useListFields( resource ) {
	listFields.useRevision();
	return listFields.all().filter( ( item ) => item.resource === resource );
}

/**
 * The registered timeline type for an activity type, or undefined.
 *
 * @param {string} id Activity type.
 * @return {Object|undefined} Type.
 */
export function timelineType( id ) {
	return timelineTypes.all().find( ( type ) => type.id === id );
}

/**
 * Keeps an extension's crash inside its own panel or action.
 */
export class ExtensionBoundary extends Component {
	constructor( props ) {
		super( props );
		this.state = { failed: false };
	}

	static getDerivedStateFromError() {
		return { failed: true };
	}

	componentDidCatch( error ) {
		// eslint-disable-next-line no-console
		console.error( `Stedica CRM: the extension “${ this.props.name }” failed.`, error );
	}

	render() {
		return this.state.failed ? null : this.props.children;
	}
}

/**
 * Whether a report section shows: its `when()` returns true, or it has none. A `when()` that
 * throws hides the section and says why in the console.
 *
 * @param {Object} section Section.
 * @param {Object} props   What the section would receive.
 * @return {boolean} Whether it shows.
 */
function shows( section, props ) {
	if ( ! section.when ) {
		return true;
	}
	try {
		return section.when( props ) === true;
	} catch ( failure ) {
		// eslint-disable-next-line no-console
		console.error( `Stedica CRM: the report section "${ section.id }" failed to decide whether to show.`, failure );
		return false;
	}
}

/**
 * Every registered section for a report, each in a card.
 *
 * @param {Object} props
 * @param {string} props.screen campaign or automation.
 */
export function ReportSections( { screen, ...props } ) {
	reportSections.useRevision();
	return reportSections
		.all()
		.filter( ( section ) => section.screen === screen && shows( section, props ) )
		.map( ( section ) => {
			const Section = section.component;
			return (
				<ExtensionBoundary key={ section.id } name={ section.id }>
					<section className="scrm-card" data-extension={ section.id }>
						<h2 className="scrm-card__title">{ section.title }</h2>
						<Section { ...props } />
					</section>
				</ExtensionBoundary>
			);
		} );
}

/**
 * Every registered panel for an object, each in a card.
 *
 * @param {Object}   props
 * @param {string}   props.object    contact, company or deal.
 * @param {Object}   props.record    The record.
 * @param {number}   props.reloadKey Changes when the record's data changed.
 * @param {Function} props.onChanged Call after the panel changed the record.
 */
export function ExtensionPanels( { object, record, reloadKey, onChanged } ) {
	panels.useRevision();
	return panels
		.all()
		.filter( ( panel ) => panel.objects.includes( object ) )
		.map( ( panel ) => {
			const Panel = panel.component;
			return (
				<ExtensionBoundary key={ panel.id } name={ panel.id }>
					<section className="scrm-card" data-extension={ panel.id }>
						<h2 className="scrm-card__title">{ panel.title }</h2>
						<Panel object={ object } record={ record } reloadKey={ reloadKey } onChanged={ onChanged } />
					</section>
				</ExtensionBoundary>
			);
		} );
}
