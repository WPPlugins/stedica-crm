<?php
/**
 * RFM: recency, frequency, monetary value.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Commerce;

use Stedica\CRM\DB\Schema;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Walks the plugin's own contacts table.

/**
 * Each customer gets three scores from 1 to 5, against the store's own customers:
 *
 * - **R**ecency: days since the last paid order (fewer is better);
 * - **F**requency: paid orders;
 * - **M**onetary: lifetime value, net of refunds.
 *
 * The cut-offs are the 20th, 40th, 60th and 80th percentiles of all customers, worked out
 * each night. Ties stay together (most customers have one order, so they share F = 1), which
 * a pure rank would split at random.
 *
 * The segment comes from R and F, using the widely used eleven-segment map: champions, loyal,
 * potential loyalists, new, promising, need attention, about to sleep, can't lose them, at
 * risk, hibernating and lost.
 */
final class Rfm {

	public const OPTION = 'stedica_crm_rfm_cutoffs';

	public const STATE = 'stedica_crm_rfm_state';

	public const DAILY = 'stedica_crm_commerce_daily';

	public const RUN = 'stedica_crm_rfm_run';

	public const SEGMENTS = array( 'champions', 'loyal', 'potential', 'new', 'promising', 'need_attention', 'about_to_sleep', 'cant_lose', 'at_risk', 'hibernating', 'lost' );

	private const BATCH = 1000;

	/**
	 * Hooks the nightly recalculation.
	 */
	public static function register(): void {
		add_action( self::DAILY, array( self::class, 'start' ) );
		add_action( self::RUN, array( self::class, 'run' ) );
	}

	/**
	 * Schedules the nightly run.
	 */
	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::DAILY ) ) {
			wp_schedule_event( strtotime( 'tomorrow 03:45 UTC' ), 'daily', self::DAILY );
		}
	}

	/**
	 * Removes the scheduled events.
	 */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::DAILY );
		wp_clear_scheduled_hook( self::RUN );
	}

	/**
	 * Scores for one customer.
	 *
	 * @param string|null $last_order_at Last paid order, UTC, or null when none.
	 * @param int         $count         Paid orders.
	 * @param float       $spent         Lifetime value.
	 * @return array{rfm: string, segment: string, r: int, f: int, m: int}
	 */
	public static function score( ?string $last_order_at, int $count, float $spent ): array {
		if ( $count <= 0 || null === $last_order_at ) {
			return array(
				'rfm'     => '',
				'segment' => '',
				'r'       => 0,
				'f'       => 0,
				'm'       => 0,
			);
		}
		$cutoffs = self::cutoffs();
		$days    = max( 0, time() - (int) strtotime( $last_order_at . ' UTC' ) ) / DAY_IN_SECONDS;
		$r       = 1 + count( array_filter( $cutoffs['r'], static fn( $cut ) => $days < $cut ) );
		$f       = 1 + count( array_filter( $cutoffs['f'], static fn( $cut ) => $count > $cut ) );
		$m       = 1 + count( array_filter( $cutoffs['m'], static fn( $cut ) => $spent > $cut ) );
		return array(
			'rfm'     => $r . $f . $m,
			'segment' => self::segment( $r, $f ),
			'r'       => $r,
			'f'       => $f,
			'm'       => $m,
		);
	}

	/**
	 * The segment for recency and frequency scores.
	 *
	 * @param int $r Recency, 1–5.
	 * @param int $f Frequency, 1–5.
	 */
	public static function segment( int $r, int $f ): string {
		if ( $r >= 4 && $f >= 4 ) {
			return 'champions';
		}
		if ( 3 === $r && $f >= 4 ) {
			return 'loyal';
		}
		if ( $r >= 4 && $f >= 2 ) {
			return 'potential';
		}
		if ( 5 === $r ) {
			return 'new';
		}
		if ( 4 === $r ) {
			return 'promising';
		}
		if ( 3 === $r ) {
			return 3 === $f ? 'need_attention' : 'about_to_sleep';
		}
		if ( 5 === $f ) {
			return 'cant_lose';
		}
		if ( $f >= 3 ) {
			return 'at_risk';
		}
		return 2 === $r ? 'hibernating' : 'lost';
	}

	/**
	 * The current cut-offs, worked out on first use.
	 *
	 * @return array{r: list<float>, f: list<float>, m: list<float>}
	 */
	public static function cutoffs(): array {
		$saved = get_option( self::OPTION );
		return is_array( $saved ) && isset( $saved['r'], $saved['f'], $saved['m'] ) ? $saved : self::recompute_cutoffs();
	}

	/**
	 * Works out the cut-offs from every customer with a paid order.
	 *
	 * @return array{r: list<float>, f: list<float>, m: list<float>}
	 */
	public static function recompute_cutoffs(): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT last_order_at, orders_count, total_spent FROM %i WHERE orders_count > 0', Schema::table( 'contacts' ) ), ARRAY_A );
		$now  = time();
		$r    = array();
		$f    = array();
		$m    = array();
		foreach ( (array) $rows as $row ) {
			$r[] = max( 0, $now - (int) strtotime( $row['last_order_at'] . ' UTC' ) ) / DAY_IN_SECONDS;
			$f[] = (float) $row['orders_count'];
			$m[] = (float) $row['total_spent'];
		}
		$cutoffs = array(
			'r' => self::quintiles( $r, array( 30, 90, 180, 365 ) ),
			'f' => self::quintiles( $f, array( 1, 2, 3, 5 ) ),
			'm' => self::quintiles( $m, array( 50, 100, 250, 500 ) ),
		);
		update_option( self::OPTION, $cutoffs, false );
		return $cutoffs;
	}

	/**
	 * Starts the nightly pass: new cut-offs, then every customer re-scored in batches.
	 */
	public static function start(): void {
		self::recompute_cutoffs();
		update_option( self::STATE, array( 'after' => 0 ), false );
		self::run();
	}

	/**
	 * Re-scores customers for a time budget, then hands over to another cron event.
	 *
	 * @param int $budget Seconds.
	 */
	public static function run( $budget = 20 ): void {
		global $wpdb;
		$state = get_option( self::STATE );
		if ( ! is_array( $state ) ) {
			return;
		}
		$started = microtime( true );
		$table   = Schema::table( 'contacts' );
		while ( microtime( true ) - $started < max( 1, (int) $budget ) ) {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, last_order_at, orders_count, total_spent, rfm, rfm_segment FROM %i WHERE id > %d AND (orders_count > 0 OR rfm <> '') ORDER BY id ASC LIMIT %d", $table, (int) $state['after'], self::BATCH ), ARRAY_A );
			if ( ! $rows ) {
				delete_option( self::STATE );
				wp_cache_set_last_changed( 'stedica_crm_contacts' );
				return;
			}
			foreach ( $rows as $row ) {
				$score = self::score( (int) $row['orders_count'] > 0 ? (string) $row['last_order_at'] : null, (int) $row['orders_count'], (float) $row['total_spent'] );
				if ( $score['rfm'] !== $row['rfm'] || $score['segment'] !== $row['rfm_segment'] ) {
					$wpdb->update(
						$table,
						array(
							'rfm'         => $score['rfm'],
							'rfm_segment' => $score['segment'],
						),
						array( 'id' => (int) $row['id'] )
					);
				}
				$state['after'] = (int) $row['id'];
			}
			update_option( self::STATE, $state, false );
		}
		wp_cache_set_last_changed( 'stedica_crm_contacts' );
		if ( ! wp_next_scheduled( self::RUN ) ) {
			wp_schedule_single_event( time() + 30, self::RUN );
		}
	}

	/**
	 * Customers per recency and frequency score, and per segment.
	 *
	 * @param array{0: string, 1: list<int|string>} $scope Scope WHERE fragment.
	 * @return array{grid: array<string, int>, segments: array<string, array{customers: int, revenue: float}>}
	 */
	public static function overview( array $scope ): array {
		global $wpdb;
		list( $scope_sql, $scope_params ) = $scope;
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $scope_sql holds placeholders only.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT rfm, rfm_segment, COUNT(*) AS n, SUM(total_spent) AS revenue FROM %i WHERE rfm <> '' AND status = 'active'{$scope_sql} GROUP BY rfm, rfm_segment", array_merge( array( Schema::table( 'contacts' ) ), $scope_params ) ), ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$grid     = array();
		$segments = array_fill_keys(
			self::SEGMENTS,
			array(
				'customers' => 0,
				'revenue'   => 0.0,
			)
		);
		foreach ( (array) $rows as $row ) {
			$cell          = substr( (string) $row['rfm'], 0, 2 );
			$grid[ $cell ] = ( $grid[ $cell ] ?? 0 ) + (int) $row['n'];
			$segment       = (string) $row['rfm_segment'];
			if ( isset( $segments[ $segment ] ) ) {
				$segments[ $segment ]['customers'] += (int) $row['n'];
				$segments[ $segment ]['revenue']   += round( (float) $row['revenue'], 2 );
			}
		}
		return array(
			'grid'     => $grid,
			'segments' => $segments,
		);
	}

	/**
	 * The 20th, 40th, 60th and 80th percentiles of a list, or defaults for an empty one.
	 *
	 * @param list<float> $values   Values.
	 * @param list<float> $defaults Cut-offs when there are no values.
	 * @return list<float>
	 */
	private static function quintiles( array $values, array $defaults ): array {
		if ( ! $values ) {
			return $defaults;
		}
		sort( $values );
		$count = count( $values );
		$out   = array();
		foreach ( array( 1, 2, 3, 4 ) as $k ) {
			$out[] = round( (float) $values[ min( $count - 1, (int) floor( $count * $k / 5 ) ) ], 2 );
		}
		return $out;
	}
}
// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
