<?php
/**
 * The engagement signals rules can score.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Scoring;

use Stedica\CRM\DB\Schema;
use Stedica\CRM\Integrations\Integrations;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the plugin's own event tables, live, for the contacts being scored.

/**
 * A signal is something a contact did that an engagement rule can give points for. The
 * engine never stores signals itself: it reads them back from where they already live
 * (page views and searches, the timeline, deals), so changing a rule can re-score history
 * exactly, and a simulation can try rules without writing anything.
 *
 * Extensions add signals with the `stedica_crm_scoring_signals` filter. Each needs a key, a
 * label, the kind of value a rule can narrow it by (`param`), and a `collect` callback that
 * returns the contacts' events since a time.
 */
final class Signals {

	/**
	 * Timeline types that count as logged conversations.
	 */
	public const ACTIVITY_TYPES = array( 'call', 'meeting', 'email', 'note' );

	/**
	 * Every signal, keyed by name.
	 *
	 * @return array<string, array{key: string, label: string, param: string, collect?: callable}>
	 */
	public static function all(): array {
		$signals = array(
			'page_view'         => array(
				'label' => __( 'Viewed a page', 'stedica-crm' ),
				'param' => 'page_group',
			),
			'return_visit'      => array(
				'label' => __( 'Came back on another day', 'stedica-crm' ),
				'param' => '',
			),
			'site_search'       => array(
				'label' => __( 'Searched the site', 'stedica-crm' ),
				'param' => 'text',
			),
			'form_submitted'    => array(
				'label' => __( 'Sent a form', 'stedica-crm' ),
				'param' => 'form',
			),
			'list_subscribed'   => array(
				'label' => __( 'Subscribed to a list', 'stedica-crm' ),
				'param' => 'list',
			),
			'list_unsubscribed' => array(
				'label' => __( 'Unsubscribed from a list', 'stedica-crm' ),
				'param' => 'list',
			),
			'tag_added'         => array(
				'label' => __( 'Was tagged', 'stedica-crm' ),
				'param' => 'tag',
			),
			'activity_logged'   => array(
				'label' => __( 'Had a call, meeting, email or note logged', 'stedica-crm' ),
				'param' => 'activity_type',
			),
			'consent_granted'   => array(
				'label' => __( 'Gave consent', 'stedica-crm' ),
				'param' => 'purpose',
			),
			'deal_created'      => array(
				'label' => __( 'Was added to a new deal', 'stedica-crm' ),
				'param' => '',
			),
			'order_placed'      => array(
				'label' => __( 'Placed a paid order', 'stedica-crm' ),
				'param' => 'product',
			),
			'cart_abandoned'    => array(
				'label' => __( 'Abandoned a cart', 'stedica-crm' ),
				'param' => '',
			),
			'email_clicked'     => array(
				'label' => __( 'Clicked a link in an email', 'stedica-crm' ),
				'param' => '',
			),
		) + Integrations::signals();

		/**
		 * Filters the engagement signals. Add one with a `label`, a `param` (page_group, text,
		 * name, form, list, tag, activity_type, purpose or an empty string) and a `collect`
		 * callback: `fn( list<int> $contact_ids, string $since ): list<array>`, returning
		 * events with contact_id, at (UTC, Y-m-d H:i:s), match and detail.
		 *
		 * @param array<string, mixed> $signals Signals by key.
		 */
		$signals = (array) apply_filters( 'stedica_crm_scoring_signals', $signals );
		$clean   = array();
		foreach ( $signals as $key => $signal ) {
			if ( is_array( $signal ) && isset( $signal['label'] ) && 1 === preg_match( '/^[a-z0-9_]{1,60}$/', (string) $key ) ) {
				$clean[ (string) $key ] = array(
					'key'   => (string) $key,
					'label' => (string) $signal['label'],
					'param' => (string) ( $signal['param'] ?? '' ),
				) + ( isset( $signal['collect'] ) && is_callable( $signal['collect'] ) ? array( 'collect' => $signal['collect'] ) : array() );
			}
		}
		return $clean;
	}

	/**
	 * The contacts' events since a time, oldest first, for the signals asked for.
	 *
	 * @param list<int>    $contact_ids Contacts.
	 * @param string       $since       UTC, Y-m-d H:i:s.
	 * @param list<string> $wanted      Signal keys.
	 * @return array<int, list<array{signal: string, at: string, match: string, detail: string}>> Events by contact.
	 */
	public static function events( array $contact_ids, string $since, array $wanted ): array {
		$events = array();
		if ( ! $contact_ids || ! $wanted ) {
			return $events;
		}
		$add = static function ( int $contact_id, string $signal, string $at, string $value, string $detail ) use ( &$events, $wanted ): void {
			if ( in_array( $signal, $wanted, true ) ) {
				$events[ $contact_id ][] = array(
					'signal' => $signal,
					'at'     => $at,
					'match'  => $value,
					'detail' => $detail,
				);
			}
		};

		if ( array_intersect( array( 'page_view', 'return_visit', 'site_search' ), $wanted ) ) {
			self::page_events( $contact_ids, $since, $add );
		}
		$activity_types = array();
		foreach ( array(
			'form_submitted'    => array( 'form_submitted' ),
			'list_subscribed'   => array( 'list_subscribed' ),
			'list_unsubscribed' => array( 'list_unsubscribed' ),
			'tag_added'         => array( 'tag_added' ),
			'activity_logged'   => self::ACTIVITY_TYPES,
			'consent_granted'   => array( 'consent' ),
		) as $signal => $types ) {
			if ( in_array( $signal, $wanted, true ) ) {
				$activity_types = array_merge( $activity_types, $types );
			}
		}
		foreach ( Integrations::EVENTS as $signal => $family ) {
			if ( in_array( $signal, $wanted, true ) ) {
				$activity_types[] = $family;
			}
		}
		if ( $activity_types ) {
			self::activities( $contact_ids, $since, $activity_types, $add );
		}
		if ( in_array( 'deal_created', $wanted, true ) ) {
			self::deals( $contact_ids, $since, $add );
		}
		if ( array_intersect( array( 'order_placed', 'cart_abandoned' ), $wanted ) ) {
			self::commerce( $contact_ids, $since, $add );
		}
		if ( in_array( 'email_clicked', $wanted, true ) ) {
			self::email_clicks( $contact_ids, $since, $add );
		}
		foreach ( self::all() as $key => $signal ) {
			if ( isset( $signal['collect'] ) && in_array( $key, $wanted, true ) ) {
				foreach ( (array) call_user_func( $signal['collect'], $contact_ids, $since ) as $event ) {
					if ( is_array( $event ) && isset( $event['contact_id'], $event['at'] ) ) {
						$add( (int) $event['contact_id'], $key, (string) $event['at'], (string) ( $event['match'] ?? '' ), (string) ( $event['detail'] ?? '' ) );
					}
				}
			}
		}
		foreach ( $events as &$list ) {
			usort( $list, static fn( $a, $b ) => strcmp( $a['at'], $b['at'] ) );
		}
		unset( $list );
		return $events;
	}

	/**
	 * Page views, searches, and visits on a new day.
	 *
	 * @param list<int> $contact_ids Contacts.
	 * @param string    $since       UTC.
	 * @param callable  $add         Collector.
	 */
	private static function page_events( array $contact_ids, string $since, callable $add ): void {
		global $wpdb;
		$placeholders = implode( ',', array_fill( 0, count( $contact_ids ), '%d' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $placeholders is a list of %d.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT contact_id, type, path, page_group, query, created_at FROM %i WHERE contact_id IN ({$placeholders}) AND created_at > %s ORDER BY created_at ASC, id ASC",
				array_merge( array( Schema::table( 'page_events' ) ), $contact_ids, array( $since ) )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$days = array();
		foreach ( (array) $rows as $row ) {
			$contact_id = (int) $row['contact_id'];
			$at         = (string) $row['created_at'];
			if ( 'search' === $row['type'] ) {
				$add( $contact_id, 'site_search', $at, strtolower( (string) $row['query'] ), (string) $row['query'] );
				continue;
			}
			$add( $contact_id, 'page_view', $at, (string) $row['page_group'], (string) $row['path'] );
			$day = substr( $at, 0, 10 );
			if ( ! isset( $days[ $contact_id ] ) ) {
				$days[ $contact_id ] = array( $day => true );
			} elseif ( ! isset( $days[ $contact_id ][ $day ] ) ) {
				$days[ $contact_id ][ $day ] = true;
				$add( $contact_id, 'return_visit', $at, '', $day );
			}
		}
	}

	/**
	 * Timeline entries: forms, lists, tags, logged conversations and consent.
	 *
	 * @param list<int>    $contact_ids Contacts.
	 * @param string       $since       UTC.
	 * @param list<string> $types       Activity types.
	 * @param callable     $add         Collector.
	 */
	private static function activities( array $contact_ids, string $since, array $types, callable $add ): void {
		global $wpdb;
		$types        = array_values( array_unique( $types ) );
		$placeholders = implode( ',', array_fill( 0, count( $contact_ids ), '%d' ) );
		$type_list    = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $placeholders and $type_list are lists of %d and %s.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT object_id, type, subject, meta, occurred_at FROM %i WHERE object_type = 'contact' AND object_id IN ({$placeholders}) AND type IN ({$type_list}) AND occurred_at > %s ORDER BY occurred_at ASC, id ASC",
				array_merge( array( Schema::table( 'activities' ) ), $contact_ids, $types, array( $since ) )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
		foreach ( (array) $rows as $row ) {
			$meta       = json_decode( (string) $row['meta'], true );
			$meta       = is_array( $meta ) ? $meta : array();
			$contact_id = (int) $row['object_id'];
			$at         = (string) $row['occurred_at'];
			$subject    = (string) $row['subject'];
			switch ( $row['type'] ) {
				case 'form_submitted':
					$add( $contact_id, 'form_submitted', $at, (string) ( $meta['form_id'] ?? '' ), $subject );
					break;
				case 'list_subscribed':
				case 'list_unsubscribed':
					$add( $contact_id, (string) $row['type'], $at, (string) ( $meta['list_id'] ?? '' ), $subject );
					break;
				case 'tag_added':
					$add( $contact_id, 'tag_added', $at, (string) ( $meta['tag_id'] ?? '' ), $subject );
					break;
				case 'consent':
					if ( 'granted' === ( $meta['status'] ?? '' ) ) {
						$add( $contact_id, 'consent_granted', $at, (string) ( $meta['purpose'] ?? '' ), (string) ( $meta['purpose'] ?? '' ) );
					}
					break;
				case 'course':
				case 'membership':
				case 'subscription':
				case 'booking':
				case 'ticket':
				case 'survey':
					// Matched by name: the course, membership, service, ticket or survey.
					$add( $contact_id, (string) ( $meta['event'] ?? '' ), $at, $subject, $subject );
					break;
				default:
					$add( $contact_id, 'activity_logged', $at, (string) $row['type'], (string) $row['type'] );
			}
		}
	}

	/**
	 * Paid orders (matched by any product in them) and abandoned carts.
	 *
	 * @param list<int> $contact_ids Contacts.
	 * @param string    $since       UTC.
	 * @param callable  $add         Collector.
	 */
	private static function commerce( array $contact_ids, string $since, callable $add ): void {
		global $wpdb;
		$placeholders = implode( ',', array_fill( 0, count( $contact_ids ), '%d' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $placeholders is a list of %d.
		$orders = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT o.id, o.contact_id, o.number, COALESCE(o.paid_at, o.ordered_at) AS at FROM %i AS o WHERE o.contact_id IN ({$placeholders}) AND o.paid = 1 AND COALESCE(o.paid_at, o.ordered_at) > %s",
				array_merge( array( Schema::table( 'orders' ) ), $contact_ids, array( $since ) )
			),
			ARRAY_A
		);
		$carts  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT contact_id, abandoned_at FROM %i WHERE contact_id IN ({$placeholders}) AND abandoned_at > %s",
				array_merge( array( Schema::table( 'carts' ) ), $contact_ids, array( $since ) )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$products = array();
		$ids      = array_map( 'intval', array_column( (array) $orders, 'id' ) );
		if ( $ids ) {
			$order_list = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
			// Items belong to an order by store and id together.
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $order_list is a list of %d.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT o.id, oi.product_id FROM %i AS o INNER JOIN %i AS oi ON oi.source = o.source AND oi.order_id = o.order_id WHERE o.id IN ({$order_list})", array_merge( array( Schema::table( 'orders' ), Schema::table( 'order_items' ) ), $ids ) ), ARRAY_A );
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
			foreach ( (array) $rows as $row ) {
				$products[ (int) $row['id'] ][] = (string) $row['product_id'];
			}
		}
		foreach ( (array) $orders as $row ) {
			/* translators: %s: order number. */
			$add( (int) $row['contact_id'], 'order_placed', (string) $row['at'], implode( ',', $products[ (int) $row['id'] ] ?? array() ), sprintf( __( 'Order #%s', 'stedica-crm' ), $row['number'] ) );
		}
		foreach ( (array) $carts as $row ) {
			$add( (int) $row['contact_id'], 'cart_abandoned', (string) $row['abandoned_at'], '', '' );
		}
	}

	/**
	 * Clicks in emails. Opens are never a signal: mail apps open emails on their own.
	 *
	 * @param list<int> $contact_ids Contacts.
	 * @param string    $since       UTC.
	 * @param callable  $add         Collector.
	 */
	private static function email_clicks( array $contact_ids, string $since, callable $add ): void {
		global $wpdb;
		$placeholders = implode( ',', array_fill( 0, count( $contact_ids ), '%d' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $placeholders is a list of %d.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT contact_id, occurred_at, url FROM %i WHERE type = 'click' AND occurred_at >= %s AND contact_id IN ({$placeholders})", array_merge( array( Schema::table( 'email_events' ), $since ), $contact_ids ) ), ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
		foreach ( (array) $rows as $row ) {
			$add( (int) $row['contact_id'], 'email_clicked', (string) $row['occurred_at'], '', (string) $row['url'] );
		}
	}

	/**
	 * New deals the contacts are on.
	 *
	 * @param list<int> $contact_ids Contacts.
	 * @param string    $since       UTC.
	 * @param callable  $add         Collector.
	 */
	private static function deals( array $contact_ids, string $since, callable $add ): void {
		global $wpdb;
		$placeholders = implode( ',', array_fill( 0, count( $contact_ids ), '%d' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $placeholders is a list of %d.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT dc.contact_id, d.name, d.created_at FROM %i AS dc INNER JOIN %i AS d ON d.id = dc.deal_id WHERE dc.contact_id IN ({$placeholders}) AND d.created_at > %s",
				array_merge( array( Schema::table( 'deal_contacts' ), Schema::table( 'deals' ) ), $contact_ids, array( $since ) )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
		foreach ( (array) $rows as $row ) {
			$add( (int) $row['contact_id'], 'deal_created', (string) $row['created_at'], '', (string) $row['name'] );
		}
	}
}
// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
