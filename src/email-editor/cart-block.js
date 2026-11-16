/**
 * "Cart contents": the products in the shopper's cart, for recovery emails. The server fills
 * it in for each shopper (Renderer::cart); the editor shows sample lines.
 */
import { registerBlockType } from '@wordpress/blocks';
import { useBlockProps } from '@wordpress/block-editor';
import { __ } from '@wordpress/i18n';
import { cart } from '@wordpress/icons';

/**
 * Registers the block.
 *
 * @param {string} currency Store currency, for the sample prices.
 */
export function registerCartBlock( currency ) {
	const money = ( value ) => {
		try {
			return new Intl.NumberFormat( undefined, { style: 'currency', currency: currency || 'USD' } ).format( value );
		} catch {
			return String( value );
		}
	};
	registerBlockType( 'stedica-crm/cart', {
		apiVersion: 3,
		title: __( 'Cart contents', 'stedica-crm' ),
		description: __( 'The products in the shopper’s cart, with quantities, prices and the total. Filled in for each shopper.', 'stedica-crm' ),
		category: 'widgets',
		icon: cart,
		supports: { html: false, multiple: false, reusable: false, inserter: true },
		edit: function Edit() {
			const props = useBlockProps( { className: 'scrm-cart-block' } );
			// The same sample as the server's preview (Renderer::cart): line totals.
			const lines = [
				[ __( 'Sample product', 'stedica-crm' ), 2, 50 ],
				[ __( 'Another product', 'stedica-crm' ), 1, 24 ],
			];
			return (
				<div { ...props }>
					<p className="scrm-cart-block__note">{ __( 'Each shopper sees their own cart here.', 'stedica-crm' ) }</p>
					<table>
						<tbody>
							{ lines.map( ( [ name, quantity, total ] ) => (
								<tr key={ name }>
									<td>{ name }</td>
									<td>× { quantity }</td>
									<td>{ money( total ) }</td>
								</tr>
							) ) }
							<tr className="scrm-cart-block__total">
								<td colSpan={ 2 }>{ __( 'Total', 'stedica-crm' ) }</td>
								<td>{ money( 74 ) }</td>
							</tr>
						</tbody>
					</table>
				</div>
			);
		},
		save: () => null,
	} );
}
