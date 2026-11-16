<?php
/**
 * The rule simulator.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Scoring;

use Stedica\CRM\DB\Schema;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Scores contacts with rules that are not saved yet and compares the result with the scores
 * they have now: how many would change, which grades they would land in, and how many would
 * cross each threshold ("31 would become marketing qualified"). Nothing is written.
 *
 * It walks contacts in id order for a few seconds at a time and returns where it stopped, so
 * a large site is simulated in several calls with a progress bar, and a small one in one.
 */
final class Simulator {

	private const BATCH = 500;

	/**
	 * Runs part of a simulation.
	 *
	 * @param array<string, mixed> $proposal fit and engagement rules, half_life_days, thresholds; missing parts use what is saved.
	 * @param int                  $after    Last contact id processed by the previous call.
	 * @param float                $budget   Seconds.
	 * @return array<string, mixed>|WP_Error Partial totals to add up, and the next `after`.
	 */
	public static function run( array $proposal, int $after = 0, float $budget = 4.0 ) {
		global $wpdb;
		$config = self::config( $proposal );
		if ( is_wp_error( $config ) ) {
			return $config;
		}
		$keys    = array_column( $config['thresholds'], null, 'key' );
		$started = microtime( true );
		$totals  = array(
			'processed'       => 0,
			'changed'         => 0,
			'fit_up'          => 0,
			'fit_down'        => 0,
			'engagement_up'   => 0,
			'engagement_down' => 0,
			'grade_changed'   => 0,
			'qualified'       => array_fill_keys( array_keys( $keys ), 0 ),
			'before'          => array(),
			'after'           => array(),
			'examples'        => array(),
		);
		$done    = false;
		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Walks the plugin's own contacts table.
			$ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE id > %d ORDER BY id ASC LIMIT %d', Schema::table( 'contacts' ), $after, self::BATCH ) ) );
			if ( ! $ids ) {
				$done = true;
				break;
			}
			foreach ( Engine::score( $ids, $config, false ) as $id => $result ) {
				$before = $result['before'];
				++$totals['processed'];
				if ( $result['fit'] !== $before['fit'] || $result['engagement'] !== $before['engagement'] || $result['grade'] !== $before['grade'] ) {
					++$totals['changed'];
				}
				$totals['fit_up']          += (int) ( $result['fit'] > $before['fit'] );
				$totals['fit_down']        += (int) ( $result['fit'] < $before['fit'] );
				$totals['engagement_up']   += (int) ( $result['engagement'] > $before['engagement'] );
				$totals['engagement_down'] += (int) ( $result['engagement'] < $before['engagement'] );
				$totals['grade_changed']   += (int) ( $result['grade'] !== $before['grade'] );
				if ( '' !== $before['grade'] ) {
					$totals['before'][ $before['grade'] ] = ( $totals['before'][ $before['grade'] ] ?? 0 ) + 1;
				}
				if ( '' !== $result['grade'] ) {
					$totals['after'][ $result['grade'] ] = ( $totals['after'][ $result['grade'] ] ?? 0 ) + 1;
				}
				foreach ( array_diff( $result['satisfied'], $before['qualified'] ) as $key ) {
					$threshold = $keys[ $key ];
					if ( '' === $threshold['to_stage'] || in_array( $before['stage'], $threshold['from_stages'], true ) ) {
						++$totals['qualified'][ $key ];
					}
				}
				$gain = ( $result['fit'] + $result['engagement'] ) - ( $before['fit'] + $before['engagement'] );
				if ( 0 !== $gain ) {
					$totals['examples'][] = array(
						'id'     => $id,
						'gain'   => $gain,
						'before' => array( $before['grade'], $before['fit'], $before['engagement'] ),
						'after'  => array( $result['grade'], $result['fit'], $result['engagement'] ),
					);
				}
			}
			usort( $totals['examples'], static fn( $a, $b ) => abs( $b['gain'] ) <=> abs( $a['gain'] ) );
			$totals['examples'] = array_slice( $totals['examples'], 0, 5 );
			$after              = end( $ids );
		} while ( microtime( true ) - $started < $budget );

		return $totals + array(
			'names' => array_column( $config['thresholds'], 'name', 'key' ),
			'next'  => $after,
			'done'  => $done,
		);
	}

	/**
	 * The proposal, validated, with saved parts filled in.
	 *
	 * @param array<string, mixed> $proposal Proposal.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function config( array $proposal ) {
		$config = Rules::config();
		foreach ( Rules::KINDS as $kind ) {
			if ( isset( $proposal[ $kind ] ) ) {
				$rules = Rules::clean( $kind, (array) $proposal[ $kind ] );
				if ( is_wp_error( $rules ) ) {
					return $rules;
				}
				// Unsaved rules get temporary ids, so their limits and receipts stay apart.
				foreach ( $rules as $n => &$rule ) {
					if ( ! $rule['id'] ) {
						$rule['id'] = -1 - $n;
					}
				}
				unset( $rule );
				$config[ $kind ] = $rules;
			}
		}
		if ( isset( $proposal['half_life_days'] ) ) {
			$config['half_life'] = max( 1, min( 365, (int) $proposal['half_life_days'] ) );
		}
		if ( isset( $proposal['thresholds'] ) ) {
			$thresholds = Rules::clean_thresholds( (array) $proposal['thresholds'] );
			if ( is_wp_error( $thresholds ) ) {
				return $thresholds;
			}
			$config['thresholds'] = $thresholds;
		}
		return $config;
	}
}
