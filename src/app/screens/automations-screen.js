/**
 * Automations: the list, and a new one from a recipe, from scratch or from a file.
 * /automations/12 opens one in the builder.
 */
import { Button, FormFileUpload, Modal, Notice, SelectControl, Spinner, TabPanel, TextControl } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { plus } from '@wordpress/icons';

import { create, list, normalizeError, post } from '../api';
import { automationStatuses, useAutomationMeta } from '../automation';
import { timeAgo } from '../i18n';
import { automationsResource } from '../resources';
import { navigate } from '../router';
import AutomationBuilder from './automation-builder';

/**
 * Recipe groups.
 *
 * @return {Object<string, string>} Labels.
 */
function recipeGroups() {
	return {
		nurture: __( 'Welcome and nurture', 'stedica-crm' ),
		sales: __( 'Sales follow-up', 'stedica-crm' ),
		store: __( 'Store', 'stedica-crm' ),
		dates: __( 'Dates', 'stedica-crm' ),
		other: __( 'Other', 'stedica-crm' ),
	};
}

/**
 * A new automation: from a recipe, blank, or imported from a file.
 *
 * @param {Object}   props
 * @param {Function} props.onClose Close.
 */
function NewAutomation( { onClose } ) {
	const meta = useAutomationMeta();
	const [ name, setName ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( null );

	async function open( promise ) {
		setBusy( true );
		setError( null );
		try {
			const record = await promise;
			automationsResource.refresh();
			onClose();
			navigate( `/automations/${ record.id }` );
		} catch ( rejection ) {
			setError( ( await normalizeError( rejection ) ).message );
			setBusy( false );
		}
	}

	function importFile( event ) {
		const file = event.target.files?.[ 0 ];
		if ( ! file ) {
			return;
		}
		const reader = new window.FileReader();
		reader.onload = () => {
			let data = null;
			try {
				data = JSON.parse( String( reader.result ) );
			} catch {
				setError( __( 'This file is not a Stedica CRM automation.', 'stedica-crm' ) );
				return;
			}
			open( post( '/automations/import', { data } ) );
		};
		reader.readAsText( file );
	}

	const groups = recipeGroups();
	const recipes = meta ? meta.recipes : [];
	return (
		<Modal title={ __( 'New automation', 'stedica-crm' ) } onRequestClose={ onClose } size="large">
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			<TabPanel
				className="scrm-tabs"
				tabs={ [
					{ name: 'recipes', title: __( 'From a recipe', 'stedica-crm' ) },
					{ name: 'blank', title: __( 'From scratch', 'stedica-crm' ) },
					{ name: 'file', title: __( 'From a file', 'stedica-crm' ) },
				] }
			>
				{ ( tab ) => {
					if ( tab.name === 'blank' ) {
						return (
							<div className="scrm-auto-new">
								<TextControl label={ __( 'Name', 'stedica-crm' ) } value={ name } onChange={ setName } __next40pxDefaultSize __nextHasNoMarginBottom />
								<div className="scrm-form__actions">
									<Button variant="primary" onClick={ () => open( create( 'automations', { name: name.trim() } ) ) } isBusy={ busy } disabled={ busy || ! name.trim() } __next40pxDefaultSize>
										{ __( 'Create and build', 'stedica-crm' ) }
									</Button>
								</div>
							</div>
						);
					}
					if ( tab.name === 'file' ) {
						return (
							<div className="scrm-auto-new">
								<p>{ __( 'Choose an automation exported from Stedica CRM, on this site or another. It comes in as a draft with its emails; tags, lists and other things it uses are matched by name, and missing tags and lists are created.', 'stedica-crm' ) }</p>
								<FormFileUpload accept="application/json,.json" onChange={ importFile } render={ ( { openFileDialog } ) => (
									<Button variant="primary" onClick={ openFileDialog } isBusy={ busy } disabled={ busy } __next40pxDefaultSize>
										{ __( 'Choose a file…', 'stedica-crm' ) }
									</Button>
								) } />
							</div>
						);
					}
					if ( ! meta ) {
						return meta === false ? <p role="alert">{ __( 'The recipes could not load. Reload the page to try again.', 'stedica-crm' ) }</p> : <Spinner />;
					}
					return (
						<div className="scrm-auto-recipes">
							<p className="scrm-muted">{ __( 'A recipe is a ready-made automation with its emails written. It starts as a draft: check the steps, change the emails to sound like you, then turn it on.', 'stedica-crm' ) }</p>
							{ Object.entries( groups ).map( ( [ group, label ] ) => {
								const inGroup = recipes.filter( ( r ) => r.group === group );
								return inGroup.length ? (
									<section key={ group } className="scrm-auto-choices">
										<h3>{ label }</h3>
										<ul>
											{ inGroup.map( ( recipe ) => (
												<li key={ recipe.key }>
													<Button variant="secondary" className="scrm-auto-choice" onClick={ () => open( post( `/automations/recipes/${ recipe.key }` ) ) } disabled={ busy || ! recipe.available } __next40pxDefaultSize>
														<span>
															<strong>{ recipe.label }</strong>
															<span className="scrm-muted">{ recipe.available ? recipe.description : recipe.needs }</span>
														</span>
													</Button>
												</li>
											) ) }
										</ul>
									</section>
								) : null;
							} ) }
						</div>
					);
				} }
			</TabPanel>
		</Modal>
	);
}

function AutomationList() {
	const meta = useAutomationMeta();
	const [ status, setStatus ] = useState( '' );
	const [ page, setPage ] = useState( 1 );
	const [ result, setResult ] = useState( null );
	const [ error, setError ] = useState( null );
	const [ adding, setAdding ] = useState( false );

	useEffect( () => {
		let live = true;
		list( 'automations', { page, per_page: 25, orderby: 'updated_at', order: 'desc', ...( status ? { status } : {} ) } )
			.then( ( found ) => live && ( setResult( found ), setError( null ) ) )
			.catch( async ( rejection ) => live && setError( ( await normalizeError( rejection ) ).message ) );
		return () => {
			live = false;
		};
	}, [ status, page ] );

	const statuses = automationStatuses();
	const triggerLabel = ( key ) => meta?.triggers?.find( ( t ) => t.key === key )?.label || '';
	return (
		<section className="scrm-card">
			<div className="scrm-card__head">
				<h2 className="scrm-card__title">{ __( 'Automations', 'stedica-crm' ) }</h2>
				<div className="scrm-toolbar">
					<SelectControl
						label={ __( 'Status', 'stedica-crm' ) }
						hideLabelFromVision
						value={ status }
						options={ [ { value: '', label: __( 'All statuses', 'stedica-crm' ) }, ...Object.entries( statuses ).map( ( [ value, label ] ) => ( { value, label } ) ) ] }
						onChange={ ( value ) => ( setStatus( value ), setPage( 1 ) ) }
						__next40pxDefaultSize
						__nextHasNoMarginBottom
					/>
					<Button variant="primary" icon={ plus } onClick={ () => setAdding( true ) } __next40pxDefaultSize>
						{ __( 'New automation', 'stedica-crm' ) }
					</Button>
				</div>
			</div>
			{ error && <p role="alert">{ error }</p> }
			{ ! error && ! result && <Spinner /> }
			{ result && result.items.length === 0 && (
				<p className="scrm-empty">
					{ status
						? __( 'No automations with this status.', 'stedica-crm' )
						: __( 'No automations yet. An automation does the follow-up for you: when something happens to a contact, it waits, sends emails, tags, creates tasks and tells your team. Start from a recipe to see how one is built.', 'stedica-crm' ) }
				</p>
			) }
			{ result && result.items.length > 0 && (
				<ul className="scrm-rows scrm-automations">
					{ result.items.map( ( automation ) => (
						<li key={ automation.id } className="scrm-rows__row">
							<span className="scrm-rows__main">
								<a href={ `#/automations/${ automation.id }` }>
									<strong>{ automation.name }</strong>
								</a>
								<span>
									{ triggerLabel( automation.trigger_key ) || __( 'No trigger yet', 'stedica-crm' ) }
									{ ' · ' }
									{ /* translators: %s: how long ago, e.g. "2 hours ago". */ sprintf( __( 'Edited %s', 'stedica-crm' ), timeAgo( automation.updated_at ) ) }
								</span>
							</span>
							<span className={ `scrm-chip scrm-chip--automation-${ automation.status }` }>{ statuses[ automation.status ] }</span>
							{ automation.entered > 0 && (
								<span className="scrm-rows__count">
									{ /* translators: %d: number of contacts who started the automation. */ sprintf( _n( '%d started', '%d started', automation.entered, 'stedica-crm' ), automation.entered ) }
									<span className="scrm-muted">
										{ ' · ' }
										{ /* translators: %d: number of contacts who finished the automation. */ sprintf( _n( '%d finished', '%d finished', automation.completed, 'stedica-crm' ), automation.completed ) }
									</span>
								</span>
							) }
						</li>
					) ) }
				</ul>
			) }
			{ result && result.totalPages > 1 && (
				<div className="scrm-pager">
					<Button variant="tertiary" onClick={ () => setPage( page - 1 ) } disabled={ page <= 1 }>
						{ __( 'Newer', 'stedica-crm' ) }
					</Button>
					<span className="scrm-muted">{ /* translators: 1: page number, 2: number of pages. */ sprintf( __( 'Page %1$d of %2$d', 'stedica-crm' ), page, result.totalPages ) }</span>
					<Button variant="tertiary" onClick={ () => setPage( page + 1 ) } disabled={ page >= result.totalPages }>
						{ __( 'Older', 'stedica-crm' ) }
					</Button>
				</div>
			) }
			{ adding && <NewAutomation onClose={ () => setAdding( false ) } /> }
		</section>
	);
}

export default function AutomationsScreen( { rest = [] } ) {
	const id = Number( rest[ 0 ] );
	if ( id > 0 ) {
		return <AutomationBuilder key={ id } id={ id } />;
	}
	return (
		<div className="scrm-automations-page">
			<AutomationList />
		</div>
	);
}
