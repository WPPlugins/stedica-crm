/**
 * Quotes and invoices: names and states, the totals the editor shows while typing (the same
 * rounding as the server's Totals class), the "new" dialog and the card on contact, company
 * and deal pages.
 */
import { Button, Modal, Notice, SelectControl, Spinner, TextControl } from '@wordpress/components';
import { useCallback, useEffect, useState } from '@wordpress/element';
import { __, _x, sprintf } from '@wordpress/i18n';
import { plus } from '@wordpress/icons';

import { create, list, normalizeError, post } from '../api';
import { can } from '../data';
import { useCompanyOptions } from '../hooks';
import { formatMoney } from '../money';
import { notify } from '../notices';
import { navigate } from '../router';
import { formatDate } from './deals';
import { ContactPicker } from './pickers';

export const DOCUMENT_STATES = {
	quote: [ 'draft', 'sent', 'expired', 'accepted', 'declined' ],
	invoice: [ 'draft', 'issued', 'partial', 'overdue', 'paid', 'void' ],
};

/**
 * The label of a document state.
 *
 * @param {string} state State key.
 * @return {string} Label.
 */
export function stateLabel( state ) {
	return (
		{
			draft: _x( 'Draft', 'document state', 'stedica-crm' ),
			sent: _x( 'Sent', 'document state', 'stedica-crm' ),
			expired: _x( 'Expired', 'document state', 'stedica-crm' ),
			accepted: _x( 'Accepted', 'document state', 'stedica-crm' ),
			declined: _x( 'Declined', 'document state', 'stedica-crm' ),
			issued: _x( 'Issued', 'document state', 'stedica-crm' ),
			partial: _x( 'Partly paid', 'document state', 'stedica-crm' ),
			overdue: _x( 'Overdue', 'document state', 'stedica-crm' ),
			paid: _x( 'Paid', 'document state', 'stedica-crm' ),
			void: _x( 'Void', 'document state', 'stedica-crm' ),
		}[ state ] ?? state
	);
}

export const StateChip = ( { state } ) => <span className={ `scrm-chip scrm-chip--doc-${ state }` }>{ stateLabel( state ) }</span>;

/**
 * A document's name: "Quote Q-0007", or "Draft quote" before it has a number.
 *
 * @param {Object} document Document.
 * @return {string} Name.
 */
export function documentName( document ) {
	if ( document.type === 'invoice' ) {
		return document.number ? sprintf( /* translators: %s: invoice number. */ __( 'Invoice %s', 'stedica-crm' ), document.number ) : __( 'Draft invoice', 'stedica-crm' );
	}
	return document.number ? sprintf( /* translators: %s: quote number. */ __( 'Quote %s', 'stedica-crm' ), document.number ) : __( 'Draft quote', 'stedica-crm' );
}

/**
 * Who a document is for, as printed on it.
 *
 * @param {Object} document Document.
 * @return {string} Name and company.
 */
export const clientName = ( document ) =>
	[ document.bill_to?.name, document.bill_to?.company ].filter( Boolean ).join( ' · ' ) || document.contact_name || document.company_name || '';

export const methodLabel = ( method ) =>
	( {
		bank_transfer: __( 'Bank transfer', 'stedica-crm' ),
		card: __( 'Card', 'stedica-crm' ),
		cash: __( 'Cash', 'stedica-crm' ),
		check: __( 'Check', 'stedica-crm' ),
		other: __( 'Other', 'stedica-crm' ),
		woocommerce: __( 'Paid online', 'stedica-crm' ),
	} )[ method ] ?? method;

const ZERO_DECIMALS = [ 'BIF', 'CLP', 'DJF', 'GNF', 'ISK', 'JPY', 'KMF', 'KRW', 'PYG', 'RWF', 'UGX', 'UYI', 'VND', 'VUV', 'XAF', 'XOF', 'XPF' ];
const THREE_DECIMALS = [ 'BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND' ];

/**
 * Decimal places of a currency, as the server counts them.
 *
 * @param {string} currency ISO 4217 code.
 * @return {number} 0, 2 or 3.
 */
export function currencyDecimals( currency ) {
	const code = String( currency || '' ).toUpperCase();
	if ( ZERO_DECIMALS.includes( code ) ) {
		return 0;
	}
	return THREE_DECIMALS.includes( code ) ? 3 : 2;
}

// Whole minor units, so the editor's figures match the saved ones to the cent.
const halfUp = ( a, b ) => ( 2n * a + b ) / ( 2n * b );
const big = ( value, scale ) => BigInt( Math.round( ( Number( value ) || 0 ) * scale ) );

/**
 * Line and document totals, rounded as the server rounds them.
 *
 * @param {Object[]} items            Lines with quantity, unit_price, discount, tax_name, tax_rate.
 * @param {boolean}  pricesIncludeTax Whether prices already include tax.
 * @param {string}   currency         ISO 4217 code.
 * @return {Object} lines (line totals), subtotal, discount_total, tax_total, total and taxes.
 */
export function computeTotals( items, pricesIncludeTax, currency ) {
	const unit = 10 ** currencyDecimals( currency );
	const toAmount = ( minor ) => Number( minor ) / unit;
	const groups = new Map();
	const lines = [];
	let gross = 0n;
	let discount = 0n;

	for ( const item of items ) {
		const lineGross = halfUp( big( item.quantity, 100 ) * big( item.unit_price, unit ), 100n );
		const lineDiscount = halfUp( lineGross * big( item.discount, 100 ), 10000n );
		const lineTotal = lineGross - lineDiscount;
		gross += lineGross;
		discount += lineDiscount;
		const rate = big( item.tax_rate, 1000 );
		const name = String( item.tax_name || '' ).trim();
		if ( rate > 0n || name ) {
			const key = `${ name }|${ rate }`;
			const group = groups.get( key ) || { name, rate, lines: 0n };
			group.lines += lineTotal;
			groups.set( key, group );
		}
		lines.push( toAmount( lineTotal ) );
	}

	const taxes = [];
	let taxTotal = 0n;
	for ( const group of groups.values() ) {
		const amount = pricesIncludeTax ? halfUp( group.lines * group.rate, 100000n + group.rate ) : halfUp( group.lines * group.rate, 100000n );
		taxTotal += amount;
		taxes.push( { name: group.name, rate: Number( group.rate ) / 1000, amount: toAmount( amount ) } );
	}
	const net = gross - discount;
	return {
		lines,
		subtotal: toAmount( gross ),
		discount_total: toAmount( discount ),
		tax_total: toAmount( taxTotal ),
		total: toAmount( pricesIncludeTax ? net : net + taxTotal ),
		taxes,
	};
}

/**
 * A tax rate as a percentage, such as 16% or 7.5%.
 *
 * @param {number} rate Percent.
 * @return {string} Text.
 */
export const formatRate = ( rate ) => `${ new Intl.NumberFormat( undefined, { maximumFractionDigits: 3 } ).format( Number( rate ) || 0 ) }%`;

/**
 * Asks for the client and makes a draft quote or invoice, then opens it.
 *
 * @param {Object}   props
 * @param {string}   props.type     quote or invoice.
 * @param {Function} props.onClose  Called on cancel.
 */
export function NewDocument( { type, onClose } ) {
	const companies = useCompanyOptions();
	const [ values, setValues ] = useState( { contact_id: null, company_id: 0, title: '' } );
	const [ saving, setSaving ] = useState( false );
	const [ error, setError ] = useState( null );
	const set = ( key ) => ( value ) => setValues( ( previous ) => ( { ...previous, [ key ]: value } ) );

	async function save( event ) {
		event.preventDefault();
		setSaving( true );
		setError( null );
		try {
			const document = await create( 'documents', {
				type,
				title: values.title,
				contact_id: values.contact_id || null,
				company_id: Number( values.company_id ) || null,
			} );
			navigate( `/documents/${ document.id }` );
		} catch ( rejection ) {
			setError( ( await normalizeError( rejection ) ).message );
			setSaving( false );
		}
	}

	return (
		<Modal title={ type === 'invoice' ? __( 'New invoice', 'stedica-crm' ) : __( 'New quote', 'stedica-crm' ) } onRequestClose={ onClose }>
			<form className="scrm-form" onSubmit={ save }>
				{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
				<ContactPicker value={ values.contact_id } onChange={ set( 'contact_id' ) } />
				<SelectControl
					label={ __( 'Company', 'stedica-crm' ) }
					value={ String( values.company_id ) }
					options={ [ { value: '0', label: __( 'None', 'stedica-crm' ) }, ...companies.map( ( c ) => ( { value: String( c.value ), label: c.label } ) ) ] }
					onChange={ set( 'company_id' ) }
					__next40pxDefaultSize
					__nextHasNoMarginBottom
				/>
				<TextControl
					label={ __( 'Title', 'stedica-crm' ) }
					help={ __( 'Optional, such as "Website redesign". It is printed under the number.', 'stedica-crm' ) }
					value={ values.title }
					onChange={ set( 'title' ) }
					maxLength={ 190 }
					__next40pxDefaultSize
					__nextHasNoMarginBottom
				/>
				<p className="scrm-hint">{ __( 'The name and address are filled in from the contact and company. You can change them on the next screen.', 'stedica-crm' ) }</p>
				<div className="scrm-form__actions">
					<Button variant="tertiary" onClick={ onClose }>{ __( 'Cancel', 'stedica-crm' ) }</Button>
					<Button variant="primary" type="submit" isBusy={ saving } disabled={ saving } __next40pxDefaultSize>
						{ __( 'Create draft', 'stedica-crm' ) }
					</Button>
				</div>
			</form>
		</Modal>
	);
}

/**
 * A short list of documents for cards.
 *
 * @param {Object}   props
 * @param {Object[]} props.documents Documents.
 */
export function DocumentRows( { documents } ) {
	return (
		<ul className="scrm-deal-rows scrm-doc-rows">
			{ documents.map( ( document ) => (
				<li key={ document.id }>
					<a href={ `#/documents/${ document.id }` }>
						<span className="scrm-deal-rows__main">
							<strong>{ documentName( document ) }</strong>
							<span>
								<StateChip state={ document.state } />
								{ document.title && ` ${ document.title }` }
								{ document.issue_date && ` · ${ formatDate( document.issue_date ) }` }
							</span>
						</span>
						<span className={ `scrm-deal-rows__value${ document.state === 'void' || document.state === 'declined' ? ' is-lost' : '' }` }>
							{ formatMoney( document.total, document.currency ) }
						</span>
					</a>
				</li>
			) ) }
		</ul>
	);
}

/**
 * Quotes and invoices of a contact, company or deal, with a button that starts a draft.
 *
 * @param {Object} props
 * @param {Object} props.query      List query, such as { contact_id: 7 }.
 * @param {Object} [props.defaults] Values for a new draft, such as { contact_id: 7, company_id: 3 }.
 * @param {number} [props.dealId]   On a deal page: the quote is made from the deal's lines.
 */
export function DocumentsCard( { query, defaults = {}, dealId } ) {
	const [ documents, setDocuments ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const key = JSON.stringify( query );

	const load = useCallback( () => {
		list( 'documents', { ...JSON.parse( key ), per_page: 20, orderby: 'updated_at', order: 'desc' } )
			.then( ( r ) => setDocuments( r.items ) )
			.catch( () => setDocuments( [] ) );
	}, [ key ] );
	useEffect( load, [ load ] );

	async function start( type ) {
		setBusy( true );
		try {
			const document = dealId ? await post( '/documents/from-deal', { deal_id: dealId } ) : await create( 'documents', { ...defaults, type } );
			navigate( `/documents/${ document.id }` );
		} catch ( rejection ) {
			notify( ( await normalizeError( rejection ) ).message );
			setBusy( false );
		}
	}

	return (
		<section className="scrm-card">
			<div className="scrm-card__head">
				<h2 className="scrm-card__title">{ __( 'Quotes and invoices', 'stedica-crm' ) }</h2>
				{ can( 'edit' ) && (
					<span className="scrm-card__actions">
						<Button variant="secondary" icon={ plus } onClick={ () => start( 'quote' ) } disabled={ busy } size="compact">
							{ dealId ? __( 'Create quote', 'stedica-crm' ) : __( 'Quote', 'stedica-crm' ) }
						</Button>
						{ ! dealId && (
							<Button variant="secondary" icon={ plus } onClick={ () => start( 'invoice' ) } disabled={ busy } size="compact">
								{ __( 'Invoice', 'stedica-crm' ) }
							</Button>
						) }
					</span>
				) }
			</div>
			{ documents === null && <Spinner /> }
			{ documents?.length === 0 && (
				<p className="scrm-empty">
					{ dealId ? __( 'No quotes yet. "Create quote" starts one from the deal\'s line items.', 'stedica-crm' ) : __( 'No quotes or invoices yet.', 'stedica-crm' ) }
				</p>
			) }
			{ documents?.length > 0 && <DocumentRows documents={ documents } /> }
		</section>
	);
}
