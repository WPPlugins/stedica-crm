<?php
/**
 * Easy Digital Downloads.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Integrations\Adapters;

use Stedica\CRM\Commerce\Orders;
use Stedica\CRM\Commerce\Rfm;
use Stedica\CRM\Integrations\Integration;
use Stedica\CRM\Integrations\Integrations;

defined( 'ABSPATH' ) || exit;

/**
 * Mirrors Easy Digital Downloads 3 orders into the CRM's order mirror, next to WooCommerce's,
 * so buyers, totals, store triggers, RFM and scoring work the same for both stores. Orders
 * are recorded at the end of the request, once EDD has added the items and totals. Test
 * mode orders are left out.
 */
class Edd extends Integration {

	/**
	 * Cron hook that imports past orders.
	 */
	public const IMPORT = 'stedica_crm_edd_import';

	/**
	 * Option with the import's progress.
	 */
	public const STATE = 'stedica_crm_edd_import';

	/**
	 * Orders per batch.
	 */
	private const BATCH = 50;

	/**
	 * Orders to record at shutdown.
	 *
	 * @var array<int, true>
	 */
	private static array $queue = array();

	/**
	 * Key.
	 */
	public function key(): string {
		return 'edd';
	}

	/**
	 * Family.
	 */
	public function family(): string {
		return 'store';
	}

	/**
	 * Name.
	 */
	public function label(): string {
		return 'Easy Digital Downloads';
	}

	/**
	 * Whether EDD 3 is active.
	 */
	public function detected(): bool {
		return defined( 'EDD_VERSION' ) && version_compare( (string) EDD_VERSION, '3.0', '>=' ) && function_exists( 'edd_get_orders' );
	}

	/**
	 * Hooks the plugin's events.
	 */
	public function listen(): void {
		add_action( 'edd_transition_order_status', array( self::class, 'transition' ), 20, 3 );
		add_action( 'edd_built_order', array( self::class, 'queue' ), 20 );
		add_action( 'edd_post_add_manual_order', array( self::class, 'queue' ), 20 );
		add_action( 'edd_refund_order', array( self::class, 'queue' ), 20 );
		add_action( 'edd_order_deleted', array( self::class, 'deleted' ), 20 );
		add_action( self::IMPORT, array( self::class, 'import_run' ) );
		add_action( 'shutdown', array( self::class, 'flush' ), 5 );
	}

	/**
	 * An order's status changed. A refund is an order of its own: its parent is queued.
	 *
	 * @param mixed $old_status Status before.
	 * @param mixed $new_status Status now.
	 * @param mixed $order_id   Order.
	 */
	public static function transition( $old_status, $new_status, $order_id ): void {
		self::queue( $order_id );
	}

	/**
	 * Queues an order for the end of the request.
	 *
	 * @param mixed $order_id Order.
	 */
	public static function queue( $order_id ): void {
		if ( is_numeric( $order_id ) && (int) $order_id > 0 ) {
			self::$queue[ (int) $order_id ] = true;
		}
	}

	/**
	 * Records the queued orders.
	 */
	public static function flush(): void {
		$ids         = array_keys( self::$queue );
		self::$queue = array();
		if ( ! Integrations::enabled( 'edd' ) ) {
			return;
		}
		foreach ( $ids as $order_id ) {
			self::sync( $order_id, true );
		}
	}

	/**
	 * Records one order now (a refund records its parent).
	 *
	 * @param int  $order_id Order.
	 * @param bool $live     False while importing.
	 * @return int|null The contact.
	 */
	public static function sync( int $order_id, bool $live ): ?int {
		$order = edd_get_order( $order_id );
		if ( ! is_object( $order ) ) {
			return null;
		}
		if ( 'refund' === $order->type ) {
			return (int) $order->parent > 0 ? self::sync( (int) $order->parent, $live ) : null;
		}
		$normalized = 'sale' === $order->type ? self::normalize( $order ) : null;
		return null === $normalized ? null : Orders::record( $normalized, $live );
	}

	/**
	 * An order EDD deleted.
	 *
	 * @param mixed $order_id Order.
	 */
	public static function deleted( $order_id ): void {
		unset( self::$queue[ (int) $order_id ] );
		Orders::delete_order( (int) $order_id, 'edd' );
	}

	/**
	 * An EDD order as Orders expects it, or null for test-mode orders.
	 *
	 * @param object $order Order (\EDD\Orders\Order).
	 * @return array<string, mixed>|null
	 */
	public static function normalize( object $order ): ?array {
		if ( 'test' === (string) $order->mode ) {
			return null;
		}
		$id     = (int) $order->id;
		$status = (string) $order->status;
		$paid   = function_exists( 'edd_get_net_order_statuses' ) ? (array) edd_get_net_order_statuses() : array( 'complete', 'partially_refunded', 'revoked', 'on_hold' );
		$total  = (float) $order->total;
		$net    = function_exists( 'edd_get_order_total' ) ? (float) edd_get_order_total( $id ) : $total;
		$items  = array();
		foreach ( (array) edd_get_order_items(
			array(
				'order_id' => $id,
				'number'   => 0,
			)
		) as $item ) {
			if ( is_object( $item ) ) {
				$items[] = array(
					'product_id'   => (int) $item->product_id,
					'variation_id' => (int) $item->price_id,
					'name'         => (string) $item->product_name,
					'quantity'     => (float) $item->quantity,
					'total'        => (float) $item->total,
				);
			}
		}
		$name = self::name( $order );
		return array(
			'source'     => 'edd',
			'order_id'   => $id,
			'number'     => method_exists( $order, 'get_number' ) ? (string) $order->get_number() : (string) $id,
			'status'     => $status,
			'paid'       => in_array( $status, $paid, true ),
			'currency'   => (string) $order->currency,
			'total'      => $total,
			'refunded'   => max( 0.0, round( $total - $net, 2 ) ),
			'ordered_at' => (string) $order->date_created,
			'paid_at'    => empty( $order->date_completed ) ? null : (string) $order->date_completed,
			'email'      => (string) $order->email,
			'first_name' => $name[0],
			'last_name'  => $name[1],
			'phone'      => (string) edd_get_order_meta( $id, '_edd_phone', true ),
			'company'    => (string) edd_get_order_meta( $id, 'company_name', true ),
			'user_id'    => (int) $order->user_id,
			'items'      => $items,
			'invoice'    => 0,
		);
	}

	/**
	 * The buyer's first and last name. EDD keeps one name on the order's address, written
	 * as "first last" at checkout; the customer's name is the fallback.
	 *
	 * @param object $order Order.
	 * @return array{0: string, 1: string}
	 */
	private static function name( object $order ): array {
		$address = method_exists( $order, 'get_address' ) ? $order->get_address() : null;
		$name    = is_object( $address ) ? trim( (string) ( $address->name ?? '' ) ) : '';
		if ( '' === $name && function_exists( 'edd_get_customer' ) ) {
			$customer = edd_get_customer( (int) $order->customer_id );
			$name     = is_object( $customer ) ? trim( (string) $customer->name ) : '';
		}
		$parts = '' === $name ? array() : (array) preg_split( '/\s+/u', $name, 2 );
		return array( (string) ( $parts[0] ?? '' ), (string) ( $parts[1] ?? '' ) );
	}

	/**
	 * Starts importing past orders, oldest first.
	 */
	public static function import_start(): void {
		update_option(
			self::STATE,
			array(
				'offset'      => 0,
				'done'        => 0,
				'total'       => (int) edd_count_orders( array( 'type' => 'sale' ) ),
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
	 * @param mixed $budget Seconds.
	 */
	public static function import_run( $budget = 20 ): void {
		$state = get_option( self::STATE );
		if ( ! Integrations::enabled( 'edd' ) || ! is_array( $state ) || null !== $state['finished_at'] ) {
			return;
		}
		$started = microtime( true );
		while ( microtime( true ) - $started < max( 1, (int) $budget ) ) {
			$orders = (array) edd_get_orders(
				array(
					'type'           => 'sale',
					'status__not_in' => array( 'trash' ),
					'orderby'        => 'id',
					'order'          => 'ASC',
					'number'         => self::BATCH,
					'offset'         => (int) $state['offset'],
					'no_found_rows'  => true,
				)
			);
			if ( ! $orders ) {
				$state['finished_at'] = current_time( 'mysql', true );
				update_option( self::STATE, $state, false );
				Rfm::start();
				return;
			}
			foreach ( $orders as $order ) {
				$normalized = is_object( $order ) ? self::normalize( $order ) : null;
				if ( null !== $normalized ) {
					Orders::record( $normalized, false );
				}
			}
			$state['done']   += count( $orders );
			$state['offset'] += count( $orders );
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
	 * Published downloads, for filters and rules.
	 *
	 * @param string $search Name contains.
	 * @return list<array{value: string, label: string}>
	 */
	public static function products( string $search = '' ): array {
		$args = array(
			'post_type'      => 'download',
			'post_status'    => 'publish',
			'posts_per_page' => 100,
			'orderby'        => 'date',
			'order'          => 'DESC',
			'no_found_rows'  => true,
		);
		if ( '' !== $search ) {
			$args['s'] = $search;
		}
		return array_map(
			static fn( $post ) => array(
				'value' => (string) $post->ID,
				'label' => wp_strip_all_tags( html_entity_decode( get_the_title( $post ), ENT_QUOTES, 'UTF-8' ) ),
			),
			get_posts( $args )
		);
	}

	/**
	 * Download categories, for filters.
	 *
	 * @return list<array{value: string, label: string}>
	 */
	public static function categories(): array {
		$terms = get_terms(
			array(
				'taxonomy'   => 'download_category',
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
}
