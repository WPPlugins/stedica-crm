/**
 * One quote or invoice: the editor while it can change, the record once it is issued or
 * accepted, and its actions (send, preview, record a payment, void, make an invoice).
 */
import { Button, CheckboxControl, Modal, Notice, SelectControl, Spinner, TextareaControl, TextControl } from '@wordpress/components';
import { dateI18n, getSettings } from '@wordpress/date';
import { useCallback, useEffect, useMemo, useState } from '@wordpress/element';
import { __, _n, _x, sprintf } from '@wordpress/i18n';
import { copy, external, plus, trash } from '@wordpress/icons';

import { get, normalizeError, post, remove, request, update } from '../api';
import { formatDate } from '../components/deals';
import { clientName, computeTotals, documentName, formatRate, methodLabel, StateChip } from '../components/documents';
import { ContactPicker } from '../components/pickers';
import { ProductSearch } from '../components/products';
import { can } from '../data';
import { useCompanyOptions, useIsPhone } from '../hooks';
import { formatMoney } from '../money';
import { notify } from '../notices';
import { documentSettingsResource, useOwnerOptions } from '../resources';
import { navigate } from '../router';

const BILL_TO = () => [
	[ 'name', __( 'Name', 'stedica-crm' ) ],
	[ 'company', __( 'Company', 'stedica-crm' ) ],
	[ 'address', __( 'Address', 'stedica-crm' ) ],
	[ 'email', __( 'Email', 'stedica-crm' ) ],
	[ 'phone', __( 'Phone', 'stedica-crm' ) ],
	[ 'tax_id', __( 'Tax ID', 'stedica-crm' ) ],
];

const today = () => dateI18n( 'Y-m-d', new Date() );

// What the editor can change, in the shape the API takes.
function editable( document ) {
	return {
		title: document.title,
		contact_id: document.contact_id,
		company_id: document.company_id,
		owner_id: document.owner_id,
		issue_date: document.issue_date,
		due_date: document.due_date,
		prices_include_tax: document.prices_include_tax,
		notes: document.notes,
		terms: document.terms,
		bill_to: { ...document.bill_to },
		items: document.items.map( ( item ) => ( {
			product_id: item.product_id,
			source: item.source,
			name: item.name,
			description: item.description,
			sku: item.sku,
			quantity: item.quantity,
			unit_price: item.unit_price,
			discount: item.discount,
			tax_key: item.tax_key,
			tax_name: item.tax_name,
			tax_rate: item.tax_rate,
		} ) ),
	};
}

// The changed values only; lines go as numbers and without the display-only tax name and rate.
function changes( document, draft ) {
	const base = editable( document );
	const out = {};
	for ( const key of Object.keys( draft ) ) {
		if ( JSON.stringify( draft[ key ] ) !== JSON.stringify( base[ key ] ) ) {
			out[ key ] = draft[ key ];
		}
	}
	if ( out.items ) {
		out.items = out.items.map( ( { tax_name: taxName, tax_rate: taxRate, ...item } ) => ( {
			...item,
			quantity: Number( item.quantity ) || 0,
			unit_price: Number( item.unit_price ) || 0,
			discount: Number( item.discount ) || 0,
		} ) );
	}
	for ( const key of [ 'issue_date', 'due_date' ] ) {
		if ( key in out && ! out[ key ] ) {
			out[ key ] = null;
		}
	}
	return out;
}

function Lines( { items, onChange, settings, currency, editing, totals } ) {
	const rates = settings?.tax_rates ?? [];
	const set = ( index, values ) => onChange( items.map( ( item, i ) => ( i === index ? { ...item, ...values } : item ) ) );
	const taxOptions = ( item ) => {
		const options = [ { value: '', label: __( 'No tax', 'stedica-crm' ) }, ...rates.map( ( r ) => ( { value: r.key, label: `${ r.name } ${ formatRate( r.rate ) }` } ) ) ];
		// A rate deleted in Settings stays on the lines that use it.
		if ( item.tax_key && ! rates.some( ( r ) => r.key === item.tax_key ) ) {
			options.push( { value: item.tax_key, label: `${ item.tax_name } ${ formatRate( item.tax_rate ) }` } );
		}
		return options;
	};
	const pickTax = ( index, key ) => {
		const rate = rates.find( ( r ) => r.key === key );
		set( index, rate ? { tax_key: key, tax_name: rate.name, tax_rate: rate.rate } : { tax_key: key, tax_name: key ? items[ index ].tax_name : '', tax_rate: key ? items[ index ].tax_rate : 0 } );
	};
	const defaultTax = () => {
		const rate = rates.find( ( r ) => r.key === settings?.default_tax );
		return rate ? { tax_key: rate.key, tax_name: rate.name, tax_rate: rate.rate } : { tax_key: '', tax_name: '', tax_rate: 0 };
	};
	const add = ( line ) => onChange( [ ...items, { description: '', ...defaultTax(), ...line } ] );

	return (
		<>
			{ items.length === 0 ? (
				<p className="scrm-hint">{ __( 'Add products or services from your catalogue or shop, or type a custom line.', 'stedica-crm' ) }</p>
			) : (
				<div className={ `scrm-items scrm-doc-lines${ editing ? ' is-editing' : '' }` } role="region" aria-label={ __( 'Line items', 'stedica-crm' ) } tabIndex={ 0 }>
					<table>
						<thead>
							<tr>
								<th scope="col">{ __( 'Item', 'stedica-crm' ) }</th>
								<th scope="col">{ __( 'Qty', 'stedica-crm' ) }</th>
								<th scope="col">{ __( 'Price', 'stedica-crm' ) }</th>
								<th scope="col">{ __( 'Discount %', 'stedica-crm' ) }</th>
								<th scope="col">{ __( 'Tax', 'stedica-crm' ) }</th>
								<th scope="col" className="scrm-items__total">{ __( 'Amount', 'stedica-crm' ) }</th>
								{ editing && <th scope="col"><span className="screen-reader-text">{ __( 'Remove', 'stedica-crm' ) }</span></th> }
							</tr>
						</thead>
						<tbody>
							{ items.map( ( item, index ) => (
								<tr key={ index }>
									<td>
										{ editing ? (
											<>
												<TextControl label={ __( 'Item', 'stedica-crm' ) } hideLabelFromVision value={ item.name } onChange={ ( name ) => set( index, { name } ) } __nextHasNoMarginBottom />
												<TextareaControl
													className="scrm-doc-lines__description"
													label={ __( 'Description', 'stedica-crm' ) }
													hideLabelFromVision
													placeholder={ __( 'Description (optional)', 'stedica-crm' ) }
													value={ item.description }
													onChange={ ( description ) => set( index, { description } ) }
													rows={ 1 }
													__nextHasNoMarginBottom
												/>
											</>
										) : (
											<>
												<strong>{ item.name }</strong>
												{ item.description && <span className="scrm-doc-lines__text">{ item.description }</span> }
											</>
										) }
									</td>
									{ [ 'quantity', 'unit_price', 'discount' ].map( ( key ) => (
										<td key={ key }>
											{ editing ? (
												<TextControl
													label={ { quantity: __( 'Qty', 'stedica-crm' ), unit_price: __( 'Price', 'stedica-crm' ), discount: __( 'Discount %', 'stedica-crm' ) }[ key ] }
													hideLabelFromVision
													type="number"
													min="0"
													max={ key === 'discount' ? '100' : undefined }
													step="any"
													value={ String( item[ key ] ) }
													onChange={ ( value ) => set( index, { [ key ]: value } ) }
													__nextHasNoMarginBottom
												/>
											) : (
												{ quantity: item.quantity, unit_price: formatMoney( item.unit_price, currency ), discount: Number( item.discount ) ? `${ item.discount }%` : '—' }[ key ]
											) }
										</td>
									) ) }
									<td>
										{ editing ? (
											<SelectControl
												label={ __( 'Tax', 'stedica-crm' ) }
												hideLabelFromVision
												value={ item.tax_key }
												options={ taxOptions( item ) }
												onChange={ ( key ) => pickTax( index, key ) }
												__nextHasNoMarginBottom
											/>
										) : (
											( item.tax_name || Number( item.tax_rate ) > 0 ) ? `${ item.tax_name } ${ formatRate( item.tax_rate ) }` : '—'
										) }
									</td>
									<td className="scrm-items__total">{ formatMoney( totals.lines[ index ], currency ) }</td>
									{ editing && (
										<td>
											<Button icon={ trash } label={ __( 'Remove', 'stedica-crm' ) } isDestructive onClick={ () => onChange( items.filter( ( _, i ) => i !== index ) ) } size="small" />
										</td>
									) }
								</tr>
							) ) }
						</tbody>
					</table>
				</div>
			) }
			{ editing && (
				<div className="scrm-items__add">
					<ProductSearch currency={ currency } onPick={ add } />
					<Button variant="secondary" icon={ plus } onClick={ () => add( { product_id: null, source: '', name: '', sku: '', quantity: 1, unit_price: 0, discount: 0 } ) } __next40pxDefaultSize>
						{ __( 'Custom line', 'stedica-crm' ) }
					</Button>
				</div>
			) }
		</>
	);
}

function Totals( { totals, document, includeTax } ) {
	const currency = document.currency;
	const rows = [ [ __( 'Subtotal', 'stedica-crm' ), totals.subtotal ] ];
	if ( totals.discount_total > 0 ) {
		rows.push( [ __( 'Discount', 'stedica-crm' ), -totals.discount_total ] );
	}
	for ( const tax of totals.taxes ) {
		const label = `${ tax.name } ${ formatRate( tax.rate ) }`.trim();
		rows.push( [ includeTax ? sprintf( /* translators: %s: tax name and rate, such as "VAT 16%". */ __( 'Includes %s', 'stedica-crm' ), label ) : label, tax.amount ] );
	}
	const issued = document.type === 'invoice' && document.status !== 'draft' && document.status !== 'void';
	return (
		<dl className="scrm-doc-totals">
			{ rows.map( ( [ label, amount ], index ) => (
				<div key={ index }>
					<dt>{ label }</dt>
					<dd>{ formatMoney( amount, currency ) }</dd>
				</div>
			) ) }
			<div className="scrm-doc-totals__total">
				<dt>{ __( 'Total', 'stedica-crm' ) }</dt>
				<dd>{ formatMoney( totals.total, currency ) }</dd>
			</div>
			{ issued && (
				<>
					<div>
						<dt>{ __( 'Paid', 'stedica-crm' ) }</dt>
						<dd>{ formatMoney( document.amount_paid, currency ) }</dd>
					</div>
					<div className="scrm-doc-totals__total">
						<dt>{ __( 'Balance due', 'stedica-crm' ) }</dt>
						<dd>{ formatMoney( document.balance, currency ) }</dd>
					</div>
				</>
			) }
		</dl>
	);
}

function BillTo( { value, onChange, editing, contactId, companyId } ) {
	const [ filling, setFilling ] = useState( false );

	async function fill() {
		setFilling( true );
		try {
			const query = new URLSearchParams( { contact_id: contactId || 0, company_id: companyId || 0 } );
			onChange( await request( `/documents/bill-to?${ query }` ) );
		} catch ( rejection ) {
			notify( ( await normalizeError( rejection ) ).message );
		} finally {
			setFilling( false );
		}
	}

	if ( ! editing ) {
		const lines = BILL_TO().map( ( [ key ] ) => value[ key ] ).filter( Boolean );
		return lines.length ? <p className="scrm-doc-billto">{ lines.join( '\n' ) }</p> : <p className="scrm-empty">—</p>;
	}
	return (
		<div className="scrm-form">
			{ BILL_TO().map( ( [ key, label ] ) =>
				key === 'address' ? (
					<TextareaControl key={ key } label={ label } value={ value[ key ] ?? '' } onChange={ ( v ) => onChange( { ...value, [ key ]: v } ) } rows={ 3 } __nextHasNoMarginBottom />
				) : (
					<TextControl key={ key } label={ label } type={ key === 'email' ? 'email' : 'text' } value={ value[ key ] ?? '' } onChange={ ( v ) => onChange( { ...value, [ key ]: v } ) } __next40pxDefaultSize __nextHasNoMarginBottom />
				)
			) }
			{ ( contactId || companyId ) && (
				<Button variant="link" onClick={ fill } disabled={ filling }>
					{ __( 'Fill in again from the contact and company', 'stedica-crm' ) }
				</Button>
			) }
		</div>
	);
}

function SendDialog( { document, onClose, onSent } ) {
	const first = document.status === 'draft' || document.status === 'declined';
	const [ defaults, setDefaults ] = useState( null );
	const [ values, setValues ] = useState( { email: true, to: '', subject: '', message: '' } );
	const [ edited, setEdited ] = useState( {} );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( null );

	useEffect( () => {
		request( `/documents/${ document.id }/email` )
			.then( ( result ) => {
				setDefaults( result );
				setValues( ( previous ) => ( { ...previous, to: result.to, subject: result.subject, message: result.message } ) );
			} )
			.catch( async ( rejection ) => setError( ( await normalizeError( rejection ) ).message ) );
	}, [ document.id ] );

	const set = ( key ) => ( value ) => {
		setValues( ( previous ) => ( { ...previous, [ key ]: value } ) );
		setEdited( ( previous ) => ( { ...previous, [ key ]: true } ) );
	};

	async function send( event ) {
		event.preventDefault();
		setBusy( true );
		setError( null );
		try {
			// Untouched text is left to the server, which fills in the number it takes.
			const data = { version: document.version, email: values.email };
			if ( values.email ) {
				if ( values.to.trim() ) {
					data.to = values.to.trim();
				}
				data.subject = edited.subject ? values.subject : '';
				data.message = edited.message ? values.message : '';
			}
			onSent( await post( `/documents/${ document.id }/send`, data ), values.email );
		} catch ( rejection ) {
			setError( ( await normalizeError( rejection ) ).message );
			setBusy( false );
		}
	}

	const invoice = document.type === 'invoice';
	let label = __( 'Send', 'stedica-crm' );
	if ( invoice && document.status === 'draft' ) {
		label = values.email ? __( 'Issue and send', 'stedica-crm' ) : __( 'Issue without emailing', 'stedica-crm' );
	} else if ( ! values.email ) {
		label = __( 'Mark as sent', 'stedica-crm' );
	}

	return (
		<Modal title={ invoice && document.status === 'draft' ? __( 'Issue the invoice', 'stedica-crm' ) : documentName( document ) } onRequestClose={ onClose } size="medium">
			<form className="scrm-form" onSubmit={ send }>
				{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
				{ invoice && document.status === 'draft' && (
					<p className="scrm-hint">{ __( 'Issuing gives the invoice its number and freezes it. After that it can only be paid or voided.', 'stedica-crm' ) }</p>
				) }
				{ first && (
					<CheckboxControl
						label={ __( 'Email it to the client', 'stedica-crm' ) }
						help={ values.email ? null : __( 'Share the link or print the page yourself.', 'stedica-crm' ) }
						checked={ values.email }
						onChange={ ( email ) => setValues( ( previous ) => ( { ...previous, email } ) ) }
						__nextHasNoMarginBottom
					/>
				) }
				{ ! defaults && ! error && <Spinner /> }
				{ defaults && values.email && (
					<>
						<TextControl label={ __( 'To', 'stedica-crm' ) } type="email" value={ values.to } onChange={ set( 'to' ) } required __next40pxDefaultSize __nextHasNoMarginBottom />
						<TextControl label={ __( 'Subject', 'stedica-crm' ) } value={ values.subject } onChange={ set( 'subject' ) } maxLength={ 255 } __next40pxDefaultSize __nextHasNoMarginBottom />
						<TextareaControl label={ __( 'Message', 'stedica-crm' ) } value={ values.message } onChange={ set( 'message' ) } rows={ 7 } __nextHasNoMarginBottom />
						<p className="scrm-hint">
							{ invoice
								? __( 'The email ends with a button to the invoice online, where the client can print it and see how to pay.', 'stedica-crm' )
								: __( 'The email ends with a button to the quote online, where the client can print it and accept or decline it.', 'stedica-crm' ) }
						</p>
					</>
				) }
				<div className="scrm-form__actions">
					<Button variant="tertiary" onClick={ onClose }>{ __( 'Cancel', 'stedica-crm' ) }</Button>
					<Button variant="primary" type="submit" isBusy={ busy } disabled={ busy || ! defaults } __next40pxDefaultSize>
						{ label }
					</Button>
				</div>
			</form>
		</Modal>
	);
}

function PaymentDialog( { document, onClose, onSaved } ) {
	const [ values, setValues ] = useState( { amount: String( document.balance ), method: 'bank_transfer', reference: '', paid_on: today() } );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( null );
	const set = ( key ) => ( value ) => setValues( ( previous ) => ( { ...previous, [ key ]: value } ) );

	async function save( event ) {
		event.preventDefault();
		setBusy( true );
		setError( null );
		try {
			onSaved( await post( `/documents/${ document.id }/payments`, { ...values, amount: Number( values.amount ), version: document.version } ) );
		} catch ( rejection ) {
			setError( ( await normalizeError( rejection ) ).message );
			setBusy( false );
		}
	}

	return (
		<Modal title={ __( 'Record a payment', 'stedica-crm' ) } onRequestClose={ onClose }>
			<form className="scrm-form" onSubmit={ save }>
				{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
				<TextControl
					label={ __( 'Amount', 'stedica-crm' ) }
					help={ sprintf( /* translators: %s: amount still due. */ __( 'Balance due: %s', 'stedica-crm' ), formatMoney( document.balance, document.currency ) ) }
					type="number"
					min="0"
					step="any"
					value={ values.amount }
					onChange={ set( 'amount' ) }
					required
					__next40pxDefaultSize
					__nextHasNoMarginBottom
				/>
				<SelectControl
					label={ __( 'Method', 'stedica-crm' ) }
					value={ values.method }
					options={ [ 'bank_transfer', 'card', 'cash', 'check', 'other' ].map( ( value ) => ( { value, label: methodLabel( value ) } ) ) }
					onChange={ set( 'method' ) }
					__next40pxDefaultSize
					__nextHasNoMarginBottom
				/>
				<TextControl label={ __( 'Reference', 'stedica-crm' ) } help={ __( 'Optional, such as the transfer or receipt number.', 'stedica-crm' ) } value={ values.reference } onChange={ set( 'reference' ) } maxLength={ 190 } __next40pxDefaultSize __nextHasNoMarginBottom />
				<TextControl label={ __( 'Paid on', 'stedica-crm' ) } type="date" value={ values.paid_on } onChange={ set( 'paid_on' ) } required __next40pxDefaultSize __nextHasNoMarginBottom />
				<div className="scrm-form__actions">
					<Button variant="tertiary" onClick={ onClose }>{ __( 'Cancel', 'stedica-crm' ) }</Button>
					<Button variant="primary" type="submit" isBusy={ busy } disabled={ busy || ! ( Number( values.amount ) > 0 ) } __next40pxDefaultSize>
						{ __( 'Record payment', 'stedica-crm' ) }
					</Button>
				</div>
			</form>
		</Modal>
	);
}

function Payments( { document, onChanged } ) {
	async function removePayment( payment ) {
		// eslint-disable-next-line no-alert
		if ( ! window.confirm( __( 'Remove this payment from the invoice?', 'stedica-crm' ) ) ) {
			return;
		}
		try {
			onChanged( await request( `/documents/${ document.id }/payments/${ payment.id }?version=${ document.version }`, { method: 'DELETE' } ), __( 'Payment removed.', 'stedica-crm' ) );
		} catch ( rejection ) {
			notify( ( await normalizeError( rejection ) ).message );
		}
	}

	if ( ! document.payments?.length ) {
		return <p className="scrm-empty">{ __( 'No payments yet.', 'stedica-crm' ) }</p>;
	}
	return (
		<ul className="scrm-deal-rows scrm-doc-payments">
			{ document.payments.map( ( payment ) => (
				<li key={ payment.id }>
					<span className="scrm-deal-rows__main">
						<strong>{ formatMoney( payment.amount, document.currency ) }</strong>
						<span>{ [ formatDate( payment.paid_on ), methodLabel( payment.method ), payment.reference ].filter( Boolean ).join( ' · ' ) }</span>
					</span>
					{ can( 'edit' ) && (
						<Button icon={ trash } label={ __( 'Remove payment', 'stedica-crm' ) } isDestructive onClick={ () => removePayment( payment ) } size="small" />
					) }
				</li>
			) ) }
		</ul>
	);
}

function History( { document } ) {
	const format = ( time ) => dateI18n( getSettings().formats.datetime, time );
	const rows = [
		[ _x( 'Created', 'document history', 'stedica-crm' ), document.created_at ],
		[ _x( 'Sent', 'document history', 'stedica-crm' ), document.sent_at ],
		[ _x( 'Issued', 'document history', 'stedica-crm' ), document.issued_at ],
		[ __( 'Opened by the client', 'stedica-crm' ), document.viewed_at ],
		[
			document.accepted_name
				? sprintf( /* translators: %s: the name the client typed when accepting. */ __( 'Accepted by %s', 'stedica-crm' ), document.accepted_name )
				: _x( 'Accepted', 'document history', 'stedica-crm' ),
			document.accepted_at,
		],
		[ _x( 'Declined', 'document history', 'stedica-crm' ), document.declined_at ],
		[ _x( 'Overdue', 'document history', 'stedica-crm' ), document.overdue_at ],
		[ _x( 'Paid', 'document history', 'stedica-crm' ), document.paid_at ],
		[ _x( 'Voided', 'document history', 'stedica-crm' ), document.voided_at ],
	].filter( ( [ , time ] ) => time );
	return (
		<dl className="scrm-details">
			{ rows.map( ( [ label, time ] ) => (
				<div key={ label } className="scrm-details__row">
					<dt>{ label }</dt>
					<dd>{ format( time ) }</dd>
				</div>
			) ) }
			{ document.decline_reason && (
				<div className="scrm-details__row">
					<dt>{ __( 'Reason given', 'stedica-crm' ) }</dt>
					<dd>{ document.decline_reason }</dd>
				</div>
			) }
		</dl>
	);
}

export default function DocumentDetail( { id } ) {
	const isPhone = useIsPhone();
	const settings = documentSettingsResource.use();
	const owners = useOwnerOptions( __( 'Unassigned', 'stedica-crm' ) );
	const companies = useCompanyOptions();
	const [ document, setDocument ] = useState( null );
	const [ draft, setDraft ] = useState( null );
	const [ error, setError ] = useState( null );
	const [ saveError, setSaveError ] = useState( null );
	const [ saving, setSaving ] = useState( false );
	const [ busy, setBusy ] = useState( false );
	const [ dialog, setDialog ] = useState( null );

	const show = useCallback( ( next ) => {
		setDocument( next );
		setDraft( editable( next ) );
		setSaveError( null );
	}, [] );

	const load = useCallback( () => {
		get( 'documents', id )
			.then( show )
			.catch( async ( rejection ) => setError( ( await normalizeError( rejection ) ).message ) );
	}, [ id, show ] );
	useEffect( load, [ load ] );

	const totals = useMemo( () => ( draft && document ? computeTotals( draft.items, draft.prices_include_tax, document.currency ) : null ), [ draft, document ] );

	if ( error ) {
		return (
			<div className="scrm-card">
				<p role="alert">{ error }</p>
				<Button variant="secondary" href="#/documents">{ __( 'Back to quotes and invoices', 'stedica-crm' ) }</Button>
			</div>
		);
	}
	if ( ! document || ! draft ) {
		return <Spinner />;
	}

	const invoice = document.type === 'invoice';
	const locked = invoice ? document.status !== 'draft' : document.status === 'accepted';
	const editing = can( 'edit' ) && ! locked;
	const pending = changes( document, draft );
	const dirty = Object.keys( pending ).length > 0;
	const set = ( key ) => ( value ) => setDraft( ( previous ) => ( { ...previous, [ key ]: value } ) );
	const open = [ 'issued', 'partial', 'overdue' ].includes( document.state );

	async function save() {
		setSaving( true );
		setSaveError( null );
		try {
			show( await update( 'documents', document.id, { ...pending, version: document.version } ) );
			notify( __( 'Saved.', 'stedica-crm' ) );
		} catch ( rejection ) {
			const failure = await normalizeError( rejection );
			setSaveError( failure.code === 'stedica_crm_conflict' ? __( 'Someone else changed this document while you were editing it. Copy anything you need, then reload to see their version.', 'stedica-crm' ) : failure.message );
		} finally {
			setSaving( false );
		}
	}

	// Runs an action that returns the document (or a new one to open), then shows the result.
	async function act( run, message, opensNew = false ) {
		setBusy( true );
		try {
			const result = await run();
			if ( opensNew ) {
				navigate( `/documents/${ result.id }` );
			} else {
				show( result );
			}
			notify( message );
		} catch ( rejection ) {
			const failure = await normalizeError( rejection );
			notify( failure.message );
			if ( failure.data?.current ) {
				show( failure.data.current );
			}
		} finally {
			setBusy( false );
		}
	}

	async function preview() {
		// The tab opens now, while the click still counts, so pop-up blockers let it through.
		const tab = window.open( '', '_blank' );
		try {
			const { url } = await request( `/documents/${ document.id }/preview` );
			if ( tab ) {
				tab.opener = null;
				tab.location.href = url;
			} else {
				window.location.href = url;
			}
		} catch ( rejection ) {
			tab?.close();
			notify( ( await normalizeError( rejection ) ).message );
		}
	}

	async function copyLink() {
		try {
			await window.navigator.clipboard.writeText( document.link );
			notify( __( 'Link copied.', 'stedica-crm' ) );
		} catch {
			// eslint-disable-next-line no-alert
			window.prompt( __( 'Copy this link:', 'stedica-crm' ), document.link );
		}
	}

	async function destroy() {
		// eslint-disable-next-line no-alert
		if ( ! window.confirm( __( 'Delete this document? This cannot be undone.', 'stedica-crm' ) ) ) {
			return;
		}
		try {
			await remove( 'documents', document.id );
			notify( __( 'Deleted.', 'stedica-crm' ) );
			navigate( `/documents${ invoice ? '?type=invoice' : '' }` );
		} catch ( rejection ) {
			notify( ( await normalizeError( rejection ) ).message );
		}
	}

	function voidInvoice() {
		// eslint-disable-next-line no-alert
		if ( window.confirm( __( 'Void this invoice? It keeps its number and stays on record as void, and can no longer be paid.', 'stedica-crm' ) ) ) {
			act( () => post( `/documents/${ document.id }/void`, { version: document.version } ), __( 'Invoice voided.', 'stedica-crm' ) );
		}
	}

	const canSend = invoice ? document.status !== 'void' && document.status !== 'paid' : document.status !== 'accepted';
	let sendLabel = __( 'Send…', 'stedica-crm' );
	if ( invoice && document.status === 'draft' ) {
		sendLabel = __( 'Issue…', 'stedica-crm' );
	} else if ( document.status !== 'draft' && document.status !== 'declined' ) {
		sendLabel = __( 'Email…', 'stedica-crm' );
	}
	const deletable = can( 'delete' ) && ( invoice ? document.status === 'draft' : document.status !== 'accepted' );

	const quick = can( 'edit' ) && (
		<div className="scrm-quick-actions">
			{ open && (
				<Button variant="primary" onClick={ () => setDialog( 'payment' ) } disabled={ busy || dirty } __next40pxDefaultSize>
					{ __( 'Record payment…', 'stedica-crm' ) }
				</Button>
			) }
			{ ! invoice && document.status === 'accepted' && (
				<Button variant="primary" onClick={ () => act( () => post( `/documents/${ document.id }/convert` ), __( 'Draft invoice created from the quote.', 'stedica-crm' ), true ) } disabled={ busy } __next40pxDefaultSize>
					{ __( 'Create invoice', 'stedica-crm' ) }
				</Button>
			) }
			{ canSend && (
				<Button variant={ open || document.status !== 'draft' ? 'secondary' : 'primary' } onClick={ () => setDialog( 'send' ) } disabled={ busy || dirty } __next40pxDefaultSize>
					{ sendLabel }
				</Button>
			) }
			<Button variant="secondary" icon={ external } onClick={ preview } disabled={ busy } __next40pxDefaultSize>
				{ __( 'Preview', 'stedica-crm' ) }
			</Button>
			{ document.link && (
				<Button variant="secondary" icon={ copy } onClick={ copyLink } __next40pxDefaultSize>
					{ __( 'Copy link', 'stedica-crm' ) }
				</Button>
			) }
			{ ! invoice && document.status !== 'accepted' && document.status !== 'draft' && (
				<Button variant="tertiary" onClick={ () => act( () => post( `/documents/${ document.id }/convert` ), __( 'Draft invoice created from the quote.', 'stedica-crm' ), true ) } disabled={ busy } __next40pxDefaultSize>
					{ __( 'Create invoice', 'stedica-crm' ) }
				</Button>
			) }
			<Button variant="tertiary" onClick={ () => act( () => post( `/documents/${ document.id }/duplicate` ), __( 'Copy created.', 'stedica-crm' ), true ) } disabled={ busy } __next40pxDefaultSize>
				{ __( 'Duplicate', 'stedica-crm' ) }
			</Button>
			{ invoice && document.status === 'issued' && Number( document.amount_paid ) === 0 && (
				<Button variant="tertiary" isDestructive onClick={ voidInvoice } disabled={ busy } __next40pxDefaultSize>
					{ __( 'Void', 'stedica-crm' ) }
				</Button>
			) }
			{ deletable && (
				<Button variant="tertiary" isDestructive icon={ trash } onClick={ destroy } disabled={ busy } __next40pxDefaultSize>
					{ __( 'Delete', 'stedica-crm' ) }
				</Button>
			) }
		</div>
	);

	const header = (
		<header className="scrm-record__header">
			<a className="scrm-record__back" href={ `#/documents${ invoice ? '?type=invoice' : '' }` } aria-label={ __( 'Back to quotes and invoices', 'stedica-crm' ) }>
				←
			</a>
			<div className="scrm-record__title">
				<h2>{ documentName( document ) }</h2>
				<p>
					<StateChip state={ document.state } />{ ' ' }
					<span className="scrm-deal-value">{ formatMoney( totals.total, document.currency ) }</span>
					{ clientName( document ) && ` · ${ clientName( document ) }` }
				</p>
			</div>
		</header>
	);

	let notice = null;
	if ( locked && invoice ) {
		notice = __( 'An issued invoice cannot be changed. To correct it, void it and issue a new one.', 'stedica-crm' );
	} else if ( locked ) {
		notice = __( 'An accepted quote cannot be changed: it is the record of what the client agreed to. Duplicate it to make a new version.', 'stedica-crm' );
	} else if ( editing && [ 'sent', 'expired', 'declined' ].includes( document.state ) ) {
		notice = __( 'Saving a change takes the quote back to draft, so the client sees "being updated" until you send it again.', 'stedica-crm' );
	}

	const client = (
		<section className="scrm-card">
			<h2 className="scrm-card__title">{ invoice ? __( 'Bill to', 'stedica-crm' ) : __( 'Prepared for', 'stedica-crm' ) }</h2>
			<BillTo value={ draft.bill_to } onChange={ set( 'bill_to' ) } editing={ editing } contactId={ draft.contact_id } companyId={ draft.company_id } />
		</section>
	);

	const detailRows = [
		[ __( 'Title', 'stedica-crm' ), draft.title || '—' ],
		[ __( 'Contact', 'stedica-crm' ), document.contact_id ? <a href={ `#/contacts/${ document.contact_id }` }>{ document.contact_name || `#${ document.contact_id }` }</a> : '—' ],
		[ __( 'Company', 'stedica-crm' ), document.company_id ? <a href={ `#/companies/${ document.company_id }` }>{ document.company_name || `#${ document.company_id }` }</a> : '—' ],
		[ __( 'Date', 'stedica-crm' ), formatDate( draft.issue_date ) || '—' ],
		[ invoice ? __( 'Due', 'stedica-crm' ) : __( 'Valid until', 'stedica-crm' ), formatDate( draft.due_date ) || '—' ],
		[ __( 'Owner', 'stedica-crm' ), owners.find( ( o ) => o.value === ( document.owner_id ?? 0 ) )?.label ?? '—' ],
		[ __( 'Prices', 'stedica-crm' ), draft.prices_include_tax ? __( 'Include tax', 'stedica-crm' ) : __( 'Before tax', 'stedica-crm' ) ],
		...( document.deal_id ? [ [ __( 'Deal', 'stedica-crm' ), <a key="deal" href={ `#/deals/${ document.deal_id }` }>{ document.deal_name || `#${ document.deal_id }` }</a> ] ] : [] ),
		...( document.quote_id ? [ [ __( 'From quote', 'stedica-crm' ), <a key="quote" href={ `#/documents/${ document.quote_id }` }>{ document.quote_number || `#${ document.quote_id }` }</a> ] ] : [] ),
	];

	const details = (
		<section className="scrm-card">
			<h2 className="scrm-card__title">{ __( 'Details', 'stedica-crm' ) }</h2>
			{ editing ? (
				<div className="scrm-form">
					<TextControl label={ __( 'Title', 'stedica-crm' ) } value={ draft.title } onChange={ set( 'title' ) } maxLength={ 190 } __next40pxDefaultSize __nextHasNoMarginBottom />
					<ContactPicker value={ draft.contact_id } valueLabel={ document.contact_name } onChange={ set( 'contact_id' ) } />
					<SelectControl
						label={ __( 'Company', 'stedica-crm' ) }
						value={ String( draft.company_id ?? 0 ) }
						options={ [ { value: '0', label: __( 'None', 'stedica-crm' ) }, ...companies.map( ( c ) => ( { value: String( c.value ), label: c.label } ) ) ] }
						onChange={ ( v ) => set( 'company_id' )( Number( v ) || null ) }
						__next40pxDefaultSize
						__nextHasNoMarginBottom
					/>
					<div className="scrm-form__row">
						<TextControl label={ __( 'Date', 'stedica-crm' ) } help={ __( 'Empty: the day it is sent.', 'stedica-crm' ) } type="date" value={ draft.issue_date ?? '' } onChange={ set( 'issue_date' ) } __next40pxDefaultSize __nextHasNoMarginBottom />
						<TextControl
							label={ invoice ? __( 'Due', 'stedica-crm' ) : __( 'Valid until', 'stedica-crm' ) }
							help={
								sprintf(
									/* translators: %d: number of days. */
									_n( 'Empty: %d day after the date.', 'Empty: %d days after the date.', invoice ? settings?.invoice_due_days ?? 14 : settings?.quote_valid_days ?? 30, 'stedica-crm' ),
									invoice ? settings?.invoice_due_days ?? 14 : settings?.quote_valid_days ?? 30
								)
							}
							type="date"
							value={ draft.due_date ?? '' }
							onChange={ set( 'due_date' ) }
							__next40pxDefaultSize
							__nextHasNoMarginBottom
						/>
					</div>
					<SelectControl
						label={ __( 'Owner', 'stedica-crm' ) }
						value={ String( draft.owner_id ?? 0 ) }
						options={ owners.map( ( o ) => ( { value: String( o.value ), label: o.label } ) ) }
						onChange={ ( v ) => set( 'owner_id' )( Number( v ) || null ) }
						__next40pxDefaultSize
						__nextHasNoMarginBottom
					/>
					<CheckboxControl label={ __( 'Prices include tax', 'stedica-crm' ) } checked={ !! draft.prices_include_tax } onChange={ set( 'prices_include_tax' ) } __nextHasNoMarginBottom />
				</div>
			) : (
				<dl className="scrm-details">
					{ detailRows.map( ( [ label, value ] ) => (
						<div key={ label } className="scrm-details__row">
							<dt>{ label }</dt>
							<dd>{ value }</dd>
						</div>
					) ) }
				</dl>
			) }
		</section>
	);

	const lines = (
		<section className="scrm-card">
			<h2 className="scrm-card__title">{ __( 'Line items', 'stedica-crm' ) }</h2>
			<Lines items={ draft.items } onChange={ set( 'items' ) } settings={ settings } currency={ document.currency } editing={ editing } totals={ totals } />
			<Totals totals={ totals } document={ document } includeTax={ !! draft.prices_include_tax } />
		</section>
	);

	const text = (
		<section className="scrm-card">
			<h2 className="scrm-card__title">{ __( 'Notes and terms', 'stedica-crm' ) }</h2>
			{ editing ? (
				<div className="scrm-form">
					<TextareaControl label={ __( 'Notes', 'stedica-crm' ) } help={ __( 'Printed under the totals.', 'stedica-crm' ) } value={ draft.notes } onChange={ set( 'notes' ) } rows={ 3 } __nextHasNoMarginBottom />
					<TextareaControl label={ __( 'Terms', 'stedica-crm' ) } value={ draft.terms } onChange={ set( 'terms' ) } rows={ 3 } __nextHasNoMarginBottom />
				</div>
			) : (
				<dl className="scrm-details scrm-details--text">
					{ [
						[ __( 'Notes', 'stedica-crm' ), draft.notes ],
						[ __( 'Terms', 'stedica-crm' ), draft.terms ],
					].map( ( [ label, value ] ) => (
						<div key={ label } className="scrm-details__row">
							<dt>{ label }</dt>
							<dd>{ value || '—' }</dd>
						</div>
					) ) }
				</dl>
			) }
		</section>
	);

	const payments = invoice && document.status !== 'draft' && (
		<section className="scrm-card">
			<h2 className="scrm-card__title">{ __( 'Payments', 'stedica-crm' ) }</h2>
			<Payments
				document={ document }
				onChanged={ ( next, message ) => {
					show( next );
					notify( message );
				} }
			/>
		</section>
	);

	const history = (
		<section className="scrm-card">
			<h2 className="scrm-card__title">{ __( 'History', 'stedica-crm' ) }</h2>
			<History document={ document } />
		</section>
	);

	return (
		<div className="scrm-record scrm-document">
			{ header }
			{ quick }
			{ notice && <Notice status="info" isDismissible={ false }>{ notice }</Notice> }
			{ isPhone ? (
				<>
					{ lines }
					{ client }
					{ details }
					{ text }
					{ payments }
					{ history }
				</>
			) : (
				<>
					{ lines }
					<div className="scrm-document__columns">
						<div>
							{ client }
							{ details }
						</div>
						<div>
							{ payments }
							{ text }
							{ history }
						</div>
					</div>
				</>
			) }
			{ dirty && editing && (
				<div className="scrm-savebar" role="region" aria-label={ __( 'Unsaved changes', 'stedica-crm' ) }>
					{ saveError && <Notice status="error" isDismissible={ false }>{ saveError }</Notice> }
					<span>{ __( 'You have unsaved changes.', 'stedica-crm' ) }</span>
					<Button variant="tertiary" onClick={ () => show( document ) } disabled={ saving }>{ __( 'Discard', 'stedica-crm' ) }</Button>
					<Button
						variant="primary"
						onClick={ save }
						isBusy={ saving }
						disabled={ saving || draft.items.some( ( item ) => ! String( item.name ).trim() ) }
						__next40pxDefaultSize
					>
						{ __( 'Save', 'stedica-crm' ) }
					</Button>
				</div>
			) }
			{ dialog === 'send' && (
				<SendDialog
					document={ document }
					onClose={ () => setDialog( null ) }
					onSent={ ( next, emailed ) => {
						setDialog( null );
						show( next );
						if ( emailed ) {
							notify( __( 'Sent.', 'stedica-crm' ) );
						} else {
							notify( invoice ? __( 'Invoice issued. Copy the link or print it to share it.', 'stedica-crm' ) : __( 'Marked as sent. Copy the link to share it.', 'stedica-crm' ) );
						}
					} }
				/>
			) }
			{ dialog === 'payment' && (
				<PaymentDialog
					document={ document }
					onClose={ () => setDialog( null ) }
					onSaved={ ( next ) => {
						setDialog( null );
						show( next );
						notify( next.status === 'paid' ? __( 'Payment recorded. The invoice is paid.', 'stedica-crm' ) : __( 'Payment recorded.', 'stedica-crm' ) );
					} }
				/>
			) }
		</div>
	);
}
