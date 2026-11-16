<?php
/**
 * Abandoned-cart recovery emails.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Email;

use Stedica\CRM\Commerce\Woo;
use Stedica\CRM\Core\Settings;
use Stedica\CRM\DB\Repo_Campaigns;
use Stedica\CRM\DB\Repo_Contacts;
use Stedica\CRM\DB\Schema;
use Stedica\CRM\Privacy\Consent;
use Stedica\CRM\Security\Scope;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own carts and sends tables, read live by the queue.

/**
 * Off until the owner turns it on. Up to three emails, each a campaign row of type
 * `recovery` with its own delay after the cart was abandoned (1 hour and 24 hours on, a third
 * at 72 hours off). Every five minutes the carts that reached a step's delay are queued for
 * it; a cart that was abandoned more than a day before the step was due is left alone, so
 * turning recovery on never emails old carts.
 *
 * The series stops when the cart is bought or closed, when the shopper unsubscribes or
 * withdraws consent, or when the address is suppressed. Carts the shopper chose not to save
 * were never saved, so they never get one.
 */
final class Recovery {

	public const DEFAULT_DELAYS = array(
		1 => 1,
		2 => 24,
		3 => 72,
	);

	/**
	 * Creates the three emails the first time they are needed.
	 *
	 * @return list<array<string, mixed>> The series, in step order.
	 */
	public static function ensure(): array {
		$series = Repo_Campaigns::recovery();
		$have   = array_map( static fn( $email ) => (int) $email['settings']['step'], $series );
		$added  = false;
		foreach ( self::DEFAULT_DELAYS as $step => $hours ) {
			if ( in_array( $step, $have, true ) ) {
				continue;
			}
			$starter = Starters::recovery( $step );
			Repo_Campaigns::create(
				array(
					'type'      => 'recovery',
					'name'      => $starter['name'],
					'subject'   => $starter['subject'],
					'preheader' => $starter['preheader'],
					'content'   => $starter['content'],
					'design'    => array(),
					'audience'  => array(),
					'settings'  => array(
						'step'        => $step,
						'delay_hours' => $hours,
						'enabled'     => 3 !== $step,
					),
					'owner_id'  => null,
				),
				Scope::everything()
			);
			$added = true;
		}
		return $added ? Repo_Campaigns::recovery() : $series;
	}

	/**
	 * Whether recovery emails may go out at all.
	 */
	public static function on(): bool {
		return Settings::get( 'carts_recovery' ) && Settings::get( 'carts_enabled' ) && Woo::active();
	}

	/**
	 * Queues the carts that reached a step's delay.
	 *
	 * @return int Rows queued.
	 */
	public static function tick(): int {
		global $wpdb;
		if ( ! self::on() ) {
			return 0;
		}
		$queued = 0;
		foreach ( Repo_Campaigns::recovery() as $email ) {
			if ( empty( $email['settings']['enabled'] ) ) {
				continue;
			}
			$delay = (int) $email['settings']['delay_hours'] * HOUR_IN_SECONDS;
			$due   = gmdate( 'Y-m-d H:i:s', time() - $delay );
			$since = gmdate( 'Y-m-d H:i:s', time() - $delay - DAY_IN_SECONDS );
			$carts = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT c.id, c.contact_id, c.email FROM %i AS c LEFT JOIN %i AS s ON s.cart_id = c.id AND s.campaign_id = %d WHERE c.status = 'abandoned' AND c.email <> '' AND c.abandoned_at <= %s AND c.abandoned_at > %s AND s.id IS NULL ORDER BY c.id ASC LIMIT 200",
					Schema::table( 'carts' ),
					Schema::table( 'sends' ),
					(int) $email['id'],
					$due,
					$since
				),
				ARRAY_A
			);
			$rows  = array();
			foreach ( (array) $carts as $cart ) {
				$rows[] = array(
					'idem'        => 'r' . (int) $cart['id'] . ':' . (int) $email['id'],
					'kind'        => 'recovery',
					'campaign_id' => (int) $email['id'],
					'contact_id'  => null === $cart['contact_id'] ? null : (int) $cart['contact_id'],
					'cart_id'     => (int) $cart['id'],
					'email'       => (string) $cart['email'],
				);
			}
			$queued += Sends::queue( $rows );
		}
		if ( $queued > 0 ) {
			Queue::kick();
		}
		return $queued;
	}

	/**
	 * Sends one claimed recovery email, or records why not.
	 *
	 * @param array<string, mixed> $row Claimed send.
	 * @return bool Whether it was sent.
	 */
	public static function deliver( array $row ): bool {
		$email_id = (int) $row['campaign_id'];
		$email    = Repo_Campaigns::find( $email_id, Scope::everything() );
		$cart     = self::cart( (int) $row['cart_id'] );
		$reason   = null;
		if ( ! self::on() ) {
			$reason = 'recovery_off';
		} elseif ( null === $email || empty( $email['settings']['enabled'] ) ) {
			$reason = 'step_off';
		} elseif ( null === $cart || 'abandoned' !== $cart['status'] ) {
			$reason = 'cart_closed';
		}
		$contact = empty( $row['contact_id'] ) ? null : Repo_Contacts::find( (int) $row['contact_id'], Scope::everything() );
		$address = null !== $contact && ! empty( $contact['email'] ) ? (string) $contact['email'] : (string) $row['email'];
		if ( null === $reason ) {
			$suppressed = Suppressions::find( $address );
			if ( null !== $suppressed ) {
				$reason = 'suppressed_' . $suppressed['reason'];
			} elseif ( null !== $contact ) {
				$state = Consent::state( (int) $contact['id'] );
				if ( in_array( 'objected', array_column( $state, 'status' ), true ) ) {
					$reason = 'objected';
				} elseif ( 'withdrawn' === ( $state['email']['status'] ?? '' ) ) {
					$reason = 'withdrawn';
				}
			}
		}
		if ( null !== $reason ) {
			Sends::not_sent( (int) $row['id'], 'skipped', $reason );
			Repo_Campaigns::bump( $email_id, array( 'skipped' => 1 ) );
			return false;
		}
		$message = Queue::compose( $email, $row, $contact, self::values( $row ), $cart );
		return Queue::finish( $row, $message, $email_id );
	}

	/**
	 * Merge values for a recovery email: the total and the restore link.
	 *
	 * @param array<string, mixed> $send Send row.
	 * @return array<string, string>
	 */
	public static function values( array $send ): array {
		$cart = self::cart( (int) $send['cart_id'] );
		if ( null === $cart ) {
			return array();
		}
		return array(
			'cart_total' => Renderer::money( (float) $cart['total'], (string) $cart['currency'] ),
			'cart_url'   => Public_Pages::url( 'r', array( 's' => (int) $send['id'] ) ),
		);
	}

	/**
	 * Fills the shopper's cart again from the saved one and returns the checkout address.
	 *
	 * @param array<string, mixed> $send Send row.
	 * @return string Checkout address, or empty when the store is gone.
	 */
	public static function restore( array $send ): string {
		if ( ! Woo::active() || ! function_exists( 'wc_load_cart' ) || ! function_exists( 'wc_get_checkout_url' ) ) {
			return '';
		}
		$cart = self::cart( (int) $send['cart_id'] );
		if ( null === $cart ) {
			return '';
		}
		if ( 'abandoned' === $cart['status'] ) {
			wc_load_cart();
			if ( WC()->cart ) {
				WC()->cart->empty_cart();
				foreach ( (array) $cart['items'] as $item ) {
					$product_id = (int) ( $item['product_id'] ?? 0 );
					if ( $product_id > 0 ) {
						WC()->cart->add_to_cart( $product_id, max( 1, (int) round( (float) ( $item['quantity'] ?? 1 ) ) ), (int) ( $item['variation_id'] ?? 0 ) );
					}
				}
			}
		}
		if ( ! Settings::get( 'email_track_clicks' ) ) {
			Events::clicked( $send, -1, (string) wc_get_checkout_url() );
		}
		return (string) wc_get_checkout_url();
	}

	/**
	 * A cart closed (bought, recovered or lost): its queued emails never go.
	 *
	 * @param int $cart_id Cart.
	 */
	public static function cart_closed( int $cart_id ): void {
		Sends::skip_queued( 'cart_id', $cart_id, 'cart_closed' );
	}

	/**
	 * Figures for the Store screen.
	 *
	 * @param int $days Period.
	 * @return array{sent: int, clicked: int, recovered: int, revenue: float}
	 */
	public static function stats( int $days ): array {
		global $wpdb;
		$since = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		// Every recovery email has a cart, so the cart index finds them among all the others.
		$sends = $wpdb->get_row( $wpdb->prepare( "SELECT SUM(status = 'sent') AS sent, SUM(clicks > 0) AS clicked FROM %i WHERE cart_id IS NOT NULL AND kind = 'recovery' AND queued_at >= %s", Schema::table( 'sends' ), $since ), ARRAY_A );
		// The carts recovered in the period, then their emails by cart, filtered here. Asked in
		// one query, or with the status in the query, MySQL reads every sent email through the
		// status index instead. Batches stay under 200 so MySQL looks each cart up rather than
		// guessing from statistics.
		$carts     = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, total, closed_at FROM %i WHERE status = 'recovered' AND closed_at >= %s", Schema::table( 'carts' ), $since ), ARRAY_A );
		$recovered = 0;
		$revenue   = 0.0;
		foreach ( array_chunk( $carts, 100 ) as $chunk ) {
			$closed = array_column( $chunk, 'closed_at', 'id' );
			$ids    = array_map( 'intval', array_keys( $closed ) );
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- The placeholders are a list of %d.
			$emails = (array) $wpdb->get_results(
				$wpdb->prepare(
					'SELECT cart_id, kind, status, sent_at FROM %i WHERE cart_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')',
					array_merge( array( Schema::table( 'sends' ) ), $ids )
				),
				ARRAY_A
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$won = array();
			foreach ( $emails as $email ) {
				$cart = (int) $email['cart_id'];
				if ( 'recovery' === $email['kind'] && 'sent' === $email['status'] && null !== $email['sent_at'] && (string) $email['sent_at'] <= (string) ( $closed[ $cart ] ?? '' ) ) {
					$won[ $cart ] = true;
				}
			}
			foreach ( $chunk as $cart ) {
				if ( isset( $won[ (int) $cart['id'] ] ) ) {
					++$recovered;
					$revenue += (float) $cart['total'];
				}
			}
		}
		return array(
			'sent'      => (int) ( $sends['sent'] ?? 0 ),
			'clicked'   => (int) ( $sends['clicked'] ?? 0 ),
			'recovered' => $recovered,
			'revenue'   => round( $revenue, 2 ),
		);
	}

	/**
	 * A saved cart.
	 *
	 * @param int $id Cart.
	 * @return array<string, mixed>|null
	 */
	private static function cart( int $id ): ?array {
		global $wpdb;
		if ( $id <= 0 ) {
			return null;
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', Schema::table( 'carts' ), $id ), ARRAY_A );
		if ( ! is_array( $row ) ) {
			return null;
		}
		$items = json_decode( (string) $row['items'], true );
		return array(
			'id'       => (int) $row['id'],
			'status'   => (string) $row['status'],
			'email'    => (string) $row['email'],
			'items'    => is_array( $items ) ? $items : array(),
			'total'    => (float) $row['total'],
			'currency' => (string) $row['currency'],
		);
	}
}
// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
