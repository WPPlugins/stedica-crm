<?php
/**
 * Wires automations to WordPress.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Automation;

use Stedica\CRM\DB\Repo_Automations;
use Stedica\CRM\DB\Repo_Fields;
use Stedica\CRM\DB\Repo_Segments;
use Stedica\CRM\DB\Schema;
use Stedica\CRM\DB\Segment_Compiler;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own tables, read and written live by the hourly check.

/**
 * Registers the triggers and the runner, and the hourly check behind the two triggers that are
 * not events: "A date comes round" (once a day, after midnight in the site's time zone) and
 * "Entered a segment" (every hour). Contacts deleted or merged take their runs with them.
 */
final class Automations {

	/**
	 * Hourly check.
	 */
	public const CHECK = 'stedica_crm_automation_check';

	/**
	 * How far today's date check got: the site day, the automations finished and, for the
	 * one in progress, the last contact started.
	 */
	public const DATES_STATE = 'stedica_crm_automation_dates';

	/**
	 * Seconds one check may use.
	 */
	private const TIME_BUDGET = 20;

	/**
	 * Contacts read at a time.
	 */
	private const BATCH = 500;

	/**
	 * When the current check started.
	 *
	 * @var float
	 */
	private static float $started = 0.0;

	/**
	 * Hooks everything.
	 */
	public static function register(): void {
		Triggers::register();
		Runner::register();
		add_action( 'init', array( self::class, 'schedule' ), 20 );
		add_action( self::CHECK, array( self::class, 'check' ) );
		add_action( 'stedica_crm_contact_deleted', array( Runs::class, 'forget' ) );
		add_action( 'stedica_crm_contact_merged', array( self::class, 'contact_merged' ), 10, 2 );
		add_action( 'stedica_crm_automation_published', array( self::class, 'published' ), 10, 2 );
	}

	/**
	 * Schedules the runner and the hourly check.
	 */
	public static function schedule(): void {
		Runner::schedule();
		if ( ! wp_next_scheduled( self::CHECK ) ) {
			wp_schedule_event( time() + 5 * MINUTE_IN_SECONDS, 'hourly', self::CHECK );
		}
	}

	/**
	 * Removes the schedules.
	 */
	public static function unschedule(): void {
		Runner::unschedule();
		wp_clear_scheduled_hook( self::CHECK );
	}

	/**
	 * A duplicate was merged: its runs move to the contact kept.
	 *
	 * @param int $keep_id Contact kept.
	 * @param int $drop_id Contact merged away.
	 */
	public static function contact_merged( $keep_id, $drop_id ): void {
		Runs::merge( (int) $drop_id, (int) $keep_id );
	}

	/**
	 * A new version went live. For "Entered a segment", who is in the segment now is noted
	 * without starting anyone, unless the automation is set to start for them too; then only
	 * people who join later start it.
	 *
	 * @param array<string, mixed>      $automation The automation, with the new definition.
	 * @param array<string, mixed>|null $previous   The definition that was live before, if any.
	 */
	public static function published( $automation, $previous ): void {
		global $wpdb;
		$id         = (int) $automation['id'];
		$definition = (array) $automation['definition'];
		$members    = Schema::table( 'automation_members' );
		if ( 'segment_entered' !== ( $definition['trigger']['key'] ?? '' ) ) {
			$wpdb->delete( $members, array( 'automation_id' => $id ), array( '%d' ) );
			return;
		}
		$settings = Triggers::clean_settings( 'segment_entered', (array) ( $definition['trigger']['settings'] ?? array() ) );
		$before   = is_array( $previous ) && 'segment_entered' === ( $previous['trigger']['key'] ?? '' ) ? (int) ( $previous['trigger']['settings']['segment'] ?? 0 ) : 0;
		if ( $before === (int) $settings['segment'] ) {
			return;
		}
		$wpdb->delete( $members, array( 'automation_id' => $id ), array( '%d' ) );
		if ( empty( $settings['existing'] ) ) {
			$where = self::segment_where( (int) $settings['segment'] );
			if ( null !== $where ) {
				// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- The fragment holds placeholders only (Segment_Compiler).
				$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO %i (automation_id, contact_id, created_at) SELECT %d, id, %s FROM %i WHERE status <> 'archived' AND {$where[0]}", array_merge( array( $members, $id, current_time( 'mysql', true ), Schema::table( 'contacts' ) ), $where[1] ) ) );
				// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
			}
		}
	}

	/**
	 * The hourly check.
	 */
	public static function check(): void {
		self::$started = microtime( true );
		self::segments();
		self::dates( (string) wp_date( 'Y-m-d' ) );
	}

	/**
	 * Starts "Entered a segment" automations for people who joined their segment.
	 */
	public static function segments(): void {
		global $wpdb;
		self::start_clock();
		$members  = Schema::table( 'automation_members' );
		$contacts = Schema::table( 'contacts' );
		foreach ( Repo_Automations::live_for_trigger( 'segment_entered' ) as $automation ) {
			$id       = (int) $automation['id'];
			$settings = Triggers::clean_settings( 'segment_entered', (array) ( $automation['live_definition']['trigger']['settings'] ?? array() ) );
			$where    = self::segment_where( (int) $settings['segment'] );
			if ( null === $where ) {
				continue;
			}
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- The fragment holds placeholders only (Segment_Compiler).
			// People who left can start again if they come back (the entry rule still applies).
			$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE automation_id = %d AND contact_id NOT IN (SELECT id FROM %i WHERE status <> 'archived' AND {$where[0]})", array_merge( array( $members, $id, $contacts ), $where[1] ) ) );
			do {
				$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE status <> 'archived' AND {$where[0]} AND id NOT IN (SELECT contact_id FROM %i WHERE automation_id = %d) ORDER BY id ASC LIMIT %d", array_merge( array( $contacts ), $where[1], array( $members, $id, self::BATCH ) ) ) ) );
				// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
				foreach ( $ids as $contact_id ) {
					$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (automation_id, contact_id, created_at) VALUES (%d, %d, %s)', $members, $id, $contact_id, current_time( 'mysql', true ) ) );
					Triggers::fire( 'segment_entered', $contact_id, array( 'segment_id' => (int) $settings['segment'] ), 'segment:' . $id . ':' . microtime( true ), $id );
				}
				$full = self::BATCH === count( $ids );
			} while ( $full && ! self::out_of_time() );
			if ( self::out_of_time() ) {
				return;
			}
		}
	}

	/**
	 * Starts "A date comes round" automations for today.
	 *
	 * A check that runs out of time carries on from the same place next hour, so nobody
	 * starts twice for one day, whatever the automation's entry rule.
	 *
	 * @param string $today Site date, Y-m-d.
	 * @return bool Whether every automation was checked.
	 */
	public static function dates( string $today ): bool {
		global $wpdb;
		self::start_clock();
		$state = get_option( self::DATES_STATE );
		if ( ! is_array( $state ) || ( $state['day'] ?? '' ) !== $today ) {
			$state = array(
				'day'   => $today,
				'done'  => array(),
				'after' => array(),
			);
		}
		$values = Schema::table( 'field_values' );
		$fields = Repo_Fields::by_key( 'contact' );
		foreach ( Repo_Automations::live_for_trigger( 'date_field' ) as $automation ) {
			$id = (int) $automation['id'];
			if ( in_array( $id, (array) $state['done'], true ) ) {
				continue;
			}
			$settings = Triggers::clean_settings( 'date_field', (array) ( $automation['live_definition']['trigger']['settings'] ?? array() ) );
			$key      = (string) $settings['field'];
			$field    = str_starts_with( $key, 'cf:' ) ? ( $fields[ substr( $key, 3 ) ] ?? null ) : null;
			if ( null === $field ) {
				$state['done'][] = $id;
				continue;
			}
			// The field's date is the day that is `offset` days before today.
			$target = ( new \DateTimeImmutable( $today, wp_timezone() ) )->modify( ( (int) $settings['offset'] >= 0 ? '-' : '+' ) . abs( (int) $settings['offset'] ) . ' days' );
			if ( 'yearly' === $settings['repeat'] ) {
				$days = array( $target->format( 'm-d' ) );
				// Born on 29 February: the 28th in other years.
				if ( '02-28' === $days[0] && ! checkdate( 2, 29, (int) $target->format( 'Y' ) ) ) {
					$days[] = '02-29';
				}
				$placeholders = implode( ',', array_fill( 0, count( $days ), '%s' ) );
				$sql          = "SELECT object_id FROM %i WHERE object_type = 'contact' AND field_id = %d AND SUBSTR(value_date, 6, 5) IN ({$placeholders}) AND object_id > %d ORDER BY object_id ASC LIMIT %d";
				$base         = array_merge( array( $values, (int) $field['id'] ), $days );
			} else {
				$sql  = "SELECT object_id FROM %i WHERE object_type = 'contact' AND field_id = %d AND value_date = %s AND object_id > %d ORDER BY object_id ASC LIMIT %d";
				$base = array( $values, (int) $field['id'], $target->format( 'Y-m-d' ) );
			}
			$after = (int) ( $state['after'][ $id ] ?? 0 );
			do {
				// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql holds placeholders only.
				$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( $sql, array_merge( $base, array( $after, self::BATCH ) ) ) ) );
				// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
				foreach ( $ids as $contact_id ) {
					Triggers::fire( 'date_field', $contact_id, array( 'date' => $today ), 'date:' . $key . ':' . $today, $id );
					$after = $contact_id;
				}
				$state['after'][ $id ] = $after;
				if ( self::out_of_time() ) {
					update_option( self::DATES_STATE, $state, false );
					return false;
				}
				$full = self::BATCH === count( $ids );
			} while ( $full );
			$state['done'][] = $id;
			unset( $state['after'][ $id ] );
		}
		update_option( self::DATES_STATE, $state, false );
		return true;
	}

	/**
	 * A saved segment's condition, or null when it is gone or broken.
	 *
	 * @param int $segment_id Segment.
	 * @return array{0: string, 1: list<mixed>}|null
	 */
	private static function segment_where( int $segment_id ): ?array {
		$segment = Repo_Segments::find( $segment_id );
		if ( null === $segment ) {
			return null;
		}
		$compiled = Segment_Compiler::compile( (array) $segment['definition'] );
		if ( is_wp_error( $compiled ) ) {
			return null;
		}
		return array( '' === $compiled[0] ? '1=1' : $compiled[0], $compiled[1] );
	}

	/**
	 * Whether this check has used its time.
	 */
	private static function out_of_time(): bool {
		return microtime( true ) - self::$started > self::TIME_BUDGET;
	}

	/**
	 * Starts the time budget, unless check() already did for both parts.
	 */
	private static function start_clock(): void {
		if ( 0.0 === self::$started ) {
			self::$started = microtime( true );
		}
	}
}
// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
