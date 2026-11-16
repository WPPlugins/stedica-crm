/**
 * Runs in words: who went through an automation and what each step did. The automation's
 * People tab lists its contacts; a contact's page lists their automations, with a way to
 * add them to one that is started by hand.
 */
import { Button, SelectControl, Spinner } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __, _x, sprintf } from '@wordpress/i18n';

import { normalizeError, post, request } from '../api';
import { can } from '../data';
import { timeAgo } from '../i18n';
import { notify } from '../notices';
import { automationsResource } from '../resources';

/**
 * Runs with what each step did.
 *
 * @param {Object}   props
 * @param {Array}    props.runs              Runs from the server (Run_Log).
 * @param {Function} [props.onTakeOut]       Takes a contact out; omitted to hide the button.
 * @param {boolean}  [props.showContact]     Name the contact (the automation's People tab).
 * @param {boolean}  [props.linkAutomations] Link each automation (people who build them).
 */
export function RunList( { runs, onTakeOut, showContact, linkAutomations } ) {
	return (
		<ul className="scrm-rows scrm-auto-runs">
			{ runs.map( ( run ) => {
				const open = [ 'active', 'waiting' ].includes( run.status );
				let who = run.automation_name;
				let href = linkAutomations ? `#/automations/${ run.automation_id }` : null;
				if ( showContact ) {
					/* translators: %d: contact id. */
					who = run.contact ? run.contact.name || run.contact.email : sprintf( __( 'Contact #%d', 'stedica-crm' ), run.contact_id );
					href = run.contact ? `#/contacts/${ run.contact_id }` : null;
				}
				return (
					<li key={ run.id } className="scrm-rows__row scrm-auto-run">
						<span className="scrm-rows__main">
							{ href ? (
								<a href={ href }>
									<strong>{ who }</strong>
								</a>
							) : (
								<strong>{ who }</strong>
							) }
							<span>
								{ /* translators: %s: how long ago, e.g. "2 hours ago". */ sprintf( _x( 'Started %s', 'how long ago', 'stedica-crm' ), timeAgo( run.started_at ) ) }
								{ run.reason_text && ` · ${ run.reason_text }` }
							</span>
						</span>
						<span className={ `scrm-chip scrm-chip--run-${ run.status }` }>{ run.status_label }</span>
						{ open && onTakeOut && (
							<Button variant="tertiary" isDestructive onClick={ () => onTakeOut( run ) } __next40pxDefaultSize>
								{ __( 'Take out', 'stedica-crm' ) }
							</Button>
						) }
						{ run.steps.length > 0 && (
							<details className="scrm-auto-run__log">
								<summary>{ __( 'What did the automation do?', 'stedica-crm' ) }</summary>
								<ol>
									{ run.steps.map( ( step, i ) => (
										<li key={ i } className={ `scrm-auto-run__step is-${ step.status }` }>
											<strong>{ step.label }</strong> <span>{ step.text }</span>
										</li>
									) ) }
								</ol>
							</details>
						) }
					</li>
				);
			} ) }
		</ul>
	);
}

/**
 * A contact's automations: the ones they are in and went through, what each did, and
 * "Add to an automation" for those started by hand.
 *
 * @param {Object} props
 * @param {number} props.contactId Contact.
 * @param {number} props.reloadKey Changes to reload.
 */
export function ContactAutomationsCard( { contactId, reloadKey } ) {
	const [ state, setState ] = useState( null );
	const [ revision, setRevision ] = useState( 0 );
	const [ choice, setChoice ] = useState( '' );
	const automations = automationsResource.use();

	useEffect( () => {
		let live = true;
		request( `/contacts/${ contactId }/automations` )
			.then( ( found ) => live && setState( found ) )
			.catch( () => live && setState( false ) );
		return () => {
			live = false;
		};
	}, [ contactId, reloadKey, revision ] );

	if ( state === null ) {
		return (
			<section className="scrm-card">
				<Spinner />
			</section>
		);
	}
	const manual = can( 'automate' ) ? ( automations || [] ).filter( ( a ) => a.status === 'active' && a.trigger_key === 'manual' ) : [];
	if ( state === false || ( ! state.runs.length && ! manual.length ) ) {
		return null;
	}

	async function takeOut( run ) {
		// eslint-disable-next-line no-alert
		if ( ! window.confirm( __( 'Take this contact out of the automation? Its emails that have not gone yet will not go.', 'stedica-crm' ) ) ) {
			return;
		}
		try {
			await post( `/automations/${ run.automation_id }/runs/${ run.id }/remove` );
			notify( __( 'Taken out.', 'stedica-crm' ) );
			setRevision( ( r ) => r + 1 );
		} catch ( rejection ) {
			notify( ( await normalizeError( rejection ) ).message );
		}
	}

	async function add() {
		try {
			const done = await post( `/automations/${ choice }/start`, { contact_ids: [ contactId ] } );
			notify( done.started ? __( 'Added. The first step runs within a few minutes.', 'stedica-crm' ) : __( 'Not added: the contact is already in it, or has been through it and may not start again.', 'stedica-crm' ) );
			setChoice( '' );
			setRevision( ( r ) => r + 1 );
		} catch ( rejection ) {
			notify( ( await normalizeError( rejection ) ).message );
		}
	}

	return (
		<section className="scrm-card">
			<h2 className="scrm-card__title">{ __( 'Automations', 'stedica-crm' ) }</h2>
			{ state.runs.length > 0 ? (
				<RunList runs={ state.runs } onTakeOut={ state.manage ? takeOut : null } linkAutomations={ state.manage } />
			) : (
				<p className="scrm-empty">{ __( 'Not in any automation yet.', 'stedica-crm' ) }</p>
			) }
			{ manual.length > 0 && (
				<div className="scrm-auto-add-people">
					<SelectControl
						label={ __( 'Add to an automation', 'stedica-crm' ) }
						value={ choice }
						options={ [ { value: '', label: __( 'Choose…', 'stedica-crm' ) }, ...manual.map( ( a ) => ( { value: String( a.id ), label: a.name } ) ) ] }
						onChange={ setChoice }
						__next40pxDefaultSize
						__nextHasNoMarginBottom
					/>
					<Button variant="secondary" onClick={ add } disabled={ ! choice } __next40pxDefaultSize>
						{ __( 'Add', 'stedica-crm' ) }
					</Button>
				</div>
			) }
		</section>
	);
}
