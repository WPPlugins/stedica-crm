/**
 * Contact import: upload a CSV, or choose another system to move from, map its columns or
 * fields, choose what to do with duplicates, then run it in small batches from the browser
 * so no request outlives the host's time limit.
 */
import { Button, CheckboxControl, FormFileUpload, Notice, ProgressBar, RadioControl, SelectControl, Spinner } from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { upload as uploadIcon } from '@wordpress/icons';

import { normalizeError, post, request, upload } from '../api';
import { Connect, MigrationMapping, MigrationReport, Sources, formatCount, useStepFocus } from '../components/migration';
import { TagPicker } from '../components/pickers';
import data from '../data';
import { navigate } from '../router';
import { listsResource, useOwnerOptions, useStages } from '../resources';

const FINISHED = [ 'done', 'cancelled', 'failed' ];

function Upload( { onUploaded } ) {
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( null );

	async function send( file ) {
		if ( ! file ) {
			return;
		}
		setBusy( true );
		setError( null );
		try {
			onUploaded( await upload( '/imports', file ) );
		} catch ( rejection ) {
			setError( ( await normalizeError( rejection ) ).message );
		} finally {
			setBusy( false );
		}
	}

	return (
		<section className="scrm-card scrm-import__upload">
			{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
			<p>{ __( 'Upload a CSV file with one contact per row. The first row must be the column names. Exports from Excel, Google Sheets, HubSpot and most CRMs work as they are.', 'stedica-crm' ) }</p>
			<FormFileUpload accept=".csv,text/csv" onChange={ ( event ) => send( event.currentTarget.files?.[ 0 ] ) } render={ ( { openFileDialog } ) => (
				<Button variant="primary" icon={ uploadIcon } onClick={ openFileDialog } isBusy={ busy } disabled={ busy } __next40pxDefaultSize>
					{ __( 'Choose a CSV file', 'stedica-crm' ) }
				</Button>
			) } />
			<p className="scrm-hint">{ __( 'Up to 200,000 rows. People already in the CRM are matched by email address.', 'stedica-crm' ) }</p>
		</section>
	);
}

function Mapping( { job, onStarted, onCancel } ) {
	const [ targets, setTargets ] = useState( null );
	const [ mapping, setMapping ] = useState( () => Object.fromEntries( job.header.map( ( _, i ) => [ i, job.mapping[ i ] ?? 'skip' ] ) ) );
	const [ dedupe, setDedupe ] = useState( 'update' );
	const [ tagIds, setTagIds ] = useState( [] );
	const [ listId, setListId ] = useState( 0 );
	const [ consent, setConsent ] = useState( false );
	const [ ownerId, setOwnerId ] = useState( data.user?.id ?? 0 );
	const stages = useStages();
	const [ stage, setStage ] = useState( '' );
	const lists = listsResource.use();
	const owners = useOwnerOptions( __( 'Nobody', 'stedica-crm' ) );
	const [ error, setError ] = useState( null );
	const [ busy, setBusy ] = useState( false );

	useEffect( () => {
		request( '/imports/targets' ).then( setTargets ).catch( () => setTargets( [] ) );
	}, [] );

	const chosen = Object.values( mapping ).filter( ( t ) => t !== 'skip' );
	const twice = chosen.find( ( t, i ) => chosen.indexOf( t ) !== i );
	const named = chosen.some( ( t ) => [ 'email', 'first_name', 'last_name', 'full_name' ].includes( t ) );

	async function start() {
		setBusy( true );
		setError( null );
		try {
			const options = { mapping, dedupe, tag_ids: tagIds, list_id: listId, consent, owner_id: ownerId };
			if ( stage ) {
				options.lifecycle_stage = stage;
			}
			onStarted( await post( `/imports/${ job.id }/start`, options ) );
		} catch ( rejection ) {
			setError( ( await normalizeError( rejection ) ).message );
			setBusy( false );
		}
	}

	if ( ! targets ) {
		return <Spinner />;
	}
	return (
		<section className="scrm-card scrm-import">
			<h2 className="scrm-card__title">
				{ /* translators: 1: file name, 2: number of rows. */ sprintf( __( '%1$s: %2$d rows', 'stedica-crm' ), job.file_name, job.total_rows ) }
			</h2>
			{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
			<p className="scrm-hint">{ __( 'Match each column to a contact field. Columns set to “Do not import” are ignored.', 'stedica-crm' ) }</p>
			<ul className="scrm-mapping">
				{ job.header.map( ( column, index ) => (
					<li key={ index } className="scrm-mapping__row">
						<span className="scrm-mapping__column">
							<strong>{ column || sprintf( /* translators: %d: column number. */ __( 'Column %d', 'stedica-crm' ), index + 1 ) }</strong>
							<span>{ job.sample.map( ( row ) => row[ index ] ).filter( Boolean ).slice( 0, 3 ).join( ' · ' ) }</span>
						</span>
						<SelectControl
							label={ sprintf( /* translators: %s: column name. */ __( 'Field for %s', 'stedica-crm' ), column ) }
							hideLabelFromVision
							value={ mapping[ index ] }
							options={ targets }
							onChange={ ( target ) => setMapping( { ...mapping, [ index ]: target } ) }
							__next40pxDefaultSize
							__nextHasNoMarginBottom
						/>
					</li>
				) ) }
			</ul>
			{ twice && <Notice status="warning" isDismissible={ false }>{ __( 'Two columns are mapped to the same field. Map each field once.', 'stedica-crm' ) }</Notice> }
			{ ! named && <Notice status="warning" isDismissible={ false }>{ __( 'Map at least one column to Email, First name, Last name or Full name.', 'stedica-crm' ) }</Notice> }

			<h3>{ __( 'Options', 'stedica-crm' ) }</h3>
			<RadioControl
				label={ __( 'When an email address is already in the CRM', 'stedica-crm' ) }
				selected={ dedupe }
				options={ [
					{ value: 'update', label: __( 'Update the existing contact (empty cells never erase data)', 'stedica-crm' ) },
					{ value: 'skip', label: __( 'Skip the row', 'stedica-crm' ) },
				] }
				onChange={ setDedupe }
			/>
			<div className="scrm-import__options">
				<TagPicker label={ __( 'Tag every imported contact with', 'stedica-crm' ) } value={ tagIds } onChange={ setTagIds } />
				<SelectControl
					label={ __( 'Owner', 'stedica-crm' ) }
					value={ String( ownerId ) }
					options={ owners.map( ( o ) => ( { value: String( o.value ), label: o.label } ) ) }
					onChange={ ( v ) => setOwnerId( Number( v ) ) }
					__next40pxDefaultSize
					__nextHasNoMarginBottom
				/>
				<SelectControl
					label={ __( 'Stage for new contacts', 'stedica-crm' ) }
					help={ __( 'Used when the file has no stage column or the cell is empty.', 'stedica-crm' ) }
					value={ stage }
					options={ [ { value: '', label: __( 'Default stage', 'stedica-crm' ) }, ...stages.map( ( s ) => ( { value: s.value, label: s.label } ) ) ] }
					onChange={ setStage }
					__next40pxDefaultSize
					__nextHasNoMarginBottom
				/>
				<SelectControl
					label={ __( 'Add to list', 'stedica-crm' ) }
					value={ String( listId ) }
					options={ [ { value: '0', label: __( 'No list', 'stedica-crm' ) }, ...lists.map( ( l ) => ( { value: String( l.id ), label: l.name } ) ) ] }
					onChange={ ( v ) => setListId( Number( v ) ) }
					__next40pxDefaultSize
					__nextHasNoMarginBottom
				/>
			</div>
			{ listId > 0 && (
				<CheckboxControl
					className="scrm-consent"
					label={ __( 'These people agreed to receive messages from me, and I can show when and how.', 'stedica-crm' ) }
					help={ __( 'People who unsubscribed from this list before stay unsubscribed.', 'stedica-crm' ) }
					checked={ consent }
					onChange={ setConsent }
					__nextHasNoMarginBottom
				/>
			) }
			<div className="scrm-form__actions">
				<Button variant="tertiary" onClick={ onCancel }>{ __( 'Cancel', 'stedica-crm' ) }</Button>
				<Button variant="primary" onClick={ start } isBusy={ busy } disabled={ busy || !! twice || ! named || ( listId > 0 && ! consent ) } __next40pxDefaultSize>
					{ __( 'Import contacts', 'stedica-crm' ) }
				</Button>
			</div>
		</section>
	);
}

function csvCell( value ) {
	const text = String( value ?? '' );
	// Same formula guard as the server's export.
	const safe = /^[=+\-@\t\r]/.test( text ) ? `'${ text }` : text;
	return /[",\n\r]/.test( safe ) ? `"${ safe.replace( /"/g, '""' ) }"` : safe;
}

function downloadErrors( job ) {
	const migration = job.kind === 'migration';
	const lines = [
		[ migration ? __( 'Record', 'stedica-crm' ) : __( 'Row', 'stedica-crm' ), __( 'Problem', 'stedica-crm' ) ],
		...job.errors.map( ( e ) => [ migration ? e.ref || e.line : e.line, e.message ] ),
	];
	const blob = new window.Blob( [ '﻿' + lines.map( ( l ) => l.map( csvCell ).join( ',' ) ).join( '\r\n' ) ], { type: 'text/csv;charset=utf-8' } );
	const link = document.createElement( 'a' );
	link.href = window.URL.createObjectURL( blob );
	link.download = `import-${ job.id }-errors.csv`;
	link.click();
	window.URL.revokeObjectURL( link.href );
}

const wait = ( seconds, stopped ) =>
	new Promise( ( resolve ) => {
		const started = Date.now();
		const timer = window.setInterval( () => {
			if ( stopped.current || Date.now() - started >= seconds * 1000 ) {
				window.clearInterval( timer );
				resolve();
			}
		}, 250 );
	} );

function Progress( { job, credentials, onUpdate, onRestart } ) {
	const heading = useStepFocus();
	const [ error, setError ] = useState( null );
	const [ attempt, setAttempt ] = useState( 0 );
	const [ waiting, setWaiting ] = useState( 0 );
	const stopped = useRef( false );
	const migration = job.kind === 'migration';

	useEffect( () => {
		stopped.current = false;
		async function loop() {
			let current = job;
			while ( ! stopped.current && current.status === 'running' ) {
				try {
					current = await post( `/imports/${ job.id }/run`, migration ? { credentials: credentials.current } : {} );
					onUpdate( current );
				} catch ( rejection ) {
					setError( ( await normalizeError( rejection ) ).message );
					return;
				}
				if ( current.retry_after > 0 ) {
					// The service asked to slow down: wait as long as it said, then carry on.
					setWaiting( current.retry_after );
					await wait( current.retry_after, stopped );
					setWaiting( 0 );
				}
			}
		}
		loop();
		return () => {
			stopped.current = true;
		};
		// Starts once per import and attempt; later updates come from the loop itself.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ job.id, attempt ] );

	async function cancel() {
		stopped.current = true;
		try {
			onUpdate( await request( `/imports/${ job.id }`, { method: 'DELETE' } ) );
		} catch ( rejection ) {
			setError( ( await normalizeError( rejection ) ).message );
		}
	}

	function retry() {
		setError( null );
		setAttempt( attempt + 1 );
	}

	const percent = job.total_rows ? Math.round( ( job.processed_rows / job.total_rows ) * 100 ) : 0;
	const finished = FINISHED.includes( job.status );
	const stats = [
		[ __( 'Created', 'stedica-crm' ), job.created_count ],
		[ __( 'Updated', 'stedica-crm' ), job.updated_count ],
		[ __( 'Skipped', 'stedica-crm' ), job.skipped_count ],
		[ __( 'Problems', 'stedica-crm' ), job.error_count ],
	];

	return (
		<section className="scrm-card scrm-import" aria-labelledby="scrm-import-progress">
			<h2 className="scrm-card__title" id="scrm-import-progress" ref={ heading } tabIndex={ -1 }>
				{ finished
					? {
						done: __( 'Import finished', 'stedica-crm' ),
						cancelled: __( 'Import cancelled', 'stedica-crm' ),
						failed: __( 'Import failed', 'stedica-crm' ),
					}[ job.status ]
					: __( 'Importing…', 'stedica-crm' ) }
			</h2>
			{ error && (
				<Notice status="error" isDismissible={ false } actions={ finished ? [] : [ { label: __( 'Try again', 'stedica-crm' ), onClick: retry, variant: 'secondary' } ] }>
					{ error }
				</Notice>
			) }
			{ waiting > 0 && ! error && <Notice status="info" isDismissible={ false }>{ job.notice }</Notice> }
			<ProgressBar value={ percent } className="scrm-import__bar" />
			<p className="scrm-hint" role="status">
				{ migration
					? /* translators: 1: records processed, 2: total records. */ sprintf( __( '%1$s of %2$s records', 'stedica-crm' ), formatCount( job.processed_rows ), formatCount( job.total_rows ) )
					: /* translators: 1: rows processed, 2: total rows. */ sprintf( __( '%1$d of %2$d rows', 'stedica-crm' ), job.processed_rows, job.total_rows ) }
				{ ! finished && ` · ${ __( 'Keep this page open until it finishes.', 'stedica-crm' ) }` }
			</p>
			<div className="scrm-stats">
				{ stats.map( ( [ label, value ] ) => (
					<div key={ label } className="scrm-stat">
						<span className="scrm-stat__value">{ value }</span>
						<span className="scrm-stat__label">{ label }</span>
					</div>
				) ) }
			</div>
			{ migration && finished && <MigrationReport stats={ job.stats } /> }
			{ job.skipped_unsubscribed > 0 && (
				<Notice status="info" isDismissible={ false }>
					{ sprintf(
						/* translators: %d: number of contacts. */
						_n( '%d contact had unsubscribed from the list before, so it was not added back.', '%d contacts had unsubscribed from the list before, so they were not added back.', job.skipped_unsubscribed, 'stedica-crm' ),
						job.skipped_unsubscribed
					) }
				</Notice>
			) }
			{ job.errors.length > 0 && (
				<>
					<table className="scrm-import__errors">
						<thead>
							<tr>
								<th scope="col">{ migration ? __( 'Record', 'stedica-crm' ) : __( 'Row', 'stedica-crm' ) }</th>
								<th scope="col">{ __( 'Problem', 'stedica-crm' ) }</th>
							</tr>
						</thead>
						<tbody>
							{ job.errors.slice( 0, 20 ).map( ( e ) => (
								<tr key={ e.line }>
									<td>{ migration ? e.ref || e.line : e.line }</td>
									<td>{ e.message }</td>
								</tr>
							) ) }
						</tbody>
					</table>
					<Button variant="secondary" onClick={ () => downloadErrors( job ) }>{ __( 'Download all problems as CSV', 'stedica-crm' ) }</Button>
				</>
			) }
			<div className="scrm-form__actions">
				{ finished ? (
					<>
						<Button variant="secondary" onClick={ onRestart }>{ migration ? __( 'Start another import', 'stedica-crm' ) : __( 'Import another file', 'stedica-crm' ) }</Button>
						<Button variant="primary" onClick={ () => navigate( '/contacts' ) } __next40pxDefaultSize>{ __( 'See contacts', 'stedica-crm' ) }</Button>
					</>
				) : (
					<Button variant="tertiary" isDestructive onClick={ cancel }>{ __( 'Stop the import', 'stedica-crm' ) }</Button>
				) }
			</div>
		</section>
	);
}

export default function ImportScreen() {
	const [ job, setJob ] = useState( null );
	const [ source, setSource ] = useState( null );
	const [ busyKey, setBusyKey ] = useState( '' );
	const [ error, setError ] = useState( null );
	// A service's key, in memory only: sent with each batch, forgotten when the import ends.
	const credentials = useRef( {} );

	function forget() {
		credentials.current = {};
	}

	function restart() {
		forget();
		setSource( null );
		setError( null );
		setJob( null );
	}

	async function cancel() {
		await request( `/imports/${ job.id }`, { method: 'DELETE' } ).catch( () => {} );
		restart();
	}

	async function prepare( chosen, { credentials: given = {}, choices = {} } = {} ) {
		setBusyKey( chosen.key );
		setError( null );
		try {
			const prepared = await post( '/imports/migrations', { source: chosen.key, credentials: given, choices } );
			credentials.current = given;
			setJob( prepared );
		} catch ( rejection ) {
			setError( ( await normalizeError( rejection ) ).message );
		} finally {
			setBusyKey( '' );
		}
	}

	function choose( chosen ) {
		setError( null );
		if ( chosen.credentials.length || chosen.choices.length ) {
			setSource( chosen );
			return;
		}
		prepare( chosen );
	}

	function update( next ) {
		if ( FINISHED.includes( next.status ) ) {
			forget();
		}
		setJob( next );
	}

	if ( ! job && source ) {
		return <Connect source={ source } busy={ !! busyKey } error={ error } onSubmit={ ( given ) => prepare( source, given ) } onBack={ restart } />;
	}
	if ( ! job ) {
		return (
			<>
				<Upload onUploaded={ setJob } />
				<Sources onChoose={ choose } busyKey={ busyKey } error={ error } />
			</>
		);
	}
	if ( job.status === 'uploaded' ) {
		return job.kind === 'migration' ? <MigrationMapping job={ job } onStarted={ setJob } onCancel={ cancel } /> : <Mapping job={ job } onStarted={ setJob } onCancel={ cancel } />;
	}
	return <Progress job={ job } credentials={ credentials } onUpdate={ update } onRestart={ restart } />;
}
