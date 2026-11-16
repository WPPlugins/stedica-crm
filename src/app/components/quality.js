/**
 * Data quality: the flags on a contact, and contacts that may be the same person (the list
 * under Contacts, and a note on the contact's page).
 */
import { Button, Modal, Notice, RadioControl, Spinner } from '@wordpress/components';
import { useCallback, useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { chevronLeft } from '@wordpress/icons';

import { normalizeError, post, request } from '../api';
import { can } from '../data';
import { formatCount } from './migration';
import { listSeparator, timeAgo } from '../i18n';
import { notify } from '../notices';
import { CsvButton } from '../screens/reports-tabs';

/**
 * Each flag's name and what it means.
 *
 * @return {Object<string, {label: string, help: string}>} Flags.
 */
export const qualityFlags = () => ( {
	email_syntax: { label: __( 'Email is not valid', 'stedica-crm' ), help: __( 'The email address is not written as an address.', 'stedica-crm' ) },
	email_no_mx: { label: __( 'Email domain takes no mail', 'stedica-crm' ), help: __( 'The email’s domain has no mail server, so mail to it cannot arrive.', 'stedica-crm' ) },
	email_disposable: { label: __( 'Throwaway email', 'stedica-crm' ), help: __( 'The address is from a throwaway mail service and will likely stop working.', 'stedica-crm' ) },
	email_role: { label: __( 'Shared mailbox', 'stedica-crm' ), help: __( 'The address belongs to a role, such as info@ or sales@, rather than a person.', 'stedica-crm' ) },
	no_name: { label: __( 'No name', 'stedica-crm' ), help: __( 'The contact has no first or last name.', 'stedica-crm' ) },
	name_case: { label: __( 'Name in all capitals or lower case', 'stedica-crm' ), help: __( 'The name is written all in capitals or all in lower case, which looks wrong in emails.', 'stedica-crm' ) },
	phone_format: { label: __( 'Phone is not a number', 'stedica-crm' ), help: __( 'The phone needs 7 to 15 digits, with only spaces, dots, dashes or brackets between them.', 'stedica-crm' ) },
	unreachable: { label: __( 'No way to reach them', 'stedica-crm' ), help: __( 'There is no usable email or phone.', 'stedica-crm' ) },
} );

/**
 * Flags as filter options.
 *
 * @return {Array<{value: string, label: string}>} Options.
 */
export const qualityOptions = () => Object.entries( qualityFlags() ).map( ( [ value, flag ] ) => ( { value, label: flag.label } ) );

/**
 * The flags as chips.
 *
 * @param {Object}   props
 * @param {string[]} props.flags Flags.
 */
export function QualityChips( { flags } ) {
	if ( ! flags?.length ) {
		return null;
	}
	const all = qualityFlags();
	return flags.map( ( flag ) => (
		<span key={ flag } className="scrm-chip scrm-chip--quality" title={ all[ flag ]?.help }>
			{ all[ flag ]?.label || flag }
		</span>
	) );
}

/**
 * Why two contacts look alike, in words.
 *
 * @param {string[]} reasons name, phone.
 * @return {string} Text.
 */
function reasonText( reasons ) {
	const words = {
		name: __( 'Same name', 'stedica-crm' ),
		phone: __( 'Same phone', 'stedica-crm' ),
	};
	return reasons.map( ( reason ) => words[ reason ] || reason ).join( listSeparator() );
}

const fullName = ( contact ) => [ contact.first_name, contact.last_name ].filter( Boolean ).join( ' ' ) || contact.email || __( '(no name)', 'stedica-crm' );

/**
 * Choose which contact stays, then merge.
 *
 * @param {Object}   props
 * @param {Object[]} props.contacts The two contacts.
 * @param {Function} props.onClose  Called with the kept contact's id after a merge, else false.
 */
function MergePair( { contacts, onClose } ) {
	const [ keep, setKeep ] = useState( String( contacts[ 0 ].id ) );
	const [ busy, setBusy ] = useState( false );
	const kept = contacts.find( ( c ) => String( c.id ) === keep );
	const dropped = contacts.find( ( c ) => String( c.id ) !== keep );
	// Two contacts with the same name are told apart by their email.
	const who = ( c ) => ( fullName( kept ) === fullName( dropped ) && c.email ? c.email : fullName( c ) );

	async function merge() {
		setBusy( true );
		try {
			await post( `/contacts/${ kept.id }/merge`, { merge_id: dropped.id } );
			notify( __( 'Contacts merged.', 'stedica-crm' ) );
			onClose( kept.id );
		} catch ( rejection ) {
			notify( ( await normalizeError( rejection ) ).message );
			setBusy( false );
		}
	}

	return (
		<Modal title={ __( 'Merge these contacts', 'stedica-crm' ) } onRequestClose={ () => onClose( false ) }>
			<div className="scrm-form">
				<RadioControl
					label={ __( 'Keep', 'stedica-crm' ) }
					selected={ keep }
					options={ contacts.map( ( c ) => ( { value: String( c.id ), label: [ fullName( c ), c.email ].filter( Boolean ).join( listSeparator() ) } ) ) }
					onChange={ setKeep }
				/>
				<p>
					{
						/* translators: 1: kept contact's name (or email, when both share a name), 2: merged contact's. */
						sprintf( __( '%1$s keeps every value it already has. Empty values, tags, lists, history and tasks come over from %2$s, which is then deleted.', 'stedica-crm' ), who( kept ), who( dropped ) )
					}
				</p>
				<div className="scrm-form__actions">
					<Button variant="tertiary" onClick={ () => onClose( false ) }>{ __( 'Cancel', 'stedica-crm' ) }</Button>
					<Button variant="primary" isDestructive onClick={ merge } isBusy={ busy } disabled={ busy }>
						{ __( 'Merge', 'stedica-crm' ) }
					</Button>
				</div>
			</div>
		</Modal>
	);
}

/**
 * One contact in a pair.
 *
 * @param {Object} props
 * @param {Object} props.contact Contact.
 */
function PairSide( { contact } ) {
	return (
		<div className="scrm-pair__side">
			<a href={ `#/contacts/${ contact.id }` }>
				<strong>{ fullName( contact ) }</strong>
			</a>
			{ [ contact.email, contact.phone, [ contact.job_title, contact.company ].filter( Boolean ).join( listSeparator() ) ]
				.filter( Boolean )
				.map( ( line ) => (
					<span key={ line } className="scrm-muted">
						{ line }
					</span>
				) ) }
			<span className="scrm-muted">
				{
					/* translators: %s: how long ago, such as "3 days ago". */
					sprintf( __( 'Added %s', 'stedica-crm' ), timeAgo( contact.created_at ) )
				}
			</span>
		</div>
	);
}

/**
 * Not the same person.
 *
 * @param {number[]} ids The pair.
 */
async function dismiss( ids ) {
	await post( '/contacts/duplicates/dismiss', { ids } );
	notify( __( 'Marked as different people.', 'stedica-crm' ) );
}

/**
 * Contacts → Possible duplicates.
 */
export function DuplicatesView() {
	const [ page, setPage ] = useState( 1 );
	const [ result, setResult ] = useState( null );
	const [ error, setError ] = useState( null );
	const [ merging, setMerging ] = useState( null );
	const [ reloadKey, setReloadKey ] = useState( 0 );

	useEffect( () => {
		let live = true;
		request( `/contacts/duplicates?page=${ page }&per_page=20`, { parse: false } )
			.then( async ( response ) => {
				const items = await response.json();
				if ( live ) {
					setResult( { items, total: Number( response.headers.get( 'X-WP-Total' ) ) || 0 } );
				}
			} )
			.catch( async ( failure ) => live && setError( ( await normalizeError( failure ) ).message ) );
		return () => {
			live = false;
		};
	}, [ page, reloadKey ] );

	const reload = () => setReloadKey( ( key ) => key + 1 );

	return (
		<div className="scrm-duplicates">
			<div className="scrm-toolbar">
				<Button variant="tertiary" icon={ chevronLeft } href="#/contacts" __next40pxDefaultSize>
					{ __( 'Back to contacts', 'stedica-crm' ) }
				</Button>
			</div>
			<section className="scrm-card">
				<h2 className="scrm-card__title">{ __( 'Possible duplicates', 'stedica-crm' ) }</h2>
				<p className="scrm-hint">{ __( 'Contacts with the same name (ignoring accents, capitals and word order) or the same phone number (its last nine digits). Merge them, or mark them as different people so they are not shown again.', 'stedica-crm' ) }</p>
				{ error && <p role="alert">{ error }</p> }
				{ ! result && ! error && <Spinner /> }
				{ result && ! result.items.length && <p className="scrm-empty">{ __( 'No possible duplicates found.', 'stedica-crm' ) }</p> }
				{ result && result.items.length > 0 && (
					<>
						<p className="scrm-muted">
							{
								/* translators: %s: number of pairs. */
								sprintf( _n( '%s pair', '%s pairs', result.total, 'stedica-crm' ), formatCount( result.total ) )
							}
						</p>
						<ul className="scrm-pairs">
							{ result.items.map( ( pair ) => (
								<li key={ pair.contacts.map( ( c ) => c.id ).join( '-' ) } className="scrm-pair">
									<span className="scrm-chip">{ reasonText( pair.reasons ) }</span>
									<div className="scrm-pair__sides">
										<PairSide contact={ pair.contacts[ 0 ] } />
										<PairSide contact={ pair.contacts[ 1 ] } />
									</div>
									{ can( 'edit' ) && (
										<div className="scrm-pair__actions">
											<Button variant="secondary" size="compact" onClick={ () => setMerging( pair.contacts ) }>
												{ __( 'Merge…', 'stedica-crm' ) }
											</Button>
											<Button
												variant="tertiary"
												size="compact"
												onClick={ async () => {
													try {
														await dismiss( pair.contacts.map( ( c ) => c.id ) );
														reload();
													} catch ( failure ) {
														notify( ( await normalizeError( failure ) ).message );
													}
												} }
											>
												{ __( 'Not the same person', 'stedica-crm' ) }
											</Button>
										</div>
									) }
								</li>
							) ) }
						</ul>
						<div className="scrm-form__actions">
							<Button variant="tertiary" onClick={ () => setPage( page - 1 ) } disabled={ page <= 1 }>
								{ __( 'Previous', 'stedica-crm' ) }
							</Button>
							<Button variant="tertiary" onClick={ () => setPage( page + 1 ) } disabled={ page * 20 >= result.total }>
								{ __( 'Next', 'stedica-crm' ) }
							</Button>
						</div>
					</>
				) }
			</section>
			{ merging && (
				<MergePair
					contacts={ merging }
					onClose={ ( merged ) => {
						setMerging( null );
						if ( merged ) {
							reload();
						}
					} }
				/>
			) }
		</div>
	);
}

/**
 * On a contact's page: another contact that may be the same person.
 *
 * @param {Object}   props
 * @param {Object}   props.contact  The contact.
 * @param {Function} props.onMerged Called with the kept contact's id after a merge.
 */
export function DuplicateNote( { contact, onMerged } ) {
	const [ pairs, setPairs ] = useState( [] );
	const [ merging, setMerging ] = useState( null );
	const load = useCallback( () => {
		request( `/contacts/duplicates?contact=${ contact.id }&per_page=3` )
			.then( setPairs )
			.catch( () => setPairs( [] ) );
	}, [ contact.id ] );
	useEffect( load, [ load, contact.version ] );

	if ( ! pairs.length ) {
		return null;
	}
	return (
		<>
			{ pairs.map( ( pair ) => {
				const other = pair.contacts.find( ( c ) => c.id !== contact.id );
				return (
					<Notice
						key={ other.id }
						status="warning"
						isDismissible={ false }
						className="scrm-duplicate-note"
						actions={ [
							{ label: __( 'Open contact', 'stedica-crm' ), url: `#/contacts/${ other.id }` },
							...( can( 'edit' )
								? [
									{ label: __( 'Merge…', 'stedica-crm' ), onClick: () => setMerging( pair.contacts ) },
									{
										label: __( 'Not the same person', 'stedica-crm' ),
										onClick: async () => {
											try {
												await dismiss( pair.contacts.map( ( c ) => c.id ) );
												load();
											} catch ( failure ) {
												notify( ( await normalizeError( failure ) ).message );
											}
										},
									},
								]
								: [] ),
						] }
					>
						{
							/* translators: 1: other contact's name, 2: why, such as "Same name". */
							sprintf( __( 'This may be the same person as %1$s (%2$s).', 'stedica-crm' ), fullName( other ), reasonText( pair.reasons ) )
						}
					</Notice>
				);
			} ) }
			{ merging && (
				<MergePair
					contacts={ merging }
					onClose={ ( merged ) => {
						setMerging( null );
						if ( merged ) {
							onMerged( merged );
						}
					} }
				/>
			) }
		</>
	);
}

/**
 * Reports → Data quality: how many contacts have each flag.
 */
export function QualityReport() {
	const [ report, setReport ] = useState( null );
	const [ error, setError ] = useState( null );
	useEffect( () => {
		request( '/reports/quality' )
			.then( setReport )
			.catch( async ( failure ) => setError( ( await normalizeError( failure ) ).message ) );
	}, [] );
	if ( error ) {
		return <p role="alert">{ error }</p>;
	}
	if ( ! report ) {
		return <Spinner />;
	}
	const flags = qualityFlags();
	const rows = Object.keys( flags )
		.filter( ( flag ) => flag !== 'email_no_mx' || report.mx )
		.map( ( flag ) => ( { key: flag, label: flags[ flag ].label, help: flags[ flag ].help, count: report.flags[ flag ] || 0 } ) );
	const max = Math.max( 0, ...rows.map( ( row ) => row.count ) );
	return (
		<div className="scrm-report">
			<div className="scrm-toolbar">
				<span className="scrm-toolbar__spacer" />
				<CsvButton name="quality" />
			</div>
			<section className="scrm-card">
				<div className="scrm-stats scrm-stats--report">
					<div className="scrm-stat">
						<span className="scrm-stat__label">{ __( 'Contacts', 'stedica-crm' ) }</span>
						<span className="scrm-stat__value">{ formatCount( report.contacts ) }</span>
					</div>
					<div className="scrm-stat">
						<span className="scrm-stat__label">{ __( 'With an issue', 'stedica-crm' ) }</span>
						<span className="scrm-stat__value">
							<a href="#/contacts?quality=any">{ formatCount( report.with_issues ) }</a>
						</span>
					</div>
					{ report.waiting > 0 && (
						<div className="scrm-stat">
							<span className="scrm-stat__label">{ __( 'Still to be checked', 'stedica-crm' ) }</span>
							<span className="scrm-stat__value">{ formatCount( report.waiting ) }</span>
							<span className="scrm-stat__detail">{ __( 'Checked in the background, a few hundred at a time.', 'stedica-crm' ) }</span>
						</div>
					) }
				</div>
				<div className="scrm-report-scroll">
					<table className="scrm-table scrm-report-table" aria-label={ __( 'Data quality', 'stedica-crm' ) }>
						<thead>
							<tr>
								<th scope="col">{ __( 'Issue', 'stedica-crm' ) }</th>
								<th scope="col">{ __( 'Contacts', 'stedica-crm' ) }</th>
							</tr>
						</thead>
						<tbody>
							{ rows.map( ( row ) => (
								<tr key={ row.key }>
									<th scope="row">
										<a href={ `#/contacts?quality=${ row.key }` }>{ row.label }</a>
										<span className="scrm-hint">{ row.help }</span>
									</th>
									<td>
										<span className="scrm-cellbar" aria-hidden="true">
											<span style={ { width: max > 0 ? `${ Math.max( row.count > 0 ? 2 : 0, ( row.count / max ) * 100 ) }%` : 0 } } />
										</span>
										{ formatCount( row.count ) }
									</td>
								</tr>
							) ) }
						</tbody>
					</table>
				</div>
				<p className="scrm-hint">
					{ report.mx ? __( 'Mail domains are checked through your server’s own DNS. Nothing is sent to the contacts.', 'stedica-crm' ) : __( 'The mail-domain check is off (Settings, Company data).', 'stedica-crm' ) }
				</p>
			</section>
		</div>
	);
}
