<?php
/**
 * Lifecycle stages.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Core;

use Stedica\CRM\Audit\Audit;
use Stedica\CRM\DB\Schema;
use WP_Error;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery -- The plugin's own stages table; reads are cached and every write flushes the cache.

/**
 * Stages live in their own table so admins can rename, add, reorder and remove them.
 * A built-in stage with an empty label shows its translated default, so a Spanish site
 * reads "Prospecto" until someone renames it.
 */
final class Lifecycle {

	public const DEFAULT_STAGE = 'lead';

	/**
	 * The stages a new site starts with, in funnel order.
	 */
	public const BUILT_IN = array( 'subscriber', 'lead', 'mql', 'sql', 'opportunity', 'customer', 'evangelist', 'other' );

	private const CACHE_GROUP = 'stedica_crm_stages';

	/**
	 * Rows for this request.
	 *
	 * @var list<array{key: string, label: string}>|null
	 */
	private static ?array $rows = null;

	/**
	 * Stage keys in order.
	 *
	 * @return list<string>
	 */
	public static function keys(): array {
		return array_column( self::rows(), 'key' );
	}

	/**
	 * Stages with display labels. Call only after init.
	 *
	 * @return list<array{value: string, label: string}>
	 */
	public static function stages(): array {
		$stages = array();
		foreach ( self::rows() as $row ) {
			$stages[] = array(
				'value' => $row['key'],
				'label' => '' !== $row['label'] ? $row['label'] : self::default_label( $row['key'] ),
			);
		}
		return $stages;
	}

	/**
	 * The stage new contacts get: "lead" while it exists, otherwise the first stage.
	 */
	public static function default_key(): string {
		$keys = self::keys();
		return in_array( self::DEFAULT_STAGE, $keys, true ) ? self::DEFAULT_STAGE : (string) ( $keys[0] ?? self::DEFAULT_STAGE );
	}

	/**
	 * The translated label of a built-in stage; other keys are returned as they are.
	 *
	 * @param string $key Stage key.
	 */
	public static function default_label( string $key ): string {
		$labels = array(
			'subscriber'  => __( 'Subscriber', 'stedica-crm' ),
			'lead'        => __( 'Lead', 'stedica-crm' ),
			'mql'         => __( 'Marketing qualified', 'stedica-crm' ),
			'sql'         => __( 'Sales qualified', 'stedica-crm' ),
			'opportunity' => __( 'Opportunity', 'stedica-crm' ),
			'customer'    => __( 'Customer', 'stedica-crm' ),
			'evangelist'  => __( 'Evangelist', 'stedica-crm' ),
			'other'       => __( 'Other', 'stedica-crm' ),
		);
		return $labels[ $key ] ?? $key;
	}

	/**
	 * Inserts the built-in stages into an empty table. Migration step.
	 */
	public static function seed(): void {
		global $wpdb;
		$table = Schema::table( 'lifecycle_stages' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching -- Migration check.
		if ( (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) ) > 0 ) {
			return;
		}
		$now = current_time( 'mysql', true );
		foreach ( self::BUILT_IN as $position => $key ) {
			$wpdb->insert(
				$table,
				array(
					'stage_key'  => $key,
					'label'      => '',
					'position'   => $position,
					'created_at' => $now,
				),
				array( '%s', '%s', '%d', '%s' )
			);
		}
		self::flush();
	}

	/**
	 * Replaces the stage list.
	 *
	 * @param list<array{key?: string, label?: string}> $stages   The whole list, in order. Entries without a key are new.
	 * @param array<string, string>                     $reassign Removed key => key its contacts move to.
	 * @return list<array{value: string, label: string}>|WP_Error The stages after the change.
	 */
	public static function save( array $stages, array $reassign ) {
		global $wpdb;
		$current = self::keys();
		$next    = array();
		foreach ( $stages as $stage ) {
			$label = mb_substr( sanitize_text_field( (string) ( $stage['label'] ?? '' ) ), 0, 100 );
			$key   = sanitize_key( (string) ( $stage['key'] ?? '' ) );
			if ( '' === $key ) {
				if ( '' === $label ) {
					return new WP_Error( 'stedica_crm_stage_label', __( 'Every new stage needs a name.', 'stedica-crm' ), array( 'status' => 400 ) );
				}
				$taken = array_merge( $current, array_column( $next, 'key' ) );
				$key   = self::built_in_key_for( $label, $taken ) ?? self::unique_key( $label, $taken );
			} elseif ( ! in_array( $key, $current, true ) ) {
				return new WP_Error( 'stedica_crm_stage_unknown', __( 'That stage no longer exists. Reload and try again.', 'stedica-crm' ), array( 'status' => 409 ) );
			}
			if ( in_array( $key, array_column( $next, 'key' ), true ) ) {
				continue;
			}
			// A built-in stage renamed back to its default keeps following translations.
			if ( in_array( $key, self::BUILT_IN, true ) && self::default_label( $key ) === $label ) {
				$label = '';
			}
			$next[] = array(
				'key'   => $key,
				'label' => $label,
			);
		}
		if ( ! $next ) {
			return new WP_Error( 'stedica_crm_stage_empty', __( 'Keep at least one stage.', 'stedica-crm' ), array( 'status' => 400 ) );
		}

		$kept    = array_column( $next, 'key' );
		$removed = array_values( array_diff( $current, $kept ) );
		foreach ( $removed as $key ) {
			$target = (string) ( $reassign[ $key ] ?? '' );
			if ( ! in_array( $target, $kept, true ) ) {
				return new WP_Error(
					'stedica_crm_stage_reassign',
					__( 'Choose a stage for the contacts in each stage you remove.', 'stedica-crm' ),
					array(
						'status'  => 400,
						'removed' => $removed,
					)
				);
			}
		}

		$table    = Schema::table( 'lifecycle_stages' );
		$contacts = Schema::table( 'contacts' );
		$now      = current_time( 'mysql', true );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching -- Writes; the caches are flushed below.
		foreach ( $removed as $key ) {
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET lifecycle_stage = %s WHERE lifecycle_stage = %s', $contacts, $reassign[ $key ], $key ) );
			$wpdb->delete( $table, array( 'stage_key' => $key ), array( '%s' ) );
		}
		foreach ( $next as $position => $stage ) {
			if ( in_array( $stage['key'], $current, true ) ) {
				$wpdb->update(
					$table,
					array(
						'label'    => $stage['label'],
						'position' => $position,
					),
					array( 'stage_key' => $stage['key'] ),
					array( '%s', '%d' ),
					array( '%s' )
				);
			} else {
				$wpdb->insert(
					$table,
					array(
						'stage_key'  => $stage['key'],
						'label'      => $stage['label'],
						'position'   => $position,
						'created_at' => $now,
					),
					array( '%s', '%s', '%d', '%s' )
				);
			}
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( $removed ) {
			wp_cache_set_last_changed( 'stedica_crm_contacts' );
		}
		self::flush();
		Audit::record( 'stages_updated', 'settings', null, array( 'removed' => $removed ) );
		return self::stages();
	}

	/**
	 * Forgets cached stages.
	 */
	public static function flush(): void {
		self::$rows = null;
		wp_cache_set_last_changed( self::CACHE_GROUP );
	}

	/**
	 * Stage rows, from the request cache, the object cache or the table.
	 *
	 * @return list<array{key: string, label: string}>
	 */
	private static function rows(): array {
		global $wpdb;
		if ( null !== self::$rows ) {
			return self::$rows;
		}
		$cache_key = 'rows:' . wp_cache_get_last_changed( self::CACHE_GROUP );
		$rows      = wp_cache_get( $cache_key, self::CACHE_GROUP );
		if ( ! is_array( $rows ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching -- Cached just below.
			$result = $wpdb->get_results( $wpdb->prepare( 'SELECT stage_key, label FROM %i ORDER BY position ASC, id ASC', Schema::table( 'lifecycle_stages' ) ), ARRAY_A );
			$rows   = array();
			foreach ( (array) $result as $row ) {
				$rows[] = array(
					'key'   => (string) $row['stage_key'],
					'label' => (string) $row['label'],
				);
			}
			wp_cache_set( $cache_key, $rows, self::CACHE_GROUP );
		}
		if ( ! $rows ) {
			// Before the migration has run, fall back to the built-in list.
			$rows = array_map(
				static fn( $key ) => array(
					'key'   => $key,
					'label' => '',
				),
				self::BUILT_IN
			);
		}
		self::$rows = $rows;
		return $rows;
	}

	/**
	 * The key of a removed built-in stage whose default label matches, so re-adding
	 * "Marketing qualified" restores `mql` and its translations rather than inventing a key.
	 *
	 * @param string       $label Stage name.
	 * @param list<string> $taken Keys in use.
	 */
	private static function built_in_key_for( string $label, array $taken ): ?string {
		foreach ( self::BUILT_IN as $key ) {
			if ( ! in_array( $key, $taken, true ) && 0 === strcasecmp( self::default_label( $key ), $label ) ) {
				return $key;
			}
		}
		return null;
	}

	/**
	 * A key derived from a label that is not already taken.
	 *
	 * @param string       $label Stage name.
	 * @param list<string> $taken Keys in use.
	 */
	private static function unique_key( string $label, array $taken ): string {
		$base = substr( sanitize_key( str_replace( ' ', '_', remove_accents( $label ) ) ), 0, 32 );
		$base = '' === $base ? 'stage' : $base;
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
