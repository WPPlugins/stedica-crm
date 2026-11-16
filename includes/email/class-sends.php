<?php
/**
 * The send log.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Email;

use Stedica\CRM\DB\Schema;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own sends table: a queue, read and written live.

/**
 * One row per message: queued, sending, sent, failed or skipped, with the reason in words
 * when it did not go. The `idem` key is unique, so a recipient is never queued twice for
 * the same campaign or recovery step, however often a batch runs.
 */
final class Sends {

	public const STATUSES = array( 'queued', 'sending', 'sent', 'failed', 'skipped' );

	public const KINDS = array( 'campaign', 'recovery', 'automation', 'optin', 'direct', 'test', 'document' );

	/**
	 * Why a message was skipped or failed, by code.
	 *
	 * @return array<string, string>
	 */
	public static function reasons(): array {
		return array(
			'deleted'                => __( 'The contact was deleted.', 'stedica-crm' ),
			'no_email'               => __( 'The contact has no email address.', 'stedica-crm' ),
			'suppressed_bounce'      => __( 'The address bounced before.', 'stedica-crm' ),
			'suppressed_complaint'   => __( 'The recipient marked an earlier email as spam.', 'stedica-crm' ),
			'suppressed_unsubscribe' => __( 'The address unsubscribed.', 'stedica-crm' ),
			'suppressed_manual'      => __( 'The address is on the suppression list.', 'stedica-crm' ),
			'suppressed_invalid'     => __( 'The address failed a check and may not exist.', 'stedica-crm' ),
			'objected'               => __( 'The contact objected to marketing.', 'stedica-crm' ),
			'withdrawn'              => __( 'The contact withdrew consent to email.', 'stedica-crm' ),
			'archived'               => __( 'The contact is archived.', 'stedica-crm' ),
			'left_audience'          => __( 'No longer subscribed to the campaign’s lists or in its segments.', 'stedica-crm' ),
			'audience'               => __( 'The campaign’s audience could not be read: a list or segment was deleted.', 'stedica-crm' ),
			'cancelled'              => __( 'The campaign was cancelled.', 'stedica-crm' ),
			'interrupted'            => __( 'Sending was interrupted. It is not retried, so nobody gets the email twice.', 'stedica-crm' ),
			'cart_closed'            => __( 'The cart was bought or closed before this email was due.', 'stedica-crm' ),
			'recovery_off'           => __( 'Cart recovery emails are turned off.', 'stedica-crm' ),
			'step_off'               => __( 'This email in the series is turned off.', 'stedica-crm' ),
			'provider'               => __( 'The connection did not accept the email.', 'stedica-crm' ),
		);
	}

	/**
	 * Queues many rows at once; rows whose key already exists are left alone.
	 *
	 * @param list<array{idem: string, kind: string, campaign_id?: int|null, contact_id?: int|null, cart_id?: int|null, run_id?: int|null, email: string, variant?: string, send_after?: string|null}> $rows Rows.
	 * @return int Rows added.
	 */
	public static function queue( array $rows ): int {
		global $wpdb;
		if ( ! $rows ) {
			return 0;
		}
		$now    = current_time( 'mysql', true );
		$values = array();
		$params = array( Schema::table( 'sends' ) );
		foreach ( $rows as $row ) {
			$values[] = '(%s, %s, ' . ( empty( $row['campaign_id'] ) ? 'NULL' : '%d' ) . ', ' . ( empty( $row['contact_id'] ) ? 'NULL' : '%d' ) . ', ' . ( empty( $row['cart_id'] ) ? 'NULL' : '%d' ) . ', ' . ( empty( $row['run_id'] ) ? 'NULL' : '%d' ) . ", %s, %s, 'queued', " . ( empty( $row['send_after'] ) ? 'NULL' : '%s' ) . ', %s)';
			$params[] = substr( $row['idem'], 0, 100 );
			$params[] = $row['kind'];
			foreach ( array( 'campaign_id', 'contact_id', 'cart_id', 'run_id' ) as $key ) {
				if ( ! empty( $row[ $key ] ) ) {
					$params[] = (int) $row[ $key ];
				}
			}
			$params[] = strtolower( $row['email'] );
			$params[] = (string) ( $row['variant'] ?? '' );
			if ( ! empty( $row['send_after'] ) ) {
				$params[] = (string) $row['send_after'];
			}
			$params[] = $now;
		}
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Each value group holds placeholders only.
		$added = $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (idem, kind, campaign_id, contact_id, cart_id, run_id, email, variant, status, send_after, queued_at) VALUES ' . implode( ', ', $values ), $params ) );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		return (int) $added;
	}

	/**
	 * A row for a message sent straight away (a confirmation, a one-to-one email, a test),
	 * already claimed by this request.
	 *
	 * @param string   $kind       A key from KINDS.
	 * @param string   $email      Recipient.
	 * @param int|null $contact_id Contact, if any.
	 * @param int|null $campaign   Campaign, for tests.
	 * @return int Row id.
	 */
	public static function start( string $kind, string $email, ?int $contact_id, ?int $campaign = null ): int {
		global $wpdb;
		$now = current_time( 'mysql', true );
		$wpdb->insert(
			Schema::table( 'sends' ),
			array(
				'idem'        => $kind . ':' . wp_generate_uuid4(),
				'kind'        => $kind,
				'campaign_id' => $campaign,
				'contact_id'  => $contact_id,
				'email'       => strtolower( $email ),
				'status'      => 'sending',
				'queued_at'   => $now,
				'claimed_at'  => $now,
			),
			array( '%s', '%s', '%d', '%d', '%s', '%s', '%s', '%s' )
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * Claims up to $limit due rows for this runner. Two runners never claim the same row:
	 * the update only takes rows still queued, and each runner reads back only its own token.
	 *
	 * @param int $limit Rows.
	 * @return list<array<string, mixed>>
	 */
	public static function claim( int $limit ): array {
		global $wpdb;
		$sends     = Schema::table( 'sends' );
		$campaigns = Schema::table( 'campaigns' );
		$now       = current_time( 'mysql', true );
		$ids       = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT s.id FROM %i AS s LEFT JOIN %i AS c ON c.id = s.campaign_id WHERE s.status = 'queued' AND (s.send_after IS NULL OR s.send_after <= %s) AND (s.kind <> 'campaign' OR c.status = 'sending') ORDER BY s.id ASC LIMIT %d",
				$sends,
				$campaigns,
				$now,
				$limit
			)
		);
		$ids       = array_map( 'intval', (array) $ids );
		if ( ! $ids ) {
			return array();
		}
		$claim        = bin2hex( random_bytes( 16 ) );
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $placeholders is a list of %d.
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'sending', claim = %s, claimed_at = %s WHERE status = 'queued' AND id IN ({$placeholders})", array_merge( array( $sends, $claim, $now ), $ids ) ) );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
		return array_map( array( self::class, 'shape' ), (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE claim = %s ORDER BY id ASC', $sends, $claim ), ARRAY_A ) );
	}

	/**
	 * Records a sent message.
	 *
	 * @param int    $id         Row.
	 * @param string $connection marketing or transactional.
	 * @param Result $result     The connection's answer.
	 * @param string $email      The address it went to (it may have changed since queueing).
	 */
	public static function sent( int $id, string $connection, Result $result, string $email = '' ): void {
		global $wpdb;
		$row = array(
			'status'     => 'sent',
			'claim'      => null,
			'connection' => $connection,
			'provider'   => $result->provider,
			'message_id' => mb_substr( trim( $result->id, '<> ' ), 0, 190 ),
			'detail'     => mb_substr( $result->error, 0, 255 ),
			'sent_at'    => current_time( 'mysql', true ),
		);
		if ( '' !== $email ) {
			$row['email'] = strtolower( $email );
		}
		$wpdb->update( Schema::table( 'sends' ), $row, array( 'id' => $id ) );
	}

	/**
	 * Records a message that did not go.
	 *
	 * @param int    $id     Row.
	 * @param string $status failed or skipped.
	 * @param string $reason A key from reasons().
	 * @param string $detail Words from the provider, if any.
	 * @param string $provider Provider tried.
	 */
	public static function not_sent( int $id, string $status, string $reason, string $detail = '', string $provider = '' ): void {
		global $wpdb;
		$wpdb->update(
			Schema::table( 'sends' ),
			array(
				'status'   => $status,
				'claim'    => null,
				'reason'   => $reason,
				'detail'   => mb_substr( sanitize_text_field( $detail ), 0, 255 ),
				'provider' => $provider,
			),
			array( 'id' => $id )
		);
	}

	/**
	 * Skips every queued row of a campaign (cancelled) or a cart (closed).
	 *
	 * @param string $column campaign_id or cart_id.
	 * @param int    $id     Its id.
	 * @param string $reason A key from reasons().
	 * @return int Rows skipped.
	 */
	public static function skip_queued( string $column, int $id, string $reason ): int {
		global $wpdb;
		$column = 'cart_id' === $column ? 'cart_id' : 'campaign_id';
		return (int) $wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'skipped', reason = %s WHERE %i = %d AND status = 'queued'", Schema::table( 'sends' ), $reason, $column, $id ) );
	}

	/**
	 * Rows a dead run left in "sending" become failed, never sent again.
	 *
	 * @return array<int, int> Campaign id => rows marked.
	 */
	public static function fail_stuck(): array {
		global $wpdb;
		$sends  = Schema::table( 'sends' );
		$before = gmdate( 'Y-m-d H:i:s', time() - 15 * MINUTE_IN_SECONDS );
		$rows   = (array) $wpdb->get_results( $wpdb->prepare( "SELECT campaign_id, COUNT(*) AS n FROM %i WHERE status = 'sending' AND claimed_at < %s GROUP BY campaign_id", $sends, $before ), ARRAY_A );
		if ( ! $rows ) {
			return array();
		}
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'failed', reason = 'interrupted', claim = NULL WHERE status = 'sending' AND claimed_at < %s", $sends, $before ) );
		$out = array();
		foreach ( $rows as $row ) {
			if ( null !== $row['campaign_id'] ) {
				$out[ (int) $row['campaign_id'] ] = (int) $row['n'];
			}
		}
		return $out;
	}

	/**
	 * One row.
	 *
	 * @param int $id Row id.
	 * @return array<string, mixed>|null
	 */
	public static function find( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', Schema::table( 'sends' ), $id ), ARRAY_A );
		return is_array( $row ) ? self::shape( $row ) : null;
	}

	/**
	 * The row a provider's message id belongs to.
	 *
	 * @param string $message_id Provider's id.
	 * @return array<string, mixed>|null
	 */
	public static function by_message_id( string $message_id ): ?array {
		global $wpdb;
		$message_id = trim( $message_id, '<> ' );
		if ( '' === $message_id ) {
			return null;
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE message_id = %s ORDER BY id DESC LIMIT 1', Schema::table( 'sends' ), $message_id ), ARRAY_A );
		return is_array( $row ) ? self::shape( $row ) : null;
	}

	/**
	 * Whether rows of a campaign are still to go.
	 *
	 * @param int $campaign_id Campaign.
	 */
	public static function pending( int $campaign_id ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE campaign_id = %d AND status IN ('queued', 'sending')", Schema::table( 'sends' ), $campaign_id ) );
	}

	/**
	 * Messages sent through a connection in the last hour, for the throttle.
	 *
	 * @param string $connection marketing or transactional.
	 */
	public static function sent_last_hour( string $connection ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE connection = %s AND sent_at > %s', Schema::table( 'sends' ), $connection, gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ) ) );
	}

	/**
	 * Figures for a campaign, overall and per subject variant.
	 *
	 * @param int $campaign_id Campaign.
	 * @return array<string, mixed>
	 */
	public static function stats( int $campaign_id ): array {
		global $wpdb;
		$rows     = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT variant, COUNT(*) AS total, SUM(status = 'queued' OR status = 'sending') AS queued, SUM(status = 'sent') AS sent, SUM(status = 'failed') AS failed, SUM(status = 'skipped') AS skipped, SUM(opens > 0) AS opened, SUM(clicks > 0) AS clicked, SUM(unsubscribed_at IS NOT NULL) AS unsubscribed, SUM(bounced_at IS NOT NULL) AS bounced, SUM(complained_at IS NOT NULL) AS complained FROM %i WHERE campaign_id = %d AND kind IN ('campaign', 'recovery', 'automation') GROUP BY variant",
				Schema::table( 'sends' ),
				$campaign_id
			),
			ARRAY_A
		);
		$keys     = array( 'total', 'queued', 'sent', 'failed', 'skipped', 'opened', 'clicked', 'unsubscribed', 'bounced', 'complained' );
		$overall  = array_fill_keys( $keys, 0 );
		$variants = array();
		foreach ( $rows as $row ) {
			$figures = array();
			foreach ( $keys as $key ) {
				$figures[ $key ]  = (int) $row[ $key ];
				$overall[ $key ] += (int) $row[ $key ];
			}
			if ( '' !== (string) $row['variant'] ) {
				$variants[ (string) $row['variant'] ] = $figures;
			}
		}
		$links = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT link, url, COUNT(*) AS clicks, COUNT(DISTINCT send_id) AS people FROM %i WHERE campaign_id = %d AND type = 'click' GROUP BY link, url ORDER BY people DESC LIMIT 50", Schema::table( 'email_events' ), $campaign_id ), ARRAY_A ) as $row ) {
			$links[] = array(
				'url'    => (string) $row['url'],
				'clicks' => (int) $row['clicks'],
				'people' => (int) $row['people'],
			);
		}
		$overall['delivered'] = max( 0, $overall['sent'] - $overall['bounced'] );
		return array(
			'overall'  => $overall,
			'variants' => (object) $variants,
			'links'    => $links,
		);
	}

	/**
	 * A page of the send log, newest first.
	 *
	 * @param array{campaign_id?: int, contact_id?: int, status?: string, kind?: string, search?: string, page?: int, per_page?: int} $args Filters.
	 * @return array{items: list<array<string, mixed>>, total: int}
	 */
	public static function list( array $args ): array {
		global $wpdb;
		$where  = 'WHERE 1=1';
		$params = array( Schema::table( 'sends' ) );
		foreach ( array( 'campaign_id', 'contact_id' ) as $key ) {
			if ( ! empty( $args[ $key ] ) ) {
				$where   .= ' AND %i = %d';
				$params[] = $key;
				$params[] = (int) $args[ $key ];
			}
		}
		if ( ! empty( $args['status'] ) && in_array( $args['status'], self::STATUSES, true ) ) {
			$where   .= ' AND status = %s';
			$params[] = $args['status'];
		}
		if ( ! empty( $args['kind'] ) && in_array( $args['kind'], self::KINDS, true ) ) {
			$where   .= ' AND kind = %s';
			$params[] = $args['kind'];
		}
		if ( ! empty( $args['search'] ) ) {
			$where   .= ' AND email LIKE %s';
			$params[] = '%' . $wpdb->esc_like( strtolower( (string) $args['search'] ) ) . '%';
		}
		$per_page = max( 1, min( 100, (int) ( $args['per_page'] ?? 50 ) ) );
		$page     = max( 1, (int) ( $args['page'] ?? 1 ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $where holds placeholders only.
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i {$where}", $params ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i {$where} ORDER BY id DESC LIMIT %d OFFSET %d", array_merge( $params, array( $per_page, ( $page - 1 ) * $per_page ) ) ), ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
		return array(
			'items' => array_map( array( self::class, 'shape' ), (array) $rows ),
			'total' => $total,
		);
	}

	/**
	 * Clicks in the last days, for the contact's card.
	 *
	 * @param int $contact_id Contact.
	 * @return array{sent: int, opened: int, clicked: int, last_sent_at: string|null}
	 */
	public static function summary( int $contact_id ): array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT SUM(status = 'sent') AS sent, SUM(opens > 0) AS opened, SUM(clicks > 0) AS clicked, MAX(sent_at) AS last_sent_at FROM %i WHERE contact_id = %d AND kind IN ('campaign', 'recovery', 'automation')", Schema::table( 'sends' ), $contact_id ), ARRAY_A );
		return array(
			'sent'         => (int) ( $row['sent'] ?? 0 ),
			'opened'       => (int) ( $row['opened'] ?? 0 ),
			'clicked'      => (int) ( $row['clicked'] ?? 0 ),
			'last_sent_at' => isset( $row['last_sent_at'] ) ? (string) $row['last_sent_at'] : null,
		);
	}

	/**
	 * A person's sends and their events, for the privacy export: the contact's, and those sent
	 * to the address with no contact (a cart reminder to a shopper).
	 *
	 * @param int    $contact_id Contact, 0 for none.
	 * @param string $email      Address.
	 * @return list<array<string, mixed>>
	 */
	public static function export( int $contact_id, string $email ): array {
		global $wpdb;
		$rows   = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE (contact_id = %d AND contact_id > 0) OR (contact_id IS NULL AND email = %s) ORDER BY id ASC LIMIT 5000', Schema::table( 'sends' ), $contact_id, Suppressions::normalise( $email ) ), ARRAY_A );
		$ids    = array_map( static fn( $row ) => (int) $row['id'], $rows );
		$events = array();
		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $placeholders is a list of %d.
			$found = (array) $wpdb->get_results( $wpdb->prepare( "SELECT send_id, type, url, occurred_at FROM %i WHERE send_id IN ({$placeholders}) ORDER BY id ASC", array_merge( array( Schema::table( 'email_events' ) ), $chunk ) ), ARRAY_A );
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
			foreach ( $found as $event ) {
				$events[ (int) $event['send_id'] ][] = $event;
			}
		}
		return array_map(
			static function ( $row ) use ( $events ) {
				$send           = self::shape( $row );
				$send['events'] = $events[ $send['id'] ] ?? array();
				return $send;
			},
			$rows
		);
	}

	/**
	 * Deletes a contact's sends and events (erasure or deletion). A campaign's totals stay.
	 *
	 * @param int    $contact_id Contact.
	 * @param string $email      Their address, for rows sent before they were a contact.
	 * @return int Rows deleted.
	 */
	public static function forget( int $contact_id, string $email = '' ): int {
		global $wpdb;
		$wpdb->delete( Schema::table( 'email_events' ), array( 'contact_id' => $contact_id ), array( '%d' ) );
		$deleted = (int) $wpdb->delete( Schema::table( 'sends' ), array( 'contact_id' => $contact_id ), array( '%d' ) );
		$email   = Suppressions::normalise( $email );
		if ( '' !== $email ) {
			$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE email = %s', Schema::table( 'sends' ), $email ) ) );
			foreach ( array_chunk( $ids, 500 ) as $chunk ) {
				$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
				// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $placeholders is a list of %d.
				$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE send_id IN ({$placeholders})", array_merge( array( Schema::table( 'email_events' ) ), $chunk ) ) );
				$deleted += (int) $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE id IN ({$placeholders})", array_merge( array( Schema::table( 'sends' ) ), $chunk ) ) );
				// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
			}
		}
		$wpdb->delete( Schema::table( 'optins' ), array( 'contact_id' => $contact_id ), array( '%d' ) );
		return $deleted;
	}

	/**
	 * Moves a merged contact's sends, events and sign-ups.
	 *
	 * @param int $from Merged contact.
	 * @param int $to   Surviving contact.
	 */
	public static function merge( int $from, int $to ): void {
		global $wpdb;
		foreach ( array( 'sends', 'email_events', 'optins' ) as $table ) {
			$wpdb->update( Schema::table( $table ), array( 'contact_id' => $to ), array( 'contact_id' => $from ), array( '%d' ), array( '%d' ) );
		}
	}

	/**
	 * A row for the screens.
	 *
	 * @param array<string, mixed> $row Raw row.
	 * @return array<string, mixed>
	 */
	public static function shape( array $row ): array {
		$out = $row;
		foreach ( array( 'id', 'campaign_id', 'contact_id', 'cart_id', 'opens', 'clicks' ) as $key ) {
			if ( array_key_exists( $key, $out ) ) {
				$out[ $key ] = null === $out[ $key ] ? null : (int) $out[ $key ];
			}
		}
		unset( $out['claim'], $out['idem'] );
		$reason              = (string) ( $row['reason'] ?? '' );
		$out['reason_label'] = '' === $reason ? '' : ( self::reasons()[ $reason ] ?? $reason );
		return $out;
	}
}
// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
