<?php
/**
 * Background re-scoring.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Scoring;

use Stedica\CRM\DB\Schema;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Walks the plugin's own contacts table in id order.

/**
 * Re-scores every contact in batches, in WP-Cron single events that hand over to each other
 * until done: after rules change, and each night so engagement decays and time-based fit
 * rules stay true. Contacts touched by a large bulk change wait in a pending list and go
 * first. The Scoring screen can also push the job along while it is open.
 */
final class Jobs {

	public const RUN = 'stedica_crm_scoring_run';

	public const NIGHTLY = 'stedica_crm_scoring_nightly';

	public const STATE = 'stedica_crm_score_job';

	public const PENDING = 'stedica_crm_score_pending';

	private const BATCH = 500;

	/**
	 * Hooks the cron events.
	 */
	public static function register(): void {
		add_action( self::RUN, array( self::class, 'run' ) );
		add_action( self::NIGHTLY, array( self::class, 'nightly' ) );
	}

	/**
	 * Schedules the nightly re-score. Called on activation and migration.
	 */
	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::NIGHTLY ) ) {
			wp_schedule_event( strtotime( 'tomorrow 03:30 UTC' ), 'daily', self::NIGHTLY );
		}
	}

	/**
	 * Removes the scheduled events.
	 */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::NIGHTLY );
		wp_clear_scheduled_hook( self::RUN );
	}

	/**
	 * The nightly run: only when rules exist or scores need clearing.
	 */
	public static function nightly(): void {
		global $wpdb;
		$scored = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE grade <> '' OR fit_score <> 0 OR engagement_score <> 0", Schema::table( 'contacts' ) ) );
		if ( Engine::active( Rules::config() ) || $scored > 0 ) {
			self::start( 'nightly' );
		}
	}

	/**
	 * Starts a full re-score from the first contact.
	 *
	 * @param string $reason rules, settings, nightly or manual.
	 */
	public static function start( string $reason ): void {
		global $wpdb;
		update_option(
			self::STATE,
			array(
				'reason'      => $reason,
				'after'       => 0,
				'total'       => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', Schema::table( 'contacts' ) ) ),
				'done'        => 0,
				'started_at'  => current_time( 'mysql', true ),
				'finished_at' => null,
			),
			false
		);
		self::kick( 5 );
	}

	/**
	 * Queues contacts to score in the background.
	 *
	 * @param list<int> $ids Contacts.
	 */
	public static function defer( array $ids ): void {
		$pending = (array) get_option( self::PENDING, array() );
		$pending = array_slice( array_values( array_unique( array_merge( array_map( 'intval', $pending ), array_map( 'intval', $ids ) ) ) ), 0, 50000 );
		update_option( self::PENDING, $pending, false );
		self::kick( 5 );
	}

	/**
	 * Works for up to a time budget, then hands over to a new cron event if anything is left.
	 *
	 * @param int $budget Seconds.
	 */
	public static function run( $budget = 20 ): void {
		global $wpdb;
		$budget  = max( 1, (int) $budget );
		$started = microtime( true );
		$config  = Rules::config();
		$table   = Schema::table( 'contacts' );

		while ( microtime( true ) - $started < $budget ) {
			$pending = array_map( 'intval', (array) get_option( self::PENDING, array() ) );
			if ( $pending ) {
				$batch = array_slice( $pending, 0, 200 );
				update_option( self::PENDING, array_slice( $pending, 200 ), false );
				Engine::score( $batch, $config );
				continue;
			}
			$state = get_option( self::STATE );
			if ( ! is_array( $state ) || null !== $state['finished_at'] ) {
				break;
			}
			$ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE id > %d ORDER BY id ASC LIMIT %d', $table, (int) $state['after'], self::BATCH ) ) );
			if ( ! $ids ) {
				$state['finished_at'] = current_time( 'mysql', true );
				$state['done']        = max( (int) $state['done'], (int) $state['total'] );
				update_option( self::STATE, $state, false );
				break;
			}
			Engine::score( $ids, $config );
			$state['after'] = end( $ids );
			$state['done'] += count( $ids );
			update_option( self::STATE, $state, false );
		}
		if ( self::busy() ) {
			self::kick( 30 );
		}
	}

	/**
	 * Whether there is work left.
	 */
	public static function busy(): bool {
		$state = get_option( self::STATE );
		return (bool) get_option( self::PENDING, array() ) || ( is_array( $state ) && null === $state['finished_at'] );
	}

	/**
	 * Progress for the Scoring screen.
	 *
	 * @return array{running: bool, done: int, total: int, reason: string, finished_at: string|null, pending: int}
	 */
	public static function status(): array {
		$state = get_option( self::STATE );
		$state = is_array( $state ) ? $state : array();
		return array(
			'running'     => self::busy(),
			'done'        => (int) ( $state['done'] ?? 0 ),
			'total'       => (int) ( $state['total'] ?? 0 ),
			'reason'      => (string) ( $state['reason'] ?? '' ),
			'finished_at' => $state['finished_at'] ?? null,
			'pending'     => count( (array) get_option( self::PENDING, array() ) ),
		);
	}

	/**
	 * Schedules the next run if none is waiting.
	 *
	 * @param int $delay Seconds.
	 */
	private static function kick( int $delay ): void {
		if ( ! wp_next_scheduled( self::RUN ) ) {
			wp_schedule_single_event( time() + $delay, self::RUN );
		}
	}
}
// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
