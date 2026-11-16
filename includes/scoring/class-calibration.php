<?php
/**
 * The calibration report.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Scoring;

use Stedica\CRM\Core\Lifecycle;
use Stedica\CRM\DB\Schema;
use Stedica\CRM\Security\Scope;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A live report over the plugin's own tables.

/**
 * Do the scores predict anything? Two views:
 *
 * - **Conversion by grade:** of the contacts in each grade, how many became customers (the
 *   customer or evangelist stage, or a won deal). If A converts no better than C, the fit
 *   rules need work.
 * - **What happened to qualified contacts:** of those a threshold qualified in the period,
 *   how many sales accepted (moved them on, or opened a deal), rejected (moved them back), or
 *   has not touched yet.
 */
final class Calibration {

	/**
	 * Most recent qualifications read for the outcome counts, so a long period on a big site
	 * stays one bounded query.
	 */
	private const QUALIFIED_CAP = 10000;

	/**
	 * The report.
	 *
	 * @param Scope $scope Viewer's scope.
	 * @param int   $days  Period for qualified contacts.
	 * @return array<string, mixed>
	 */
	public static function report( Scope $scope, int $days = 90 ): array {
		global $wpdb;
		$contacts                         = Schema::table( 'contacts' );
		$customers                        = array_values( array_intersect( array( 'customer', 'evangelist' ), Lifecycle::keys() ) );
		$customers                        = $customers ? $customers : array( '' );
		$in                               = implode( ',', array_fill( 0, count( $customers ), '%s' ) );
		list( $scope_sql, $scope_params ) = $scope->where();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $in and $scope_sql hold placeholders only.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				// The won-deal contacts are one uncorrelated list; a correlated EXISTS took 24 s on
				// SQLite at 100,000 contacts.
				"SELECT grade, COUNT(*) AS total, SUM(CASE WHEN lifecycle_stage IN ({$in}) OR id IN (SELECT dc.contact_id FROM %i AS dc INNER JOIN %i AS dl ON dl.id = dc.deal_id WHERE dl.outcome = 'won') THEN 1 ELSE 0 END) AS converted FROM %i WHERE grade <> '' AND status = 'active'{$scope_sql} GROUP BY grade",
				array_merge( $customers, array( Schema::table( 'deal_contacts' ), Schema::table( 'deals' ), $contacts ), $scope_params )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$found = array();
		foreach ( (array) $rows as $row ) {
			$found[ (string) $row['grade'] ] = array( (int) $row['total'], (int) $row['converted'] );
		}
		$grades  = array();
		$letters = array();
		$levels  = array();
		foreach ( Rules::GRADES as $letter ) {
			foreach ( array( 1, 2, 3, 4 ) as $level ) {
				$grade                     = $letter . $level;
				list( $total, $converted ) = $found[ $grade ] ?? array( 0, 0 );
				$grades[]                  = array(
					'grade'     => $grade,
					'total'     => $total,
					'converted' => $converted,
				);
				$letters[ $letter ]        = array(
					'total'     => ( $letters[ $letter ]['total'] ?? 0 ) + $total,
					'converted' => ( $letters[ $letter ]['converted'] ?? 0 ) + $converted,
				);
				$levels[ $level ]          = array(
					'total'     => ( $levels[ $level ]['total'] ?? 0 ) + $total,
					'converted' => ( $levels[ $level ]['converted'] ?? 0 ) + $converted,
				);
			}
		}
		return array(
			'grades'    => $grades,
			'letters'   => $letters,
			'levels'    => $levels,
			'graded'    => array_sum( array_column( $grades, 'total' ) ),
			'qualified' => self::qualified( $scope, $days ),
		);
	}

	/**
	 * Outcomes of contacts qualified by a threshold in the period.
	 *
	 * @param Scope $scope Viewer's scope.
	 * @param int   $days  Period.
	 * @return array{days: int, total: int, accepted: int, rejected: int, pending: int}
	 */
	private static function qualified( Scope $scope, int $days ): array {
		global $wpdb;
		$since  = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		$rows   = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT a.object_id, a.meta, c.lifecycle_stage, c.owner_id FROM %i AS a INNER JOIN %i AS c ON c.id = a.object_id WHERE a.object_type = 'contact' AND a.type = 'score_qualified' AND a.occurred_at > %s ORDER BY a.occurred_at DESC LIMIT %d",
				Schema::table( 'activities' ),
				Schema::table( 'contacts' ),
				$since,
				self::QUALIFIED_CAP
			),
			ARRAY_A
		);
		$latest = array();
		foreach ( (array) $rows as $row ) {
			$id = (int) $row['object_id'];
			if ( ! isset( $latest[ $id ] ) && $scope->allows( null === $row['owner_id'] ? null : (int) $row['owner_id'] ) ) {
				$latest[ $id ] = $row;
			}
		}
		$out = array(
			'days'     => $days,
			'total'    => count( $latest ),
			'accepted' => 0,
			'rejected' => 0,
			'pending'  => 0,
		);
		if ( ! $latest ) {
			return $out;
		}
		$ids          = array_keys( $latest );
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $placeholders is a list of %d.
		$with_deals = array_map(
			'intval',
			$wpdb->get_col(
				$wpdb->prepare(
					"SELECT DISTINCT dc.contact_id FROM %i AS dc INNER JOIN %i AS dl ON dl.id = dc.deal_id WHERE dc.contact_id IN ({$placeholders}) AND dl.outcome IN ('open', 'won')",
					array_merge( array( Schema::table( 'deal_contacts' ), Schema::table( 'deals' ) ), $ids )
				)
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$order = array_flip( Lifecycle::keys() );
		foreach ( $latest as $id => $row ) {
			$meta    = json_decode( (string) $row['meta'], true );
			$target  = (string) ( is_array( $meta ) ? ( $meta['to'] ?? '' ) : '' );
			$current = (string) $row['lifecycle_stage'];
			if ( in_array( $id, $with_deals, true ) || in_array( $current, array( 'customer', 'evangelist' ), true ) ) {
				++$out['accepted'];
			} elseif ( 'other' === $current ) {
				++$out['rejected'];
			} elseif ( '' !== $target && isset( $order[ $current ], $order[ $target ] ) && $order[ $current ] > $order[ $target ] ) {
				++$out['accepted'];
			} elseif ( '' !== $target && isset( $order[ $current ], $order[ $target ] ) && $order[ $current ] < $order[ $target ] ) {
				++$out['rejected'];
			} else {
				++$out['pending'];
			}
		}
		return $out;
	}
}
// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
