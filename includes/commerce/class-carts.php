<?php
/**
 * Abandoned-cart capture.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Commerce;

use Stedica\CRM\Core\Settings;
use Stedica\CRM\DB\Repo_Activities;
use Stedica\CRM\DB\Repo_Contacts;
use Stedica\CRM\DB\Schema;
use Stedica\CRM\DB\Timeline;
use Stedica\CRM\Privacy\Consent;
use Stedica\CRM\Security\Scope;
use Stedica\CRM\Tracking\Tracking;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own carts table, written as shoppers check out and read live.

/**
 * A cart is saved once the shopper's email is known at checkout, and kept current as the cart
 * changes. Each cart moves through:
 *
 * - **active**: being filled;
 * - **abandoned** (recoverable): no change for the abandonment window (60 minutes by
 *   default, so a shopper fetching their card is not counted);
 * - **recovered**: an order followed an abandonment, in the same session or later by email;
 * - **converted**: an order followed without an abandonment;
 * - **lost**: still abandoned after the lost period (7 days by default).
 *
 * Consent at checkout: in "ask" mode a box under the email field must be ticked before
 * anything is saved; in "notice" mode a line explains the cart is saved, with a link to stop
 * it. The default asks in the EU, the EEA, Switzerland, the UK and unknown countries, and
 * explains elsewhere. Recovery emails (Email\Recovery) are a separate step with their own
 * checks.
 *
 * Writes are single-row updates or inserts, never transactions, so busy checkouts cannot
 * deadlock on this table.
 */
final class Carts {

	public const CRON = 'stedica_crm_carts_check';

	public const OPT_OUT = 'scrm_cart_optout';

	private const SESSION_EMAIL = 'stedica_crm_cart_email';

	private const SESSION_CONSENT = 'stedica_crm_cart_consent';

	private static bool $saving = false;

	/**
	 * Hooks the checkout, the cart and the periodic check.
	 */
	public static function register(): void {
		// phpcs:disable WordPress.WP.CronInterval.CronSchedulesInterval -- 15 minutes, for the abandonment window.
		add_filter( 'cron_schedules', array( self::class, 'schedules' ) );
		// phpcs:enable WordPress.WP.CronInterval.CronSchedulesInterval
		add_action( self::CRON, array( self::class, 'check' ) );
		if ( ! Woo::active() || ! Settings::get( 'carts_enabled' ) ) {
			return;
		}
		add_action( 'init', array( self::class, 'schedule' ), 20 );
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue' ) );
		add_action( 'woocommerce_cart_updated', array( self::class, 'cart_updated' ) );
		add_action( 'woocommerce_checkout_order_created', array( self::class, 'checkout_order' ) );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( self::class, 'checkout_order' ) );
	}

	/**
	 * Adds a 15-minute cron schedule.
	 *
	 * @param array<string, array<string, mixed>> $schedules Schedules.
	 * @return array<string, array<string, mixed>>
	 */
	public static function schedules( $schedules ): array {
		$schedules                      = (array) $schedules;
		$schedules['stedica_crm_15min'] = array(
			'interval' => 15 * MINUTE_IN_SECONDS,
			'display'  => did_action( 'init' ) ? __( 'Every 15 minutes', 'stedica-crm' ) : 'Every 15 minutes',
		);
		return $schedules;
	}

	/**
	 * Schedules the check every 15 minutes. On init, not earlier: scheduling reads every
	 * plugin's cron schedules, and reading translated ones before init logs a notice.
	 */
	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + 15 * MINUTE_IN_SECONDS, 'stedica_crm_15min', self::CRON );
		}
	}

	/**
	 * Removes the scheduled check.
	 */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::CRON );
	}

	/**
	 * Whether this shopper must tick the box before their cart is saved. Global Privacy
	 * Control always means asking, whatever the mode.
	 *
	 * @param bool $gpc Whether the checkout script saw Global Privacy Control.
	 */
	public static function must_ask( bool $gpc = false ): bool {
		$mode = (string) Settings::get( 'carts_consent' );
		if ( 'ask' === $mode || $gpc || Consent::gpc_header() ) {
			return true;
		}
		if ( 'notice' === $mode ) {
			return false;
		}
		return in_array( Tracking::jurisdiction( Tracking::country() ), array( 'eu', 'uk' ), true );
	}

	/**
	 * The words shown at checkout, also stored with each cart as proof.
	 *
	 * @return array{ask: string, notice: string, stop: string, stopped: string}
	 */
	public static function wording(): array {
		$days = (int) Settings::get( 'carts_lost_days' );
		return array(
			/* translators: %d: number of days. */
			'ask'     => sprintf( _n( 'Save my cart and email me a link if I do not finish. It is kept for %d day.', 'Save my cart and email me a link if I do not finish. It is kept for %d days.', $days, 'stedica-crm' ), $days ),
			/* translators: %d: number of days. */
			'notice'  => sprintf( _n( 'We save your cart for %d day so you can come back to it, and may email you a link.', 'We save your cart for %d days so you can come back to it, and may email you a link.', $days, 'stedica-crm' ), $days ),
			'stop'    => __( 'Do not save it', 'stedica-crm' ),
			'stopped' => __( 'Your cart will not be saved.', 'stedica-crm' ),
		);
	}

	/**
	 * Loads the checkout script on the checkout page only.
	 */
	public static function enqueue(): void {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || ( function_exists( 'is_order_received_page' ) && is_order_received_page() ) || isset( $_COOKIE[ self::OPT_OUT ] ) ) {
			return;
		}
		wp_enqueue_script( 'stedica-crm-cart', STEDICA_CRM_URL . 'assets/js/cart.js', array(), STEDICA_CRM_VERSION, array( 'in_footer' => true ) );
		wp_add_inline_script(
			'stedica-crm-cart',
			'window.stedicaCRMCart = ' . wp_json_encode(
				array(
					'capture' => rest_url( 'stedica-crm/v1/cart/capture' ),
					'forget'  => rest_url( 'stedica-crm/v1/cart/forget' ),
					'nonce'   => wp_create_nonce( 'wp_rest' ),
					'token'   => self::token(),
					'ask'     => self::must_ask(),
					'saved'   => WC()->session && '' !== (string) WC()->session->get( self::SESSION_EMAIL ),
					'text'    => self::wording(),
				),
				JSON_HEX_TAG | JSON_HEX_AMP
			) . ';',
			'before'
		);
		wp_enqueue_style( 'stedica-crm-form' );
	}

	/**
	 * A token tied to this shopper's WooCommerce session, which the checkout script sends
	 * back. A guest's REST nonce is the same for every guest, so it cannot tell another
	 * site's forged request from the shopper's own; this can.
	 */
	public static function token(): string {
		$key = self::session_key();
		return '' === $key ? '' : wp_hash( 'stedica-crm-cart|' . $key, 'nonce' );
	}

	/**
	 * Whether a request carries this shopper's token.
	 *
	 * @param string $token Token from the request.
	 */
	public static function verify( string $token ): bool {
		if ( ! Woo::active() ) {
			return false;
		}
		if ( function_exists( 'wc_load_cart' ) ) {
			wc_load_cart();
		}
		$expected = self::token();
		return '' !== $expected && hash_equals( $expected, $token );
	}

	/**
	 * Saves the shopper's cart under their email (from the checkout script).
	 *
	 * @param string $email   Email typed at checkout.
	 * @param bool   $consent Whether the box was ticked.
	 * @param bool   $gpc     Whether the browser sent Global Privacy Control.
	 * @return string saved, or why not: disabled, opted_out, invalid, no_consent, empty.
	 */
	public static function capture( string $email, bool $consent, bool $gpc = false ): string {
		if ( ! Woo::active() || ! Settings::get( 'carts_enabled' ) ) {
			return 'disabled';
		}
		if ( isset( $_COOKIE[ self::OPT_OUT ] ) ) {
			return 'opted_out';
		}
		$email = strtolower( trim( $email ) );
		if ( ! is_email( $email ) ) {
			return 'invalid';
		}
		$ask = self::must_ask( $gpc );
		if ( $ask && ! $consent ) {
			self::forget_session_cart();
			return 'no_consent';
		}
		if ( function_exists( 'wc_load_cart' ) ) {
			wc_load_cart();
		}
		if ( ! WC()->session || ! WC()->cart || WC()->cart->is_empty() ) {
			return 'empty';
		}
		WC()->session->set( self::SESSION_EMAIL, $email );
		WC()->session->set( self::SESSION_CONSENT, $ask ? 'asked' : 'notice' );
		self::save_session_cart();
		return 'saved';
	}

	/**
	 * The cart changed: keep a saved cart current at the end of the request.
	 */
	public static function cart_updated(): void {
		if ( ! self::$saving && WC()->session && WC()->session->get( self::SESSION_EMAIL ) ) {
			self::$saving = true;
			add_action( 'shutdown', array( self::class, 'save_session_cart' ), 4 );
		}
	}

	/**
	 * Writes the session's cart, or removes it if the cart is now empty.
	 */
	public static function save_session_cart(): void {
		global $wpdb;
		if ( ! WC()->session || ! WC()->cart ) {
			return;
		}
		$email = (string) WC()->session->get( self::SESSION_EMAIL );
		$key   = self::session_key();
		if ( '' === $email || '' === $key ) {
			return;
		}
		$table = Schema::table( 'carts' );
		if ( WC()->cart->is_empty() ) {
			$wpdb->delete(
				$table,
				array(
					'cart_key' => $key,
					'status'   => 'active',
				)
			);
			return;
		}
		$items = array();
		foreach ( WC()->cart->get_cart() as $line ) {
			$product = $line['data'] ?? null;
			$items[] = array(
				'product_id'   => (int) ( $line['product_id'] ?? 0 ),
				'variation_id' => (int) ( $line['variation_id'] ?? 0 ),
				'name'         => $product instanceof \WC_Product ? (string) $product->get_name() : '',
				'quantity'     => (float) ( $line['quantity'] ?? 0 ),
				'total'        => round( (float) ( $line['line_total'] ?? 0 ), 2 ),
			);
		}
		$consent = (string) WC()->session->get( self::SESSION_CONSENT );
		$wording = self::wording()[ 'asked' === $consent ? 'ask' : 'notice' ];
		$now     = current_time( 'mysql', true );
		$row     = array(
			'email'           => $email,
			'items'           => (string) wp_json_encode( $items ),
			'items_count'     => (int) array_sum( array_column( $items, 'quantity' ) ),
			'total'           => round( (float) WC()->cart->get_total( 'edit' ), 2 ),
			'currency'        => function_exists( 'get_woocommerce_currency' ) ? (string) get_woocommerce_currency() : '',
			'consent'         => 'asked' === $consent ? 'asked' : 'notice',
			'consent_wording' => $wording,
			'status'          => 'active',
			'updated_at'      => $now,
		);
		$updated = $wpdb->update( $table, $row, array( 'cart_key' => $key ) );
		if ( ! $updated ) {
			$exists = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE cart_key = %s', $table, $key ) );
			if ( null === $exists ) {
				$wpdb->insert(
					$table,
					$row + array(
						'cart_key'   => $key,
						'created_at' => $now,
					)
				);
			}
		}
	}

	/**
	 * An order was placed at checkout: close the session's cart.
	 *
	 * @param \WC_Order|mixed $order Order.
	 */
	public static function checkout_order( $order ): void {
		global $wpdb;
		$key = self::session_key();
		if ( '' === $key || ! $order instanceof \WC_Order ) {
			return;
		}
		$cart = $wpdb->get_row( $wpdb->prepare( "SELECT id, abandoned_at, contact_id FROM %i WHERE cart_key = %s AND status IN ('active', 'abandoned')", Schema::table( 'carts' ), $key ), ARRAY_A );
		if ( is_array( $cart ) ) {
			self::close( (int) $cart['id'], $key, null === $cart['abandoned_at'] ? 'converted' : 'recovered', (int) $order->get_id() );
		}
		WC()->session->set( self::SESSION_EMAIL, null );
	}

	/**
	 * A paid order arrived: abandoned carts with the same email count as recovered (the
	 * shopper came back, perhaps on another device).
	 *
	 * @param string $email    Billing email.
	 * @param int    $order_id Store order id.
	 */
	public static function order_paid( string $email, int $order_id ): void {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, cart_key FROM %i WHERE email = %s AND status = 'abandoned'", Schema::table( 'carts' ), strtolower( $email ) ), ARRAY_A );
		foreach ( (array) $rows as $row ) {
			self::close( (int) $row['id'], (string) $row['cart_key'], 'recovered', $order_id );
		}
	}

	/**
	 * Marks carts abandoned or lost, and deletes old ones. Runs every 15 minutes.
	 */
	public static function check(): void {
		global $wpdb;
		$table = Schema::table( 'carts' );
		$now   = current_time( 'mysql', true );
		if ( Settings::get( 'carts_enabled' ) ) {
			$quiet = gmdate( 'Y-m-d H:i:s', time() - (int) Settings::get( 'carts_abandon_minutes' ) * MINUTE_IN_SECONDS );
			$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT id, email, total, currency, items_count FROM %i WHERE status = 'active' AND updated_at < %s ORDER BY id ASC LIMIT 500", $table, $quiet ), ARRAY_A );
			foreach ( (array) $rows as $row ) {
				$wpdb->update(
					$table,
					array(
						'status'       => 'abandoned',
						'abandoned_at' => $now,
					),
					array(
						'id'     => (int) $row['id'],
						'status' => 'active',
					)
				);
				self::abandoned( $row );
			}
			$lost = gmdate( 'Y-m-d H:i:s', time() - (int) Settings::get( 'carts_lost_days' ) * DAY_IN_SECONDS );
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, cart_key FROM %i WHERE status = 'abandoned' AND abandoned_at < %s LIMIT 500", $table, $lost ), ARRAY_A ) as $row ) {
				self::close( (int) $row['id'], (string) $row['cart_key'], 'lost', null );
			}
		}
		$old = gmdate( 'Y-m-d H:i:s', time() - (int) Settings::get( 'carts_retention_days' ) * DAY_IN_SECONDS );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE updated_at < %s', $table, $old ) );
	}

	/**
	 * Stops saving this shopper's cart and deletes what was saved.
	 */
	public static function opt_out(): void {
		self::forget_session_cart();
		Tracking::set_cookie( self::OPT_OUT, '1', time() + YEAR_IN_SECONDS, false );
	}

	/**
	 * Cart figures for a period.
	 *
	 * @param int $days Period.
	 * @return array<string, mixed>
	 */
	public static function stats( int $days ): array {
		global $wpdb;
		$table  = Schema::table( 'carts' );
		$since  = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		$pair   = static fn( $row ) => array(
			'count' => (int) ( $row['n'] ?? 0 ),
			'value' => round( (float) ( $row['v'] ?? 0 ), 2 ),
		);
		$closed = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT status, COUNT(*) AS n, SUM(total) AS v FROM %i WHERE status IN ('recovered', 'converted', 'lost') AND closed_at >= %s GROUP BY status", $table, $since ), ARRAY_A ) as $row ) {
			$closed[ (string) $row['status'] ] = $pair( $row );
		}
		$open = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT status, COUNT(*) AS n, SUM(total) AS v FROM %i WHERE status IN ('active', 'abandoned') GROUP BY status", $table ), ARRAY_A ) as $row ) {
			$open[ (string) $row['status'] ] = $pair( $row );
		}
		$abandoned = $pair( $wpdb->get_row( $wpdb->prepare( 'SELECT COUNT(*) AS n, SUM(total) AS v FROM %i WHERE abandoned_at >= %s', $table, $since ), ARRAY_A ) );
		$none      = $pair( array() );
		$recovered = $closed['recovered'] ?? $none;
		return array(
			'days'        => $days,
			'abandoned'   => $abandoned,
			'recovered'   => $recovered,
			'lost'        => $closed['lost'] ?? $none,
			'converted'   => $closed['converted'] ?? $none,
			'recoverable' => $open['abandoned'] ?? $none,
			'active'      => $open['active'] ?? $none,
			'rate'        => $abandoned['count'] > 0 ? round( $recovered['count'] / $abandoned['count'], 4 ) : 0.0,
		);
	}

	/**
	 * Carts for the Store screen, newest first.
	 *
	 * @param string $status Status, or empty for all.
	 * @param int    $page   Page.
	 * @return array{items: list<array<string, mixed>>, total: int}
	 */
	public static function list( string $status, int $page ): array {
		global $wpdb;
		$table  = Schema::table( 'carts' );
		$offset = max( 0, $page - 1 ) * 25;
		if ( '' === $status ) {
			$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) );
			$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY updated_at DESC, id DESC LIMIT 25 OFFSET %d', $table, $offset ), ARRAY_A );
		} else {
			$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE status = %s', $table, $status ) );
			$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE status = %s ORDER BY updated_at DESC, id DESC LIMIT 25 OFFSET %d', $table, $status, $offset ), ARRAY_A );
		}
		return array(
			'items' => array_map( array( self::class, 'shape' ), (array) $rows ),
			'total' => $total,
		);
	}

	/**
	 * A contact's carts.
	 *
	 * @param int    $contact_id Contact.
	 * @param string $email      Their email, for carts not yet linked.
	 * @return list<array<string, mixed>>
	 */
	public static function for_contact( int $contact_id, string $email ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE contact_id = %d OR (email <> %s AND email = %s) ORDER BY updated_at DESC LIMIT 20', Schema::table( 'carts' ), $contact_id, '', strtolower( $email ) ), ARRAY_A );
		return array_map( array( self::class, 'shape' ), (array) $rows );
	}

	/**
	 * Deletes carts saved under an email (erasure, even without a contact).
	 *
	 * @param string $email Email.
	 */
	public static function forget_email( string $email ): int {
		global $wpdb;
		return (int) $wpdb->delete( Schema::table( 'carts' ), array( 'email' => strtolower( trim( $email ) ) ) );
	}

	/**
	 * Deletes a contact's carts.
	 *
	 * @param int $contact_id Contact.
	 */
	public static function forget_contact( int $contact_id ): void {
		global $wpdb;
		$wpdb->delete( Schema::table( 'carts' ), array( 'contact_id' => $contact_id ), array( '%d' ) );
	}

	/**
	 * Moves a merged contact's carts.
	 *
	 * @param int $from Merged contact.
	 * @param int $to   Surviving contact.
	 */
	public static function merge_contact( int $from, int $to ): void {
		global $wpdb;
		$wpdb->update( Schema::table( 'carts' ), array( 'contact_id' => $to ), array( 'contact_id' => $from ), array( '%d' ), array( '%d' ) );
	}

	/**
	 * A cart row for the screen.
	 *
	 * @param array<string, mixed> $row Row.
	 * @return array<string, mixed>
	 */
	public static function shape( array $row ): array {
		$items = json_decode( (string) $row['items'], true );
		return array(
			'id'           => (int) $row['id'],
			'contact_id'   => null === $row['contact_id'] ? null : (int) $row['contact_id'],
			'email'        => (string) $row['email'],
			'status'       => (string) $row['status'],
			'items'        => is_array( $items ) ? $items : array(),
			'items_count'  => (int) $row['items_count'],
			'total'        => (float) $row['total'],
			'currency'     => (string) $row['currency'],
			'consent'      => (string) $row['consent'],
			'order_id'     => null === $row['order_id'] ? null : (int) $row['order_id'],
			'created_at'   => (string) $row['created_at'],
			'updated_at'   => (string) $row['updated_at'],
			'abandoned_at' => $row['abandoned_at'],
			'closed_at'    => $row['closed_at'],
		);
	}

	/**
	 * A cart was just abandoned: link or add the contact, and note it on their timeline.
	 *
	 * @param array<string, mixed> $row Cart.
	 */
	private static function abandoned( array $row ): void {
		global $wpdb;
		$email      = (string) $row['email'];
		$contact_id = Repo_Contacts::id_by_email( $email );
		if ( null === $contact_id && Settings::get( 'carts_create_contacts' ) ) {
			$source = Timeline::source();
			Timeline::set_source( 'cart' );
			$created = Repo_Contacts::create( array( 'email' => $email ), Scope::everything() );
			Timeline::set_source( $source );
			$contact_id = is_wp_error( $created ) ? null : (int) $created['id'];
		}
		if ( null === $contact_id ) {
			return;
		}
		$wpdb->update( Schema::table( 'carts' ), array( 'contact_id' => $contact_id ), array( 'id' => (int) $row['id'] ) );
		Repo_Activities::add(
			'contact',
			$contact_id,
			'cart_abandoned',
			array(
				'subject' => '',
				'meta'    => array(
					'cart_id'  => (int) $row['id'],
					'total'    => (float) $row['total'],
					'currency' => (string) $row['currency'],
					'items'    => (int) $row['items_count'],
				),
				'user_id' => null,
			)
		);

		/**
		 * Fires after a cart is marked abandoned and linked to a contact.
		 *
		 * @param int $cart_id    Cart.
		 * @param int $contact_id Contact.
		 */
		do_action( 'stedica_crm_cart_abandoned', (int) $row['id'], $contact_id );
	}

	/**
	 * Closes a cart and frees its session key for the next cart.
	 *
	 * @param int      $id       Cart.
	 * @param string   $key      Its key.
	 * @param string   $status   recovered, converted or lost.
	 * @param int|null $order_id Order that closed it.
	 */
	private static function close( int $id, string $key, string $status, ?int $order_id ): void {
		global $wpdb;
		$wpdb->update(
			Schema::table( 'carts' ),
			array(
				'status'    => $status,
				'order_id'  => $order_id,
				'closed_at' => current_time( 'mysql', true ),
				'cart_key'  => substr( $key, 0, 60 ) . '#' . $id,
			),
			array( 'id' => $id )
		);

		/**
		 * Fires after a cart is closed: bought, recovered after an abandonment, or lost.
		 *
		 * @param int    $id     Cart.
		 * @param string $status recovered, converted or lost.
		 */
		do_action( 'stedica_crm_cart_closed', $id, $status );
		if ( 'recovered' === $status ) {
			$contact_id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT contact_id FROM %i WHERE id = %d', Schema::table( 'carts' ), $id ) );
			if ( $contact_id > 0 ) {
				Repo_Activities::add(
					'contact',
					$contact_id,
					'cart_recovered',
					array(
						'meta'    => array(
							'cart_id'  => $id,
							'order_id' => (int) $order_id,
						),
						'user_id' => null,
					)
				);
			}
		}
	}

	/**
	 * Deletes the session's active cart and forgets its email.
	 */
	private static function forget_session_cart(): void {
		global $wpdb;
		if ( function_exists( 'wc_load_cart' ) ) {
			wc_load_cart();
		}
		$key = self::session_key();
		if ( '' !== $key ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE cart_key = %s AND status IN ('active', 'abandoned')", Schema::table( 'carts' ), $key ) );
		}
		if ( WC()->session ) {
			WC()->session->set( self::SESSION_EMAIL, null );
		}
	}

	/**
	 * The WooCommerce session's key, or an empty string.
	 */
	private static function session_key(): string {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return '';
		}
		$id = (string) WC()->session->get_customer_id();
		return '' === $id ? '' : 'wc:' . substr( $id, 0, 60 );
	}
}
// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
