<?php
/**
 * Pipeline board, attention panel and pipeline report.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\DB;

use DateTimeImmutable;
use DateTimeZone;
use Stedica\CRM\Core\Pipelines;
use Stedica\CRM\Core\Settings;
use Stedica\CRM\Security\Scope;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Live aggregates over the plugin's own deals table. Every interpolated fragment is built here from placeholders only; every value goes through prepare().

/**
 * Read-only views over deals. Every query takes the reader's Scope, so totals never
 * include deals the reader may not see. Weighted values use each stage's win probability.
 * Dates are grouped in PHP rather than with database date functions, which differ between
 * MySQL and SQLite.
 */
final class Deal_Insights {

	/**
	 * Deals per board column. More are fetched page by page from /deals.
	 */
	public const PER_STAGE = 50;

	/**
	 * Open deals of a pipeline, by stage, with each column's count and totals.
	 *
	 * @param array{id: int, stages: list<array{id: int, name: string, probability: int}>} $pipeline Pipeline from Pipelines::find().
	 * @param Scope                                                                       $scope    Visibility.
	 * @param array{owner?: int|string|null, search?: string}                             $args     Filters.
	 * @return array{stages: list<array<string, mixed>>, totals: array{count: int, value: float, weighted: float}}
	 */
	public static function board( array $pipeline, Scope $scope, array $args ): array {
		global $wpdb;
		$table                  = Schema::table( 'deals' );
		list( $where, $params ) = self::open_where( $scope, $args );
		$where                 .= ' AND pipeline_id = %d';
		$params[]               = $pipeline['id'];

		$sums = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT stage_id, COUNT(*) AS n, SUM(value) AS total FROM %i WHERE {$where} GROUP BY stage_id", array_merge( array( $table ), $params ) ), ARRAY_A ) as $row ) {
			$sums[ (int) $row['stage_id'] ] = array( (int) $row['n'], (float) $row['total'] );
		}

		$stages = array();
		$totals = array(
			'count'    => 0,
			'value'    => 0.0,
			'weighted' => 0.0,
		);
		foreach ( $pipeline['stages'] as $stage ) {
			list( $count, $value ) = $sums[ $stage['id'] ] ?? array( 0, 0.0 );
			$weighted              = round( $value * $stage['probability'] / 100, 2 );
			$deals                 = array();
			if ( $count > 0 ) {
				$rows  = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT * FROM %i WHERE {$where} AND stage_id = %d ORDER BY stage_changed_at DESC, id DESC LIMIT %d",
						array_merge( array( $table ), $params, array( $stage['id'], self::PER_STAGE ) )
					),
					ARRAY_A
				);
				$deals = array_map( array( Repo_Deals::class, 'hydrate' ), (array) $rows );
			}
			$stages[]            = array(
				'id'          => $stage['id'],
				'name'        => $stage['name'],
				'probability' => $stage['probability'],
				'count'       => $count,
				'value'       => round( $value, 2 ),
				'weighted'    => $weighted,
				'deals'       => $deals,
			);
			$totals['count']    += $count;
			$totals['value']    += $value;
			$totals['weighted'] += $weighted;
		}
		$totals['value']    = round( $totals['value'], 2 );
		$totals['weighted'] = round( $totals['weighted'], 2 );
		return array(
			'stages' => $stages,
			'totals' => $totals,
		);
	}

	/**
	 * Open deals across every pipeline: how many and their total value.
	 *
	 * @param Scope $scope Visibility.
	 * @return array{count: int, value: float}
	 */
	public static function open_totals( Scope $scope ): array {
		global $wpdb;
		list( $where, $params ) = self::open_where( $scope, array() );
		$row                    = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS n, SUM(value) AS total FROM %i WHERE {$where}", array_merge( array( Schema::table( 'deals' ) ), $params ) ), ARRAY_A );
		return array(
			'count' => (int) ( $row['n'] ?? 0 ),
			'value' => round( (float) ( $row['total'] ?? 0 ), 2 ),
		);
	}

	/**
	 * Open deals that need someone: nothing logged for a while (stalled), past their
	 * expected close date, or with an overdue task. Biggest first.
	 *
	 * @param Scope                                        $scope Visibility.
	 * @param array{owner?: int|string|null, limit?: int} $args  Filters.
	 * @return array{items: list<array<string, mixed>>, total: int, stalled_days: int}
	 */
	public static function attention( Scope $scope, array $args ): array {
		global $wpdb;
		$days   = (int) Settings::get( 'deal_stalled_days' );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - max( 1, $days ) * DAY_IN_SECONDS );
		$today  = wp_date( 'Y-m-d' );
		$now    = current_time( 'mysql', true );
		$limit  = max( 1, min( 100, (int) ( $args['limit'] ?? 20 ) ) );

		$stalled = 'COALESCE(last_activity_at, created_at) < %s';
		$late    = 'expected_close IS NOT NULL AND expected_close < %s';
		// Uncorrelated, so it runs once per query. Most tasks belong to contacts, so their deal_id
		// is mostly empty; MySQL then judged the deal_id index useless and scanned every task
		// once per open deal (31 s with 20,000 deals and 20,000 tasks).
		$overdue = "d.id IN (SELECT t.deal_id FROM %i AS t WHERE t.deal_id IS NOT NULL AND t.status = 'open' AND t.due_at IS NOT NULL AND t.due_at < %s)";
		$flags   = array( $cutoff, $today, Schema::table( 'tasks' ), $now );

		list( $where, $params ) = self::open_where( $scope, $args );
		$where                 .= " AND (({$stalled}) OR ({$late}) OR {$overdue})";
		$params                 = array_merge( $params, $flags );
		$table                  = Schema::table( 'deals' );

		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i AS d WHERE {$where}", array_merge( array( $table ), $params ) ) );
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT d.*, CASE WHEN {$stalled} THEN 1 ELSE 0 END AS is_stalled, CASE WHEN {$late} THEN 1 ELSE 0 END AS is_late, CASE WHEN {$overdue} THEN 1 ELSE 0 END AS has_overdue_task FROM %i AS d WHERE {$where} ORDER BY value DESC, id DESC LIMIT %d",
				array_merge( $flags, array( $table ), $params, array( $limit ) )
			),
			ARRAY_A
		);

		$items = array();
		foreach ( (array) $rows as $row ) {
			$reasons = array();
			foreach ( array(
				'is_stalled'       => 'stalled',
				'is_late'          => 'past_close',
				'has_overdue_task' => 'overdue_task',
			) as $flag => $reason ) {
				if ( ! empty( $row[ $flag ] ) ) {
					$reasons[] = $reason;
				}
				unset( $row[ $flag ] );
			}
			$deal            = Repo_Deals::hydrate( $row );
			$deal['reasons'] = $reasons;
			$items[]         = $deal;
		}
		return array(
			'items'        => $items,
			'total'        => $total,
			'stalled_days' => $days,
		);
	}

	/**
	 * The pipeline report for a period: what is open now (by stage and by expected close
	 * month), what closed in the period (won, lost, win rate, average size and time to
	 * win), why deals were lost, and how many deals were created.
	 *
	 * @param Scope                                                                 $scope Visibility.
	 * @param array{pipeline_id?: int, from: string, to: string, owner?: int|string|null} $args  Period as site-time dates (Y-m-d), inclusive.
	 * @return array<string, mixed>
	 */
	public static function report( Scope $scope, array $args ): array {
		global $wpdb;
		$table       = Schema::table( 'deals' );
		$pipeline_id = (int) ( $args['pipeline_id'] ?? 0 );
		$probability = array();
		$stage_names = array();
		$pipelines   = Pipelines::all();
		foreach ( $pipelines as $pipeline ) {
			foreach ( $pipeline['stages'] as $stage ) {
				$probability[ $stage['id'] ] = $stage['probability'];
				// Across several pipelines, a stage is named with its pipeline.
				$stage_names[ $stage['id'] ] = $pipeline_id > 0 || count( $pipelines ) < 2 ? $stage['name'] : $pipeline['name'] . ' · ' . $stage['name'];
			}
		}

		// Open deals now.
		list( $where, $params ) = self::open_where( $scope, $args );
		if ( $pipeline_id > 0 ) {
			$where   .= ' AND pipeline_id = %d';
			$params[] = $pipeline_id;
		}
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT stage_id, expected_close, COUNT(*) AS n, SUM(value) AS total FROM %i WHERE {$where} GROUP BY stage_id, expected_close", array_merge( array( $table ), $params ) ), ARRAY_A );

		$today    = wp_date( 'Y-m-d' );
		$month    = substr( $today, 0, 7 );
		$months   = array();
		$cursor   = new DateTimeImmutable( $month . '-01' );
		$forecast = array( 'overdue' => self::bucket( 'overdue' ) );
		for ( $i = 0; $i < 6; $i++ ) {
			$key              = $cursor->format( 'Y-m' );
			$months[]         = $key;
			$forecast[ $key ] = self::bucket( $key );
			$cursor           = $cursor->modify( '+1 month' );
		}
		$forecast['later'] = self::bucket( 'later' );
		$forecast['none']  = self::bucket( 'none' );

		$by_stage = array();
		$open     = array(
			'count'    => 0,
			'value'    => 0.0,
			'weighted' => 0.0,
		);
		foreach ( $rows as $row ) {
			$stage_id = (int) $row['stage_id'];
			$count    = (int) $row['n'];
			$value    = (float) $row['total'];
			$weighted = $value * ( $probability[ $stage_id ] ?? 0 ) / 100;
			$close    = (string) $row['expected_close'];
			if ( '' === $close ) {
				$key = 'none';
			} elseif ( $close < $today ) {
				$key = 'overdue';
			} elseif ( in_array( substr( $close, 0, 7 ), $months, true ) ) {
				$key = substr( $close, 0, 7 );
			} else {
				$key = 'later';
			}
			self::add( $forecast[ $key ], $count, $value, $weighted );
			$by_stage[ $stage_id ] ??= array(
				'id'          => $stage_id,
				'name'        => $stage_names[ $stage_id ] ?? '',
				'probability' => $probability[ $stage_id ] ?? 0,
				'count'       => 0,
				'value'       => 0.0,
				'weighted'    => 0.0,
			);
			self::add( $by_stage[ $stage_id ], $count, $value, $weighted );
			self::add( $open, $count, $value, $weighted );
		}
		$stages = array();
		foreach ( array_keys( $stage_names ) as $stage_id ) {
			if ( isset( $by_stage[ $stage_id ] ) ) {
				$stages[] = self::rounded( $by_stage[ $stage_id ] );
			} elseif ( $pipeline_id > 0 && null !== Pipelines::stage( $stage_id ) && Pipelines::stage( $stage_id )['pipeline_id'] === $pipeline_id ) {
				$stages[] = array(
					'id'          => $stage_id,
					'name'        => $stage_names[ $stage_id ],
					'probability' => $probability[ $stage_id ],
					'count'       => 0,
					'value'       => 0.0,
					'weighted'    => 0.0,
				);
			}
		}

		// Closed and created in the period.
		list( $from, $to )         = self::period( (string) $args['from'], (string) $args['to'] );
		list( $scope_sql, $scope ) = self::scope_where( $scope, $args );
		$pipeline_sql              = $pipeline_id > 0 ? ' AND pipeline_id = %d' : '';
		$pipeline_param            = $pipeline_id > 0 ? array( $pipeline_id ) : array();
		$closed                    = "outcome IN ('won','lost') AND closed_at >= %s AND closed_at < %s{$scope_sql}{$pipeline_sql}";
		$closed_params             = array_merge( array( $from, $to ), $scope, $pipeline_param );

		$won  = array(
			'count' => 0,
			'value' => 0.0,
		);
		$lost = $won;
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT outcome, COUNT(*) AS n, SUM(value) AS total FROM %i WHERE {$closed} GROUP BY outcome", array_merge( array( $table ), $closed_params ) ), ARRAY_A ) as $row ) {
			$total = array(
				'count' => (int) $row['n'],
				'value' => round( (float) $row['total'], 2 ),
			);
			if ( 'won' === $row['outcome'] ) {
				$won = $total;
			} else {
				$lost = $total;
			}
		}

		$reasons = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT lost_reason, COUNT(*) AS n, SUM(value) AS total FROM %i WHERE outcome = 'lost' AND closed_at >= %s AND closed_at < %s{$scope_sql}{$pipeline_sql} GROUP BY lost_reason ORDER BY n DESC, lost_reason ASC", array_merge( array( $table ), $closed_params ) ), ARRAY_A ) as $row ) {
			$reasons[] = array(
				'reason' => (string) $row['lost_reason'],
				'count'  => (int) $row['n'],
				'value'  => round( (float) $row['total'], 2 ),
			);
		}

		$days = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT created_at, closed_at FROM %i WHERE outcome = 'won' AND closed_at >= %s AND closed_at < %s{$scope_sql}{$pipeline_sql} LIMIT 10000", array_merge( array( $table ), $closed_params ) ), ARRAY_A ) as $row ) {
			$days[] = max( 0, strtotime( (string) $row['closed_at'] . ' UTC' ) - strtotime( (string) $row['created_at'] . ' UTC' ) ) / DAY_IN_SECONDS;
		}

		$created = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS n, SUM(value) AS total FROM %i WHERE created_at >= %s AND created_at < %s{$scope_sql}{$pipeline_sql}", array_merge( array( $table ), $closed_params ) ), ARRAY_A );

		$decided = $won['count'] + $lost['count'];
		return array(
			'currency'            => (string) Settings::get( 'currency' ),
			'pipeline_id'         => $pipeline_id,
			'from'                => (string) $args['from'],
			'to'                  => (string) $args['to'],
			'open'                => self::rounded( $open ),
			'stages'              => $stages,
			'forecast'            => array_values( array_map( array( self::class, 'rounded' ), $forecast ) ),
			'won'                 => $won,
			'lost'                => $lost,
			'win_rate'            => $decided > 0 ? round( $won['count'] / $decided, 4 ) : null,
			'average_won'         => $won['count'] > 0 ? round( $won['value'] / $won['count'], 2 ) : null,
			'average_days_to_win' => $days ? round( array_sum( $days ) / count( $days ), 1 ) : null,
			'created'             => array(
				'count' => (int) ( $created['n'] ?? 0 ),
				'value' => round( (float) ( $created['total'] ?? 0 ), 2 ),
			),
			'lost_reasons'        => $reasons,
		);
	}

	/**
	 * Deals per stage the scope may see: open ones (count and value) and all of them.
	 *
	 * @param Scope $scope Visibility.
	 * @return array<int, array{open_count: int, open_value: float, deal_count: int}>
	 */
	public static function stage_counts( Scope $scope ): array {
		global $wpdb;
		list( $scope_sql, $params ) = $scope->where();
		$rows                       = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT stage_id, outcome, COUNT(*) AS n, SUM(value) AS total FROM %i WHERE 1=1{$scope_sql} GROUP BY stage_id, outcome",
				array_merge( array( Schema::table( 'deals' ) ), $params )
			),
			ARRAY_A
		);
		$counts                     = array();
		foreach ( (array) $rows as $row ) {
			$stage_id                           = (int) $row['stage_id'];
			$counts[ $stage_id ]              ??= array(
				'open_count' => 0,
				'open_value' => 0.0,
				'deal_count' => 0,
			);
			$counts[ $stage_id ]['deal_count'] += (int) $row['n'];
			if ( 'open' === $row['outcome'] ) {
				$counts[ $stage_id ]['open_count'] = (int) $row['n'];
				$counts[ $stage_id ]['open_value'] = round( (float) $row['total'], 2 );
			}
		}
		return $counts;
	}

	/**
	 * WHERE fragment and params for open, active deals in the scope, by owner and search.
	 *
	 * @param Scope                                           $scope Visibility.
	 * @param array{owner?: int|string|null, search?: string} $args  Filters.
	 * @return array{0: string, 1: list<mixed>}
	 */
	private static function open_where( Scope $scope, array $args ): array {
		global $wpdb;
		list( $scope_sql, $params ) = self::scope_where( $scope, $args );
		$where                      = "outcome = 'open' AND status = 'active'" . $scope_sql;
		$search                     = trim( (string) ( $args['search'] ?? '' ) );
		if ( '' !== $search ) {
			$where   .= ' AND name LIKE %s';
			$params[] = '%' . $wpdb->esc_like( $search ) . '%';
		}
		return array( $where, $params );
	}

	/**
	 * Scope and owner filter as a fragment that starts with " AND", or empty.
	 *
	 * @param Scope                          $scope Visibility.
	 * @param array{owner?: int|string|null} $args  `me`, `none`, a user id, or absent for everyone.
	 * @return array{0: string, 1: list<mixed>}
	 */
	private static function scope_where( Scope $scope, array $args ): array {
		list( $sql, $params ) = $scope->where();
		$owner                = $args['owner'] ?? null;
		if ( 'me' === $owner ) {
			$owner = get_current_user_id();
		}
		if ( 'none' === $owner || 0 === $owner || '0' === $owner ) {
			$sql .= ' AND owner_id IS NULL';
		} elseif ( is_numeric( $owner ) && (int) $owner > 0 ) {
			$sql     .= ' AND owner_id = %d';
			$params[] = (int) $owner;
		}
		return array( $sql, $params );
	}

	/**
	 * A site-time date range as UTC bounds: [from 00:00, the day after `to` 00:00).
	 *
	 * @param string $from Y-m-d.
	 * @param string $to   Y-m-d.
	 * @return array{0: string, 1: string}
	 */
	private static function period( string $from, string $to ): array {
		$zone = wp_timezone();
		$utc  = new DateTimeZone( 'UTC' );
		$from = DateTimeImmutable::createFromFormat( '!Y-m-d', $from, $zone );
		$to   = DateTimeImmutable::createFromFormat( '!Y-m-d', $to, $zone );
		$from = false === $from ? new DateTimeImmutable( 'today', $zone ) : $from;
		$to   = false === $to ? new DateTimeImmutable( 'today', $zone ) : $to;
		return array(
			$from->setTimezone( $utc )->format( 'Y-m-d H:i:s' ),
			$to->modify( '+1 day' )->setTimezone( $utc )->format( 'Y-m-d H:i:s' ),
		);
	}

	/**
	 * An empty forecast bucket.
	 *
	 * @param string $key Bucket key.
	 * @return array{key: string, count: int, value: float, weighted: float}
	 */
	private static function bucket( string $key ): array {
		return array(
			'key'      => $key,
			'count'    => 0,
			'value'    => 0.0,
			'weighted' => 0.0,
		);
	}

	/**
	 * Adds to a running total.
	 *
	 * @param array<string, mixed> $total    Total, changed in place.
	 * @param int                  $count    Deals.
	 * @param float                $value    Value.
	 * @param float                $weighted Weighted value.
	 */
	private static function add( array &$total, int $count, float $value, float $weighted ): void {
		$total['count']    += $count;
		$total['value']    += $value;
		$total['weighted'] += $weighted;
	}

	/**
	 * A total with its money rounded to cents.
	 *
	 * @param array<string, mixed> $total Total.
	 * @return array<string, mixed>
	 */
	private static function rounded( array $total ): array {
		$total['value']    = round( (float) $total['value'], 2 );
		$total['weighted'] = round( (float) $total['weighted'], 2 );
		return $total;
	}
}
// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter
