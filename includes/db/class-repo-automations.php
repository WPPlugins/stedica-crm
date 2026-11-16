<?php
/**
 * Automations and their versions.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\DB;

use Stedica\CRM\Audit\Audit;
use Stedica\CRM\Automation\Definition;
use Stedica\CRM\Automation\Email_Step;
use Stedica\CRM\Automation\Runs;
use Stedica\CRM\Security\Scope;
use WP_Error;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery -- The plugin's own automation tables.

/**
 * The automation row holds the definition being edited. Turning an automation on, and every
 * later save that changes it while it is on or paused, appends a row to automation_versions
 * (never changed afterwards) and points `live_version_id` at it: new runs start on that
 * version, and runs already going stay on theirs.
 *
 * Status moves draft → active ⇄ paused. Only activate() and pause() change it.
 */
final class Repo_Automations extends Repository {

	public const STATUSES = array( 'draft', 'active', 'paused' );

	/**
	 * Live automations by trigger, for this request.
	 *
	 * @var array<string, list<array<string, mixed>>>
	 */
	private static array $live = array();

	/**
	 * Version definitions read in this request.
	 *
	 * @var array<int, array<string, mixed>|null>
	 */
	private static array $versions = array();

	/**
	 * Table key.
	 */
	protected static function table_key(): string {
		return 'automations';
	}

	/**
	 * Record type.
	 */
	public static function object_type(): string {
		return 'automation';
	}

	/**
	 * Writable columns.
	 *
	 * @return array<string, string>
	 */
	protected static function columns(): array {
		return array(
			'name'        => '%s',
			'description' => '%s',
			'definition'  => '%s',
			'trigger_key' => '%s',
			'owner_id'    => '%d',
		);
	}

	/**
	 * Sortable columns.
	 *
	 * @return list<string>
	 */
	protected static function sortable(): array {
		return array( 'name', 'status', 'entered', 'completed', 'created_at', 'updated_at' );
	}

	/**
	 * Filterable columns.
	 *
	 * @return list<string>
	 */
	protected static function filterable(): array {
		return array( 'status', 'trigger_key' );
	}

	/**
	 * Searched columns.
	 *
	 * @return list<string>
	 */
	protected static function searchable(): array {
		return array( 'name', 'description' );
	}

	/**
	 * Integer columns.
	 *
	 * @return list<string>
	 */
	protected static function int_columns(): array {
		return array_merge( parent::int_columns(), array( 'live_version_id', 'entered', 'completed' ) );
	}

	/**
	 * Decodes the definition.
	 *
	 * @param array<string, string|null> $row Raw row.
	 * @return array<string, mixed>
	 */
	public static function hydrate( array $row ): array {
		$record = parent::hydrate( $row );
		if ( array_key_exists( 'definition', $record ) ) {
			$definition           = json_decode( (string) $record['definition'], true );
			$record['definition'] = Definition::clean( is_array( $definition ) ? $definition : array() );
		}
		return $record;
	}

	/**
	 * Validates a write. The definition may be incomplete while the automation is a draft; once
	 * it has been turned on, a change must be complete, because it becomes the live version.
	 *
	 * @param array<string, mixed>      $data     Submitted values.
	 * @param array<string, mixed>|null $existing Current automation, or null on create.
	 * @param Scope                     $scope    The writer's scope.
	 * @return array<string, mixed>|WP_Error
	 */
	protected static function prepare( array $data, ?array $existing, Scope $scope ) {
		unset( $scope );
		$out = array();
		if ( array_key_exists( 'name', $data ) || null === $existing ) {
			$name = mb_substr( sanitize_text_field( (string) ( $data['name'] ?? '' ) ), 0, 190 );
			if ( '' === $name ) {
				return new WP_Error( 'stedica_crm_automation_name', __( 'An automation needs a name.', 'stedica-crm' ), array( 'status' => 400 ) );
			}
			$out['name'] = $name;
		}
		if ( array_key_exists( 'description', $data ) ) {
			$out['description'] = mb_substr( sanitize_text_field( (string) $data['description'] ), 0, 255 );
		}
		if ( array_key_exists( 'definition', $data ) || null === $existing ) {
			$definition = Definition::clean( $data['definition'] ?? array() );
			if ( null !== $existing && 'draft' !== $existing['status'] ) {
				$problems = Definition::problems( $definition );
				if ( $problems ) {
					return self::incomplete( $problems );
				}
			}
			$out['definition']  = (string) wp_json_encode( $definition );
			$out['trigger_key'] = (string) $definition['trigger']['key'];
		}
		if ( array_key_exists( 'owner_id', $data ) ) {
			$out['owner_id'] = empty( $data['owner_id'] ) ? null : (int) $data['owner_id'];
		}
		return $out;
	}

	/**
	 * The error for a definition that cannot run yet.
	 *
	 * @param list<array{step: string, message: string}> $problems Problems.
	 */
	public static function incomplete( array $problems ): WP_Error {
		return new WP_Error(
			'stedica_crm_automation_incomplete',
			__( 'Some steps need finishing before this can run.', 'stedica-crm' ),
			array(
				'status'   => 400,
				'problems' => $problems,
			)
		);
	}

	/**
	 * Saves, and makes the saved definition live when the automation is on or paused.
	 *
	 * @param int                  $id      Automation.
	 * @param array<string, mixed> $data    Changes.
	 * @param int                  $version Version the writer saw.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function save( int $id, array $data, int $version ) {
		$updated = self::update( $id, $data, $version, Scope::everything() );
		if ( is_wp_error( $updated ) || 'draft' === $updated['status'] ) {
			return $updated;
		}
		self::publish( $updated );
		return self::find( $id, Scope::everything() ) ?? $updated;
	}

	/**
	 * Turns an automation on (or back on), making its definition live.
	 *
	 * @param int $id Automation.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function activate( int $id ) {
		global $wpdb;
		$automation = self::find( $id, Scope::everything() );
		if ( null === $automation ) {
			return self::not_found();
		}
		$problems = Definition::problems( $automation['definition'] );
		if ( $problems ) {
			return self::incomplete( $problems );
		}
		$first = null === $automation['live_version_id'];
		self::publish( $automation );
		$changes = array(
			'status'     => 'active',
			'updated_at' => current_time( 'mysql', true ),
		);
		if ( 'webhook' === $automation['trigger_key'] && empty( $automation['hook_key'] ) ) {
			$changes['hook_key'] = bin2hex( random_bytes( 16 ) );
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching -- A write; the cache group is invalidated right after.
		$wpdb->update( self::table(), $changes, array( 'id' => $id ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.NoCaching
		self::changed();
		Audit::record( $first ? 'activated' : 'resumed', 'automation', $id );
		$record = self::find( $id, Scope::everything() );

		/**
		 * Fires after an automation is turned on.
		 *
		 * @param array<string, mixed> $record The automation.
		 * @param bool                 $first  Whether it is the first time.
		 */
		do_action( 'stedica_crm_automation_activated', $record, $first );
		\Stedica\CRM\Automation\Runner::kick();
		return $record ?? self::not_found();
	}

	/**
	 * Pauses an automation: its runs stay where they are and its queued emails are skipped.
	 *
	 * @param int $id Automation.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function pause( int $id ) {
		global $wpdb;
		$automation = self::find( $id, Scope::everything() );
		if ( null === $automation ) {
			return self::not_found();
		}
		if ( 'active' !== $automation['status'] ) {
			return new WP_Error( 'stedica_crm_automation_state', __( 'Only an automation that is on can be paused.', 'stedica-crm' ), array( 'status' => 409 ) );
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching -- A write; the cache group is invalidated right after.
		$wpdb->update(
			self::table(),
			array(
				'status'     => 'paused',
				'updated_at' => current_time( 'mysql', true ),
			),
			array(
				'id'     => $id,
				'status' => 'active',
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.NoCaching
		self::changed();
		Email_Step::skip_queued( $id, 'automation_paused' );
		Audit::record( 'paused', 'automation', $id );
		return self::find( $id, Scope::everything() ) ?? self::not_found();
	}

	/**
	 * Appends a version when the definition differs from the live one.
	 *
	 * @param array<string, mixed> $automation Automation.
	 */
	private static function publish( array $automation ): void {
		global $wpdb;
		$live = null === $automation['live_version_id'] ? null : self::version_definition( (int) $automation['live_version_id'] );
		if ( null !== $live && Definition::same( $live, $automation['definition'] ) ) {
			return;
		}
		$versions = Schema::table( 'automation_versions' );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching -- Version numbers are read and written live.
		$number = 1 + (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(number) FROM %i WHERE automation_id = %d', $versions, (int) $automation['id'] ) );
		$wpdb->insert(
			$versions,
			array(
				'automation_id' => (int) $automation['id'],
				'number'        => $number,
				'definition'    => (string) wp_json_encode( $automation['definition'] ),
				'created_by'    => get_current_user_id() > 0 ? get_current_user_id() : null,
				'created_at'    => current_time( 'mysql', true ),
			)
		);
		$wpdb->update( self::table(), array( 'live_version_id' => (int) $wpdb->insert_id ), array( 'id' => (int) $automation['id'] ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.NoCaching
		self::changed();

		/**
		 * Fires after a new version of an automation goes live.
		 *
		 * @param array<string, mixed>      $automation The automation, with the definition now live.
		 * @param array<string, mixed>|null $live       The definition live before, or null.
		 */
		do_action( 'stedica_crm_automation_published', $automation, $live );
	}

	/**
	 * Clears the caches after a change.
	 */
	private static function changed(): void {
		self::$live = array();
		wp_cache_set_last_changed( self::cache_group() );
	}

	/**
	 * Active automations with a trigger, each with its live definition.
	 *
	 * @param string $trigger Trigger key.
	 * @return list<array<string, mixed>>
	 */
	public static function live_for_trigger( string $trigger ): array {
		global $wpdb;
		$key = 'live:' . $trigger . ':' . wp_cache_get_last_changed( self::cache_group() );
		if ( isset( self::$live[ $key ] ) ) {
			return self::$live[ $key ];
		}
		// Every page view asks, so the answer is kept in the object cache as well.
		$rows = wp_cache_get( $key, self::cache_group() );
		if ( ! is_array( $rows ) ) {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching -- Cached just below, keyed on the group's last change.
			$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, name, trigger_key, live_version_id FROM %i WHERE status = 'active' AND trigger_key = %s AND live_version_id IS NOT NULL ORDER BY id ASC", self::table(), $trigger ), ARRAY_A );
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.NoCaching
			wp_cache_set( $key, $rows, self::cache_group() );
		}
		$out = array();
		foreach ( $rows as $row ) {
			$definition = self::version_definition( (int) $row['live_version_id'] );
			if ( null !== $definition ) {
				$out[] = array(
					'id'              => (int) $row['id'],
					'name'            => (string) $row['name'],
					'trigger_key'     => (string) $row['trigger_key'],
					'live_version_id' => (int) $row['live_version_id'],
					'live_definition' => $definition,
				);
			}
		}
		self::$live[ $key ] = $out;
		return $out;
	}

	/**
	 * One active automation with its live definition, or null.
	 *
	 * @param int $id Automation.
	 * @return array<string, mixed>|null
	 */
	public static function live( int $id ): ?array {
		$automation = self::find( $id, Scope::everything() );
		if ( null === $automation || 'active' !== $automation['status'] || null === $automation['live_version_id'] ) {
			return null;
		}
		$definition = self::version_definition( (int) $automation['live_version_id'] );
		return null === $definition ? null : $automation + array( 'live_definition' => $definition );
	}

	/**
	 * A version's definition.
	 *
	 * @param int $version_id Version.
	 * @return array<string, mixed>|null
	 */
	public static function version_definition( int $version_id ): ?array {
		global $wpdb;
		if ( ! array_key_exists( $version_id, self::$versions ) ) {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching -- Versions never change; kept for the request.
			$json = $wpdb->get_var( $wpdb->prepare( 'SELECT definition FROM %i WHERE id = %d', Schema::table( 'automation_versions' ), $version_id ) );
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.NoCaching
			$definition                    = null === $json ? null : json_decode( (string) $json, true );
			self::$versions[ $version_id ] = is_array( $definition ) ? $definition : null;
		}
		return self::$versions[ $version_id ];
	}

	/**
	 * An automation's versions, newest first.
	 *
	 * @param int $id Automation.
	 * @return list<array{id: int, number: int, created_at: string, created_by: int|null, runs: int}>
	 */
	public static function versions( int $id ): array {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching -- A short list, read live.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT v.id, v.number, v.created_at, v.created_by, (SELECT COUNT(*) FROM %i AS r WHERE r.version_id = v.id) AS runs FROM %i AS v WHERE v.automation_id = %d ORDER BY v.number DESC', Schema::table( 'automation_runs' ), Schema::table( 'automation_versions' ), $id ), ARRAY_A );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.NoCaching
		return array_map(
			static fn( $row ) => array(
				'id'         => (int) $row['id'],
				'number'     => (int) $row['number'],
				'created_at' => (string) $row['created_at'],
				'created_by' => null === $row['created_by'] ? null : (int) $row['created_by'],
				'runs'       => (int) $row['runs'],
			),
			(array) $rows
		);
	}

	/**
	 * An automation's status, or "" when it does not exist.
	 *
	 * @param int $id Automation.
	 */
	public static function status( int $id ): string {
		$automation = self::find( $id, Scope::everything() );
		return null === $automation ? '' : (string) $automation['status'];
	}

	/**
	 * An automation's name, or a placeholder when it was deleted.
	 *
	 * @param int $id Automation.
	 */
	public static function name( int $id ): string {
		$automation = self::find( $id, Scope::everything() );
		return null === $automation ? __( 'Deleted automation', 'stedica-crm' ) : (string) $automation['name'];
	}

	/**
	 * The automation an inbound webhook address belongs to.
	 *
	 * @param string $key Secret key from the address.
	 * @return array<string, mixed>|null
	 */
	public static function by_hook_key( string $key ): ?array {
		global $wpdb;
		if ( 1 !== preg_match( '/^[a-f0-9]{32}$/', $key ) ) {
			return null;
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching -- One indexed lookup, live.
		$id = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE hook_key = %s', self::table(), $key ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.NoCaching
		return null === $id ? null : self::find( (int) $id, Scope::everything() );
	}

	/**
	 * Adds one to a counter.
	 *
	 * @param int    $id     Automation.
	 * @param string $column entered or completed.
	 */
	public static function bump( int $id, string $column ): void {
		global $wpdb;
		if ( ! in_array( $column, array( 'entered', 'completed' ), true ) ) {
			return;
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching -- A counter; the cache group is invalidated right after.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET %i = %i + 1 WHERE id = %d', self::table(), $column, $column, $id ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.NoCaching
		wp_cache_set_last_changed( self::cache_group() );
	}

	/**
	 * Gives the automation a new inbound webhook address (the old one stops working).
	 *
	 * @param int $id Automation.
	 */
	public static function new_hook_key( int $id ): string {
		global $wpdb;
		$key = bin2hex( random_bytes( 16 ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching -- A write; the cache group is invalidated right after.
		$wpdb->update( self::table(), array( 'hook_key' => $key ), array( 'id' => $id ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.NoCaching
		self::changed();
		return $key;
	}

	/**
	 * After a delete: runs end, queued emails are skipped, versions and emails go.
	 *
	 * @param int $id Automation.
	 */
	protected static function after_delete( int $id ): void {
		global $wpdb;
		self::changed();
		Runs::cancel_all( $id, 'automation_deleted' );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching -- Deletes of the automation's own rows.
		$wpdb->delete( Schema::table( 'automation_versions' ), array( 'automation_id' => $id ), array( '%d' ) );
		$wpdb->delete( Schema::table( 'automation_members' ), array( 'automation_id' => $id ), array( '%d' ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.NoCaching
		foreach ( Repo_Campaigns::for_automation( $id ) as $email_id ) {
			Repo_Campaigns::delete( $email_id, Scope::everything() );
		}
	}
}
// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery
