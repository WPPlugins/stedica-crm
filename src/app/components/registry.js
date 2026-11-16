/**
 * A company's entry in a public registry: what was found, and the lookup that finds it.
 * Shown only when the site turned at least one registry on, or the company was already
 * looked up.
 */
import { Button, Modal, Notice, SelectControl, Spinner, TextControl } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { search as searchIcon, update } from '@wordpress/icons';

import { normalizeError, post, request } from '../api';
import data, { can } from '../data';
import { listSeparator, timeAgo } from '../i18n';
import { notify } from '../notices';

const STATUSES = () => ( {
	active: __( 'Active', 'stedica-crm' ),
	inactive: __( 'Inactive', 'stedica-crm' ),
	dissolved: __( 'Dissolved', 'stedica-crm' ),
	ceased: __( 'Ceased trading', 'stedica-crm' ),
	closed: __( 'Closed', 'stedica-crm' ),
	'converted-closed': __( 'Closed', 'stedica-crm' ),
	liquidation: __( 'In liquidation', 'stedica-crm' ),
	administration: __( 'In administration', 'stedica-crm' ),
	receivership: __( 'In receivership', 'stedica-crm' ),
	'insolvency-proceedings': __( 'Insolvency proceedings', 'stedica-crm' ),
	'voluntary-arrangement': __( 'Voluntary arrangement', 'stedica-crm' ),
	removed: __( 'Removed', 'stedica-crm' ),
	registered: __( 'Registered', 'stedica-crm' ),
	open: __( 'Open', 'stedica-crm' ),
} );

const SOURCES = () => ( {
	companies_house: __( 'Companies House (UK)', 'stedica-crm' ),
	gleif: __( 'GLEIF (LEI, worldwide)', 'stedica-crm' ),
	sec: __( 'SEC EDGAR (US listed companies)', 'stedica-crm' ),
	sirene: __( 'Annuaire des entreprises (France)', 'stedica-crm' ),
} );

/**
 * A registry status in words; one the CRM does not know is shown as the registry gives it.
 *
 * @param {string} status Status.
 * @return {string} Label.
 */
export const statusLabel = ( status ) => STATUSES()[ status ] || status.replace( /-/g, ' ' );

/**
 * Search and pick.
 *
 * @param {Object}   props
 * @param {Object}   props.company The company.
 * @param {Function} props.onClose Closes it.
 * @param {Function} props.onPicked Called with the stored registry details.
 */
function Lookup( { company, onClose, onPicked } ) {
	const sources = data.registries || [];
	const [ source, setSource ] = useState( sources[ 0 ] || '' );
	const [ query, setQuery ] = useState( company.name );
	const [ results, setResults ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( null );

	async function search( event ) {
		event?.preventDefault();
		setBusy( true );
		setError( null );
		try {
			setResults( await request( `/companies/${ company.id }/registry/search?source=${ encodeURIComponent( source ) }&q=${ encodeURIComponent( query ) }` ) );
		} catch ( failure ) {
			setResults( null );
			setError( ( await normalizeError( failure ) ).message );
		} finally {
			setBusy( false );
		}
	}

	async function pick( row ) {
		setBusy( true );
		setError( null );
		try {
			const saved = await post( `/companies/${ company.id }/registry`, { source, registry_id: row.id } );
			onPicked( saved.registry );
		} catch ( failure ) {
			setError( ( await normalizeError( failure ) ).message );
			setBusy( false );
		}
	}

	return (
		<Modal title={ __( 'Look up in a registry', 'stedica-crm' ) } onRequestClose={ onClose } size="medium">
			<form className="scrm-registry-search" onSubmit={ search }>
				{ sources.length > 1 && (
					<SelectControl
						label={ __( 'Registry', 'stedica-crm' ) }
						value={ source }
						options={ sources.map( ( value ) => ( { value, label: SOURCES()[ value ] || value } ) ) }
						onChange={ ( value ) => {
							setSource( value );
							setResults( null );
						} }
						__next40pxDefaultSize
						__nextHasNoMarginBottom
					/>
				) }
				<TextControl label={ __( 'Company name or number', 'stedica-crm' ) } value={ query } onChange={ setQuery } __next40pxDefaultSize __nextHasNoMarginBottom />
				<Button variant="primary" type="submit" icon={ searchIcon } isBusy={ busy } disabled={ busy || query.trim().length < 2 } __next40pxDefaultSize>
					{ __( 'Search', 'stedica-crm' ) }
				</Button>
			</form>
			<p className="scrm-hint">
				{
					/* translators: %s: registry name. */
					sprintf( __( 'Only what you type is sent to %s.', 'stedica-crm' ), SOURCES()[ source ] || source )
				}
			</p>
			{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
			{ results && ! results.length && <p className="scrm-empty">{ __( 'No company found. Try fewer words, or the registered number.', 'stedica-crm' ) }</p> }
			{ results && results.length > 0 && (
				<ul className="scrm-registry-results">
					{ results.map( ( row ) => (
						<li key={ row.id }>
							<span>
								<strong>{ row.name }</strong>
								<span className="scrm-muted">{ [ row.id, row.status ? statusLabel( row.status ) : '' ].filter( Boolean ).join( listSeparator() ) }</span>
								{ row.address && <span className="scrm-muted">{ row.address }</span> }
							</span>
							<Button variant="secondary" size="compact" onClick={ () => pick( row ) } disabled={ busy }>
								{ __( 'Use this', 'stedica-crm' ) }
							</Button>
						</li>
					) ) }
				</ul>
			) }
		</Modal>
	);
}

/**
 * The company page's registry card.
 *
 * @param {Object}   props
 * @param {Object}   props.company  The company.
 * @param {Function} props.onChange Called with the new registry details (or null).
 */
export default function RegistryCard( { company, onChange } ) {
	const [ looking, setLooking ] = useState( false );
	const [ busy, setBusy ] = useState( false );
	const registry = company.registry;
	const enabled = ( data.registries || [] ).length > 0;
	if ( ! registry && ! ( enabled && can( 'edit' ) ) ) {
		return null;
	}

	async function act( promise, done ) {
		setBusy( true );
		try {
			const result = await promise;
			onChange( result.registry );
			notify( done );
		} catch ( failure ) {
			notify( ( await normalizeError( failure ) ).message );
		} finally {
			setBusy( false );
		}
	}

	return (
		<section className="scrm-card">
			<div className="scrm-card__head">
				<h2 className="scrm-card__title">{ __( 'Registry', 'stedica-crm' ) }</h2>
				{ busy && <Spinner /> }
			</div>
			{ registry ? (
				<>
					<dl className="scrm-details">
						{ [
							[ __( 'Legal name', 'stedica-crm' ), registry.legal_name ],
							[ registry.label, registry.id ],
							[ __( 'Status', 'stedica-crm' ), registry.status ? statusLabel( registry.status ) : '—' ],
							[ __( 'Registered address', 'stedica-crm' ), registry.address || '—' ],
						].map( ( [ label, value ] ) => (
							<div key={ label } className="scrm-details__row">
								<dt>{ label }</dt>
								<dd>{ value }</dd>
							</div>
						) ) }
					</dl>
					<p className="scrm-hint">
						{
							/* translators: %s: how long ago, such as "3 days ago". */
							sprintf( __( 'Checked %s.', 'stedica-crm' ), timeAgo( registry.checked_at ) )
						}
					</p>
					{ can( 'edit' ) && (
						<div className="scrm-form__actions">
							{ ( data.registries || [] ).includes( registry.source ) && (
								<Button variant="secondary" size="compact" icon={ update } disabled={ busy } onClick={ () => act( post( `/companies/${ company.id }/registry/refresh` ), __( 'Registry details updated.', 'stedica-crm' ) ) }>
									{ __( 'Refresh', 'stedica-crm' ) }
								</Button>
							) }
							<Button variant="tertiary" size="compact" isDestructive disabled={ busy } onClick={ () => act( request( `/companies/${ company.id }/registry`, { method: 'DELETE' } ), __( 'Registry details removed.', 'stedica-crm' ) ) }>
								{ __( 'Remove', 'stedica-crm' ) }
							</Button>
						</div>
					) }
				</>
			) : (
				<>
					<p className="scrm-empty">{ __( 'Find the company’s legal name, number, status and registered address in a public registry.', 'stedica-crm' ) }</p>
					<Button variant="secondary" icon={ searchIcon } onClick={ () => setLooking( true ) } __next40pxDefaultSize>
						{ __( 'Look up in a registry', 'stedica-crm' ) }
					</Button>
				</>
			) }
			{ looking && (
				<Lookup
					company={ company }
					onClose={ () => setLooking( false ) }
					onPicked={ ( picked ) => {
						setLooking( false );
						onChange( picked );
						notify( __( 'Registry details saved.', 'stedica-crm' ) );
					} }
				/>
			) }
		</section>
	);
}
