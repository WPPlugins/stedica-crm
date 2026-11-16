/**
 * Bulk actions on selected contacts: tags, lists, stage, owner, an automation started by
 * hand, delete. The server applies them only to contacts the user can see and says how
 * many it skipped.
 */
import { Button, CheckboxControl, SelectControl } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

import { normalizeError, post } from '../api';
import { notify } from '../notices';
import { automationsResource, listsResource, tagsResource, useOwnerOptions, useStages } from '../resources';

/**
 * The confirmation text after a bulk action.
 *
 * @param {Object} result Server result.
 * @return {string} Message.
 */
function summary( result ) {
	/* translators: %d: number of contacts. */
	let text = sprintf( _n( '%d contact changed.', '%d contacts changed.', result.affected, 'stedica-crm' ), result.affected );
	if ( result.skipped_unsubscribed ) {
		/* translators: %d: number of contacts. */
		text += ' ' + sprintf( _n( '%d had unsubscribed and was not added back.', '%d had unsubscribed and were not added back.', result.skipped_unsubscribed, 'stedica-crm' ), result.skipped_unsubscribed );
	}
	if ( result.skipped ) {
		/* translators: %d: number of contacts. */
		text += ' ' + sprintf( _n( '%d is not visible to you and was skipped.', '%d are not visible to you and were skipped.', result.skipped, 'stedica-crm' ), result.skipped );
	}
	return text;
}

/**
 * The confirmation text after adding contacts to an automation.
 *
 * @param {Object} result Server result: { started, skipped }.
 * @param {number} chosen Contacts selected.
 * @return {string} Message.
 */
function startedSummary( result, chosen ) {
	/* translators: %d: number of contacts. */
	let text = sprintf( _n( '%d contact added to the automation.', '%d contacts added to the automation.', result.started, 'stedica-crm' ), result.started );
	if ( result.skipped ) {
		/* translators: %d: number of contacts. */
		text += ' ' + sprintf( _n( '%d was already in it, or has been through it and may not start again.', '%d were already in it, or have been through it and may not start again.', result.skipped, 'stedica-crm' ), result.skipped );
	}
	const hidden = chosen - result.started - result.skipped;
	if ( hidden > 0 ) {
		/* translators: %d: number of contacts. */
		text += ' ' + sprintf( _n( '%d is not visible to you and was skipped.', '%d are not visible to you and were skipped.', hidden, 'stedica-crm' ), hidden );
	}
	return text;
}

export function BulkAction( { action, items, closeModal, onDone } ) {
	const tags = tagsResource.use();
	const lists = listsResource.use();
	const stages = useStages();
	const owners = useOwnerOptions( __( 'Unassigned', 'stedica-crm' ) );
	const automations = automationsResource.use();
	const [ value, setValue ] = useState( '' );
	const [ consent, setConsent ] = useState( false );
	const [ busy, setBusy ] = useState( false );

	const options = {
		add_tag: tags.map( ( t ) => ( { value: t.id, label: t.name } ) ),
		remove_tag: tags.map( ( t ) => ( { value: t.id, label: t.name } ) ),
		subscribe_list: lists.map( ( l ) => ( { value: l.id, label: l.name } ) ),
		remove_list: lists.map( ( l ) => ( { value: l.id, label: l.name } ) ),
		set_stage: stages,
		set_owner: owners,
		automation: ( automations || [] ).filter( ( a ) => a.status === 'active' && a.trigger_key === 'manual' ).map( ( a ) => ( { value: a.id, label: a.name } ) ),
	}[ action ];

	async function apply() {
		setBusy( true );
		try {
			if ( action === 'automation' ) {
				const started = await post( `/automations/${ Number( value ) }/start`, { contact_ids: items.map( ( item ) => item.id ) } );
				notify( startedSummary( started, items.length ) );
				closeModal?.();
				onDone();
				return;
			}
			const payloadValue = action === 'delete' ? null : action === 'set_stage' ? value : Number( value );
			const result = await post( '/contacts/bulk', { ids: items.map( ( item ) => item.id ), action, value: payloadValue, consent } );
			notify( action === 'delete' ? sprintf( /* translators: %d: number of contacts. */ _n( '%d contact deleted.', '%d contacts deleted.', result.affected, 'stedica-crm' ), result.affected ) : summary( result ) );
			closeModal?.();
			onDone();
		} catch ( rejection ) {
			notify( ( await normalizeError( rejection ) ).message );
			setBusy( false );
		}
	}

	return (
		<div className="scrm-bulk">
			<p>
				{ /* translators: %d: number of contacts. */ sprintf( _n( '%d contact selected.', '%d contacts selected.', items.length, 'stedica-crm' ), items.length ) }
				{ action === 'delete' && ' ' + __( 'Deleting removes their notes, tasks and history too. This cannot be undone.', 'stedica-crm' ) }
			</p>
			{ action === 'automation' && options.length === 0 && (
				<p className="scrm-muted">{ __( 'No automation can take people by hand right now. Turn on an automation that starts with “Added by hand” to add people to it here.', 'stedica-crm' ) }</p>
			) }
			{ options && ( action !== 'automation' || options.length > 0 ) && (
				<SelectControl
					label={ __( 'Choose', 'stedica-crm' ) }
					value={ String( value ) }
					options={ [ { value: '', label: '—' }, ...options.map( ( o ) => ( { value: String( o.value ), label: o.label } ) ) ] }
					onChange={ setValue }
					__next40pxDefaultSize
					__nextHasNoMarginBottom
				/>
			) }
			{ action === 'subscribe_list' && (
				<CheckboxControl
					className="scrm-consent"
					label={ __( 'These people agreed to receive messages from me, and I can show when and how.', 'stedica-crm' ) }
					help={ __( 'People who unsubscribed from this list, withdrew consent or objected are left off.', 'stedica-crm' ) }
					checked={ consent }
					onChange={ setConsent }
					__nextHasNoMarginBottom
				/>
			) }
			<div className="scrm-form__actions">
				<Button variant="tertiary" onClick={ closeModal } __next40pxDefaultSize>{ __( 'Cancel', 'stedica-crm' ) }</Button>
				<Button
					variant="primary"
					isDestructive={ action === 'delete' }
					isBusy={ busy }
					disabled={ busy || ( options && value === '' ) || ( action === 'subscribe_list' && ! consent ) }
					onClick={ apply }
					__next40pxDefaultSize
				>
					{ action === 'delete' ? __( 'Delete', 'stedica-crm' ) : __( 'Apply', 'stedica-crm' ) }
				</Button>
			</div>
		</div>
	);
}

/**
 * DataViews actions for the contacts list.
 *
 * @param {Object}   caps   { edit, delete, automate }.
 * @param {Function} onDone Called after any action.
 * @return {Array<Object>} Actions.
 */
export function bulkActions( caps, onDone ) {
	const make = ( id, label, isDestructive = false ) => ( {
		id,
		label,
		isDestructive,
		supportsBulk: true,
		RenderModal: ( { items, closeModal } ) => <BulkAction action={ id } items={ items } closeModal={ closeModal } onDone={ onDone } />,
	} );
	const actions = [];
	if ( caps.edit ) {
		actions.push(
			make( 'add_tag', __( 'Add tag', 'stedica-crm' ) ),
			make( 'remove_tag', __( 'Remove tag', 'stedica-crm' ) ),
			make( 'subscribe_list', __( 'Add to list', 'stedica-crm' ) ),
			make( 'remove_list', __( 'Take off list', 'stedica-crm' ) ),
			make( 'set_stage', __( 'Change stage', 'stedica-crm' ) ),
			make( 'set_owner', __( 'Change owner', 'stedica-crm' ) )
		);
	}
	if ( caps.automate ) {
		actions.push( make( 'automation', __( 'Add to an automation', 'stedica-crm' ) ) );
	}
	if ( caps.delete ) {
		actions.push( make( 'delete', __( 'Delete', 'stedica-crm' ), true ) );
	}
	return actions;
}
