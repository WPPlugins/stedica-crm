<?php
/**
 * Base for record repositories.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\DB;

use Stedica\CRM\Audit\Audit;
use Stedica\CRM\Security\Scope;
use WP_Error;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom tables. Repositories are the only path to them; reads by id are cached and every write invalidates the cache group.

/**
 * The only code that reads or writes a record table.
 *
 * - Every read takes a Scope, so a user can never load a record they may not see.
 * - Updates are compare-and-swap on `version`: a stale write gets a 409 with the current
 *   record instead of silently overwriting someone else's change.
 * - Every write bumps the cache group's last-changed time and is audited.
 */
abstract class Repository {

	/**
	 * Table key from Schema::TABLES.
	 */
	abstract protected static function table_key(): string;

	/**
	 * Record type for the audit log and hook names, e.g. `contact`.
	 */
	abstract public static function object_type(): string;

	/**
	 * Writable columns and their wpdb formats.
	 *
	 * @return array<string, string>
	 */
	abstract protected static function columns(): array;

	/**
	 * Columns a list may be sorted by.
	 *
	 * @return list<string>
	 */
	abstract protected static function sortable(): array;

	/**
	 * Columns a list may be filtered on by equality.
	 *
	 * @return list<string>
	 */
	abstract protected static function filterable(): array;

	/**
	 * Columns a search matches.
	 *
	 * @return list<string>
	 */
	abstract protected static function searchable(): array;

	/**
	 * Validates and normalises a write. Returns only the keys present in $data.
	 *
	 * @param array<string, mixed>      $data     Submitted values.
	 * @param array<string, mixed>|null $existing The current record, or null on create.
	 * @param Scope                     $scope    The writer's scope, for checking references.
	 * @return array<string, mixed>|WP_Error
	 */
	abstract protected static function prepare( array $data, ?array $existing, Scope $scope );

	// phpcs:disable Generic.CodeAnalysis.UnusedFunctionParameter -- Default no-op hooks; subclasses with related data override them.

	/**
	 * Validates related data sent with a write (custom fields, tags). Keys absent from
	 * $data stay absent. Repositories without related data return an empty array.
	 *
	 * @param array<string, mixed>      $data     Submitted values.
	 * @param array<string, mixed>|null $existing The current record, or null on create.
	 * @param Scope                     $scope    The writer's scope.
	 * @return array<string, mixed>|WP_Error
	 */
	protected static function prepare_related( array $data, ?array $existing, Scope $scope ) {
		return array();
	}

	/**
	 * Which prepared related keys differ from what is stored.
	 *
	 * @param int                  $id      Record id.
	 * @param array<string, mixed> $related Output of prepare_related().
	 * @return list<string>
	 */
	protected static function changed_related( int $id, array $related ): array {
		return array();
	}

	/**
	 * Stores prepared related data.
	 *
	 * @param int                  $id      Record id.
	 * @param array<string, mixed> $related Output of prepare_related().
	 */
	protected static function write_related( int $id, array $related ): void {}

	// phpcs:enable Generic.CodeAnalysis.UnusedFunctionParameter

	/**
	 * Columns a list may be sorted by, for the REST schema's enum.
	 *
	 * @return list<string>
	 */
	public static function sort_columns(): array {
		return static::sortable();
	}

	/**
	 * Columns holding integers (or null), cast on read.
	 *
	 * @return list<string>
	 */
	protected static function int_columns(): array {
		return array( 'id', 'owner_id', 'created_by', 'version' );
	}

	/**
	 * Full table name.
	 */
	protected static function table(): string {
		return Schema::table( static::table_key() );
	}

	/**
	 * Object-cache group for this table.
	 */
	protected static function cache_group(): string {
		return 'stedica_crm_' . static::table_key();
	}

	/**
	 * One record, or null when it does not exist or is outside the scope.
	 *
	 * @param int   $id    Record id.
	 * @param Scope $scope Visibility.
	 * @return array<string, mixed>|null
	 */
	public static function find( int $id, Scope $scope ): ?array {
		global $wpdb;
		if ( $id <= 0 ) {
			return null;
		}
		$key = $id . ':' . wp_cache_get_last_changed( static::cache_group() );
		$row = wp_cache_get( $key, static::cache_group() );
		if ( false === $row ) {
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', static::table(), $id ), ARRAY_A );
			wp_cache_set( $key, $row ?? 0, static::cache_group() );
		}
		if ( ! is_array( $row ) ) {
			return null;
		}
		$record = static::hydrate( $row );
		return $scope->allows( $record['owner_id'] ?? null ) ? $record : null;
	}

	/**
	 * A page of records inside the scope.
	 *
	 * `where` is a fragment from Segment_Compiler: placeholders only, values in its params.
	 *
	 * `skip_count` leaves total at -1, for exports that page until a page comes back empty.
	 *
	 * @param array{search?: string, filters?: array<string, int|string|null>, where?: array{0: string, 1: list<mixed>}, orderby?: string, order?: string, page?: int, per_page?: int, skip_count?: bool} $args Query.
	 * @param Scope                                                                                                                                                                  $scope Visibility.
	 * @return array{items: list<array<string, mixed>>, total: int}
	 */
	public static function list( array $args, Scope $scope ): array {
		global $wpdb;
		$per_page = max( 1, min( 100, (int) ( $args['per_page'] ?? 20 ) ) );
		$page     = max( 1, (int) ( $args['page'] ?? 1 ) );

		$where  = 'WHERE 1=1';
		$params = array( static::table() );

		list( $scope_sql, $scope_params ) = $scope->where();
		$where                           .= $scope_sql;
		$params                           = array_merge( $params, $scope_params );

		$search = trim( (string) ( $args['search'] ?? '' ) );
		if ( '' !== $search && static::searchable() ) {
			$like  = '%' . $wpdb->esc_like( $search ) . '%';
			$parts = array();
			foreach ( static::searchable() as $column ) {
				$parts[]  = '%i LIKE %s';
				$params[] = $column;
				$params[] = $like;
			}
			$where .= ' AND (' . implode( ' OR ', $parts ) . ')';
		}

		foreach ( (array) ( $args['filters'] ?? array() ) as $column => $value ) {
			if ( ! in_array( $column, static::filterable(), true ) ) {
				continue;
			}
			if ( null === $value ) {
				$where   .= ' AND %i IS NULL';
				$params[] = $column;
			} else {
				$where   .= is_int( $value ) ? ' AND %i = %d' : ' AND %i = %s';
				$params[] = $column;
				$params[] = $value;
			}
		}

		if ( ! empty( $args['where'][0] ) ) {
			$where .= ' AND (' . $args['where'][0] . ')';
			$params = array_merge( $params, $args['where'][1] );
		}

		$orderby = in_array( $args['orderby'] ?? '', static::sortable(), true ) ? $args['orderby'] : 'updated_at';
		$order   = 'ASC' === strtoupper( (string) ( $args['order'] ?? '' ) ) ? 'ASC' : 'DESC';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Lists are live. $where holds only placeholders built above, every value goes through prepare(); $order is ASC or DESC.
		$total = empty( $args['skip_count'] ) ? (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i {$where}", $params ) ) : -1;
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i {$where} ORDER BY %i {$order}, id {$order} LIMIT %d OFFSET %d",
				array_merge( $params, array( $orderby, $per_page, ( $page - 1 ) * $per_page ) )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter

		return array(
			'items' => array_map( array( static::class, 'hydrate' ), (array) $rows ),
			'total' => $total,
		);
	}

	/**
	 * Every record that matches, page by page: list() returns at most 100 at a time. For pickers
	 * and lookups that must see the whole set (a site may have more than 100 forms).
	 *
	 * @param array{search?: string, filters?: array<string, int|string|null>, where?: array{0: string, 1: list<mixed>}, orderby?: string, order?: string} $args  Query, without paging.
	 * @param Scope                                                                                                                                         $scope Visibility.
	 * @return list<array<string, mixed>>
	 */
	public static function every( array $args, Scope $scope ): array {
		$all = array();
		for ( $page = 1; ; $page++ ) {
			$items = static::list(
				array_merge(
					$args,
					array(
						'page'       => $page,
						'per_page'   => 100,
						'skip_count' => true,
					)
				),
				$scope
			)['items'];
			$all   = array_merge( $all, $items );
			if ( count( $items ) < 100 ) {
				return $all;
			}
		}
	}

	/**
	 * The subset of ids that exist and are inside the scope. Bulk actions use it so a
	 * request can never touch a record the user may not see.
	 *
	 * @param list<int> $ids   Record ids.
	 * @param Scope     $scope Visibility.
	 * @return list<int>
	 */
	public static function visible_ids( array $ids, Scope $scope ): array {
		global $wpdb;
		$ids = array_slice( array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) ), 0, 1000 );
		if ( ! $ids ) {
			return array();
		}
		list( $scope_sql, $scope_params ) = $scope->where();
		$placeholders                     = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Live check; the fragments hold only placeholders.
		$visible = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT id FROM %i WHERE id IN ({$placeholders}){$scope_sql}",
				array_merge( array( static::table() ), $ids, $scope_params )
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
		return array_map( 'intval', (array) $visible );
	}

	/**
	 * How many records inside the scope point at each of the given ids, such as the contacts
	 * of each company on a page. One query for the whole page.
	 *
	 * @param string                $column Column holding the ids, such as company_id.
	 * @param list<int>             $ids    Ids.
	 * @param array<string, string> $equals Further conditions, column => value.
	 * @param Scope                 $scope  Visibility.
	 * @return array<int, int> Id => count; ids with no records are left out.
	 */
	public static function count_by( string $column, array $ids, array $equals, Scope $scope ): array {
		global $wpdb;
		$ids = array_slice( array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) ), 0, 1000 );
		if ( ! $ids ) {
			return array();
		}
		list( $scope_sql, $scope_params ) = $scope->where();
		$placeholders                     = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$extra                            = '';
		$extra_params                     = array();
		foreach ( $equals as $name => $value ) {
			$extra .= ' AND %i = %s';
			array_push( $extra_params, $name, $value );
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Live counts; the fragments hold only placeholders and every value goes through prepare().
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT %i AS ref, COUNT(*) AS n FROM %i WHERE %i IN ({$placeholders}){$extra}{$scope_sql} GROUP BY %i",
				array_merge( array( $column, static::table(), $column ), $ids, $extra_params, $scope_params, array( $column ) )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$counts = array();
		foreach ( (array) $rows as $row ) {
			$counts[ (int) $row['ref'] ] = (int) $row['n'];
		}
		return $counts;
	}

	/**
	 * Creates a record.
	 *
	 * @param array<string, mixed> $data  Submitted values.
	 * @param Scope                $scope The creator's scope.
	 * @return array<string, mixed>|WP_Error The new record.
	 */
	public static function create( array $data, Scope $scope ) {
		global $wpdb;
		$prepared = static::prepare( $data, null, $scope );
		if ( is_wp_error( $prepared ) ) {
			return $prepared;
		}
		$related = static::prepare_related( $data, null, $scope );
		if ( is_wp_error( $related ) ) {
			return $related;
		}
		$now  = current_time( 'mysql', true );
		$user = get_current_user_id();
		$row  = array_merge(
			$prepared,
			array(
				'uuid'       => wp_generate_uuid4(),
				'created_by' => $user > 0 ? $user : null,
				'created_at' => $now,
				'updated_at' => $now,
				'version'    => 1,
			)
		);

		if ( false === $wpdb->insert( static::table(), $row, static::formats( $row ) ) ) {
			return static::db_error();
		}
		$id = (int) $wpdb->insert_id;
		if ( $related ) {
			static::write_related( $id, $related );
		}
		wp_cache_set_last_changed( static::cache_group() );
		Audit::record( 'created', static::object_type(), $id );

		$record = static::find( $id, Scope::everything() );

		/**
		 * Fires after a record is created. The hook name carries the type, e.g.
		 * stedica_crm_contact_created.
		 *
		 * @param array<string, mixed> $record The new record.
		 */
		do_action( 'stedica_crm_' . static::object_type() . '_created', $record );

		return $record ?? static::db_error();
	}

	/**
	 * Updates a record if nobody changed it since `$expected_version`.
	 *
	 * @param int                  $id               Record id.
	 * @param array<string, mixed> $data             Changed values only.
	 * @param int                  $expected_version The version the writer last saw.
	 * @param Scope                $scope            The writer's scope.
	 * @return array<string, mixed>|WP_Error The record after the update.
	 */
	public static function update( int $id, array $data, int $expected_version, Scope $scope ) {
		global $wpdb;
		$existing = static::find( $id, $scope );
		if ( null === $existing ) {
			return static::not_found();
		}
		if ( $existing['version'] !== $expected_version ) {
			return static::conflict( $existing );
		}
		$prepared = static::prepare( $data, $existing, $scope );
		if ( is_wp_error( $prepared ) ) {
			return $prepared;
		}
		$related = static::prepare_related( $data, $existing, $scope );
		if ( is_wp_error( $related ) ) {
			return $related;
		}
		$related_changed = $related ? static::changed_related( $id, $related ) : array();

		$changes = array();
		foreach ( $prepared as $column => $value ) {
			if ( ! self::same( $value, $existing[ $column ] ?? null ) ) {
				$changes[ $column ] = $value;
			}
		}
		if ( ! $changes && ! $related_changed ) {
			return $existing;
		}

		$fields                = array_merge( array_keys( $changes ), $related_changed );
		$changes['updated_at'] = current_time( 'mysql', true );
		$changes['version']    = $expected_version + 1;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching -- A write; the cache group is invalidated right after.
		$updated = $wpdb->update(
			static::table(),
			$changes,
			array(
				'id'      => $id,
				'version' => $expected_version,
			),
			static::formats( $changes ),
			array( '%d', '%d' )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.NoCaching
		wp_cache_set_last_changed( static::cache_group() );
		if ( false === $updated ) {
			return static::db_error();
		}
		if ( 0 === $updated ) {
			// Someone else's write landed between our read and this one. Their version is shown
			// only if the record is still the writer's to see.
			$current = static::find( $id, $scope );
			return null === $current ? static::not_found() : static::conflict( $current );
		}
		if ( $related_changed ) {
			static::write_related( $id, $related );
			wp_cache_set_last_changed( static::cache_group() );
		}
		$current = static::find( $id, Scope::everything() );
		Audit::record( 'updated', static::object_type(), $id, array( 'fields' => $fields ) );

		/**
		 * Fires after a record is updated, e.g. stedica_crm_contact_updated.
		 *
		 * @param array<string, mixed> $current  The record after the update.
		 * @param list<string>         $fields   Changed column names.
		 * @param array<string, mixed> $existing The record before the update.
		 */
		do_action( 'stedica_crm_' . static::object_type() . '_updated', $current, $fields, $existing );

		return $current ?? static::not_found();
	}

	/**
	 * Deletes a record.
	 *
	 * @param int   $id    Record id.
	 * @param Scope $scope The deleter's scope.
	 * @return true|WP_Error
	 */
	public static function delete( int $id, Scope $scope ) {
		global $wpdb;
		$existing = static::find( $id, $scope );
		if ( null === $existing ) {
			return static::not_found();
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching -- A write; the cache group is invalidated right after.
		$deleted = $wpdb->delete( static::table(), array( 'id' => $id ), array( '%d' ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( false === $deleted ) {
			return static::db_error();
		}
		wp_cache_set_last_changed( static::cache_group() );
		static::after_delete( $id );
		Audit::record( 'deleted', static::object_type(), $id );

		/**
		 * Fires after a record is deleted, e.g. stedica_crm_contact_deleted. Extensions
		 * holding data about the record must erase it here.
		 *
		 * @param int $id The deleted record's id.
		 */
		do_action( 'stedica_crm_' . static::object_type() . '_deleted', $id );

		return true;
	}

	/**
	 * Whether a submitted value equals a stored one. Null differs from an empty string. A JSON
	 * column is prepared as a string but hydrated as an array; those compare by content.
	 *
	 * @param mixed $a Submitted value.
	 * @param mixed $b Stored value.
	 */
	private static function same( $a, $b ): bool {
		if ( null === $a || null === $b ) {
			return null === $a && null === $b;
		}
		if ( is_array( $a ) || is_array( $b ) ) {
			return self::canonical( is_array( $a ) ? $a : json_decode( (string) $a, true ) ) === self::canonical( is_array( $b ) ? $b : json_decode( (string) $b, true ) );
		}
		return (string) $a === (string) $b;
	}

	/**
	 * A decoded JSON value with object keys sorted, so key order does not count as a change.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	private static function canonical( $value ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		$value = array_map( array( self::class, 'canonical' ), $value );
		if ( ! array_is_list( $value ) ) {
			ksort( $value );
		}
		return $value;
	}

	/**
	 * Clean-up after a delete, such as unlinking references. Runs before the hook.
	 *
	 * @param int $id The deleted record's id.
	 */
	protected static function after_delete( int $id ): void {}

	/**
	 * Casts a database row.
	 *
	 * @param array<string, string|null> $row Raw row.
	 * @return array<string, mixed>
	 */
	public static function hydrate( array $row ): array {
		foreach ( static::int_columns() as $column ) {
			if ( array_key_exists( $column, $row ) ) {
				$row[ $column ] = null === $row[ $column ] ? null : (int) $row[ $column ];
			}
		}
		return $row;
	}

	/**
	 * Formats for a row about to be written.
	 *
	 * @param array<string, mixed> $row Column => value.
	 * @return list<string>
	 */
	protected static function formats( array $row ): array {
		$known   = static::columns() + array(
			'uuid'       => '%s',
			'created_by' => '%d',
			'created_at' => '%s',
			'updated_at' => '%s',
			'version'    => '%d',
		);
		$formats = array();
		foreach ( array_keys( $row ) as $column ) {
			$formats[] = $known[ $column ] ?? '%s';
		}
		return $formats;
	}

	/**
	 * Error for a missing or invisible record. The two are indistinguishable on purpose.
	 */
	protected static function not_found(): WP_Error {
		return new WP_Error( 'stedica_crm_not_found', __( 'That record does not exist or you cannot see it.', 'stedica-crm' ), array( 'status' => 404 ) );
	}

	/**
	 * Error for a write based on an out-of-date copy.
	 *
	 * @param array<string, mixed> $current The record as it is now.
	 */
	protected static function conflict( array $current ): WP_Error {
		return new WP_Error(
			'stedica_crm_conflict',
			__( 'Someone else changed this record while you were editing it. Review their changes and try again.', 'stedica-crm' ),
			array(
				'status'  => 409,
				'current' => $current,
			)
		);
	}

	/**
	 * Error for a failed query. The database message is not exposed.
	 */
	protected static function db_error(): WP_Error {
		return new WP_Error( 'stedica_crm_db_error', __( 'The record could not be saved. Please try again.', 'stedica-crm' ), array( 'status' => 500 ) );
	}
}
// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery
