/**
 * The Manual button beside each page title, and the pop-up it opens: what the page is for,
 * what is on it and how to use it. The manuals load as their own chunk the first time
 * someone opens one.
 *
 * A screen gets the manual for its id, or for "<id>:record" on a single record (a contact,
 * company, deal or form). An extension's screen can bring its own with `manual`, a function
 * returning the same shape; a screen without one shows no button.
 */
import { Button, Modal, Spinner } from '@wordpress/components';
import { createInterpolateElement, useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { help } from '@wordpress/icons';

import { extraManualSections } from '../extensions';
import { navigate } from '../router';

const BUILT_IN = [ 'today', 'contacts', 'deals', 'documents', 'companies', 'tasks', 'email', 'automations', 'reports', 'store', 'scoring', 'forms', 'import', 'audit', 'settings', 'setup' ];

/**
 * The manual's key for a screen and its route: "contacts" for the list, "contacts:record"
 * for one contact, and "email:record" for one campaign under a tab (/email/campaigns/3).
 * Tabs (such as /scoring/fit) belong to the screen's own manual.
 *
 * @param {Object}   screen Screen.
 * @param {string[]} rest   Path segments after the screen's base.
 * @return {string} Key.
 */
export function manualKey( screen, rest ) {
	const first = rest[ 0 ] || '';
	const record = first === 'new' || /^\d+$/.test( first ) || /^\d+$/.test( rest[ 1 ] || '' );
	return record ? `${ screen.id }:record` : screen.id;
}

/**
 * Text with UI labels in <b></b>, as React elements.
 *
 * @param {string} text Translated text.
 * @return {Element} Text.
 */
const rich = ( text ) => createInterpolateElement( text, { b: <strong /> } );

function ManualBody( { content, onNavigate } ) {
	return (
		<>
			<p className="scrm-manual__intro">{ rich( content.intro ) }</p>
			{ content.sections.map( ( section ) => (
				<section key={ section.title } className="scrm-manual__section">
					<h2>{ section.title }</h2>
					{ section.text && <p>{ rich( section.text ) }</p> }
					{ section.items && (
						<ul>
							{ section.items.map( ( item ) => (
								<li key={ item }>{ rich( item ) }</li>
							) ) }
						</ul>
					) }
					{ section.steps && (
						<ol>
							{ section.steps.map( ( step ) => (
								<li key={ step }>{ rich( step ) }</li>
							) ) }
						</ol>
					) }
				</section>
			) ) }
			{ content.related?.length > 0 && (
				<nav className="scrm-manual__related" aria-label={ __( 'Related pages', 'stedica-crm' ) }>
					<h2>{ __( 'Related pages', 'stedica-crm' ) }</h2>
					<div className="scrm-manual__links">
						{ content.related.map( ( link ) => (
							<Button key={ link.path } variant="secondary" onClick={ () => onNavigate( link.path ) } __next40pxDefaultSize>
								{ link.label }
							</Button>
						) ) }
					</div>
				</nav>
			) }
		</>
	);
}

function ManualModal( { screen, manual, onClose } ) {
	const [ content, setContent ] = useState( () => ( screen.manual ? screen.manual() : null ) );

	useEffect( () => {
		if ( screen.manual ) {
			return;
		}
		let live = true;
		import( /* webpackChunkName: "manual" */ '../manual' ).then( ( module ) => live && setContent( module.manualFor( manual ) ) );
		return () => {
			live = false;
		};
	}, [ screen, manual ] );

	return (
		<Modal
			title={ /* translators: %s: page name, such as Contacts. */ sprintf( __( 'Manual: %s', 'stedica-crm' ), content?.title || screen.title ) }
			onRequestClose={ onClose }
			size="medium"
			className="scrm-manual"
		>
			{ content ? (
				<ManualBody
					content={ { ...content, sections: [ ...content.sections, ...extraManualSections( manual ) ] } }
					onNavigate={ ( path ) => {
						onClose();
						navigate( path );
					} }
				/>
			) : (
				<Spinner />
			) }
		</Modal>
	);
}

/**
 * The button and its pop-up.
 *
 * @param {Object}   props        Props.
 * @param {Object}   props.screen Active screen.
 * @param {string[]} props.rest   Path segments after the screen's base.
 */
export default function ManualButton( { screen, rest } ) {
	const [ open, setOpen ] = useState( false );
	if ( ! screen.manual && ! BUILT_IN.includes( screen.id ) ) {
		return null;
	}
	return (
		<>
			<Button className="scrm-manual-button" variant="secondary" icon={ help } size="compact" aria-haspopup="dialog" onClick={ () => setOpen( true ) }>
				<span className="scrm-manual-button__label">{ __( 'Manual', 'stedica-crm' ) }</span>
			</Button>
			{ open && <ManualModal screen={ screen } manual={ manualKey( screen, rest ) } onClose={ () => setOpen( false ) } /> }
		</>
	);
}
