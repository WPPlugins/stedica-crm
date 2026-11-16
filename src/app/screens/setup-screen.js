/**
 * The setup checklist. One step is open at a time, starting with the next one to do. Steps
 * tick themselves from what the site holds, and a person can mark or skip any of them.
 */
import { Button, Notice, Spinner, TextControl, TextareaControl } from '@wordpress/components';
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Icon, check } from '@wordpress/icons';

import { normalizeError, request } from '../api';
import { SetupProgress } from '../components/setup-card';
import { openFromSetup } from '../components/setup-return';
import data from '../data';
import { notify } from '../notices';

function BusinessForm( { onSaved } ) {
	const [ form, setForm ] = useState( null );
	const [ postal, setPostal ] = useState( '' );
	const [ saving, setSaving ] = useState( false );
	const [ error, setError ] = useState( null );

	useEffect( () => {
		Promise.all( [ request( '/documents/settings' ), request( '/settings' ) ] )
			.then( ( [ business, settings ] ) => {
				setForm( { name: business.business_name, address: business.business_address, currency: settings.currency } );
				setPostal( settings.email_postal_address );
			} )
			.catch( async ( failure ) => setError( ( await normalizeError( failure ) ).message ) );
	}, [] );

	if ( ! form ) {
		return error ? <p role="alert">{ error }</p> : <Spinner />;
	}
	const currency = form.currency.trim().toUpperCase();
	const valid = form.address.trim() && /^[A-Z]{3}$/.test( currency );

	const save = async ( event ) => {
		event.preventDefault();
		setSaving( true );
		setError( null );
		try {
			await request( '/documents/settings', { method: 'POST', data: { settings: { business_name: form.name, business_address: form.address } } } );
			// The address goes on email too, unless someone has already written one there.
			const next = await request( '/settings', { method: 'POST', data: { currency, ...( postal.trim() ? {} : { email_postal_address: form.address } ) } } );
			data.currency = next.currency;
			notify( __( 'Settings saved.', 'stedica-crm' ) );
			onSaved();
		} catch ( failure ) {
			setError( ( await normalizeError( failure ) ).message );
			setSaving( false );
		}
	};

	return (
		<form className="scrm-setup-form" onSubmit={ save } noValidate>
			{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
			<TextControl label={ __( 'Business name', 'stedica-crm' ) } value={ form.name } onChange={ ( name ) => setForm( { ...form, name } ) } __next40pxDefaultSize __nextHasNoMarginBottom />
			<TextareaControl label={ __( 'Postal address', 'stedica-crm' ) } value={ form.address } onChange={ ( address ) => setForm( { ...form, address } ) } rows={ 3 } __nextHasNoMarginBottom />
			<TextControl
				label={ __( 'Currency', 'stedica-crm' ) }
				help={ __( 'Three letters, such as USD, EUR or MXN.', 'stedica-crm' ) }
				value={ form.currency }
				maxLength={ 3 }
				onChange={ ( value ) => setForm( { ...form, currency: value } ) }
				__next40pxDefaultSize
				__nextHasNoMarginBottom
			/>
			<div>
				<Button variant="primary" type="submit" isBusy={ saving } disabled={ saving || ! valid } __next40pxDefaultSize>
					{ __( 'Save', 'stedica-crm' ) }
				</Button>
			</div>
		</form>
	);
}

function Step( { step, isOpen, onToggle, onMark, onReload } ) {
	const panel = `scrm-setup-step-${ step.id }`;
	let status = '';
	if ( step.done ) {
		status = __( 'Step done', 'stedica-crm' );
	} else if ( step.skipped ) {
		status = __( 'Skipped', 'stedica-crm' );
	}
	return (
		<li className={ `scrm-setup-step${ step.done ? ' is-done' : '' }${ step.skipped ? ' is-skipped' : '' }${ isOpen ? ' is-open' : '' }` }>
			<button type="button" className="scrm-setup-step__head" aria-expanded={ isOpen } aria-controls={ panel } onClick={ onToggle }>
				<span className="scrm-setup-step__mark" aria-hidden="true">
					{ step.done && <Icon icon={ check } size={ 20 } /> }
				</span>
				<span className="scrm-setup-step__title">{ step.title }</span>
				{ status && <span className="scrm-setup-step__status">{ status }</span> }
			</button>
			{ isOpen && (
				<div id={ panel } className="scrm-setup-step__body">
					<p>{ step.text }</p>
					{ 'business' === step.form && ! step.done && <BusinessForm onSaved={ onReload } /> }
					<div className="scrm-setup-step__actions">
						{ step.route && (
							<Button variant={ step.done ? 'secondary' : 'primary' } onClick={ () => openFromSetup( step.route ) } __next40pxDefaultSize>
								{ step.action }
							</Button>
						) }
						{ step.url && (
							<Button variant={ step.done ? 'secondary' : 'primary' } href={ step.url } __next40pxDefaultSize>
								{ step.action }
							</Button>
						) }
						{ ! step.done && ! step.skipped && (
							<>
								<Button variant="secondary" onClick={ () => onMark( step, 'done' ) } __next40pxDefaultSize>
									{ __( 'Mark as done', 'stedica-crm' ) }
								</Button>
								<Button variant="tertiary" onClick={ () => onMark( step, 'skipped' ) } __next40pxDefaultSize>
									{ __( 'Skip for now', 'stedica-crm' ) }
								</Button>
							</>
						) }
						{ ! step.found && ( step.done || step.skipped ) && (
							<Button variant="tertiary" onClick={ () => onMark( step, '' ) } __next40pxDefaultSize>
								{ __( 'Undo', 'stedica-crm' ) }
							</Button>
						) }
					</div>
				</div>
			) }
		</li>
	);
}

function Group( { group, onChange } ) {
	const first = group.steps.find( ( step ) => ! step.done && ! step.skipped );
	const [ open, setOpen ] = useState( null );
	const [ error, setError ] = useState( null );
	const [ moveFocus, setMoveFocus ] = useState( false );
	const section = useRef( null );
	const current = open === null ? first?.id : open;

	// The button just pressed is gone, so keyboard users carry on from the step that is open now.
	useEffect( () => {
		if ( moveFocus ) {
			setMoveFocus( false );
			( section.current?.querySelector( '.is-open .scrm-setup-step__head' ) || section.current?.querySelector( '.scrm-card__title' ) )?.focus();
		}
	}, [ moveFocus ] );

	const send = useCallback(
		async ( path, body ) => {
			setError( null );
			try {
				onChange( await request( path, { method: 'POST', data: body } ) );
				return true;
			} catch ( failure ) {
				setError( ( await normalizeError( failure ) ).message );
				return false;
			}
		},
		[ onChange ]
	);

	const mark = async ( step, value ) => {
		// The next step opens by itself; undoing keeps this one open.
		if ( await send( `/setup/steps/${ step.id }`, { mark: value } ) ) {
			setOpen( '' === value ? step.id : null );
			setMoveFocus( true );
		}
	};
	const reload = async () => {
		onChange( await request( '/setup' ) );
		setOpen( null );
		setMoveFocus( true );
	};

	const list = ( steps ) => (
		<ul className="scrm-setup-steps">
			{ steps.map( ( step ) => (
				<Step
					key={ step.id }
					step={ step }
					isOpen={ current === step.id }
					onToggle={ () => setOpen( current === step.id ? '' : step.id ) }
					onMark={ mark }
					onReload={ reload }
				/>
			) ) }
		</ul>
	);
	const needed = group.steps.filter( ( step ) => ! step.optional );
	const optional = group.steps.filter( ( step ) => step.optional );

	return (
		<section ref={ section } className="scrm-card scrm-setup">
			<div className="scrm-card__head">
				<h2 className="scrm-card__title" tabIndex={ -1 }>{ group.title }</h2>
				<Button variant="tertiary" onClick={ () => send( `/setup/groups/${ group.id }`, { hidden: ! group.hidden } ) }>
					{ group.hidden ? __( 'Show on Today', 'stedica-crm' ) : __( 'Hide from Today', 'stedica-crm' ) }
				</Button>
			</div>
			<p>{ group.intro }</p>
			<SetupProgress group={ group } />
			{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
			{ 0 === group.pending && <Notice status="success" isDismissible={ false }>{ sprintf( /* translators: %s: name of a checklist, such as "Set up Stedica CRM". */ __( '%s: everything you need is done. The rest is there when you want it.', 'stedica-crm' ), group.title ) }</Notice> }
			{ needed.length > 0 && (
				<>
					<h3 className="scrm-setup__heading">{ __( 'Start here', 'stedica-crm' ) }</h3>
					{ list( needed ) }
				</>
			) }
			{ optional.length > 0 && (
				<>
					<h3 className="scrm-setup__heading">{ __( 'When you are ready', 'stedica-crm' ) }</h3>
					{ list( optional ) }
				</>
			) }
		</section>
	);
}

export default function SetupScreen() {
	const [ groups, setGroups ] = useState( null );
	const [ order, setOrder ] = useState( [] );
	const [ error, setError ] = useState( null );

	useEffect( () => {
		request( '/setup' )
			.then( ( answer ) => {
				// The newest thing to set up comes first, so Premium's steps don't sit under a
				// finished list. Set once on opening: a list never moves while someone works in it.
				setOrder( [ ...answer.groups ].sort( ( a, b ) => ( 0 === a.pending ) - ( 0 === b.pending ) ).map( ( group ) => group.id ) );
				setGroups( answer.groups );
				// Having opened the list, the notice on the Plugins page has done its job.
				answer.groups
					.filter( ( group ) => ! group.seen )
					.forEach( ( group ) => request( `/setup/groups/${ group.id }`, { method: 'POST', data: { seen: true } } ).catch( () => {} ) );
			} )
			.catch( async ( failure ) => setError( ( await normalizeError( failure ) ).message ) );
	}, [] );

	if ( ! groups ) {
		return error ? <p role="alert">{ error }</p> : <Spinner />;
	}
	const ordered = [ ...groups ].sort( ( a, b ) => order.indexOf( a.id ) - order.indexOf( b.id ) );
	return (
		<div className="scrm-setup-page">
			{ ordered.map( ( group ) => (
				<Group key={ group.id } group={ group } onChange={ ( answer ) => setGroups( answer.groups ) } />
			) ) }
		</div>
	);
}
