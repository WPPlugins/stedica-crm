/**
 * The setup card on Today: how far along setup is and what comes next, for people who manage
 * settings. It disappears when the needed steps are finished or someone hides it, and it only
 * ever points the way: nothing in the CRM waits for it.
 */
import { Button } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

import { request } from '../api';
import { can } from '../data';
import { navigate } from '../router';

/**
 * The progress bar shared with the checklist.
 *
 * @param {Object} props       Props.
 * @param {Object} props.group Group.
 * @return {Element} Bar.
 */
export function SetupProgress( { group } ) {
	/* translators: 1: steps finished, 2: all steps. */
	const label = sprintf( __( '%1$d of %2$d steps done', 'stedica-crm' ), group.finished, group.total );
	return (
		<div className="scrm-setup-progress">
			<div className="scrm-setup-progress__bar" role="progressbar" aria-label={ group.title } aria-valuemin={ 0 } aria-valuemax={ group.total } aria-valuenow={ group.finished } aria-valuetext={ label }>
				<span style={ { width: `${ Math.round( ( group.finished / group.total ) * 100 ) }%` } } />
			</div>
			<span className="scrm-setup-progress__label">{ label }</span>
		</div>
	);
}

export default function SetupCards() {
	const [ groups, setGroups ] = useState( [] );

	useEffect( () => {
		if ( ! can( 'settings' ) ) {
			return;
		}
		// Without an answer, as when offline, Today simply shows no card.
		request( '/setup' )
			.then( ( answer ) => setGroups( answer.groups ) )
			.catch( () => setGroups( [] ) );
	}, [] );

	const [ moveFocus, setMoveFocus ] = useState( false );

	// The card and its button are gone, so keyboard users carry on from the next card or the page.
	useEffect( () => {
		if ( moveFocus ) {
			setMoveFocus( false );
			( document.querySelector( '.scrm-setup-card button' ) || document.querySelector( '.scrm__heading button' ) )?.focus();
		}
	}, [ moveFocus ] );

	const hide = ( id ) =>
		request( `/setup/groups/${ id }`, { method: 'POST', data: { hidden: true } } )
			.then( ( answer ) => setGroups( answer.groups ) )
			.catch( () => setGroups( ( current ) => current.filter( ( group ) => group.id !== id ) ) )
			.finally( () => setMoveFocus( true ) );

	return groups
		.filter( ( group ) => ! group.hidden && group.pending > 0 )
		.map( ( group ) => {
			const next = group.steps.find( ( step ) => ! step.optional && ! step.done && ! step.skipped );
			return (
				<section key={ group.id } className="scrm-card scrm-setup-card">
					<div className="scrm-card__head">
						<h2 className="scrm-card__title">{ group.title }</h2>
					</div>
					<SetupProgress group={ group } />
					{ next && (
						<p className="scrm-setup-card__next">
							{ /* translators: %s: the next setup step, such as "Add your business details". */ sprintf( __( 'Next: %s', 'stedica-crm' ), next.title ) }
						</p>
					) }
					<div className="scrm-setup-card__actions">
						<Button variant="primary" onClick={ () => navigate( '/setup' ) } __next40pxDefaultSize>
							{ __( 'Continue setup', 'stedica-crm' ) }
						</Button>
						<Button variant="tertiary" onClick={ () => hide( group.id ) } __next40pxDefaultSize>
							{ __( 'Hide', 'stedica-crm' ) }
						</Button>
					</div>
				</section>
			);
		} );
}
