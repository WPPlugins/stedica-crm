<?php
/**
 * Sales pipelines and their stages.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Core;

use Stedica\CRM\Audit\Audit;
use Stedica\CRM\DB\Schema;
use WP_Error;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery -- The plugin's own pipeline tables; reads are cached and every write flushes the cache.

/**
 * Any number of pipelines, each an ordered list of stages with a win probability. A deal
 * sits in one stage of one pipeline; whether it was won or lost is its outcome, not a
 * stage, so closed deals leave the board but reports still know where they ended.
 *
 * The seeded pipeline and its stages carry keys and empty names, and show translated
 * defaults until someone renames them, the same way lifecycle stages do.
 */
final class Pipelines {

	public const BUILT_IN_PIPELINE = 'sales';

	/**
	 * The stages a new site starts with, in order, with their win probability.
	 */
	public const BUILT_IN_STAGES = array(
		'qualified'   => 10,
		'meeting'     => 25,
		'proposal'    => 50,
		'negotiation' => 75,
		'commitment'  => 90,
	);

	private const CACHE_GROUP = 'stedica_crm_pipelines';

	/**
	 * Raw rows for this request.
	 *
	 * @var list<array{id: int, key: string, name: string, stages: list<array{id: int, key: string, name: string, probability: int}>}>|null
	 */
	private static ?array $rows = null;

	/**
	 * Every pipeline with its stages, in order, with display names. Call only after init.
	 *
	 * @return list<array{id: int, key: string, name: string, stages: list<array{id: int, pipeline_id: int, key: string, name: string, probability: int}>}>
	 */
	public static function all(): array {
		$pipelines = array();
		foreach ( self::rows() as $row ) {
			$stages = array();
			foreach ( $row['stages'] as $stage ) {
				$stages[] = array(
					'id'          => $stage['id'],
					'pipeline_id' => $row['id'],
					'key'         => $stage['key'],
					'name'        => '' !== $stage['name'] ? $stage['name'] : self::default_stage_name( $stage['key'] ),
					'probability' => $stage['probability'],
				);
			}
			$pipelines[] = array(
				'id'     => $row['id'],
				'key'    => $row['key'],
				'name'   => '' !== $row['name'] ? $row['name'] : self::default_pipeline_name( $row['key'] ),
				'stages' => $stages,
			);
		}
		return $pipelines;
	}

	/**
	 * One pipeline, or null.
	 *
	 * @param int $id Pipeline id.
	 * @return array{id: int, key: string, name: string, stages: list<array{id: int, pipeline_id: int, key: string, name: string, probability: int}>}|null
	 */
	public static function find( int $id ): ?array {
		foreach ( self::all() as $pipeline ) {
			if ( $pipeline['id'] === $id ) {
				return $pipeline;
			}
		}
		return null;
	}

	/**
	 * One stage with its pipeline id, or null.
	 *
	 * @param int $stage_id Stage id.
	 * @return array{id: int, pipeline_id: int, key: string, name: string, probability: int}|null
	 */
	public static function stage( int $stage_id ): ?array {
		foreach ( self::all() as $pipeline ) {
			foreach ( $pipeline['stages'] as $stage ) {
				if ( $stage['id'] === $stage_id ) {
					return $stage;
				}
			}
		}
		return null;
	}

	/**
	 * The pipeline new deals go to when none is given: the first one.
	 */
	public static function default_id(): int {
		return (int) ( self::rows()[0]['id'] ?? 0 );
	}

	/**
	 * A pipeline's first stage, where new deals start.
	 *
	 * @param int $pipeline_id Pipeline id.
	 */
	public static function first_stage( int $pipeline_id ): ?int {
		foreach ( self::rows() as $row ) {
			if ( $row['id'] === $pipeline_id ) {
				return $row['stages'][0]['id'] ?? null;
			}
		}
		return null;
	}

	/**
	 * The translated name of the built-in pipeline.
	 *
	 * @param string $key Pipeline key.
	 */
	public static function default_pipeline_name( string $key ): string {
		return self::BUILT_IN_PIPELINE === $key ? __( 'Sales pipeline', 'stedica-crm' ) : $key;
	}

	/**
	 * The translated name of a built-in stage; other keys come back as they are.
	 *
	 * @param string $key Stage key.
	 */
	public static function default_stage_name( string $key ): string {
		$names = array(
			'qualified'   => __( 'Qualified', 'stedica-crm' ),
			'meeting'     => __( 'Meeting held', 'stedica-crm' ),
			'proposal'    => __( 'Proposal sent', 'stedica-crm' ),
			'negotiation' => __( 'Negotiation', 'stedica-crm' ),
			'commitment'  => __( 'Verbal yes', 'stedica-crm' ),
		);
		return $names[ $key ] ?? $key;
	}

	/**
	 * Creates the sales pipeline on a site that has none. Migration step.
	 */
	public static function seed(): void {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching -- Migration check.
		$existing = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', Schema::table( 'pipelines' ) ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( $existing > 0 ) {
			return;
		}
		$now = current_time( 'mysql', true );
		$wpdb->insert(
			Schema::table( 'pipelines' ),
			array(
				'pipeline_key' => self::BUILT_IN_PIPELINE,
				'name'         => '',
				'position'     => 0,
				'created_at'   => $now,
				'updated_at'   => $now,
			),
			array( '%s', '%s', '%d', '%s', '%s' )
		);
		$pipeline_id = (int) $wpdb->insert_id;
		$position    = 0;
		foreach ( self::BUILT_IN_STAGES as $key => $probability ) {
			self::insert_stage( $pipeline_id, $key, '', $probability, $position++ );
		}
		self::flush();
	}

	/**
	 * Adds a pipeline. Without stages it starts with copies of the built-in ones.
	 *
	 * @param string                                          $name   Pipeline name.
	 * @param list<array{name?: string, probability?: mixed}> $stages Stages in order.
	 * @return array<string, mixed>|WP_Error The new pipeline.
	 */
	public static function create( string $name, array $stages ) {
		global $wpdb;
		$name = mb_substr( sanitize_text_field( $name ), 0, 100 );
		if ( '' === $name ) {
			return self::error( 'stedica_crm_pipeline_name', __( 'A pipeline needs a name.', 'stedica-crm' ) );
		}
		if ( ! $stages ) {
			foreach ( self::BUILT_IN_STAGES as $key => $probability ) {
				$stages[] = array(
					'name'        => self::default_stage_name( $key ),
					'probability' => $probability,
				);
			}
		}
		$clean = self::clean_stages( $stages );
		if ( is_wp_error( $clean ) ) {
			return $clean;
		}
		$now = current_time( 'mysql', true );
		$wpdb->insert(
			Schema::table( 'pipelines' ),
			array(
				'pipeline_key' => '',
				'name'         => $name,
				'position'     => count( self::rows() ),
				'created_at'   => $now,
				'updated_at'   => $now,
			),
			array( '%s', '%s', '%d', '%s', '%s' )
		);
		$id = (int) $wpdb->insert_id;
		foreach ( $clean as $position => $stage ) {
			self::insert_stage( $id, '', $stage['name'], $stage['probability'], $position );
		}
		self::flush();
		Audit::record( 'created', 'pipeline', $id );
		return self::find( $id ) ?? self::error( 'stedica_crm_db_error', __( 'The record could not be saved. Please try again.', 'stedica-crm' ), 500 );
	}

	/**
	 * Renames a pipeline and replaces its stage list.
	 *
	 * @param int                                                       $id       Pipeline id.
	 * @param string                                                    $name     New name.
	 * @param list<array{id?: mixed, name?: string, probability?: mixed}> $stages   The whole list, in order. Entries without an id are new.
	 * @param array<int|string, mixed>                                  $reassign Removed stage id => stage id its deals move to.
	 * @return array<string, mixed>|WP_Error The pipeline after the change.
	 */
	public static function save( int $id, string $name, array $stages, array $reassign ) {
		global $wpdb;
		$row = self::row( $id );
		if ( null === $row ) {
			return self::error( 'stedica_crm_not_found', __( 'That record does not exist or you cannot see it.', 'stedica-crm' ), 404 );
		}
		$name = mb_substr( sanitize_text_field( $name ), 0, 100 );
		if ( '' === $name ) {
			return self::error( 'stedica_crm_pipeline_name', __( 'A pipeline needs a name.', 'stedica-crm' ) );
		}
		if ( '' !== $row['key'] && self::default_pipeline_name( $row['key'] ) === $name ) {
			$name = '';
		}

		$current = array_column( $row['stages'], null, 'id' );
		$clean   = self::clean_stages( $stages );
		if ( is_wp_error( $clean ) ) {
			return $clean;
		}
		foreach ( $clean as $stage ) {
			if ( null !== $stage['id'] && ! isset( $current[ $stage['id'] ] ) ) {
				return self::error( 'stedica_crm_stage_unknown', __( 'That stage no longer exists. Reload and try again.', 'stedica-crm' ), 409 );
			}
		}

		$kept    = array_values( array_filter( array_column( $clean, 'id' ) ) );
		$removed = array_values( array_diff( array_keys( $current ), $kept ) );
		$deals   = Schema::table( 'deals' );
		foreach ( $removed as $stage_id ) {
			$target = (int) ( $reassign[ $stage_id ] ?? 0 );
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching -- Live count before a destructive change.
			$count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE stage_id = %d', $deals, $stage_id ) );
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.NoCaching
			if ( $count > 0 && ! in_array( $target, $kept, true ) ) {
				return new WP_Error(
					'stedica_crm_stage_reassign',
					__( 'Choose a stage for the deals in each stage you remove.', 'stedica-crm' ),
					array(
						'status'  => 400,
						'removed' => $removed,
					)
				);
			}
		}

		$table = Schema::table( 'pipeline_stages' );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching -- Writes; the caches are flushed below.
		foreach ( $removed as $stage_id ) {
			$target = (int) ( $reassign[ $stage_id ] ?? 0 );
			if ( $target > 0 ) {
				$wpdb->query( $wpdb->prepare( 'UPDATE %i SET stage_id = %d WHERE stage_id = %d', $deals, $target, $stage_id ) );
			}
			$wpdb->delete( $table, array( 'id' => $stage_id ), array( '%d' ) );
		}
		foreach ( $clean as $position => $stage ) {
			if ( null === $stage['id'] ) {
				self::insert_stage( $id, '', $stage['name'], $stage['probability'], $position );
				continue;
			}
			$key        = $current[ $stage['id'] ]['key'];
			$stage_name = '' !== $key && self::default_stage_name( $key ) === $stage['name'] ? '' : $stage['name'];
			$wpdb->update(
				$table,
				array(
					'name'        => $stage_name,
					'probability' => $stage['probability'],
					'position'    => $position,
				),
				array( 'id' => $stage['id'] ),
				array( '%s', '%d', '%d' ),
				array( '%d' )
			);
		}
		$wpdb->update(
			Schema::table( 'pipelines' ),
			array(
				'name'       => $name,
				'updated_at' => current_time( 'mysql', true ),
			),
			array( 'id' => $id ),
			array( '%s', '%s' ),
			array( '%d' )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( $removed ) {
			wp_cache_set_last_changed( 'stedica_crm_deals' );
		}
		self::flush();
		Audit::record( 'updated', 'pipeline', $id, array( 'removed' => $removed ) );
		return self::find( $id ) ?? self::error( 'stedica_crm_not_found', __( 'That record does not exist or you cannot see it.', 'stedica-crm' ), 404 );
	}

	/**
	 * Deletes a pipeline. Its deals, open or closed, move to a stage of another pipeline.
	 *
	 * @param int $id      Pipeline id.
	 * @param int $move_to Stage (in another pipeline) for its deals; needed only if it has any.
	 * @return true|WP_Error
	 */
	public static function delete( int $id, int $move_to ) {
		global $wpdb;
		if ( null === self::row( $id ) ) {
			return self::error( 'stedica_crm_not_found', __( 'That record does not exist or you cannot see it.', 'stedica-crm' ), 404 );
		}
		if ( count( self::rows() ) < 2 ) {
			return self::error( 'stedica_crm_pipeline_last', __( 'Keep at least one pipeline.', 'stedica-crm' ) );
		}
		$deals = Schema::table( 'deals' );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching -- Live count before a destructive change.
		$count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE pipeline_id = %d', $deals, $id ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.NoCaching
		$target = $count > 0 ? self::stage( $move_to ) : null;
		if ( $count > 0 && ( null === $target || $target['pipeline_id'] === $id ) ) {
			return self::error( 'stedica_crm_pipeline_move', __( 'Choose a stage in another pipeline for this pipeline\'s deals.', 'stedica-crm' ) );
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching -- Writes; the caches are flushed below.
		if ( null !== $target ) {
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET pipeline_id = %d, stage_id = %d WHERE pipeline_id = %d', $deals, $target['pipeline_id'], $target['id'], $id ) );
			wp_cache_set_last_changed( 'stedica_crm_deals' );
		}
		$wpdb->delete( Schema::table( 'pipeline_stages' ), array( 'pipeline_id' => $id ), array( '%d' ) );
		$wpdb->delete( Schema::table( 'pipelines' ), array( 'id' => $id ), array( '%d' ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.NoCaching
		self::flush();
		Audit::record( 'deleted', 'pipeline', $id, array( 'moved' => $count ) );
		return true;
	}

	/**
	 * Reasons offered when a deal is marked lost: the site's own list, or the defaults.
	 *
	 * @return list<string>
	 */
	public static function lost_reasons(): array {
		$saved = Settings::get( 'lost_reasons' );
		if ( is_array( $saved ) && $saved ) {
			return $saved;
		}
		return array(
			__( 'Price', 'stedica-crm' ),
			__( 'Chose a competitor', 'stedica-crm' ),
			__( 'No budget', 'stedica-crm' ),
			__( 'No decision or went quiet', 'stedica-crm' ),
			__( 'Timing', 'stedica-crm' ),
			__( 'Not a good fit', 'stedica-crm' ),
		);
	}

	/**
	 * Forgets cached pipelines.
	 */
	public static function flush(): void {
		self::$rows = null;
		wp_cache_set_last_changed( self::CACHE_GROUP );
	}

	/**
	 * Validates a submitted stage list.
	 *
	 * @param list<array{id?: mixed, name?: string, probability?: mixed}> $stages Stages in order.
	 * @return list<array{id: int|null, name: string, probability: int}>|WP_Error
	 */
	private static function clean_stages( array $stages ) {
		$clean = array();
		$seen  = array();
		foreach ( $stages as $stage ) {
			$id   = isset( $stage['id'] ) && (int) $stage['id'] > 0 ? (int) $stage['id'] : null;
			$name = mb_substr( sanitize_text_field( (string) ( $stage['name'] ?? '' ) ), 0, 100 );
			if ( null !== $id && isset( $seen[ $id ] ) ) {
				continue;
			}
			if ( '' === $name ) {
				return self::error( 'stedica_crm_stage_label', __( 'Every stage needs a name.', 'stedica-crm' ) );
			}
			$probability = $stage['probability'] ?? 0;
			if ( ! is_numeric( $probability ) || (int) $probability < 0 || (int) $probability > 100 ) {
				return self::error( 'stedica_crm_stage_probability', __( 'A win probability is a number from 0 to 100.', 'stedica-crm' ) );
			}
			if ( null !== $id ) {
				$seen[ $id ] = true;
			}
			$clean[] = array(
				'id'          => $id,
				'name'        => $name,
				'probability' => (int) $probability,
			);
		}
		if ( ! $clean ) {
			return self::error( 'stedica_crm_stage_empty', __( 'Keep at least one stage.', 'stedica-crm' ) );
		}
		if ( count( $clean ) > 30 ) {
			return self::error( 'stedica_crm_stage_many', __( 'A pipeline can have at most 30 stages.', 'stedica-crm' ) );
		}
		return $clean;
	}

	/**
	 * Inserts one stage row.
	 *
	 * @param int    $pipeline_id Pipeline.
	 * @param string $key         Built-in key, or empty.
	 * @param string $name        Name, or empty for a built-in default.
	 * @param int    $probability Win probability.
	 * @param int    $position    Order.
	 */
	private static function insert_stage( int $pipeline_id, string $key, string $name, int $probability, int $position ): void {
		global $wpdb;
		$wpdb->insert(
			Schema::table( 'pipeline_stages' ),
			array(
				'pipeline_id' => $pipeline_id,
				'stage_key'   => $key,
				'name'        => $name,
				'probability' => $probability,
				'position'    => $position,
				'created_at'  => current_time( 'mysql', true ),
			),
			array( '%d', '%s', '%s', '%d', '%d', '%s' )
		);
	}

	/**
	 * One raw pipeline row.
	 *
	 * @param int $id Pipeline id.
	 * @return array{id: int, key: string, name: string, stages: list<array{id: int, key: string, name: string, probability: int}>}|null
	 */
	private static function row( int $id ): ?array {
		foreach ( self::rows() as $row ) {
			if ( $row['id'] === $id ) {
				return $row;
			}
		}
		return null;
	}

	/**
	 * Raw pipelines with stages, from the request cache, the object cache or the tables.
	 *
	 * @return list<array{id: int, key: string, name: string, stages: list<array{id: int, key: string, name: string, probability: int}>}>
	 */
	private static function rows(): array {
		global $wpdb;
		if ( null !== self::$rows ) {
			return self::$rows;
		}
		$cache_key = 'rows:' . wp_cache_get_last_changed( self::CACHE_GROUP );
		$rows      = wp_cache_get( $cache_key, self::CACHE_GROUP );
		if ( ! is_array( $rows ) ) {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching -- Cached just below.
			$pipelines = $wpdb->get_results( $wpdb->prepare( 'SELECT id, pipeline_key, name FROM %i ORDER BY position ASC, id ASC', Schema::table( 'pipelines' ) ), ARRAY_A );
			$stages    = $wpdb->get_results( $wpdb->prepare( 'SELECT id, pipeline_id, stage_key, name, probability FROM %i ORDER BY position ASC, id ASC', Schema::table( 'pipeline_stages' ) ), ARRAY_A );
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.NoCaching
			$by_pipeline = array();
			foreach ( (array) $stages as $stage ) {
				$by_pipeline[ (int) $stage['pipeline_id'] ][] = array(
					'id'          => (int) $stage['id'],
					'key'         => (string) $stage['stage_key'],
					'name'        => (string) $stage['name'],
					'probability' => (int) $stage['probability'],
				);
			}
			$rows = array();
			foreach ( (array) $pipelines as $pipeline ) {
				$rows[] = array(
					'id'     => (int) $pipeline['id'],
					'key'    => (string) $pipeline['pipeline_key'],
					'name'   => (string) $pipeline['name'],
					'stages' => $by_pipeline[ (int) $pipeline['id'] ] ?? array(),
				);
			}
			wp_cache_set( $cache_key, $rows, self::CACHE_GROUP );
		}
		self::$rows = $rows;
		return $rows;
	}

	/**
	 * A 400 (or other) error.
	 *
	 * @param string $code    Code.
	 * @param string $message Message.
	 * @param int    $status  HTTP status.
	 */
	private static function error( string $code, string $message, int $status = 400 ): WP_Error {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}
}
// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery
