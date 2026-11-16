/**
 * A contact's store history: lifetime value, orders, average order, RFM segment, recent
 * orders with a link into WooCommerce, and saved carts.
 */
import { Button, Spinner } from '@wordpress/components';
import { dateI18n, getSettings } from '@wordpress/date';
import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

import { request } from '../api';
import { cartStatusLabel, cartSummary, orderStatusLabel, segmentLabel } from '../commerce';
import { formatMoney } from '../money';
import { timeAgo } from '../i18n';

const SHOWN = 5;

export default function OrdersCard( { contactId, reloadKey = 0 } ) {
	const [ store, setStore ] = useState( null );
	const [ all, setAll ] = useState( false );
	useEffect( () => {
		let live = true;
		request( `/contacts/${ contactId }/orders` )
			.then( ( result ) => live && setStore( result ) )
			.catch( () => live && setStore( false ) );
		return () => {
			live = false;
		};
	}, [ contactId, reloadKey ] );

	// Nothing to show for people who never bought or saved a cart.
	if ( store === false || ( store && store.orders.length === 0 && store.carts.length === 0 ) ) {
		return null;
	}
	const orders = store ? ( all ? store.orders : store.orders.slice( 0, SHOWN ) ) : [];
	return (
		<section className="scrm-card scrm-orders">
			<h2 className="scrm-card__title">{ __( 'Orders', 'stedica-crm' ) }</h2>
			{ store === null && <Spinner /> }
			{ store && store.orders_count > 0 && (
				<div className="scrm-stats scrm-stats--compact scrm-orders__facts">
					<div className="scrm-stat">
						<span className="scrm-stat__value">{ formatMoney( store.total_spent ) }</span>
						<span className="scrm-stat__label">{ __( 'Lifetime value', 'stedica-crm' ) }</span>
					</div>
					<div className="scrm-stat">
						<span className="scrm-stat__value">{ store.orders_count }</span>
						<span className="scrm-stat__label">{ _n( 'Paid order', 'Paid orders', store.orders_count, 'stedica-crm' ) }</span>
					</div>
					<div className="scrm-stat">
						<span className="scrm-stat__value">{ formatMoney( store.average ) }</span>
						<span className="scrm-stat__label">{ __( 'Average order', 'stedica-crm' ) }</span>
					</div>
				</div>
			) }
			{ store?.rfm_segment && (
				<p className="scrm-muted">
					<a href={ `#/contacts?rfm=${ store.rfm_segment }` }>
						<span className="scrm-chip">{ segmentLabel( store.rfm_segment ) }</span>
					</a>{ ' ' }
					{ /* translators: 1: recency score, 2: frequency score, 3: monetary score, each 1 to 5. */ sprintf( __( 'Recency %1$s, frequency %2$s, spend %3$s (out of 5)', 'stedica-crm' ), store.rfm[ 0 ], store.rfm[ 1 ], store.rfm[ 2 ] ) }
				</p>
			) }
			{ store?.first_order_at && (
				<p className="scrm-muted">
					{ /* translators: 1: date of the first order, 2: how long ago the last order was. */ sprintf( __( 'Customer since %1$s · last order %2$s', 'stedica-crm' ), dateI18n( getSettings().formats.date, store.first_order_at ), timeAgo( store.last_order_at ) ) }
				</p>
			) }
			{ orders.length > 0 && (
				<ul className="scrm-rows scrm-rows--dense scrm-orders__list">
					{ orders.map( ( order ) => (
						<li key={ `${ order.source }-${ order.order_id }` } className="scrm-rows__row">
							<span className="scrm-rows__main">
								{ order.edit_url ? (
									<a href={ order.edit_url } target="_blank" rel="noreferrer">
										{ /* translators: %s: order number. */ sprintf( __( 'Order #%s', 'stedica-crm' ), order.number ) }
									</a>
								) : (
									/* translators: %s: order number. */ sprintf( __( 'Order #%s', 'stedica-crm' ), order.number )
								) }
								<span>
									{ orderStatusLabel( order.status ) } · { dateI18n( getSettings().formats.date, order.ordered_at ) }
								</span>
							</span>
							<span className="scrm-rows__count">
								{ formatMoney( order.total - order.refunded, order.currency || undefined ) }
								{ order.refunded > 0 && <span className="scrm-muted"> { /* translators: %s: money amount. */ sprintf( __( '(%s refunded)', 'stedica-crm' ), formatMoney( order.refunded, order.currency || undefined ) ) }</span> }
							</span>
						</li>
					) ) }
				</ul>
			) }
			{ store && store.orders.length > SHOWN && ! all && (
				<p className="scrm-orders__more">
					<Button variant="link" onClick={ () => setAll( true ) }>
						{ /* translators: %d: number of orders. */ sprintf( _n( 'Show %d more order', 'Show %d more orders', store.orders.length - SHOWN, 'stedica-crm' ), store.orders.length - SHOWN ) }
					</Button>
				</p>
			) }
			{ store?.carts.length > 0 && (
				<>
					<h3 className="scrm-website__heading">{ __( 'Saved carts', 'stedica-crm' ) }</h3>
					<ul className="scrm-rows scrm-rows--dense scrm-carts">
						{ store.carts.map( ( cart ) => (
							<li key={ cart.id } className="scrm-rows__row">
								<span className="scrm-rows__main">
									<span>{ cartSummary( cart.items ) }</span>
									<span>{ timeAgo( cart.closed_at || cart.abandoned_at || cart.updated_at ) }</span>
								</span>
								<span className={ `scrm-chip scrm-chip--cart-${ cart.status }` }>{ cartStatusLabel( cart.status ) }</span>
								<span className="scrm-rows__count">{ formatMoney( cart.total, cart.currency || undefined ) }</span>
							</li>
						) ) }
					</ul>
				</>
			) }
		</section>
	);
}
