<?php
/**
 * Saved segments.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\DB;

use Stedica\CRM\Audit\Audit;
use WP_Error;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own segments table; the list is small and read live.

/**
 * Named filters shared by the team. A segment stores its definition, never its members:
 * membership is computed when it is used, through the reader's own visibility scope.
 */
final class Repo_Segments {

	/**
	 * Every segment, alphabetical.
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function all(): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY name ASC', Schema::table( 'segments' ) ), ARRAY_A );
		return array_map( array( self::class, 'hydrate' ), (array) $rows );
	}

	/**
	 * One segment.
	 *
	 * @param int $id Segment id.
	 * @return array<string, mixed>|null
	 */
	public static function find( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', Schema::table( 'segments' ), $id ), ARRAY_A );
		return is_array( $row ) ? self::hydrate( $row ) : null;
	}

	/**
	 * Creates a segment.
	 *
	 * @param string $name       Name.
	 * @param mixed  $definition Definition.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function create( string $name, $definition ) {
		global $wpdb;
		$name = mb_substr( sanitize_text_field( $name ), 0, 190 );
		if ( '' === $name ) {
			return new WP_Error( 'stedica_crm_segment_name', __( 'A segment needs a name.', 'stedica-crm' ), array( 'status' => 400 ) );
		}
		$definition = Segment_Compiler::validate( $definition );
		if ( is_wp_error( $definition ) ) {
			return $definition;
		}
		$now  = current_time( 'mysql', true );
		$user = get_current_user_id();
		$wpdb->insert(
			Schema::table( 'segments' ),
			array(
				'name'        => $name,
				'object_type' => 'contact',
				'definition'  => wp_json_encode( $definition ),
				'created_by'  => $user > 0 ? $user : null,
				'created_at'  => $now,
				'updated_at'  => $now,
				'version'     => 1,
			),
			array( '%s', '%s', '%s', '%d', '%s', '%s', '%d' )
		);
		$id = (int) $wpdb->insert_id;
		Audit::record( 'created', 'segment', $id );
		return self::find( $id ) ?? new WP_Error( 'stedica_crm_db_error', __( 'The record could not be saved. Please try again.', 'stedica-crm' ), array( 'status' => 500 ) );
	}

	/**
	 * Renames a segment or changes its definition, if nobody changed it since `$version`.
	 *
	 * @param int                  $id      Segment id.
	 * @param array<string, mixed> $data    name, definition.
	 * @param int                  $version Version the editor loaded.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function update( int $id, array $data, int $version ) {
		global $wpdb;
		$current = self::find( $id );
		if ( null === $current ) {
			return new WP_Error( 'stedica_crm_not_found', __( 'That record does not exist or you cannot see it.', 'stedica-crm' ), array( 'status' => 404 ) );
		}
		$row = array();
		if ( array_key_exists( 'name', $data ) ) {
			$name = mb_substr( sanitize_text_field( (string) $data['name'] ), 0, 190 );
			if ( '' === $name ) {
				return new WP_Error( 'stedica_crm_segment_name', __( 'A segment needs a name.', 'stedica-crm' ), array( 'status' => 400 ) );
			}
			$row['name'] = $name;
		}
		if ( array_key_exists( 'definition', $data ) ) {
			$definition = Segment_Compiler::validate( $data['definition'] );
			if ( is_wp_error( $definition ) ) {
				return $definition;
			}
			$row['definition'] = wp_json_encode( $definition );
		}
		if ( ! $row ) {
			return $current;
		}
		$row['updated_at'] = current_time( 'mysql', true );
		$row['version']    = $version + 1;
		$updated           = $wpdb->update(
			Schema::table( 'segments' ),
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
		Audit::record( 'updated', 'segment', $id, array( 'fields' => array_keys( array_diff_key( $row, array_flip( array( 'updated_at', 'version' ) ) ) ) ) );
		return self::find( $id ) ?? $current;
	}

	/**
	 * Deletes a segment. Its contacts are untouched.
	 *
	 * @param int $id Segment id.
	 * @return true|WP_Error
	 */
	public static function delete( int $id ) {
		global $wpdb;
		if ( null === self::find( $id ) ) {
			return new WP_Error( 'stedica_crm_not_found', __( 'That record does not exist or you cannot see it.', 'stedica-crm' ), array( 'status' => 404 ) );
		}
		$wpdb->delete( Schema::table( 'segments' ), array( 'id' => $id ), array( '%d' ) );
		Audit::record( 'deleted', 'segment', $id );
		return true;
	}

	/**
	 * Casts a row.
	 *
	 * @param array<string, string|null> $row Raw row.
	 * @return array<string, mixed>
	 */
	private static function hydrate( array $row ): array {
		$definition = json_decode( (string) $row['definition'], true );
		return array(
			'id'         => (int) $row['id'],
			'name'       => (string) $row['name'],
			'definition' => is_array( $definition ) ? $definition : array(),
			'created_by' => null === $row['created_by'] ? null : (int) $row['created_by'],
			'updated_at' => (string) $row['updated_at'],
			'version'    => (int) $row['version'],
		);
	}
}
// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
