<?php
/**
 * Audit log.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Audit;

use Stedica\CRM\Core\Settings;
use Stedica\CRM\DB\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Who did what to which record, and when. Entries name records by type and id only and
 * meta holds field names, never values, so the log never keeps personal data that an
 * erasure request removed from the record itself.
 */
final class Audit {

	public const PURGE_HOOK = 'stedica_crm_audit_purge';

	/**
	 * While true, record() does nothing. Bulk jobs (imports) mute per-record entries and
	 * write one summary entry instead.
	 *
	 * @var bool
	 */
	private static bool $muted = false;

	/**
	 * Mutes or unmutes per-record entries.
	 *
	 * @param bool $muted Whether to mute.
	 */
	public static function mute( bool $muted ): void {
		self::$muted = $muted;
	}

	/**
	 * Hooks the daily purge.
	 */
	public static function register(): void {
		add_action( self::PURGE_HOOK, array( self::class, 'purge' ) );
	}

	/**
	 * Schedules the daily purge if it is not scheduled. Run on install and upgrade.
	 */
	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::PURGE_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::PURGE_HOOK );
		}
	}

	/**
	 * Records one action by the current user.
	 *
	 * @param string               $action      What happened, e.g. created, updated, deleted.
	 * @param string               $object_type Record type, e.g. contact.
	 * @param int|null             $object_id   Record id.
	 * @param array<string, mixed> $meta        Non-personal detail, such as changed field names.
	 */
	public static function record( string $action, string $object_type = '', ?int $object_id = null, array $meta = array() ): void {
		global $wpdb;
		if ( self::$muted ) {
			return;
		}
		$user_id = get_current_user_id();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Append-only log in the plugin's own table; nothing reads it back within the request.
		$wpdb->insert(
			Schema::table( 'audit_log' ),
			array(
				'occurred_at' => current_time( 'mysql', true ),
				'user_id'     => $user_id > 0 ? $user_id : null,
				'action'      => substr( sanitize_key( $action ), 0, 60 ),
				'object_type' => substr( sanitize_key( $object_type ), 0, 40 ),
				'object_id'   => $object_id,
				'meta'        => $meta ? wp_json_encode( $meta ) : null,
			),
			array( '%s', '%d', '%s', '%s', '%d', '%s' )
		);
	}

	/**
	 * A page of entries, newest first.
	 *
	 * @param array{object_type?: string, object_id?: int, page?: int, per_page?: int} $args Filters.
	 * @return array{items: list<array<string, mixed>>, total: int}
	 */
	public static function query( array $args ): array {
		global $wpdb;
		$per_page = max( 1, min( 100, (int) ( $args['per_page'] ?? 20 ) ) );
		$page     = max( 1, (int) ( $args['page'] ?? 1 ) );

		$where  = 'WHERE 1=1';
		$params = array( Schema::table( 'audit_log' ) );
		if ( ! empty( $args['object_type'] ) ) {
			$where   .= ' AND object_type = %s';
			$params[] = sanitize_key( $args['object_type'] );
		}
		if ( ! empty( $args['object_id'] ) ) {
			$where   .= ' AND object_id = %d';
			$params[] = (int) $args['object_id'];
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Live log, so no cache; $where holds only placeholders built above.
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i {$where}", $params ) );
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i {$where} ORDER BY id DESC LIMIT %d OFFSET %d",
				array_merge( $params, array( $per_page, ( $page - 1 ) * $per_page ) )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter

		$items = array();
		foreach ( (array) $rows as $row ) {
			$items[] = array(
				'id'          => (int) $row['id'],
				'occurred_at' => $row['occurred_at'],
				'user_id'     => null === $row['user_id'] ? null : (int) $row['user_id'],
				'action'      => $row['action'],
				'object_type' => $row['object_type'],
				'object_id'   => null === $row['object_id'] ? null : (int) $row['object_id'],
				'meta'        => null === $row['meta'] ? array() : (array) json_decode( $row['meta'], true ),
			);
		}
		return array(
			'items' => $items,
			'total' => $total,
		);
	}

	/**
	 * Deletes entries older than the retention setting.
	 */
	public static function purge(): void {
		global $wpdb;
		$days   = (int) Settings::get( 'audit_retention_days' );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - max( 7, $days ) * DAY_IN_SECONDS );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Retention purge on the plugin's own table.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE occurred_at < %s', Schema::table( 'audit_log' ), $cutoff ) );
	}
}
