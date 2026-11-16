<?php
/**
 * Custom field definitions.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\DB;

use Stedica\CRM\Audit\Audit;
use Stedica\CRM\Core\Field_Types;
use WP_Error;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery -- The plugin's own fields table; reads are cached and every write flushes the cache group.

/**
 * Field definitions per record type. A field's key and type are fixed once created:
 * values already stored in typed columns would otherwise change meaning.
 */
final class Repo_Fields {

	public const OBJECT_TYPES = array( 'contact', 'company', 'deal' );

	private const CACHE_GROUP = 'stedica_crm_fields';

	/**
	 * Fields of a record type, in display order.
	 *
	 * @param string $object_type contact or company.
	 * @return list<array{id: int, object_type: string, key: string, label: string, type: string, options: list<array{value: string, label: string}>, position: int, is_sensitive: bool}>
	 */
	public static function all( string $object_type ): array {
		global $wpdb;
		$cache_key = $object_type . ':' . wp_cache_get_last_changed( self::CACHE_GROUP );
		$fields    = wp_cache_get( $cache_key, self::CACHE_GROUP );
		if ( is_array( $fields ) ) {
			return $fields;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching -- Cached just below.
		$rows   = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE object_type = %s ORDER BY position ASC, id ASC', Schema::table( 'fields' ), $object_type ), ARRAY_A );
		$fields = array_map( array( self::class, 'hydrate' ), (array) $rows );
		wp_cache_set( $cache_key, $fields, self::CACHE_GROUP );
		return $fields;
	}

	/**
	 * Fields of a record type keyed by field key.
	 *
	 * @param string $object_type contact or company.
	 * @return array<string, array<string, mixed>>
	 */
	public static function by_key( string $object_type ): array {
		$fields = array();
		foreach ( self::all( $object_type ) as $field ) {
			$fields[ $field['key'] ] = $field;
		}
		return $fields;
	}

	/**
	 * One field.
	 *
	 * @param int $id Field id.
	 * @return array<string, mixed>|null
	 */
	public static function find( int $id ): ?array {
		foreach ( self::OBJECT_TYPES as $type ) {
			foreach ( self::all( $type ) as $field ) {
				if ( $field['id'] === $id ) {
					return $field;
				}
			}
		}
		return null;
	}

	/**
	 * Creates a field.
	 *
	 * @param array<string, mixed> $data object_type, label, type, options, is_sensitive.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function create( array $data ) {
		global $wpdb;
		$object_type = (string) ( $data['object_type'] ?? 'contact' );
		if ( ! in_array( $object_type, self::OBJECT_TYPES, true ) ) {
			return new WP_Error( 'stedica_crm_field_object', __( 'Fields can be added to contacts, companies or deals.', 'stedica-crm' ), array( 'status' => 400 ) );
		}
		$type = (string) ( $data['type'] ?? '' );
		if ( ! in_array( $type, Field_Types::TYPES, true ) ) {
			return new WP_Error( 'stedica_crm_field_type', __( 'Choose a field type from the list.', 'stedica-crm' ), array( 'status' => 400 ) );
		}
		$label = mb_substr( sanitize_text_field( (string) ( $data['label'] ?? '' ) ), 0, 190 );
		if ( '' === $label ) {
			return new WP_Error( 'stedica_crm_field_label', __( 'A field needs a name.', 'stedica-crm' ), array( 'status' => 400 ) );
		}
		$options = self::clean_options( $type, $data['options'] ?? array() );
		if ( is_wp_error( $options ) ) {
			return $options;
		}
		$existing = self::all( $object_type );
		$now      = current_time( 'mysql', true );
		$wpdb->insert(
			Schema::table( 'fields' ),
			array(
				'object_type'  => $object_type,
				'field_key'    => self::unique_key( $label, array_column( $existing, 'key' ) ),
				'label'        => $label,
				'type'         => $type,
				'options'      => $options ? wp_json_encode( $options ) : null,
				'position'     => count( $existing ),
				'is_sensitive' => empty( $data['is_sensitive'] ) ? 0 : 1,
				'created_at'   => $now,
				'updated_at'   => $now,
			),
			array( '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%s', '%s' )
		);
		$id = (int) $wpdb->insert_id;
		wp_cache_set_last_changed( self::CACHE_GROUP );
		Audit::record( 'created', 'field', $id );
		return self::find( $id ) ?? new WP_Error( 'stedica_crm_db_error', __( 'The record could not be saved. Please try again.', 'stedica-crm' ), array( 'status' => 500 ) );
	}

	/**
	 * Updates a field's label, options, sensitivity or position. Key and type never change.
	 *
	 * @param int                  $id   Field id.
	 * @param array<string, mixed> $data Changes.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function update( int $id, array $data ) {
		global $wpdb;
		$field = self::find( $id );
		if ( null === $field ) {
			return new WP_Error( 'stedica_crm_not_found', __( 'That record does not exist or you cannot see it.', 'stedica-crm' ), array( 'status' => 404 ) );
		}
		$row = array();
		if ( array_key_exists( 'label', $data ) ) {
			$label = mb_substr( sanitize_text_field( (string) $data['label'] ), 0, 190 );
			if ( '' === $label ) {
				return new WP_Error( 'stedica_crm_field_label', __( 'A field needs a name.', 'stedica-crm' ), array( 'status' => 400 ) );
			}
			$row['label'] = $label;
		}
		if ( array_key_exists( 'options', $data ) ) {
			$options = self::clean_options( $field['type'], $data['options'] );
			if ( is_wp_error( $options ) ) {
				return $options;
			}
			// Removing an option that values still use would orphan them.
			$removed = array_diff( Field_Types::option_values( $field ), array_column( $options, 'value' ) );
			if ( $removed && Field_Values::uses_options( $field, $removed ) ) {
				return new WP_Error( 'stedica_crm_option_in_use', __( 'Some records still use an option you removed. Change them first, or keep the option.', 'stedica-crm' ), array( 'status' => 409 ) );
			}
			$row['options'] = $options ? wp_json_encode( $options ) : null;
		}
		if ( array_key_exists( 'is_sensitive', $data ) ) {
			$row['is_sensitive'] = rest_sanitize_boolean( is_scalar( $data['is_sensitive'] ) ? (string) $data['is_sensitive'] : '' ) ? 1 : 0;
		}
		if ( array_key_exists( 'position', $data ) ) {
			$row['position'] = max( 0, (int) $data['position'] );
		}
		if ( ! $row ) {
			return $field;
		}
		$row['updated_at'] = current_time( 'mysql', true );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching -- A write; the cache group is invalidated right after.
		$wpdb->update( Schema::table( 'fields' ), $row, array( 'id' => $id ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.NoCaching
		wp_cache_set_last_changed( self::CACHE_GROUP );
		Audit::record( 'updated', 'field', $id, array( 'fields' => array_keys( $row ) ) );
		return self::find( $id ) ?? $field;
	}

	/**
	 * Deletes a field and every value stored in it.
	 *
	 * @param int $id Field id.
	 * @return true|WP_Error
	 */
	public static function delete( int $id ) {
		global $wpdb;
		if ( null === self::find( $id ) ) {
			return new WP_Error( 'stedica_crm_not_found', __( 'That record does not exist or you cannot see it.', 'stedica-crm' ), array( 'status' => 404 ) );
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching -- Writes; the cache group is invalidated right after.
		$wpdb->delete( Schema::table( 'field_values' ), array( 'field_id' => $id ), array( '%d' ) );
		$wpdb->delete( Schema::table( 'fields' ), array( 'id' => $id ), array( '%d' ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.NoCaching
		wp_cache_set_last_changed( self::CACHE_GROUP );
		Audit::record( 'deleted', 'field', $id );
		return true;
	}

	/**
	 * Casts a row.
	 *
	 * @param array<string, string|null> $row Raw row.
	 * @return array<string, mixed>
	 */
	private static function hydrate( array $row ): array {
		$options = json_decode( (string) $row['options'], true );
		return array(
			'id'           => (int) $row['id'],
			'object_type'  => (string) $row['object_type'],
			'key'          => (string) $row['field_key'],
			'label'        => (string) $row['label'],
			'type'         => (string) $row['type'],
			'options'      => is_array( $options ) ? array_values( $options ) : array(),
			'position'     => (int) $row['position'],
			'is_sensitive' => '1' === (string) $row['is_sensitive'],
		);
	}

	/**
	 * Normalises submitted options: labels in, `{value, label}` pairs out. Values stay
	 * stable when an option is renamed, because existing pairs keep their value.
	 *
	 * @param string $type    Field type.
	 * @param mixed  $options List of labels or of `{value?, label}` pairs.
	 * @return list<array{value: string, label: string}>|WP_Error
	 */
	private static function clean_options( string $type, $options ) {
		if ( ! in_array( $type, array( 'select', 'multiselect' ), true ) ) {
			return array();
		}
		$clean = array();
		foreach ( array_slice( (array) $options, 0, 400 ) as $option ) {
			if ( count( $clean ) >= 200 ) {
				break;
			}
			$label = mb_substr( sanitize_text_field( is_array( $option ) ? (string) ( $option['label'] ?? '' ) : (string) $option ), 0, 100 );
			if ( '' === $label ) {
				continue;
			}
			$value = is_array( $option ) && ! empty( $option['value'] ) ? sanitize_key( (string) $option['value'] ) : '';
			if ( '' === $value ) {
				$value = self::unique_key( $label, array_column( $clean, 'value' ) );
			}
			if ( in_array( $value, array_column( $clean, 'value' ), true ) ) {
				continue;
			}
			$clean[] = array(
				'value' => $value,
				'label' => $label,
			);
		}
		if ( ! $clean ) {
			return new WP_Error( 'stedica_crm_field_options', __( 'A choice field needs at least one option.', 'stedica-crm' ), array( 'status' => 400 ) );
		}
		return array_slice( $clean, 0, 200 );
	}

	/**
	 * A key derived from a label that is not already taken.
	 *
	 * @param string       $label Name.
	 * @param list<string> $taken Keys in use.
	 */
	private static function unique_key( string $label, array $taken ): string {
		$base = substr( sanitize_key( str_replace( array( ' ', '-' ), '_', remove_accents( $label ) ) ), 0, 48 );
		$base = '' === $base ? 'field' : $base;
		$key  = $base;
		$i    = 2;
		while ( in_array( $key, $taken, true ) ) {
			$key = $base . '_' . $i;
			++$i;
		}
		return $key;
	}
}
// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery
