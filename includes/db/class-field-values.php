<?php
/**
 * Custom field values.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\DB;

use Stedica\CRM\Core\Field_Types;
use WP_Error;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own values table. Values are read with their record, whose cache group changes on every write.

/**
 * Values of custom fields for contacts and companies. One row per record and field;
 * clearing a value deletes its row.
 */
final class Field_Values {

	/**
	 * Validates submitted values against the record type's fields.
	 *
	 * @param string               $object_type contact or company.
	 * @param array<string, mixed> $values      Field key => submitted value.
	 * @return array<string, array<string, mixed>|null>|WP_Error Field key => columns to store (null clears).
	 */
	public static function prepare( string $object_type, array $values ) {
		$fields   = Repo_Fields::by_key( $object_type );
		$prepared = array();
		foreach ( $values as $key => $value ) {
			$key = (string) $key;
			if ( ! isset( $fields[ $key ] ) ) {
				return new WP_Error(
					'stedica_crm_unknown_field',
					/* translators: %s: field key. */
					sprintf( __( 'There is no field called %s.', 'stedica-crm' ), $key ),
					array( 'status' => 400 )
				);
			}
			$stored = Field_Types::store( $fields[ $key ], $value );
			if ( is_wp_error( $stored ) ) {
				return $stored;
			}
			$prepared[ $key ] = $stored;
		}
		return $prepared;
	}

	/**
	 * Keys whose prepared value differs from what is stored.
	 *
	 * @param string                                    $object_type contact or company.
	 * @param int                                       $object_id   Record id.
	 * @param array<string, array<string, mixed>|null> $prepared    Output of prepare().
	 * @return list<string>
	 */
	public static function changed( string $object_type, int $object_id, array $prepared ): array {
		$fields  = Repo_Fields::by_key( $object_type );
		$current = self::raw_for( $object_type, array( $object_id ) )[ $object_id ] ?? array();
		$changed = array();
		foreach ( $prepared as $key => $columns ) {
			$stored = $current[ $fields[ $key ]['id'] ] ?? null;
			if ( null === $columns || null === $stored ) {
				if ( ( null === $columns ) !== ( null === $stored ) ) {
					$changed[] = $key;
				}
				continue;
			}
			foreach ( $columns as $column => $value ) {
				if ( (string) $value !== (string) $stored[ $column ] && ! ( is_numeric( $value ) && is_numeric( $stored[ $column ] ) && (float) $value === (float) $stored[ $column ] ) ) {
					$changed[] = $key;
					break;
				}
			}
		}
		return $changed;
	}

	/**
	 * Stores prepared values.
	 *
	 * @param string                                    $object_type contact or company.
	 * @param int                                       $object_id   Record id.
	 * @param array<string, array<string, mixed>|null> $prepared    Output of prepare().
	 */
	public static function save( string $object_type, int $object_id, array $prepared ): void {
		global $wpdb;
		$fields = Repo_Fields::by_key( $object_type );
		$table  = Schema::table( 'field_values' );
		foreach ( $prepared as $key => $columns ) {
			$where = array(
				'object_type' => $object_type,
				'object_id'   => $object_id,
				'field_id'    => $fields[ $key ]['id'],
			);
			$wpdb->delete( $table, $where, array( '%s', '%d', '%d' ) );
			if ( null !== $columns ) {
				$wpdb->insert( $table, $where + $columns, array( '%s', '%d', '%d', '%s', '%s', '%f', '%s' ) );
			}
		}
	}

	/**
	 * API values for a page of records, in one query.
	 *
	 * @param string    $object_type contact or company.
	 * @param list<int> $object_ids  Record ids.
	 * @return array<int, array<string, mixed>> Record id => field key => value.
	 */
	public static function for_objects( string $object_type, array $object_ids ): array {
		$fields = array();
		foreach ( Repo_Fields::all( $object_type ) as $field ) {
			$fields[ $field['id'] ] = $field;
		}
		$values = array();
		foreach ( self::raw_for( $object_type, $object_ids ) as $object_id => $rows ) {
			foreach ( $rows as $field_id => $row ) {
				if ( isset( $fields[ $field_id ] ) ) {
					$values[ $object_id ][ $fields[ $field_id ]['key'] ] = Field_Types::read( $fields[ $field_id ], $row );
				}
			}
		}
		return $values;
	}

	/**
	 * Whether any stored value of a choice field uses one of the given options.
	 *
	 * @param array<string, mixed> $field   Field definition.
	 * @param list<string>         $options Option values.
	 */
	public static function uses_options( array $field, array $options ): bool {
		global $wpdb;
		foreach ( $options as $option ) {
			$pattern = 'multiselect' === $field['type'] ? '%|' . $wpdb->esc_like( $option ) . '|%' : $wpdb->esc_like( $option );
			if ( $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE field_id = %d AND value_text LIKE %s LIMIT 1', Schema::table( 'field_values' ), $field['id'], $pattern ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Deletes every value of a record.
	 *
	 * @param string $object_type contact or company.
	 * @param int    $object_id   Record id.
	 */
	public static function delete_object( string $object_type, int $object_id ): void {
		global $wpdb;
		$wpdb->delete(
			Schema::table( 'field_values' ),
			array(
				'object_type' => $object_type,
				'object_id'   => $object_id,
			),
			array( '%s', '%d' )
		);
	}

	/**
	 * Copies values from one record to another where the target has none (merges).
	 *
	 * @param string $object_type contact or company.
	 * @param int    $from        Source record.
	 * @param int    $to          Target record.
	 */
	public static function fill_missing( string $object_type, int $from, int $to ): void {
		global $wpdb;
		$rows   = self::raw_for( $object_type, array( $from, $to ) );
		$target = $rows[ $to ] ?? array();
		$table  = Schema::table( 'field_values' );
		foreach ( $rows[ $from ] ?? array() as $field_id => $row ) {
			if ( isset( $target[ $field_id ] ) ) {
				continue;
			}
			$wpdb->insert(
				$table,
				array(
					'object_type'  => $object_type,
					'object_id'    => $to,
					'field_id'     => $field_id,
					'value_text'   => $row['value_text'],
					'value_long'   => $row['value_long'],
					'value_number' => $row['value_number'],
					'value_date'   => $row['value_date'],
				),
				array( '%s', '%d', '%d', '%s', '%s', '%f', '%s' )
			);
		}
	}

	/**
	 * Stored rows for records, keyed by record id then field id.
	 *
	 * @param string    $object_type contact or company.
	 * @param list<int> $object_ids  Record ids.
	 * @return array<int, array<int, array<string, mixed>>>
	 */
	private static function raw_for( string $object_type, array $object_ids ): array {
		global $wpdb;
		$object_ids = array_values( array_unique( array_filter( array_map( 'intval', $object_ids ) ) ) );
		if ( ! $object_ids ) {
			return array();
		}
		$placeholders = implode( ',', array_fill( 0, count( $object_ids ), '%d' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $placeholders is a list of %d.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE object_type = %s AND object_id IN ({$placeholders})",
				array_merge( array( Schema::table( 'field_values' ), $object_type ), $object_ids )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row['object_id'] ][ (int) $row['field_id'] ] = $row;
		}
		return $out;
	}
}
// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
