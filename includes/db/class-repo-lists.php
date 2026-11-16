<?php
/**
 * Lists and memberships.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\DB;

use Stedica\CRM\Audit\Audit;
use Stedica\CRM\Security\Scope;
use WP_Error;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own list tables. List data is small and live; membership changes invalidate the contacts cache group.

/**
 * Lists are what people subscribe to. A membership has a status, and an unsubscribe is a
 * record, not an absence: staff can never resubscribe someone in bulk or on import, and
 * removing someone from a list never erases their unsubscribe.
 */
final class Repo_Lists {

	public const STATUSES = array( 'subscribed', 'unsubscribed', 'pending' );

	/**
	 * Every list with subscriber and unsubscribe counts, alphabetical.
	 *
	 * @param Scope|null $scope Count only the contacts in this scope; everyone when null.
	 * @return list<array{id: int, name: string, description: string, is_public: bool, subscribed: int, unsubscribed: int, pending: int}>
	 */
	public static function all( ?Scope $scope = null ): array {
		global $wpdb;
		list( $scope_sql, $scope_params ) = null === $scope ? array( '', array() ) : $scope->where();
		$visible                          = '' === $scope_sql ? '' : ' AND cl.contact_id IN (SELECT id FROM %i WHERE 1 = 1' . $scope_sql . ')';
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $visible holds placeholders only.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT l.id, l.name, l.description, l.is_public, SUM(CASE WHEN cl.status = 'subscribed' THEN 1 ELSE 0 END) AS subscribed, SUM(CASE WHEN cl.status = 'unsubscribed' THEN 1 ELSE 0 END) AS unsubscribed, SUM(CASE WHEN cl.status = 'pending' THEN 1 ELSE 0 END) AS pending FROM %i AS l LEFT JOIN %i AS cl ON cl.list_id = l.id{$visible} GROUP BY l.id, l.name, l.description, l.is_public ORDER BY l.name ASC",
				array_merge( array( Schema::table( 'lists' ), Schema::table( 'contact_lists' ) ), '' === $visible ? array() : array_merge( array( Schema::table( 'contacts' ) ), $scope_params ) )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
		return array_map(
			static fn( $row ) => array(
				'id'           => (int) $row['id'],
				'name'         => (string) $row['name'],
				'description'  => (string) $row['description'],
				'is_public'    => (bool) $row['is_public'],
				'subscribed'   => (int) $row['subscribed'],
				'unsubscribed' => (int) $row['unsubscribed'],
				'pending'      => (int) $row['pending'],
			),
			(array) $rows
		);
	}

	/**
	 * Creates a list.
	 *
	 * @param string $name        Name.
	 * @param string $description Description.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function create( string $name, string $description = '' ) {
		global $wpdb;
		$name = mb_substr( sanitize_text_field( $name ), 0, 100 );
		if ( '' === $name ) {
			return new WP_Error( 'stedica_crm_list_name', __( 'A list needs a name.', 'stedica-crm' ), array( 'status' => 400 ) );
		}
		if ( null !== self::id_by_name( $name ) ) {
			return new WP_Error( 'stedica_crm_list_exists', __( 'A list with that name already exists.', 'stedica-crm' ), array( 'status' => 409 ) );
		}
		$wpdb->insert(
			Schema::table( 'lists' ),
			array(
				'name'        => $name,
				'description' => mb_substr( sanitize_text_field( $description ), 0, 255 ),
				'created_at'  => current_time( 'mysql', true ),
			),
			array( '%s', '%s', '%s' )
		);
		$id = (int) $wpdb->insert_id;
		Audit::record( 'created', 'list', $id );
		return array(
			'id'           => $id,
			'name'         => $name,
			'description'  => mb_substr( sanitize_text_field( $description ), 0, 255 ),
			'is_public'    => false,
			'subscribed'   => 0,
			'unsubscribed' => 0,
			'pending'      => 0,
		);
	}

	/**
	 * Renames a list, changes its description, or shows or hides it in the preference
	 * centre (`is_public`).
	 *
	 * @param int                  $id   List id.
	 * @param array<string, mixed> $data name, description, is_public.
	 * @return true|WP_Error
	 */
	public static function update( int $id, array $data ) {
		global $wpdb;
		if ( ! self::exists( $id ) ) {
			return new WP_Error( 'stedica_crm_not_found', __( 'That record does not exist or you cannot see it.', 'stedica-crm' ), array( 'status' => 404 ) );
		}
		$row = array();
		if ( array_key_exists( 'name', $data ) ) {
			$name = mb_substr( sanitize_text_field( (string) $data['name'] ), 0, 100 );
			if ( '' === $name ) {
				return new WP_Error( 'stedica_crm_list_name', __( 'A list needs a name.', 'stedica-crm' ), array( 'status' => 400 ) );
			}
			$other = self::id_by_name( $name );
			if ( null !== $other && $other !== $id ) {
				return new WP_Error( 'stedica_crm_list_exists', __( 'A list with that name already exists.', 'stedica-crm' ), array( 'status' => 409 ) );
			}
			$row['name'] = $name;
		}
		if ( array_key_exists( 'description', $data ) ) {
			$row['description'] = mb_substr( sanitize_text_field( (string) $data['description'] ), 0, 255 );
		}
		if ( array_key_exists( 'is_public', $data ) ) {
			$row['is_public'] = wp_validate_boolean( $data['is_public'] ) ? 1 : 0;
		}
		if ( $row ) {
			$wpdb->update( Schema::table( 'lists' ), $row, array( 'id' => $id ) );
			Audit::record( 'updated', 'list', $id, array( 'fields' => array_keys( $row ) ) );
		}
		return true;
	}

	/**
	 * Deletes a list and its memberships.
	 *
	 * @param int $id List id.
	 * @return true|WP_Error
	 */
	public static function delete( int $id ) {
		global $wpdb;
		if ( ! self::exists( $id ) ) {
			return new WP_Error( 'stedica_crm_not_found', __( 'That record does not exist or you cannot see it.', 'stedica-crm' ), array( 'status' => 404 ) );
		}
		$wpdb->delete( Schema::table( 'contact_lists' ), array( 'list_id' => $id ), array( '%d' ) );
		$wpdb->delete( Schema::table( 'lists' ), array( 'id' => $id ), array( '%d' ) );
		wp_cache_set_last_changed( 'stedica_crm_contacts' );
		Audit::record( 'deleted', 'list', $id );
		return true;
	}

	/**
	 * Subscribes contacts to a list. Contacts who unsubscribed from it are skipped: only
	 * the person themselves can resubscribe.
	 *
	 * @param list<int> $contact_ids Contact ids.
	 * @param int       $list_id     List id.
	 * @return array{added: list<int>, skipped_unsubscribed: list<int>}
	 */
	public static function subscribe( array $contact_ids, int $list_id ): array {
		global $wpdb;
		$current = self::statuses( $contact_ids, $list_id );
		$added   = array();
		$skipped = array();
		$now     = current_time( 'mysql', true );
		foreach ( array_unique( array_map( 'intval', $contact_ids ) ) as $contact_id ) {
			$status = $current[ $contact_id ] ?? null;
			if ( 'unsubscribed' === $status ) {
				$skipped[] = $contact_id;
				continue;
			}
			if ( 'subscribed' === $status ) {
				continue;
			}
			if ( null === $status ) {
				$wpdb->insert(
					Schema::table( 'contact_lists' ),
					array(
						'contact_id' => $contact_id,
						'list_id'    => $list_id,
						'status'     => 'subscribed',
						'created_at' => $now,
						'updated_at' => $now,
					),
					array( '%d', '%d', '%s', '%s', '%s' )
				);
			} else {
				self::set_status( $contact_id, $list_id, 'subscribed' );
			}
			$added[] = $contact_id;
		}
		if ( $added ) {
			wp_cache_set_last_changed( 'stedica_crm_contacts' );
			/**
			 * Fires after contacts are subscribed to a list.
			 *
			 * @param list<int> $added   Contacts now subscribed.
			 * @param int       $list_id List id.
			 */
			do_action( 'stedica_crm_list_subscribed', $added, $list_id );
		}
		return array(
			'added'                => $added,
			'skipped_unsubscribed' => $skipped,
		);
	}

	/**
	 * Records an unsubscribe.
	 *
	 * @param list<int> $contact_ids Contact ids.
	 * @param int       $list_id     List id.
	 * @return list<int> Contacts now unsubscribed.
	 */
	public static function unsubscribe( array $contact_ids, int $list_id ): array {
		global $wpdb;
		$current = self::statuses( $contact_ids, $list_id );
		$changed = array();
		$now     = current_time( 'mysql', true );
		foreach ( array_unique( array_map( 'intval', $contact_ids ) ) as $contact_id ) {
			$status = $current[ $contact_id ] ?? null;
			if ( 'unsubscribed' === $status ) {
				continue;
			}
			if ( null === $status ) {
				$wpdb->insert(
					Schema::table( 'contact_lists' ),
					array(
						'contact_id' => $contact_id,
						'list_id'    => $list_id,
						'status'     => 'unsubscribed',
						'created_at' => $now,
						'updated_at' => $now,
					),
					array( '%d', '%d', '%s', '%s', '%s' )
				);
			} else {
				self::set_status( $contact_id, $list_id, 'unsubscribed' );
			}
			$changed[] = $contact_id;
		}
		if ( $changed ) {
			wp_cache_set_last_changed( 'stedica_crm_contacts' );
			/**
			 * Fires after contacts unsubscribe from a list.
			 *
			 * @param list<int> $changed Contacts now unsubscribed.
			 * @param int       $list_id List id.
			 */
			do_action( 'stedica_crm_list_unsubscribed', $changed, $list_id );
		}
		return $changed;
	}

	/**
	 * A sign-up waiting for its confirmation email (double opt-in). Someone already
	 * subscribed stays subscribed.
	 *
	 * @param int $contact_id Contact id.
	 * @param int $list_id    List id.
	 * @return bool Whether the membership now waits for confirmation.
	 */
	public static function mark_pending( int $contact_id, int $list_id ): bool {
		global $wpdb;
		$status = self::status( $contact_id, $list_id );
		if ( 'subscribed' === $status ) {
			return false;
		}
		if ( null === $status ) {
			$now = current_time( 'mysql', true );
			$wpdb->insert(
				Schema::table( 'contact_lists' ),
				array(
					'contact_id' => $contact_id,
					'list_id'    => $list_id,
					'status'     => 'pending',
					'created_at' => $now,
					'updated_at' => $now,
				),
				array( '%d', '%d', '%s', '%s', '%s' )
			);
		} else {
			self::set_status( $contact_id, $list_id, 'pending' );
		}
		wp_cache_set_last_changed( 'stedica_crm_contacts' );
		return true;
	}

	/**
	 * The person confirmed their own sign-up from their inbox, which proves it is them, so
	 * it also lifts an earlier unsubscribe from this list (staff can never do that).
	 *
	 * @param int $contact_id Contact id.
	 * @param int $list_id    List id.
	 */
	public static function confirm( int $contact_id, int $list_id ): void {
		if ( 'unsubscribed' === self::status( $contact_id, $list_id ) ) {
			self::set_status( $contact_id, $list_id, 'pending' );
		}
		self::subscribe( array( $contact_id ), $list_id );
	}

	/**
	 * Drops a sign-up that was never confirmed. Other memberships are untouched.
	 *
	 * @param int $contact_id Contact id.
	 * @param int $list_id    List id.
	 */
	public static function expire_pending( int $contact_id, int $list_id ): void {
		global $wpdb;
		$wpdb->delete(
			Schema::table( 'contact_lists' ),
			array(
				'contact_id' => $contact_id,
				'list_id'    => $list_id,
				'status'     => 'pending',
			),
			array( '%d', '%d', '%s' )
		);
		wp_cache_set_last_changed( 'stedica_crm_contacts' );
	}

	/**
	 * One membership's status, or null when the contact was never on the list.
	 *
	 * @param int $contact_id Contact id.
	 * @param int $list_id    List id.
	 */
	public static function status( int $contact_id, int $list_id ): ?string {
		return self::statuses( array( $contact_id ), $list_id )[ $contact_id ] ?? null;
	}

	/**
	 * Takes contacts off a list. Unsubscribe records stay, so the removal can never be
	 * used to clear an unsubscribe and add the person back.
	 *
	 * @param list<int> $contact_ids Contact ids.
	 * @param int       $list_id     List id.
	 * @return list<int> Contacts removed.
	 */
	public static function remove( array $contact_ids, int $list_id ): array {
		global $wpdb;
		$removed = array();
		foreach ( self::statuses( $contact_ids, $list_id ) as $contact_id => $status ) {
			if ( 'unsubscribed' === $status ) {
				continue;
			}
			$wpdb->delete(
				Schema::table( 'contact_lists' ),
				array(
					'contact_id' => $contact_id,
					'list_id'    => $list_id,
				),
				array( '%d', '%d' )
			);
			$removed[] = $contact_id;
		}
		if ( $removed ) {
			wp_cache_set_last_changed( 'stedica_crm_contacts' );
			/**
			 * Fires after contacts are taken off a list by staff.
			 *
			 * @param list<int> $removed Contacts removed.
			 * @param int       $list_id List id.
			 */
			do_action( 'stedica_crm_list_removed', $removed, $list_id );
		}
		return $removed;
	}

	/**
	 * Memberships of a page of contacts.
	 *
	 * @param list<int> $contact_ids Contact ids.
	 * @return array<int, list<array{id: int, name: string, status: string}>>
	 */
	public static function for_contacts( array $contact_ids ): array {
		global $wpdb;
		$contact_ids = array_values( array_unique( array_filter( array_map( 'intval', $contact_ids ) ) ) );
		if ( ! $contact_ids ) {
			return array();
		}
		$placeholders = implode( ',', array_fill( 0, count( $contact_ids ), '%d' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $placeholders is a list of %d.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT cl.contact_id, cl.status, l.id, l.name FROM %i AS cl INNER JOIN %i AS l ON l.id = cl.list_id WHERE cl.contact_id IN ({$placeholders}) ORDER BY l.name ASC",
				array_merge( array( Schema::table( 'contact_lists' ), Schema::table( 'lists' ) ), $contact_ids )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row['contact_id'] ][] = array(
				'id'     => (int) $row['id'],
				'name'   => (string) $row['name'],
				'status' => (string) $row['status'],
			);
		}
		return $out;
	}

	/**
	 * Moves a merged contact's memberships. An unsubscribe on either side wins.
	 *
	 * @param int $from Merged contact.
	 * @param int $to   Surviving contact.
	 */
	public static function merge( int $from, int $to ): void {
		foreach ( self::for_contacts( array( $from ) )[ $from ] ?? array() as $membership ) {
			if ( 'unsubscribed' === $membership['status'] ) {
				self::unsubscribe( array( $to ), $membership['id'] );
			} else {
				self::subscribe( array( $to ), $membership['id'] );
			}
		}
		self::delete_for_contact( $from );
	}

	/**
	 * Deletes every membership of a contact (contact deleted or erased).
	 *
	 * @param int $contact_id Contact id.
	 */
	public static function delete_for_contact( int $contact_id ): void {
		global $wpdb;
		$wpdb->delete( Schema::table( 'contact_lists' ), array( 'contact_id' => $contact_id ), array( '%d' ) );
	}

	/**
	 * Whether every id is an existing list.
	 *
	 * @param list<int> $ids List ids.
	 */
	public static function all_exist( array $ids ): bool {
		global $wpdb;
		$ids = array_values( array_unique( array_map( 'intval', $ids ) ) );
		if ( ! $ids ) {
			return true;
		}
		// By id alone: all() also counts every list's contacts, which on a big site is slow.
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $placeholders is a list of %d.
		$found = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i WHERE id IN ({$placeholders})",
				array_merge( array( Schema::table( 'lists' ) ), $ids )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
		return count( $ids ) === $found;
	}

	/**
	 * Name of a list, for timeline text.
	 *
	 * @param int $id List id.
	 */
	public static function name( int $id ): string {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT name FROM %i WHERE id = %d', Schema::table( 'lists' ), $id ) );
	}

	/**
	 * Current statuses of contacts on a list.
	 *
	 * @param list<int> $contact_ids Contact ids.
	 * @param int       $list_id     List id.
	 * @return array<int, string>
	 */
	private static function statuses( array $contact_ids, int $list_id ): array {
		global $wpdb;
		$contact_ids = array_values( array_unique( array_filter( array_map( 'intval', $contact_ids ) ) ) );
		if ( ! $contact_ids ) {
			return array();
		}
		$placeholders = implode( ',', array_fill( 0, count( $contact_ids ), '%d' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $placeholders is a list of %d.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT contact_id, status FROM %i WHERE list_id = %d AND contact_id IN ({$placeholders})",
				array_merge( array( Schema::table( 'contact_lists' ), $list_id ), $contact_ids )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row['contact_id'] ] = (string) $row['status'];
		}
		return $out;
	}

	/**
	 * Changes one membership's status.
	 *
	 * @param int    $contact_id Contact id.
	 * @param int    $list_id    List id.
	 * @param string $status     New status.
	 */
	private static function set_status( int $contact_id, int $list_id, string $status ): void {
		global $wpdb;
		$wpdb->update(
			Schema::table( 'contact_lists' ),
			array(
				'status'     => $status,
				'updated_at' => current_time( 'mysql', true ),
			),
			array(
				'contact_id' => $contact_id,
				'list_id'    => $list_id,
			),
			array( '%s', '%s' ),
			array( '%d', '%d' )
		);
	}

	/**
	 * Id of a list by name, case-insensitively.
	 *
	 * @param string $name Name.
	 */
	private static function id_by_name( string $name ): ?int {
		global $wpdb;
		$id = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE LOWER(name) = LOWER(%s)', Schema::table( 'lists' ), $name ) );
		return null === $id ? null : (int) $id;
	}

	/**
	 * Whether a list exists.
	 *
	 * @param int $id List id.
	 */
	private static function exists( int $id ): bool {
		return self::all_exist( array( $id ) );
	}
}
// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
