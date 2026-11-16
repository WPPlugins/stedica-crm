<?php
/**
 * Tags and their contacts.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\DB;

use Stedica\CRM\Audit\Audit;
use Stedica\CRM\Security\Scope;
use WP_Error;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own tag tables. Tag lists are small and live; membership changes invalidate the contacts cache group.

/**
 * Free-form labels. Names are unique regardless of case.
 */
final class Repo_Tags {

	/**
	 * Every tag with its contact count, alphabetical.
	 *
	 * @param Scope|null $scope Count only the contacts in this scope; everyone when null.
	 * @return list<array{id: int, name: string, color: string, count: int}>
	 */
	public static function all( ?Scope $scope = null ): array {
		global $wpdb;
		list( $scope_sql, $scope_params ) = null === $scope ? array( '', array() ) : $scope->where();
		$visible                          = '' === $scope_sql ? '' : ' AND ct.contact_id IN (SELECT id FROM %i WHERE 1 = 1' . $scope_sql . ')';
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $visible holds placeholders only.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT t.id, t.name, t.color, COUNT(ct.contact_id) AS contact_count FROM %i AS t LEFT JOIN %i AS ct ON ct.tag_id = t.id{$visible} GROUP BY t.id, t.name, t.color ORDER BY t.name ASC",
				array_merge( array( Schema::table( 'tags' ), Schema::table( 'contact_tags' ) ), '' === $visible ? array() : array_merge( array( Schema::table( 'contacts' ) ), $scope_params ) )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
		return array_map(
			static fn( $row ) => array(
				'id'    => (int) $row['id'],
				'name'  => (string) $row['name'],
				'color' => (string) $row['color'],
				'count' => (int) $row['contact_count'],
			),
			(array) $rows
		);
	}

	/**
	 * Creates a tag.
	 *
	 * @param string $name  Name.
	 * @param string $color Hex colour or empty.
	 * @return array{id: int, name: string, color: string, count: int}|WP_Error
	 */
	public static function create( string $name, string $color = '' ) {
		global $wpdb;
		$name = mb_substr( sanitize_text_field( $name ), 0, 100 );
		if ( '' === $name ) {
			return new WP_Error( 'stedica_crm_tag_name', __( 'A tag needs a name.', 'stedica-crm' ), array( 'status' => 400 ) );
		}
		$existing = self::id_by_name( $name );
		if ( null !== $existing ) {
			return new WP_Error(
				'stedica_crm_tag_exists',
				__( 'A tag with that name already exists.', 'stedica-crm' ),
				array(
					'status' => 409,
					'id'     => $existing,
				)
			);
		}
		$wpdb->insert(
			Schema::table( 'tags' ),
			array(
				'name'       => $name,
				'color'      => (string) sanitize_hex_color( $color ),
				'created_at' => current_time( 'mysql', true ),
			),
			array( '%s', '%s', '%s' )
		);
		$id = (int) $wpdb->insert_id;
		Audit::record( 'created', 'tag', $id );
		return array(
			'id'    => $id,
			'name'  => $name,
			'color' => (string) sanitize_hex_color( $color ),
			'count' => 0,
		);
	}

	/**
	 * Renames or recolours a tag.
	 *
	 * @param int                  $id   Tag id.
	 * @param array<string, mixed> $data name, color.
	 * @return true|WP_Error
	 */
	public static function update( int $id, array $data ) {
		global $wpdb;
		if ( ! self::exists( $id ) ) {
			return new WP_Error( 'stedica_crm_not_found', __( 'That record does not exist or you cannot see it.', 'stedica-crm' ), array( 'status' => 404 ) );
		}
		$row = array();
		if ( array_key_exists( 'name', $data ) ) {
			$name     = mb_substr( sanitize_text_field( (string) $data['name'] ), 0, 100 );
			$other_id = self::id_by_name( $name );
			if ( '' === $name ) {
				return new WP_Error( 'stedica_crm_tag_name', __( 'A tag needs a name.', 'stedica-crm' ), array( 'status' => 400 ) );
			}
			if ( null !== $other_id && $other_id !== $id ) {
				return new WP_Error( 'stedica_crm_tag_exists', __( 'A tag with that name already exists.', 'stedica-crm' ), array( 'status' => 409 ) );
			}
			$row['name'] = $name;
		}
		if ( array_key_exists( 'color', $data ) ) {
			$row['color'] = (string) sanitize_hex_color( (string) $data['color'] );
		}
		if ( $row ) {
			$wpdb->update( Schema::table( 'tags' ), $row, array( 'id' => $id ) );
			Audit::record( 'updated', 'tag', $id, array( 'fields' => array_keys( $row ) ) );
		}
		return true;
	}

	/**
	 * Deletes a tag and removes it from every contact.
	 *
	 * @param int $id Tag id.
	 * @return true|WP_Error
	 */
	public static function delete( int $id ) {
		global $wpdb;
		if ( ! self::exists( $id ) ) {
			return new WP_Error( 'stedica_crm_not_found', __( 'That record does not exist or you cannot see it.', 'stedica-crm' ), array( 'status' => 404 ) );
		}
		$wpdb->delete( Schema::table( 'contact_tags' ), array( 'tag_id' => $id ), array( '%d' ) );
		$wpdb->delete( Schema::table( 'tags' ), array( 'id' => $id ), array( '%d' ) );
		wp_cache_set_last_changed( 'stedica_crm_contacts' );
		Audit::record( 'deleted', 'tag', $id );
		return true;
	}

	/**
	 * Ids of tags by name, creating the missing ones. For imports.
	 *
	 * @param list<string> $names Names.
	 * @return list<int>
	 */
	public static function ensure( array $names ): array {
		$ids = array();
		foreach ( $names as $name ) {
			$name = mb_substr( sanitize_text_field( (string) $name ), 0, 100 );
			if ( '' === $name ) {
				continue;
			}
			$id = self::id_by_name( $name );
			if ( null === $id ) {
				$created = self::create( $name );
				$id      = is_wp_error( $created ) ? null : $created['id'];
			}
			if ( null !== $id ) {
				$ids[] = $id;
			}
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Whether every id is an existing tag.
	 *
	 * @param list<int> $ids Tag ids.
	 */
	public static function all_exist( array $ids ): bool {
		global $wpdb;
		$ids = array_values( array_unique( array_map( 'intval', $ids ) ) );
		if ( ! $ids ) {
			return true;
		}
		// By id alone: all() also counts every tag's contacts, which on a big site is slow.
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $placeholders is a list of %d.
		$found = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i WHERE id IN ({$placeholders})",
				array_merge( array( Schema::table( 'tags' ) ), $ids )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
		return count( $ids ) === $found;
	}

	/**
	 * Tags of a page of contacts, in one query.
	 *
	 * @param list<int> $contact_ids Contact ids.
	 * @return array<int, list<array{id: int, name: string, color: string}>>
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
				"SELECT ct.contact_id, t.id, t.name, t.color FROM %i AS ct INNER JOIN %i AS t ON t.id = ct.tag_id WHERE ct.contact_id IN ({$placeholders}) ORDER BY t.name ASC",
				array_merge( array( Schema::table( 'contact_tags' ), Schema::table( 'tags' ) ), $contact_ids )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row['contact_id'] ][] = array(
				'id'    => (int) $row['id'],
				'name'  => (string) $row['name'],
				'color' => (string) $row['color'],
			);
		}
		return $out;
	}

	/**
	 * Makes a contact's tags exactly the given set.
	 *
	 * @param int       $contact_id Contact id.
	 * @param list<int> $tag_ids    Tag ids.
	 */
	public static function set_for_contact( int $contact_id, array $tag_ids ): void {
		$current = array_column( self::for_contacts( array( $contact_id ) )[ $contact_id ] ?? array(), 'id' );
		$tag_ids = array_values( array_unique( array_map( 'intval', $tag_ids ) ) );
		foreach ( array_diff( $tag_ids, $current ) as $tag_id ) {
			self::attach( array( $contact_id ), $tag_id );
		}
		foreach ( array_diff( $current, $tag_ids ) as $tag_id ) {
			self::detach( array( $contact_id ), $tag_id );
		}
	}

	/**
	 * Adds a tag to contacts that do not have it.
	 *
	 * @param list<int> $contact_ids Contact ids.
	 * @param int       $tag_id      Tag id.
	 * @return list<int> Contacts that gained the tag.
	 */
	public static function attach( array $contact_ids, int $tag_id ): array {
		global $wpdb;
		$have  = self::contacts_with( $contact_ids, $tag_id );
		$added = array();
		$now   = current_time( 'mysql', true );
		foreach ( array_diff( array_map( 'intval', $contact_ids ), $have ) as $contact_id ) {
			$wpdb->insert(
				Schema::table( 'contact_tags' ),
				array(
					'contact_id' => $contact_id,
					'tag_id'     => $tag_id,
					'created_at' => $now,
				),
				array( '%d', '%d', '%s' )
			);
			$added[] = $contact_id;
		}
		if ( $added ) {
			wp_cache_set_last_changed( 'stedica_crm_contacts' );
			/**
			 * Fires after a tag is added to contacts.
			 *
			 * @param list<int> $added  Contacts that gained the tag.
			 * @param int       $tag_id Tag id.
			 */
			do_action( 'stedica_crm_tag_added', $added, $tag_id );
		}
		return $added;
	}

	/**
	 * Removes a tag from contacts.
	 *
	 * @param list<int> $contact_ids Contact ids.
	 * @param int       $tag_id      Tag id.
	 * @return list<int> Contacts that lost the tag.
	 */
	public static function detach( array $contact_ids, int $tag_id ): array {
		global $wpdb;
		$removed = self::contacts_with( $contact_ids, $tag_id );
		foreach ( $removed as $contact_id ) {
			$wpdb->delete(
				Schema::table( 'contact_tags' ),
				array(
					'contact_id' => $contact_id,
					'tag_id'     => $tag_id,
				),
				array( '%d', '%d' )
			);
		}
		if ( $removed ) {
			wp_cache_set_last_changed( 'stedica_crm_contacts' );
			/**
			 * Fires after a tag is removed from contacts.
			 *
			 * @param list<int> $removed Contacts that lost the tag.
			 * @param int       $tag_id  Tag id.
			 */
			do_action( 'stedica_crm_tag_removed', $removed, $tag_id );
		}
		return $removed;
	}

	/**
	 * Name of a tag, for timeline text.
	 *
	 * @param int $id Tag id.
	 */
	public static function name( int $id ): string {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT name FROM %i WHERE id = %d', Schema::table( 'tags' ), $id ) );
	}

	/**
	 * Moves a merged contact's tags to the contact it was merged into.
	 *
	 * @param int $from Merged contact.
	 * @param int $to   Surviving contact.
	 */
	public static function merge( int $from, int $to ): void {
		foreach ( array_column( self::for_contacts( array( $from ) )[ $from ] ?? array(), 'id' ) as $tag_id ) {
			self::attach( array( $to ), $tag_id );
		}
		self::delete_for_contact( $from );
	}

	/**
	 * Removes every tag from a contact (contact deleted).
	 *
	 * @param int $contact_id Contact id.
	 */
	public static function delete_for_contact( int $contact_id ): void {
		global $wpdb;
		$wpdb->delete( Schema::table( 'contact_tags' ), array( 'contact_id' => $contact_id ), array( '%d' ) );
	}

	/**
	 * Which of the given contacts have the tag.
	 *
	 * @param list<int> $contact_ids Contact ids.
	 * @param int       $tag_id      Tag id.
	 * @return list<int>
	 */
	private static function contacts_with( array $contact_ids, int $tag_id ): array {
		global $wpdb;
		$contact_ids = array_values( array_unique( array_filter( array_map( 'intval', $contact_ids ) ) ) );
		if ( ! $contact_ids ) {
			return array();
		}
		$placeholders = implode( ',', array_fill( 0, count( $contact_ids ), '%d' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $placeholders is a list of %d.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT contact_id FROM %i WHERE tag_id = %d AND contact_id IN ({$placeholders})",
				array_merge( array( Schema::table( 'contact_tags' ), $tag_id ), $contact_ids )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Id of a tag by name, case-insensitively.
	 *
	 * @param string $name Name.
	 */
	private static function id_by_name( string $name ): ?int {
		global $wpdb;
		$id = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE LOWER(name) = LOWER(%s)', Schema::table( 'tags' ), $name ) );
		return null === $id ? null : (int) $id;
	}

	/**
	 * Whether a tag exists.
	 *
	 * @param int $id Tag id.
	 */
	private static function exists( int $id ): bool {
		return self::all_exist( array( $id ) );
	}
}
// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
