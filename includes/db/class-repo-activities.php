<?php
/**
 * Timeline activities.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\DB;

use WP_Error;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own timeline table. Timelines are read live, newest first.

/**
 * Everything that happened to a contact, company or deal: notes, calls and meetings people log,
 * and events the CRM records itself (stage changed, tag added, task completed).
 *
 * Unlike the audit log, the timeline is customer data: it may hold names and notes, so it
 * is included in personal-data exports and deleted with the record.
 */
final class Repo_Activities {

	/**
	 * Types people can log by hand.
	 */
	public const MANUAL_TYPES = array( 'note', 'call', 'meeting', 'email' );

	/**
	 * Records an activity.
	 *
	 * Anything logged on a deal also marks it active, which keeps it out of "stalled".
	 *
	 * @param string               $object_type contact, company or deal.
	 * @param int                  $object_id   Record id.
	 * @param string               $type        Activity type.
	 * @param array<string, mixed> $data        subject, body, meta, user_id, occurred_at (UTC Y-m-d H:i:s).
	 * @return int Activity id.
	 */
	public static function add( string $object_type, int $object_id, string $type, array $data = array() ): int {
		global $wpdb;
		$now     = current_time( 'mysql', true );
		$user_id = array_key_exists( 'user_id', $data ) ? $data['user_id'] : get_current_user_id();
		$wpdb->insert(
			Schema::table( 'activities' ),
			array(
				'object_type' => $object_type,
				'object_id'   => $object_id,
				'type'        => substr( sanitize_key( $type ), 0, 30 ),
				'subject'     => mb_substr( (string) ( $data['subject'] ?? '' ), 0, 190 ),
				'body'        => isset( $data['body'] ) ? (string) $data['body'] : null,
				'meta'        => empty( $data['meta'] ) ? null : wp_json_encode( $data['meta'] ),
				'user_id'     => $user_id ? (int) $user_id : null,
				'occurred_at' => (string) ( $data['occurred_at'] ?? $now ),
				'created_at'  => $now,
				'updated_at'  => $now,
				'version'     => 1,
			),
			array( '%s', '%d', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%d' )
		);
		$id = (int) $wpdb->insert_id;
		if ( 'deal' === $object_type ) {
			Repo_Deals::touch( $object_id );
		}

		/**
		 * Fires after something is added to a record's timeline.
		 *
		 * @param string $object_type contact, company or deal.
		 * @param int    $object_id   Record id.
		 * @param string $type        Activity type.
		 * @param int    $id          Activity id.
		 */
		do_action( 'stedica_crm_activity_added', $object_type, $object_id, $type, $id );
		return $id;
	}

	/**
	 * A page of a record's timeline, newest first.
	 *
	 * @param string $object_type contact or company.
	 * @param int    $object_id   Record id.
	 * @param int    $page        Page.
	 * @param int    $per_page    Items per page.
	 * @return array{items: list<array<string, mixed>>, total: int}
	 */
	public static function list_for( string $object_type, int $object_id, int $page = 1, int $per_page = 30 ): array {
		global $wpdb;
		$table    = Schema::table( 'activities' );
		$per_page = max( 1, min( 100, $per_page ) );
		$total    = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE object_type = %s AND object_id = %d', $table, $object_type, $object_id ) );
		$rows     = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE object_type = %s AND object_id = %d ORDER BY occurred_at DESC, id DESC LIMIT %d OFFSET %d',
				$table,
				$object_type,
				$object_id,
				$per_page,
				( max( 1, $page ) - 1 ) * $per_page
			),
			ARRAY_A
		);
		return array(
			'items' => array_map( array( self::class, 'hydrate' ), (array) $rows ),
			'total' => $total,
		);
	}

	/**
	 * One activity.
	 *
	 * @param int $id Activity id.
	 * @return array<string, mixed>|null
	 */
	public static function find( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', Schema::table( 'activities' ), $id ), ARRAY_A );
		return is_array( $row ) ? self::hydrate( $row ) : null;
	}

	/**
	 * Edits a hand-logged activity, if nobody changed it since `$version`.
	 *
	 * @param int                  $id      Activity id.
	 * @param array<string, mixed> $data    subject, body, occurred_at.
	 * @param int                  $version Version the editor loaded.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function update( int $id, array $data, int $version ) {
		global $wpdb;
		$current = self::find( $id );
		if ( null === $current ) {
			return new WP_Error( 'stedica_crm_not_found', __( 'That record does not exist or you cannot see it.', 'stedica-crm' ), array( 'status' => 404 ) );
		}
		$row = array_intersect_key( $data, array_flip( array( 'subject', 'body', 'occurred_at' ) ) );
		if ( ! $row ) {
			return $current;
		}
		$row['updated_at'] = current_time( 'mysql', true );
		$row['version']    = $version + 1;
		$updated           = $wpdb->update(
			Schema::table( 'activities' ),
			$row,
			array(
				'id'      => $id,
				'version' => $version,
			)
		);
		if ( 0 === $updated ) {
			return new WP_Error(
				'stedica_crm_conflict',
				__( 'Someone else changed this record while you were editing it. Review their changes and try again.', 'stedica-crm' ),
				array(
					'status'  => 409,
					'current' => self::find( $id ),
				)
			);
		}
		return self::find( $id ) ?? $current;
	}

	/**
	 * Deletes one activity.
	 *
	 * @param int $id Activity id.
	 */
	public static function delete( int $id ): void {
		global $wpdb;
		$wpdb->delete( Schema::table( 'activities' ), array( 'id' => $id ), array( '%d' ) );
	}

	/**
	 * Deletes a record's whole timeline (record deleted or erased).
	 *
	 * @param string $object_type contact or company.
	 * @param int    $object_id   Record id.
	 */
	public static function delete_for( string $object_type, int $object_id ): void {
		global $wpdb;
		$wpdb->delete(
			Schema::table( 'activities' ),
			array(
				'object_type' => $object_type,
				'object_id'   => $object_id,
			),
			array( '%s', '%d' )
		);
	}

	/**
	 * Moves a merged record's timeline to the record it was merged into.
	 *
	 * @param string $object_type contact or company.
	 * @param int    $from        Merged record.
	 * @param int    $to          Surviving record.
	 */
	public static function reassign( string $object_type, int $from, int $to ): void {
		global $wpdb;
		$wpdb->update(
			Schema::table( 'activities' ),
			array( 'object_id' => $to ),
			array(
				'object_type' => $object_type,
				'object_id'   => $from,
			),
			array( '%d' ),
			array( '%s', '%d' )
		);
	}

	/**
	 * Casts a row.
	 *
	 * @param array<string, string|null> $row Raw row.
	 * @return array<string, mixed>
	 */
	private static function hydrate( array $row ): array {
		$meta = json_decode( (string) $row['meta'], true );
		return array(
			'id'          => (int) $row['id'],
			'object_type' => (string) $row['object_type'],
			'object_id'   => (int) $row['object_id'],
			'type'        => (string) $row['type'],
			'subject'     => (string) $row['subject'],
			'body'        => $row['body'],
			'meta'        => is_array( $meta ) ? $meta : array(),
			'user_id'     => null === $row['user_id'] ? null : (int) $row['user_id'],
			'occurred_at' => (string) $row['occurred_at'],
			'created_at'  => (string) $row['created_at'],
			'updated_at'  => (string) $row['updated_at'],
			'version'     => (int) $row['version'],
		);
	}
}
// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
