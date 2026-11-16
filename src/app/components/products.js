/**
 * Picking a product from the CRM catalogue or the WooCommerce shop, for deal and document lines.
 */
import { ComboboxControl } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

import { request } from '../api';
import { formatMoney } from '../money';

/**
 * A search box that adds a product as a line.
 *
 * @param {Object}   props
 * @param {Function} props.onPick     Receives a new line: product_id, source, name, sku, quantity, unit_price, discount.
 * @param {string}   [props.currency] Currency the prices are shown in.
 */
export function ProductSearch( { onPick, currency } ) {
	const [ search, setSearch ] = useState( '' );
	const [ found, setFound ] = useState( [] );

	useEffect( () => {
		let live = true;
		const timer = setTimeout( () => {
			request( `/products/search?search=${ encodeURIComponent( search ) }` )
				.then( ( results ) => live && setFound( results ) )
				.catch( () => {} );
		}, 250 );
		return () => {
			live = false;
			clearTimeout( timer );
		};
	}, [ search ] );

	return (
		<ComboboxControl
			label={ __( 'Add a product', 'stedica-crm' ) }
			value={ null }
			options={ found.map( ( p, index ) => ( {
				value: String( index ),
				label: `${ p.name }${ p.sku ? ` (${ p.sku })` : '' } · ${ formatMoney( p.price, currency ) }${ p.source === 'woocommerce' ? ` · ${ __( 'shop', 'stedica-crm' ) }` : '' }`,
			} ) ) }
			onFilterValueChange={ setSearch }
			onChange={ ( index ) => {
				const product = found[ Number( index ) ];
				if ( product ) {
					onPick( { product_id: product.product_id, source: product.source, name: product.name, sku: product.sku, quantity: 1, unit_price: product.price, discount: 0 } );
				}
			} }
			__next40pxDefaultSize
			__nextHasNoMarginBottom
		/>
	);
}
