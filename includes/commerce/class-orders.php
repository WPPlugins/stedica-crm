<?php
/**
 * Orders mirrored from the store.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Commerce;

use Stedica\CRM\Core\Lifecycle;
use Stedica\CRM\Core\Pipelines;
use Stedica\CRM\Core\Settings;
use Stedica\CRM\DB\Repo_Activities;
use Stedica\CRM\DB\Repo_Companies;
use Stedica\CRM\DB\Repo_Contacts;
use Stedica\CRM\DB\Repo_Deals;
use Stedica\CRM\DB\Schema;
use Stedica\CRM\DB\Timeline;
use Stedica\CRM\Integrations\Integrations;
use Stedica\CRM\Security\Scope;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own order mirror, written on every order change and read live.

/**
 * The CRM keeps a small copy of each order: who, when, status, total, refunds and the
 * products bought. That copy drives lifetime value, RFM, segments ("bought this product",
 * "spent more than…"), scoring and the contact's timeline, without reading the store's own
 * tables, so it works the same with or without WooCommerce's order tables.
 *
 * Recording is idempotent: the same order recorded twice changes nothing, and the timeline
 * gets each event once (paid, refunded, cancelled). Orders are matched to contacts by billing
 * email; a new email creates a contact, and an existing contact only gets empty fields filled.
 *
 * Each order belongs to a store (`source`: woocommerce or edd), and is unique per store and
 * id, since two stores on one site number their orders independently.
 */
final class Orders {

	/**
	 * Records an order, as normalised by the store adapter.
	 *
	 * @param array<string, mixed> $order source (woocommerce when absent), order_id, number,
	 *                                    status, paid, currency, total, refunded, ordered_at,
	 *                                    paid_at (UTC), email, first_name, last_name, phone,
	 *                                    company, user_id, items (product_id, variation_id, name,
	 *                                    quantity, total), and invoice (the CRM invoice a "Pay
	 *                                    online" order pays, 0 for none).
	 * @param bool                 $live  False while importing past orders: no deals, and
	 *                                    timeline entries keep the order's own dates.
	 * @return int|null The contact, or null when the order has no usable email.
	 */
	public static function record( array $order, bool $live = true ): ?int {
		global $wpdb;
		$email = strtolower( trim( (string) ( $order['email'] ?? '' ) ) );
		if ( ! is_email( $email ) || (int) ( $order['order_id'] ?? 0 ) <= 0 ) {
			return null;
		}
		$table      = Schema::table( 'orders' );
		$source     = self::source( $order['source'] ?? '' );
		$order_id   = (int) $order['order_id'];
		$existing   = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE source = %s AND order_id = %d', $table, $source, $order_id ), ARRAY_A );
		$contact_id = self::contact_for( $order, $email, $source );
		if ( null === $contact_id ) {
			return null;
		}
		$paid     = ! empty( $order['paid'] );
		$total    = round( (float) $order['total'], 2 );
		$refunded = round( (float) $order['refunded'], 2 );
		$row      = array(
			'contact_id'  => $contact_id,
			'number'      => mb_substr( (string) $order['number'], 0, 40 ),
			'status'      => mb_substr( (string) $order['status'], 0, 30 ),
			'paid'        => $paid ? 1 : 0,
			'currency'    => substr( (string) $order['currency'], 0, 3 ),
			'total'       => $total,
			'refunded'    => $refunded,
			'items_count' => (int) array_sum( array_map( static fn( $item ) => (float) $item['quantity'], (array) $order['items'] ) ),
			'ordered_at'  => (string) $order['ordered_at'],
			'paid_at'     => $order['paid_at'] ? (string) $order['paid_at'] : null,
			'synced_at'   => current_time( 'mysql', true ),
		);
		if ( is_array( $existing ) ) {
			$wpdb->update(
				$table,
				$row,
				array(
					'source'   => $source,
					'order_id' => $order_id,
				)
			);
		} else {
			$wpdb->insert(
				$table,
				$row + array(
					'source'   => $source,
					'order_id' => $order_id,
				)
			);
		}
		self::write_items( $source, $order_id, (array) $order['items'] );

		$was_paid     = is_array( $existing ) && (bool) $existing['paid'];
		$was_refunded = is_array( $existing ) ? (float) $existing['refunded'] : 0.0;
		$meta         = array(
			'order_id' => $order_id,
			'source'   => $source,
			'total'    => $total,
			'currency' => $row['currency'],
		);
		$when         = $live ? current_time( 'mysql', true ) : (string) ( $row['paid_at'] ?? $row['ordered_at'] );
		if ( $paid && ! $was_paid ) {
			Repo_Activities::add(
				'contact',
				$contact_id,
				'order_placed',
				array(
					'subject'     => $row['number'],
					'meta'        => $meta + array( 'items' => $row['items_count'] ),
					'user_id'     => null,
					'occurred_at' => $when,
				)
			);
			self::make_customer( $contact_id, $source );
			// An invoice paid online is money for work already sold, never a new won deal.
			if ( $live && self::is_local( $source ) && Settings::get( 'woo_deals' ) && empty( $order['invoice'] ) && ! ( is_array( $existing ) && $existing['deal_id'] ) ) {
				self::create_deal( $source, $order_id, $contact_id, $row );
			}
			// Saved carts are WooCommerce's only.
			if ( 'woocommerce' === $source ) {
				Carts::order_paid( $email, $order_id );
			}
		}
		if ( $refunded > $was_refunded + 0.004 ) {
			Repo_Activities::add(
				'contact',
				$contact_id,
				'order_refunded',
				array(
					'subject'     => $row['number'],
					'meta'        => array_merge( $meta, array( 'amount' => round( $refunded - $was_refunded, 2 ) ) ),
					'user_id'     => null,
					'occurred_at' => $when,
				)
			);
		}
		if ( $was_paid && ! $paid && in_array( $row['status'], array( 'cancelled', 'failed', 'trash' ), true ) ) {
			Repo_Activities::add(
				'contact',
				$contact_id,
				'order_cancelled',
				array(
					'subject' => $row['number'],
					'meta'    => $meta,
					'user_id' => null,
				)
			);
		}

		self::recompute_contact( $contact_id );
		if ( is_array( $existing ) && (int) $existing['contact_id'] && (int) $existing['contact_id'] !== $contact_id ) {
			self::recompute_contact( (int) $existing['contact_id'] );
		}
		if ( $live ) {
			/**
			 * Fires after a store order is recorded as it happens (not while importing past
			 * orders).
			 *
			 * @param int                       $contact_id Contact.
			 * @param array<string, mixed>      $order      The order, as given to record().
			 * @param array<string, mixed>|null $existing   The order's row before, or null when new.
			 */
			do_action( 'stedica_crm_order_recorded', $contact_id, $order, is_array( $existing ) ? $existing : null );
		}
		return $contact_id;
	}

	/**
	 * Forgets an order the store deleted.
	 *
	 * @param int    $order_id Store order id.
	 * @param string $source   Store: woocommerce or edd.
	 */
	public static function delete_order( int $order_id, string $source = 'woocommerce' ): void {
		global $wpdb;
		$where      = array(
			'source'   => self::source( $source ),
			'order_id' => $order_id,
		);
		$contact_id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT contact_id FROM %i WHERE source = %s AND order_id = %d', Schema::table( 'orders' ), $where['source'], $order_id ) );
		$wpdb->delete( Schema::table( 'orders' ), $where, array( '%s', '%d' ) );
		$wpdb->delete( Schema::table( 'order_items' ), $where, array( '%s', '%d' ) );
		if ( $contact_id > 0 ) {
			self::recompute_contact( $contact_id );
		}
	}

	/**
	 * A known store key, woocommerce when empty or unknown.
	 *
	 * @param mixed $source Store key.
	 */
	public static function source( $source ): string {
		$source = is_string( $source ) ? $source : '';
		return in_array( $source, self::sources(), true ) ? $source : 'woocommerce';
	}

	/**
	 * The stores an order can come from: this site's WooCommerce and Easy Digital Downloads,
	 * and the outside stores an extension adds with `stedica_crm_order_sources` (such as
	 * another site connected to this CRM).
	 *
	 * @return list<string>
	 */
	public static function sources(): array {
		$sources = self::local_sources();
		/**
		 * Filters the outside stores orders can come from. Keys are 1 to 20 characters of
		 * a-z, 0-9, `:`, `_` and `-`. Their orders count for lifetime value, RFM and the order
		 * triggers, but never make deals, saved carts or category matches, which belong to this
		 * site's own store.
		 *
		 * @since 1.19.0
		 * @param array<mixed> $extra Store keys (strings; anything else is ignored).
		 */
		foreach ( (array) apply_filters( 'stedica_crm_order_sources', array() ) as $key ) {
			if ( is_string( $key ) && 1 === preg_match( '/^[a-z0-9:_-]{1,20}$/', $key ) && ! in_array( $key, $sources, true ) ) {
				$sources[] = $key;
			}
		}
		return $sources;
	}

	/**
	 * The stores on this site itself.
	 *
	 * @since 1.19.0
	 * @return list<string>
	 */
	public static function local_sources(): array {
		return array( 'woocommerce', 'edd' );
	}

	/**
	 * Whether orders reach this CRM at all: from this site's WooCommerce or Easy Digital
	 * Downloads, or from an outside store.
	 *
	 * @since 1.19.0
	 */
	public static function expected(): bool {
		return Woo::active() || Integrations::enabled( 'edd' ) || count( self::sources() ) > count( self::local_sources() );
	}

	/**
	 * Whether a store key is one on this site itself.
	 *
	 * @since 1.19.0
	 * @param string $source Store key.
	 */
	public static function is_local( string $source ): bool {
		return in_array( $source, self::local_sources(), true );
	}

	/**
	 * Recalculates a contact's order totals and RFM from the mirrored orders.
	 *
	 * @param int $contact_id Contact.
	 */
	public static function recompute_contact( int $contact_id ): void {
		global $wpdb;
		$totals = $wpdb->get_row( $wpdb->prepare( 'SELECT COUNT(*) AS n, COALESCE(SUM(total - refunded), 0) AS spent, MIN(ordered_at) AS first_at, MAX(ordered_at) AS last_at FROM %i WHERE contact_id = %d AND paid = 1', Schema::table( 'orders' ), $contact_id ), ARRAY_A );
		$count  = (int) ( $totals['n'] ?? 0 );
		$spent  = round( max( 0.0, (float) ( $totals['spent'] ?? 0 ) ), 2 );
		$rfm    = Rfm::score( $count > 0 ? (string) $totals['last_at'] : null, $count, $spent );
		$wpdb->update(
			Schema::table( 'contacts' ),
			array(
				'orders_count'   => $count,
				'total_spent'    => $spent,
				'first_order_at' => $count > 0 ? $totals['first_at'] : null,
				'last_order_at'  => $count > 0 ? $totals['last_at'] : null,
				'rfm'            => $rfm['rfm'],
				'rfm_segment'    => $rfm['segment'],
			),
			array( 'id' => $contact_id )
		);
		wp_cache_set_last_changed( 'stedica_crm_contacts' );
	}

	/**
	 * A contact's orders, newest first, with totals.
	 *
	 * @param int $contact_id Contact.
	 * @return array<string, mixed>
	 */
	public static function for_contact( int $contact_id ): array {
		global $wpdb;
		$rows    = $wpdb->get_results( $wpdb->prepare( 'SELECT source, order_id, number, status, paid, currency, total, refunded, items_count, deal_id, ordered_at FROM %i WHERE contact_id = %d ORDER BY ordered_at DESC, id DESC LIMIT 50', Schema::table( 'orders' ), $contact_id ), ARRAY_A );
		$contact = $wpdb->get_row( $wpdb->prepare( 'SELECT orders_count, total_spent, first_order_at, last_order_at, rfm, rfm_segment FROM %i WHERE id = %d', Schema::table( 'contacts' ), $contact_id ), ARRAY_A );
		$count   = (int) ( $contact['orders_count'] ?? 0 );
		$spent   = (float) ( $contact['total_spent'] ?? 0 );
		return array(
			'orders_count'   => $count,
			'total_spent'    => $spent,
			'average'        => $count > 0 ? round( $spent / $count, 2 ) : 0.0,
			'first_order_at' => $contact['first_order_at'] ?? null,
			'last_order_at'  => $contact['last_order_at'] ?? null,
			'rfm'            => (string) ( $contact['rfm'] ?? '' ),
			'rfm_segment'    => (string) ( $contact['rfm_segment'] ?? '' ),
			'orders'         => array_map(
				static fn( $row ) => array(
					'source'      => (string) $row['source'],
					'order_id'    => (int) $row['order_id'],
					'number'      => (string) $row['number'],
					'status'      => (string) $row['status'],
					'paid'        => (bool) $row['paid'],
					'currency'    => (string) $row['currency'],
					'total'       => (float) $row['total'],
					'refunded'    => (float) $row['refunded'],
					'items_count' => (int) $row['items_count'],
					'deal_id'     => null === $row['deal_id'] ? null : (int) $row['deal_id'],
					'ordered_at'  => (string) $row['ordered_at'],
				),
				(array) $rows
			),
		);
	}

	/**
	 * Totals for the Store screen, over the orders of the contacts in a scope.
	 *
	 * @param array{0: string, 1: list<int|string>} $scope Scope::where() on the contacts table.
	 * @return array{customers: int, orders: int, revenue: float}
	 */
	public static function totals( array $scope = array( '', array() ) ): array {
		global $wpdb;
		list( $scope_sql, $scope_params ) = $scope;
		$sql                              = 'SELECT COUNT(DISTINCT contact_id) AS customers, COUNT(*) AS orders, COALESCE(SUM(total - refunded), 0) AS revenue FROM %i WHERE paid = 1';
		$params                           = array( Schema::table( 'orders' ) );
		if ( '' !== $scope_sql ) {
			$sql   .= ' AND contact_id IN (SELECT id FROM %i WHERE 1 = 1' . $scope_sql . ')';
			$params = array_merge( $params, array( Schema::table( 'contacts' ) ), $scope_params );
		}
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql holds placeholders only.
		$row = $wpdb->get_row( $wpdb->prepare( $sql, $params ), ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		return array(
			'customers' => (int) ( $row['customers'] ?? 0 ),
			'orders'    => (int) ( $row['orders'] ?? 0 ),
			'revenue'   => round( (float) ( $row['revenue'] ?? 0 ), 2 ),
		);
	}

	/**
	 * Deletes a contact's mirrored orders (the contact was deleted or erased). The store's own
	 * orders are untouched: WooCommerce's privacy eraser handles those.
	 *
	 * @param int $contact_id Contact.
	 */
	public static function forget_contact( int $contact_id ): void {
		global $wpdb;
		$orders = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT source, order_id FROM %i WHERE contact_id = %d', Schema::table( 'orders' ), $contact_id ), ARRAY_A );
		foreach ( $orders as $order ) {
			$wpdb->delete(
				Schema::table( 'order_items' ),
				array(
					'source'   => (string) $order['source'],
					'order_id' => (int) $order['order_id'],
				),
				array( '%s', '%d' )
			);
		}
		$wpdb->delete( Schema::table( 'orders' ), array( 'contact_id' => $contact_id ), array( '%d' ) );
	}

	/**
	 * Moves a merged contact's orders to the surviving contact.
	 *
	 * @param int $from Merged contact.
	 * @param int $to   Surviving contact.
	 */
	public static function merge_contact( int $from, int $to ): void {
		global $wpdb;
		$wpdb->update( Schema::table( 'orders' ), array( 'contact_id' => $to ), array( 'contact_id' => $from ), array( '%d' ), array( '%d' ) );
		self::recompute_contact( $to );
	}

	/**
	 * The contact for an order's email: found, or created; empty fields filled.
	 *
	 * @param array<string, mixed> $order      Order.
	 * @param string               $email      Billing email.
	 * @param string               $source_key Store, the timeline's source for a new contact.
	 */
	private static function contact_for( array $order, string $email, string $source_key ): ?int {
		global $wpdb;
		$everything = Scope::everything();
		$id         = Repo_Contacts::id_by_email( $email );
		$fields     = array(
			'first_name' => mb_substr( sanitize_text_field( (string) ( $order['first_name'] ?? '' ) ), 0, 100 ),
			'last_name'  => mb_substr( sanitize_text_field( (string) ( $order['last_name'] ?? '' ) ), 0, 100 ),
			'phone'      => mb_substr( sanitize_text_field( (string) ( $order['phone'] ?? '' ) ), 0, 50 ),
		);
		$company    = mb_substr( sanitize_text_field( (string) ( $order['company'] ?? '' ) ), 0, 190 );
		$source     = Timeline::source();
		Timeline::set_source( $source_key );
		if ( null === $id ) {
			$data = array_filter( $fields ) + array( 'email' => $email );
			if ( '' !== $company ) {
				$data['company_id'] = self::company_id( $company );
			}
			$created = Repo_Contacts::create( $data, $everything );
			Timeline::set_source( $source );
			if ( is_wp_error( $created ) ) {
				return null;
			}
			$id = (int) $created['id'];
		} else {
			$contact = Repo_Contacts::find( $id, $everything );
			$fill    = array();
			foreach ( $fields as $key => $value ) {
				if ( '' !== $value && '' === (string) ( $contact[ $key ] ?? '' ) ) {
					$fill[ $key ] = $value;
				}
			}
			if ( '' !== $company && empty( $contact['company_id'] ) ) {
				$fill['company_id'] = self::company_id( $company );
			}
			if ( $fill && null !== $contact ) {
				Repo_Contacts::update( $id, $fill, (int) $contact['version'], $everything );
			}
			Timeline::set_source( $source );
		}
		$user_id = (int) ( $order['user_id'] ?? 0 );
		if ( $user_id > 0 ) {
			// Only when the order's email is the account's own: any address can be typed at checkout.
			Repo_Contacts::link_account( $user_id, $email );
		}
		return $id;
	}

	/**
	 * A company by name, created when new.
	 *
	 * @param string $name Company name.
	 */
	private static function company_id( string $name ): ?int {
		$id = Repo_Companies::id_by_name( $name );
		if ( null !== $id ) {
			return $id;
		}
		$created = Repo_Companies::create( array( 'name' => $name ), Scope::everything() );
		return is_wp_error( $created ) ? null : (int) $created['id'];
	}

	/**
	 * Moves a buyer to the customer stage, if the site wants it and they are earlier in the
	 * lifecycle.
	 *
	 * @param int    $contact_id Contact.
	 * @param string $source_key Store, the timeline's source for the change.
	 */
	private static function make_customer( int $contact_id, string $source_key ): void {
		$keys = Lifecycle::keys();
		if ( ! Settings::get( 'woo_customer_stage' ) || ! in_array( 'customer', $keys, true ) ) {
			return;
		}
		$contact = Repo_Contacts::find( $contact_id, Scope::everything() );
		$order   = array_flip( $keys );
		if ( null === $contact || ! isset( $order[ $contact['lifecycle_stage'] ] ) || $order[ $contact['lifecycle_stage'] ] >= $order['customer'] || 'other' === $contact['lifecycle_stage'] ) {
			return;
		}
		$source = Timeline::source();
		Timeline::set_source( $source_key );
		Repo_Contacts::update( $contact_id, array( 'lifecycle_stage' => 'customer' ), (int) $contact['version'], Scope::everything() );
		Timeline::set_source( $source );
	}

	/**
	 * Records a paid order as a won deal, when the site asked for it.
	 *
	 * @param string               $source     Store.
	 * @param int                  $order_id   Store order id.
	 * @param int                  $contact_id Contact.
	 * @param array<string, mixed> $row        Order row.
	 */
	private static function create_deal( string $source, int $order_id, int $contact_id, array $row ): void {
		global $wpdb;
		$pipeline_id = (int) Settings::get( 'woo_deal_pipeline' );
		$ids         = array_map( 'intval', array_column( Pipelines::all(), 'id' ) );
		if ( ! in_array( $pipeline_id, $ids, true ) ) {
			$pipeline_id = $ids[0] ?? 0;
		}
		if ( $pipeline_id <= 0 ) {
			return;
		}
		$contact = Repo_Contacts::find( $contact_id, Scope::everything() );
		$deal    = Repo_Deals::create(
			array(
				/* translators: %s: order number. */
				'name'        => sprintf( __( 'Order #%s', 'stedica-crm' ), $row['number'] ),
				'value'       => max( 0.0, (float) $row['total'] ),
				'pipeline_id' => $pipeline_id,
				'stage_id'    => Pipelines::first_stage( $pipeline_id ),
				'outcome'     => 'won',
				'owner_id'    => $contact['owner_id'] ?? null,
				'contacts'    => array( $contact_id ),
			),
			Scope::everything()
		);
		if ( ! is_wp_error( $deal ) ) {
			$wpdb->update(
				Schema::table( 'orders' ),
				array( 'deal_id' => (int) $deal['id'] ),
				array(
					'source'   => $source,
					'order_id' => $order_id,
				)
			);
		}
	}

	/**
	 * Replaces an order's items.
	 *
	 * @param string                     $source   Store.
	 * @param int                        $order_id Store order id.
	 * @param list<array<string, mixed>> $items    Items.
	 */
	private static function write_items( string $source, int $order_id, array $items ): void {
		global $wpdb;
		$table = Schema::table( 'order_items' );
		$wpdb->delete(
			$table,
			array(
				'source'   => $source,
				'order_id' => $order_id,
			),
			array( '%s', '%d' )
		);
		foreach ( array_slice( $items, 0, 200 ) as $item ) {
			$wpdb->insert(
				$table,
				array(
					'source'       => $source,
					'order_id'     => $order_id,
					'product_id'   => (int) ( $item['product_id'] ?? 0 ),
					'variation_id' => (int) ( $item['variation_id'] ?? 0 ),
					'name'         => mb_substr( sanitize_text_field( (string) ( $item['name'] ?? '' ) ), 0, 190 ),
					'quantity'     => round( (float) ( $item['quantity'] ?? 0 ), 2 ),
					'total'        => round( (float) ( $item['total'] ?? 0 ), 2 ),
				),
				array( '%s', '%d', '%d', '%d', '%s', '%f', '%f' )
			);
		}
	}
}
// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
