<?php
/**
 * WooCommerce Subscriptions.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Integrations\Adapters;

use Stedica\CRM\Integrations\Integration;

defined( 'ABSPATH' ) || exit;

/**
 * Subscriptions started, renewed, failed, cancelled and expired. Most payment services put
 * a subscription on hold and back to active around every renewal, so going active counts
 * as a start only the first time. WooCommerce Subscriptions is a paid plugin: this adapter
 * follows its published hooks and is tested with a stand-in.
 */
class Woo_Subscriptions extends Integration {

	/**
	 * Key.
	 */
	public function key(): string {
		return 'woo_subscriptions';
	}

	/**
	 * Family.
	 */
	public function family(): string {
		return 'subscription';
	}

	/**
	 * Name.
	 */
	public function label(): string {
		return 'WooCommerce Subscriptions';
	}

	/**
	 * Whether the plugin is active.
	 */
	public function detected(): bool {
		return function_exists( 'wcs_get_subscription' ) && class_exists( 'WC_Subscription' );
	}

	/**
	 * Built against the plugin's documentation and its open-source core.
	 */
	public function stand_in(): bool {
		return true;
	}

	/**
	 * Hooks the plugin's events.
	 */
	public function listen(): void {
		add_action( 'woocommerce_subscription_status_active', array( $this, 'activated' ) );
		add_action( 'woocommerce_subscription_status_cancelled', array( $this, 'cancelled' ) );
		add_action( 'woocommerce_subscription_status_expired', array( $this, 'expired' ) );
		add_action( 'woocommerce_subscription_renewal_payment_complete', array( $this, 'renewed' ), 10, 2 );
		add_action( 'woocommerce_subscription_renewal_payment_failed', array( $this, 'failed' ), 10, 2 );
	}

	/**
	 * A subscription became active: the first time, it started.
	 *
	 * @param mixed $subscription Subscription (WC_Subscription).
	 */
	public function activated( $subscription ): void {
		$this->subscription_event( 'subscription_started', $subscription, 'subscription:' . self::sub_id( $subscription ), true, array() );
	}

	/**
	 * A subscription was cancelled.
	 *
	 * @param mixed $subscription Subscription.
	 */
	public function cancelled( $subscription ): void {
		$this->subscription_event( 'subscription_ended', $subscription, 'subscription:' . self::sub_id( $subscription ), false, array( 'status' => 'cancelled' ) );
	}

	/**
	 * A subscription expired.
	 *
	 * @param mixed $subscription Subscription.
	 */
	public function expired( $subscription ): void {
		$this->subscription_event( 'subscription_ended', $subscription, 'subscription:' . self::sub_id( $subscription ), false, array( 'status' => 'expired' ) );
	}

	/**
	 * A renewal was paid.
	 *
	 * @param mixed $subscription Subscription.
	 * @param mixed $order        Renewal order.
	 */
	public function renewed( $subscription, $order = null ): void {
		$order_id = is_object( $order ) && method_exists( $order, 'get_id' ) ? (int) $order->get_id() : 0;
		$this->subscription_event( 'subscription_renewed', $subscription, 'order:' . $order_id, $order_id > 0, array() );
	}

	/**
	 * A renewal payment failed.
	 *
	 * @param mixed $subscription Subscription.
	 * @param mixed $order        Renewal order.
	 */
	public function failed( $subscription, $order = null ): void {
		$order_id = is_object( $order ) && method_exists( $order, 'get_id' ) ? (int) $order->get_id() : 0;
		$this->subscription_event( 'subscription_failed', $subscription, $order_id > 0 ? 'order:' . $order_id : 'subscription:' . self::sub_id( $subscription ), $order_id > 0, array() );
	}

	/**
	 * A subscription's id.
	 *
	 * @param mixed $subscription Subscription.
	 */
	private static function sub_id( $subscription ): int {
		return is_object( $subscription ) && method_exists( $subscription, 'get_id' ) ? (int) $subscription->get_id() : 0;
	}

	/**
	 * Sends a subscription event.
	 *
	 * @param string               $event        Event.
	 * @param mixed                $subscription Subscription.
	 * @param string               $ref          Reference.
	 * @param bool                 $once         Whether it can only happen once.
	 * @param array<string, mixed> $extra        Details.
	 */
	private function subscription_event( string $event, $subscription, string $ref, bool $once, array $extra ): void {
		if ( self::sub_id( $subscription ) <= 0 ) {
			return;
		}
		$name    = '';
		$product = 0;
		foreach ( (array) $subscription->get_items() as $item ) {
			if ( is_object( $item ) && method_exists( $item, 'get_name' ) ) {
				$name    = (string) $item->get_name();
				$product = method_exists( $item, 'get_product_id' ) ? (int) $item->get_product_id() : 0;
				break;
			}
		}
		$this->send(
			$event,
			$ref,
			array(
				'user_id'    => (int) $subscription->get_user_id(),
				'email'      => (string) $subscription->get_billing_email(),
				'first_name' => (string) $subscription->get_billing_first_name(),
				'last_name'  => (string) $subscription->get_billing_last_name(),
				'phone'      => (string) $subscription->get_billing_phone(),
				'name'       => $name,
				'object_id'  => $product,
				'once'       => $once,
				'extra'      => $extra + array(
					'subscription_id' => self::sub_id( $subscription ),
					'total'           => (float) $subscription->get_total(),
					'currency'        => (string) $subscription->get_currency(),
				),
			)
		);
	}
}
