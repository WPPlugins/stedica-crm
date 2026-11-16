/**
 * Settings → Quotes and invoices: the business details printed on them, numbering, tax
 * rates, default dates and wording, paper size and paying online.
 */
import apiFetch from '@wordpress/api-fetch';
import { Button, CheckboxControl, FormFileUpload, Notice, SelectControl, Spinner, TextareaControl, TextControl } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { plus, trash } from '@wordpress/icons';

import { normalizeError, request } from '../api';
import { formatRate } from '../components/documents';
import { notify } from '../notices';
import { documentSettingsResource } from '../resources';

const TEXTS = () => [
	[ 'quote_notes', __( 'Notes on new quotes', 'stedica-crm' ) ],
	[ 'quote_terms', __( 'Terms on new quotes', 'stedica-crm' ) ],
	[ 'invoice_notes', __( 'Notes on new invoices', 'stedica-crm' ) ],
	[ 'invoice_terms', __( 'Terms on new invoices', 'stedica-crm' ) ],
];

export default function DocumentSettings() {
	const [ saved, setSaved ] = useState( null );
	const [ edits, setEdits ] = useState( {} );
	const [ saving, setSaving ] = useState( false );
	const [ uploading, setUploading ] = useState( false );
	const [ error, setError ] = useState( null );

	useEffect( () => {
		request( '/documents/settings' )
			.then( setSaved )
			.catch( async ( failure ) => setError( ( await normalizeError( failure ) ).message ) );
	}, [] );

	if ( ! saved ) {
		return error ? <p role="alert">{ error }</p> : <Spinner />;
	}

	const values = { ...saved, ...edits };
	const set = ( key ) => ( value ) => setEdits( ( previous ) => ( { ...previous, [ key ]: value } ) );
	const text = ( key, label, props = {} ) => <TextControl key={ key } label={ label } value={ String( values[ key ] ?? '' ) } onChange={ set( key ) } __next40pxDefaultSize __nextHasNoMarginBottom { ...props } />;
	const rates = values.tax_rates;
	const setRate = ( index, key ) => ( value ) => set( 'tax_rates' )( rates.map( ( rate, i ) => ( i === index ? { ...rate, [ key ]: value } : rate ) ) );

	async function save( event ) {
		event.preventDefault();
		setSaving( true );
		setError( null );
		try {
			const changes = { ...edits };
			delete changes.logo_url;
			if ( changes.tax_rates ) {
				changes.tax_rates = changes.tax_rates.map( ( rate ) => ( { ...rate, rate: Number( rate.rate ) } ) );
			}
			setSaved( await request( '/documents/settings', { method: 'POST', data: { settings: changes } } ) );
			setEdits( {} );
			documentSettingsResource.refresh();
			notify( __( 'Settings saved.', 'stedica-crm' ) );
		} catch ( failure ) {
			setError( ( await normalizeError( failure ) ).message );
		} finally {
			setSaving( false );
		}
	}

	async function uploadLogo( files ) {
		const file = files?.[ 0 ];
		if ( ! file ) {
			return;
		}
		setUploading( true );
		setError( null );
		try {
			const body = new window.FormData();
			body.append( 'file', file, file.name );
			const media = await apiFetch( { path: '/wp/v2/media', method: 'POST', body } );
			setEdits( ( previous ) => ( { ...previous, logo_id: media.id, logo_url: media.media_details?.sizes?.medium?.source_url || media.source_url } ) );
		} catch ( failure ) {
			setError( ( await normalizeError( failure ) ).message );
		} finally {
			setUploading( false );
		}
	}

	const { logo_url: logoUrl, ...changes } = edits;
	const dirty = Object.keys( changes ).length > 0;

	return (
		<form className="scrm-card scrm-settings scrm-settings-documents" onSubmit={ save } noValidate>
			{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }

			<h3>{ __( 'Your business', 'stedica-crm' ) }</h3>
			<p className="scrm-hint">{ __( 'Printed at the top of every quote and invoice. A sent quote or issued invoice keeps the details it went out with.', 'stedica-crm' ) }</p>
			<div className="scrm-settings-documents__logo">
				{ ( logoUrl || values.logo_url ) && values.logo_id > 0 ? <img src={ logoUrl || values.logo_url } alt={ __( 'Logo', 'stedica-crm' ) } /> : null }
				<FormFileUpload accept="image/png,image/jpeg,image/gif,image/webp" onChange={ ( event ) => uploadLogo( event.target.files ) } render={ ( { openFileDialog } ) => (
					<Button variant="secondary" onClick={ openFileDialog } isBusy={ uploading } disabled={ uploading } __next40pxDefaultSize>
						{ values.logo_id > 0 ? __( 'Change logo', 'stedica-crm' ) : __( 'Upload logo', 'stedica-crm' ) }
					</Button>
				) } />
				{ values.logo_id > 0 && (
					<Button variant="tertiary" isDestructive onClick={ () => set( 'logo_id' )( 0 ) }>
						{ __( 'Remove logo', 'stedica-crm' ) }
					</Button>
				) }
			</div>
			{ text( 'business_name', __( 'Business name', 'stedica-crm' ), { maxLength: 190 } ) }
			<TextareaControl label={ __( 'Address', 'stedica-crm' ) } value={ values.business_address } onChange={ set( 'business_address' ) } rows={ 3 } __nextHasNoMarginBottom />
			{ text( 'business_tax_id', __( 'Tax ID', 'stedica-crm' ), { help: __( 'Such as your VAT number, RFC or EIN, if it must appear on invoices.', 'stedica-crm' ) } ) }
			{ text( 'business_email', __( 'Email', 'stedica-crm' ), { type: 'email' } ) }
			{ text( 'business_phone', __( 'Phone', 'stedica-crm' ) ) }
			{ text( 'business_website', __( 'Website', 'stedica-crm' ), { type: 'url' } ) }

			<h3>{ __( 'Numbers', 'stedica-crm' ) }</h3>
			<p className="scrm-hint">{ __( 'A quote gets its number when it is first sent, and an invoice when it is issued. Numbers never repeat, and a deleted draft never used one.', 'stedica-crm' ) }</p>
			<div className="scrm-form__row">
				{ text( 'quote_prefix', __( 'Quote prefix', 'stedica-crm' ), { maxLength: 20 } ) }
				{ text( 'quote_next', __( 'Next quote number', 'stedica-crm' ), {
					type: 'number',
					min: saved.quote_minimum,
					help: sprintf( /* translators: %d: lowest number allowed. */ __( 'At least %d.', 'stedica-crm' ), saved.quote_minimum ),
				} ) }
			</div>
			<div className="scrm-form__row">
				{ text( 'invoice_prefix', __( 'Invoice prefix', 'stedica-crm' ), { maxLength: 20 } ) }
				{ text( 'invoice_next', __( 'Next invoice number', 'stedica-crm' ), {
					type: 'number',
					min: saved.invoice_minimum,
					help: sprintf( /* translators: %d: lowest number allowed. */ __( 'At least %d.', 'stedica-crm' ), saved.invoice_minimum ),
				} ) }
			</div>

			<h3>{ __( 'Taxes', 'stedica-crm' ) }</h3>
			<p className="scrm-hint">{ __( 'Each line takes one rate. Tax is worked out on each rate\'s lines together and rounded once per rate.', 'stedica-crm' ) }</p>
			{ rates.length > 0 && (
				<ul className="scrm-rows">
					{ rates.map( ( rate, index ) => (
						<li key={ rate.key || `new-${ index }` } className="scrm-rows__row">
							<TextControl label={ __( 'Tax name', 'stedica-crm' ) } hideLabelFromVision placeholder={ __( 'Tax name, such as VAT', 'stedica-crm' ) } value={ rate.name } onChange={ setRate( index, 'name' ) } maxLength={ 60 } __next40pxDefaultSize __nextHasNoMarginBottom />
							<TextControl className="scrm-rows__probability" label={ __( 'Rate (%)', 'stedica-crm' ) } hideLabelFromVision type="number" min="0" max="100" step="any" value={ String( rate.rate ) } onChange={ setRate( index, 'rate' ) } __next40pxDefaultSize __nextHasNoMarginBottom />
							<span className="scrm-rows__unit" aria-hidden="true">%</span>
							<Button icon={ trash } label={ __( 'Remove rate', 'stedica-crm' ) } isDestructive onClick={ () => set( 'tax_rates' )( rates.filter( ( _, i ) => i !== index ) ) } size="small" />
						</li>
					) ) }
				</ul>
			) }
			<Button variant="secondary" icon={ plus } onClick={ () => set( 'tax_rates' )( [ ...rates, { key: '', name: '', rate: 0 } ] ) } disabled={ rates.length >= 20 } __next40pxDefaultSize>
				{ __( 'Add tax rate', 'stedica-crm' ) }
			</Button>
			<SelectControl
				label={ __( 'Tax on new lines', 'stedica-crm' ) }
				value={ values.default_tax }
				options={ [ { value: '', label: __( 'No tax', 'stedica-crm' ) }, ...rates.filter( ( r ) => r.key ).map( ( r ) => ( { value: r.key, label: `${ r.name } ${ formatRate( r.rate ) }` } ) ) ] }
				onChange={ set( 'default_tax' ) }
				help={ __( 'A new rate can be chosen here once it is saved.', 'stedica-crm' ) }
				__next40pxDefaultSize
				__nextHasNoMarginBottom
			/>
			<CheckboxControl label={ __( 'Prices include tax', 'stedica-crm' ) } help={ __( 'For new quotes and invoices. Each one can change it.', 'stedica-crm' ) } checked={ !! values.prices_include_tax } onChange={ set( 'prices_include_tax' ) } __nextHasNoMarginBottom />

			<h3>{ __( 'Dates and wording', 'stedica-crm' ) }</h3>
			<div className="scrm-form__row">
				{ text( 'quote_valid_days', __( 'Quotes are valid for (days)', 'stedica-crm' ), { type: 'number', min: 1, max: 365 } ) }
				{ text( 'invoice_due_days', __( 'Invoices are due after (days)', 'stedica-crm' ), { type: 'number', min: 0, max: 365 } ) }
			</div>
			{ TEXTS().map( ( [ key, label ] ) => (
				<TextareaControl key={ key } label={ label } value={ values[ key ] } onChange={ set( key ) } rows={ 3 } __nextHasNoMarginBottom />
			) ) }
			<TextareaControl
				label={ __( 'How to pay', 'stedica-crm' ) }
				help={ __( 'Printed on every invoice, such as your bank details.', 'stedica-crm' ) }
				value={ values.payment_instructions }
				onChange={ set( 'payment_instructions' ) }
				rows={ 4 }
				__nextHasNoMarginBottom
			/>
			<SelectControl
				label={ __( 'Paper size for printing', 'stedica-crm' ) }
				value={ values.paper }
				options={ [
					{ value: 'a4', label: __( 'A4', 'stedica-crm' ) },
					{ value: 'letter', label: __( 'US Letter', 'stedica-crm' ) },
				] }
				onChange={ set( 'paper' ) }
				__next40pxDefaultSize
				__nextHasNoMarginBottom
			/>

			<h3>{ __( 'Paying online', 'stedica-crm' ) }</h3>
			{ saved.woocommerce ? (
				<CheckboxControl
					label={ __( 'Let clients pay invoices online through WooCommerce', 'stedica-crm' ) }
					help={ __( 'The invoice page gets a button to pay online. It opens your shop\'s checkout for the amount due, with the payment methods you set up in WooCommerce. When the order is paid, the payment is recorded on the invoice.', 'stedica-crm' ) }
					checked={ !! values.pay_online }
					onChange={ set( 'pay_online' ) }
					__nextHasNoMarginBottom
				/>
			) : (
				<p className="scrm-hint">{ __( 'With WooCommerce active, clients can pay invoices online with your shop\'s payment methods.', 'stedica-crm' ) }</p>
			) }

			<div className="scrm-form__actions">
				<Button variant="primary" type="submit" isBusy={ saving } disabled={ saving || uploading || ! dirty } __next40pxDefaultSize>
					{ __( 'Save settings', 'stedica-crm' ) }
				</Button>
			</div>
		</form>
	);
}
