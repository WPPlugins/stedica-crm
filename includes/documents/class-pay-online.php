<?php
/**
 * Paying an invoice online through WooCommerce.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Documents;

use Stedica\CRM\DB\Repo_Contacts;
use Stedica\CRM\DB\Repo_Documents;
use Stedica\CRM\Security\Scope;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * "Pay online" makes a pending WooCommerce order with one fee line for the amount due (no
 * product, no extra tax) and the invoice's billing details, and sends the client to the
 * order's payment page, where the store's own payment methods take over. When the order is
 * paid, the payment is recorded on the invoice once. The order is a guest order, so the
 * client does not need to log in to pay it.
 */
final class Pay_Online {

	/**
	 * Order meta naming the invoice an order pays.
	 */
	public const META = '_stedica_crm_invoice';

	/**
	 * Hooks.
	 */
	public static function register(): void {
		add_action( 'woocommerce_order_status_changed', array( self::class, 'status_changed' ), 30, 3 );
	}

	/**
	 * Whether an invoice can be paid online now.
	 *
	 * @param array<string, mixed> $document Document.
	 */
	public static function available( array $document ): bool {
		return Document_Settings::pay_online()
			&& 'invoice' === $document['type']
			&& 'issued' === $document['status']
			&& (float) $document['balance'] > 0;
	}

	/**
	 * Makes (or reuses) the order for the amount due and returns its payment page.
	 *
	 * @param array<string, mixed> $document Invoice.
	 * @return string|WP_Error
	 */
	public static function start( array $document ) {
		if ( ! self::available( $document ) ) {
			return new WP_Error( 'stedica_crm_pay_online', __( 'This invoice cannot be paid online. See "How to pay" on the invoice.', 'stedica-crm' ), array( 'status' => 400 ) );
		}
		$decimals = Totals::decimals( (string) $document['currency'] );
		$balance  = (float) $document['balance'];

		// The same unpaid order is reused while the amount due is unchanged.
		if ( ! empty( $document['wc_order_id'] ) ) {
			$order = wc_get_order( (int) $document['wc_order_id'] );
			if ( $order instanceof \WC_Order && $order->has_status( array( 'pending', 'failed' ) ) && Totals::minor( (float) $order->get_total(), $decimals ) === Totals::minor( $balance, $decimals ) ) {
				return $order->get_checkout_payment_url();
			}
		}

		$order = wc_create_order(
			array(
				'customer_id' => 0,
				'created_via' => 'stedica-crm',
			)
		);
		if ( ! $order instanceof \WC_Order ) {
			return new WP_Error( 'stedica_crm_pay_online', __( 'The payment could not be started. Please try again or see "How to pay" on the invoice.', 'stedica-crm' ), array( 'status' => 500 ) );
		}
		$fee = new \WC_Order_Item_Fee();
		/* translators: %s: invoice number. */
		$fee->set_name( sprintf( __( 'Invoice %s', 'stedica-crm' ), (string) $document['number'] ) );
		$fee->set_amount( (string) $balance );
		$fee->set_total( (string) $balance );
		$fee->set_tax_status( 'none' );
		$order->add_item( $fee );
		$order->set_currency( (string) $document['currency'] );

		$bill = (array) $document['bill_to'];
		$name = trim( (string) ( $bill['name'] ?? '' ) );
		if ( ! empty( $document['contact_id'] ) ) {
			$contact = Repo_Contacts::find( (int) $document['contact_id'], Scope::everything() );
			if ( null !== $contact && '' !== trim( $contact['first_name'] . $contact['last_name'] ) ) {
				$order->set_billing_first_name( (string) $contact['first_name'] );
				$order->set_billing_last_name( (string) $contact['last_name'] );
				$name = '';
			}
		}
		if ( '' !== $name ) {
			$order->set_billing_first_name( $name );
		}
		$order->set_billing_company( (string) ( $bill['company'] ?? '' ) );
		$order->set_billing_email( (string) ( $bill['email'] ?? '' ) );
		$order->set_billing_phone( (string) ( $bill['phone'] ?? '' ) );
		$order->update_meta_data( self::META, (int) $document['id'] );
		$order->calculate_totals( false );
		$order->save();

		Repo_Documents::link_order( (int) $document['id'], (int) $order->get_id() );
		return $order->get_checkout_payment_url();
	}

	/**
	 * Records the payment when an invoice's order becomes paid.
	 *
	 * @param int|mixed $order_id Order id.
	 * @param mixed     $from     Old status.
	 * @param mixed     $to       New status.
	 */
	public static function status_changed( $order_id, $from, $to ): void {
		unset( $from );
		if ( ! function_exists( 'wc_get_order' ) || ! in_array( (string) $to, (array) wc_get_is_paid_statuses(), true ) ) {
			return;
		}
		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$invoice_id = (int) $order->get_meta( self::META );
		if ( $invoice_id <= 0 || null !== Repo_Documents::payment_for_order( (int) $order->get_id() ) ) {
			return;
		}
		$document = Repo_Documents::find( $invoice_id, Scope::everything() );
		if ( null === $document || 'issued' !== $document['status'] ) {
			$order->add_order_note( __( 'Stedica CRM: this payment was not recorded on the invoice, because the invoice is no longer waiting for payment. Check it in the CRM.', 'stedica-crm' ) );
			return;
		}
		$amount    = min( (float) $order->get_total(), (float) $document['balance'] );
		$reference = trim( (string) $order->get_payment_method_title() . ' ' . (string) $order->get_transaction_id() );
		$result    = Documents::add_payment(
			$invoice_id,
			(int) $document['version'],
			array(
				'amount'      => $amount,
				'method'      => 'woocommerce',
				'reference'   => '' !== $reference ? $reference : '#' . $order->get_order_number(),
				'paid_on'     => current_time( 'Y-m-d' ),
				'wc_order_id' => (int) $order->get_id(),
			),
			0
		);
		if ( is_wp_error( $result ) ) {
			/* translators: %s: the reason. */
			$order->add_order_note( sprintf( __( 'Stedica CRM: this payment could not be recorded on the invoice: %s', 'stedica-crm' ), $result->get_error_message() ) );
		}
	}
}
