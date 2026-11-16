<?php
/**
 * The WooCommerce connection.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Commerce;

use Stedica\CRM\Core\Settings;
use Stedica\CRM\Security\Capabilities;

defined( 'ABSPATH' ) || exit;

/**
 * Listens to WooCommerce and hands normalised orders to Orders. Every change counts, not only
 * new orders: status changes, edits, refunds, trashing and deleting. A request that saves the
 * same order several times records it once, at the end.
 *
 * It only uses WooCommerce's order API, so it works with both order storages (HPOS and posts).
 * Past orders come in through an import that runs in WP-Cron batches, oldest first, and can
 * be pushed along from the Store screen.
 */
final class Woo {

	public const IMPORT = 'stedica_crm_woo_import';

	public const STATE = 'stedica_crm_woo_import_state';

	private const BATCH = 50;

	/**
	 * Store order ids to record at the end of the request.
	 *
	 * @var array<int, true>
	 */
	private static array $queue = array();

	/**
	 * Whether WooCommerce is running.
	 */
	public static function active(): bool {
		return class_exists( 'WooCommerce' ) && function_exists( 'wc_get_order' );
	}

	/**
	 * Declares compatibility and hooks the order events when syncing is on.
	 */
	public static function register(): void {
		add_action( 'before_woocommerce_init', array( self::class, 'declare_compatibility' ) );
		add_action( self::IMPORT, array( self::class, 'import_run' ) );
		// WooCommerce keeps everyone who cannot edit posts out of wp-admin and hides their
		// toolbar. CRM users are staff: without this they could not open the CRM's admin page.
		add_filter( 'woocommerce_disable_admin_bar', array( self::class, 'staff_lockdown' ) );
		add_filter( 'woocommerce_prevent_admin_access', array( self::class, 'staff_lockdown' ) );
		if ( ! self::active() || ! Settings::get( 'woo_sync' ) ) {
			return;
		}
		add_action( 'woocommerce_new_order', array( self::class, 'queue' ), 20 );
		add_action( 'woocommerce_update_order', array( self::class, 'queue' ), 20 );
		add_action( 'woocommerce_order_status_changed', array( self::class, 'queue' ), 20 );
		add_action( 'woocommerce_order_refunded', array( self::class, 'queue' ), 20 );
		add_action( 'woocommerce_trash_order', array( self::class, 'queue' ), 20 );
		add_action( 'woocommerce_untrash_order', array( self::class, 'queue' ), 20 );
		add_action( 'woocommerce_before_delete_order', array( self::class, 'deleted' ), 20 );
		add_action( 'shutdown', array( self::class, 'flush' ), 5 );
	}

	/**
	 * WooCommerce's lockdown of wp-admin and the toolbar, lifted for users with CRM access.
	 *
	 * @param bool $lock Whether WooCommerce would keep the current user out.
	 */
	public static function staff_lockdown( $lock ): bool {
		return (bool) $lock && ! current_user_can( Capabilities::ACCESS );
	}

	/**
	 * Tells WooCommerce this plugin works with its order tables and checkout blocks.
	 */
	public static function declare_compatibility(): void {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', STEDICA_CRM_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', STEDICA_CRM_FILE, true );
		}
	}

	/**
	 * Queues an order.
	 *
	 * @param int|mixed $order_id Store order id.
	 */
	public static function queue( $order_id ): void {
		$order_id = (int) $order_id;
		if ( $order_id > 0 ) {
			self::$queue[ $order_id ] = true;
		}
	}

	/**
	 * Records the queued orders, unless the sync was turned off during this request.
	 */
	public static function flush(): void {
		$ids         = array_keys( self::$queue );
		self::$queue = array();
		if ( ! Settings::get( 'woo_sync' ) ) {
			return;
		}
		foreach ( $ids as $order_id ) {
			self::sync( $order_id, true );
		}
	}

	/**
	 * Records one order now.
	 *
	 * @param int  $order_id Store order id.
	 * @param bool $live     False while importing.
	 * @return int|null The contact.
	 */
	public static function sync( int $order_id, bool $live ): ?int {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order || 'shop_order' !== $order->get_type() ) {
			return null;
		}
		$normalized = self::normalize( $order );
		return null === $normalized ? null : Orders::record( $normalized, $live );
	}

	/**
	 * An order the store deleted.
	 *
	 * @param int|mixed $order_id Store order id.
	 */
	public static function deleted( $order_id ): void {
		unset( self::$queue[ (int) $order_id ] );
		Orders::delete_order( (int) $order_id );
	}

	/**
	 * A WooCommerce order as Orders expects it, or null for checkout drafts.
	 *
	 * @param \WC_Order $order Order.
	 * @return array<string, mixed>|null
	 */
	public static function normalize( \WC_Order $order ): ?array {
		$status = (string) $order->get_status();
		if ( in_array( $status, array( 'checkout-draft', 'draft', 'auto-draft' ), true ) ) {
			return null;
		}
		$paid_statuses = (array) wc_get_is_paid_statuses();
		$created       = $order->get_date_created();
		$paid          = $order->get_date_paid();
		$items         = array();
		foreach ( $order->get_items() as $item ) {
			if ( $item instanceof \WC_Order_Item_Product ) {
				$items[] = array(
					'product_id'   => (int) $item->get_product_id(),
					'variation_id' => (int) $item->get_variation_id(),
					'name'         => (string) $item->get_name(),
					'quantity'     => (float) $item->get_quantity(),
					'total'        => (float) $item->get_total(),
				);
			}
		}
		return array(
			'source'     => 'woocommerce',
			'order_id'   => (int) $order->get_id(),
			'number'     => (string) $order->get_order_number(),
			'status'     => $status,
			'paid'       => in_array( $status, $paid_statuses, true ),
			'currency'   => (string) $order->get_currency(),
			'total'      => (float) $order->get_total(),
			'refunded'   => (float) $order->get_total_refunded(),
			'ordered_at' => $created ? gmdate( 'Y-m-d H:i:s', $created->getTimestamp() ) : current_time( 'mysql', true ),
			'paid_at'    => $paid ? gmdate( 'Y-m-d H:i:s', $paid->getTimestamp() ) : null,
			'email'      => (string) $order->get_billing_email(),
			'first_name' => (string) $order->get_billing_first_name(),
			'last_name'  => (string) $order->get_billing_last_name(),
			'phone'      => (string) $order->get_billing_phone(),
			'company'    => (string) $order->get_billing_company(),
			'user_id'    => (int) $order->get_customer_id(),
			'items'      => $items,
			'invoice'    => (int) $order->get_meta( \Stedica\CRM\Documents\Pay_Online::META ),
		);
	}

	/**
	 * Starts importing past orders, oldest first.
	 */
	public static function import_start(): void {
		update_option(
			self::STATE,
			array(
				'page'        => 1,
				'done'        => 0,
				'total'       => self::count_orders(),
				'started_at'  => current_time( 'mysql', true ),
				'finished_at' => null,
			),
			false
		);
		if ( ! wp_next_scheduled( self::IMPORT ) ) {
			wp_schedule_single_event( time() + 5, self::IMPORT );
		}
	}

	/**
	 * Imports for a time budget, then hands over to another cron event.
	 *
	 * @param int $budget Seconds.
	 */
	public static function import_run( $budget = 20 ): void {
		$state = get_option( self::STATE );
		if ( ! self::active() || ! is_array( $state ) || null !== $state['finished_at'] ) {
			return;
		}
		$started = microtime( true );
		while ( microtime( true ) - $started < max( 1, (int) $budget ) ) {
			$ids = wc_get_orders(
				array(
					'type'    => 'shop_order',
					'status'  => self::statuses(),
					'limit'   => self::BATCH,
					'page'    => (int) $state['page'],
					'orderby' => 'ID',
					'order'   => 'ASC',
					'return'  => 'ids',
				)
			);
			if ( ! $ids ) {
				$state['finished_at'] = current_time( 'mysql', true );
				update_option( self::STATE, $state, false );
				Rfm::start();
				return;
			}
			foreach ( (array) $ids as $order_id ) {
				self::sync( (int) $order_id, false );
			}
			$state['done'] += count( (array) $ids );
			++$state['page'];
			update_option( self::STATE, $state, false );
		}
		if ( ! wp_next_scheduled( self::IMPORT ) ) {
			wp_schedule_single_event( time() + 30, self::IMPORT );
		}
	}

	/**
	 * Import progress.
	 *
	 * @return array{running: bool, done: int, total: int, finished_at: string|null}
	 */
	public static function import_status(): array {
		$state = get_option( self::STATE );
		$state = is_array( $state ) ? $state : array();
		return array(
			'running'     => isset( $state['finished_at'] ) ? false : ! empty( $state ),
			'done'        => (int) ( $state['done'] ?? 0 ),
			'total'       => (int) ( $state['total'] ?? 0 ),
			'finished_at' => $state['finished_at'] ?? null,
		);
	}

	/**
	 * Recent products, for filters and rules.
	 *
	 * @param string $search Name contains.
	 * @return list<array{value: string, label: string}>
	 */
	public static function products( string $search = '' ): array {
		if ( ! self::active() ) {
			return array();
		}
		$args = array(
			// Published only: every CRM user sees this list, and private products are not theirs to see.
			'status'  => array( 'publish' ),
			'limit'   => 200,
			'orderby' => 'date',
			'order'   => 'DESC',
			'return'  => 'objects',
		);
		if ( '' !== $search ) {
			$args['s'] = $search;
		}
		return array_map(
			static fn( $product ) => array(
				'value' => (string) $product->get_id(),
				'label' => (string) $product->get_name(),
			),
			array_values( array_filter( (array) wc_get_products( $args ), static fn( $product ) => $product instanceof \WC_Product ) )
		);
	}

	/**
	 * Product categories, for filters.
	 *
	 * @return list<array{value: string, label: string}>
	 */
	public static function categories(): array {
		$terms = get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => false,
				'number'     => 200,
			)
		);
		return is_array( $terms ) ? array_values(
			array_map(
				static fn( $term ) => array(
					'value' => (string) $term->term_id,
					'label' => (string) $term->name,
				),
				$terms
			)
		) : array();
	}

	/**
	 * Order statuses worth importing.
	 *
	 * @return list<string>
	 */
	private static function statuses(): array {
		return array_values( array_diff( array_map( static fn( $key ) => str_starts_with( (string) $key, 'wc-' ) ? substr( (string) $key, 3 ) : (string) $key, array_keys( wc_get_order_statuses() ) ), array( 'checkout-draft' ) ) );
	}

	/**
	 * How many orders the import will go through.
	 */
	private static function count_orders(): int {
		$result = wc_get_orders(
			array(
				'type'     => 'shop_order',
				'status'   => self::statuses(),
				'limit'    => 1,
				'paginate' => true,
				'return'   => 'ids',
			)
		);
		return is_object( $result ) ? (int) $result->total : 0;
	}
}
