<?php
/**
 * Scoring models, rules and thresholds.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Scoring;

use Stedica\CRM\Audit\Audit;
use Stedica\CRM\Core\Lifecycle;
use Stedica\CRM\DB\Repo_Fields;
use Stedica\CRM\DB\Schema;
use Stedica\CRM\DB\Segment_Compiler;
use WP_Error;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own scoring tables, small and read live after every edit.

/**
 * The free plugin has one fit model and one engagement model.
 *
 * - **Fit** asks "is this who we sell to?". Each rule is a filter, like a segment, worth
 *   points when the contact matches. It does not decay.
 * - **Engagement** asks "are they paying attention now?". Each rule gives points per signal,
 *   optionally capped per day, week, month or ever. Points halve every half-life.
 *
 * Rules may be negative. Thresholds turn a grade and an engagement level into a lifecycle
 * stage move.
 */
final class Rules {

	public const KINDS = array( 'fit', 'engagement' );

	public const MAX_RULES = 50;

	public const MAX_THRESHOLDS = 10;

	public const CAP_PERIODS = array( 'day', 'week', 'month', 'ever' );

	public const GRADES = array( 'A', 'B', 'C', 'D' );

	public const THRESHOLDS_OPTION = 'stedica_crm_score_thresholds';

	/**
	 * Creates the two models. Database version 5.
	 */
	public static function seed(): void {
		global $wpdb;
		$table = Schema::table( 'score_models' );
		$now   = current_time( 'mysql', true );
		foreach ( array(
			'fit'        => array(),
			'engagement' => array( 'half_life_days' => 30 ),
		) as $kind => $settings ) {
			if ( null === $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE kind = %s AND is_default = 1', $table, $kind ) ) ) {
				$wpdb->insert(
					$table,
					array(
						'kind'       => $kind,
						'name'       => $kind,
						'settings'   => wp_json_encode( $settings ),
						'is_default' => 1,
						'created_at' => $now,
						'updated_at' => $now,
					)
				);
			}
		}
		Email_Type::backfill();
	}

	/**
	 * The default model of a kind.
	 *
	 * @param string $kind fit or engagement.
	 * @return array{id: int, settings: array<string, mixed>}
	 */
	public static function model( string $kind ): array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, settings FROM %i WHERE kind = %s AND is_default = 1 ORDER BY id ASC LIMIT 1', Schema::table( 'score_models' ), $kind ), ARRAY_A );
		if ( ! is_array( $row ) ) {
			self::seed();
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, settings FROM %i WHERE kind = %s AND is_default = 1 ORDER BY id ASC LIMIT 1', Schema::table( 'score_models' ), $kind ), ARRAY_A );
		}
		$settings = json_decode( (string) ( $row['settings'] ?? '' ), true );
		return array(
			'id'       => (int) ( $row['id'] ?? 0 ),
			'settings' => is_array( $settings ) ? $settings : array(),
		);
	}

	/**
	 * Days for engagement points to halve.
	 */
	public static function half_life(): int {
		return max( 1, (int) ( self::model( 'engagement' )['settings']['half_life_days'] ?? 30 ) );
	}

	/**
	 * A model's rules, in order.
	 *
	 * @param string $kind fit or engagement.
	 * @return list<array<string, mixed>>
	 */
	public static function get( string $kind ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE model_id = %d ORDER BY position ASC, id ASC', Schema::table( 'score_rules' ), self::model( $kind )['id'] ), ARRAY_A );
		return array_map( array( self::class, 'hydrate' ), (array) $rows );
	}

	/**
	 * Everything the engine needs, as saved.
	 *
	 * @return array{fit: list<array<string, mixed>>, engagement: list<array<string, mixed>>, half_life: int, thresholds: list<array<string, mixed>>}
	 */
	public static function config(): array {
		return array(
			'fit'        => self::get( 'fit' ),
			'engagement' => self::get( 'engagement' ),
			'half_life'  => self::half_life(),
			'thresholds' => self::thresholds(),
		);
	}

	/**
	 * Saves a model's rules: existing ones (with their id) are updated, new ones added, and
	 * the rest removed.
	 *
	 * @param string       $kind  fit or engagement.
	 * @param array<mixed> $rules Rules in order.
	 * @return list<array<string, mixed>>|WP_Error The saved rules.
	 */
	public static function save( string $kind, array $rules ) {
		global $wpdb;
		$clean = self::clean( $kind, $rules );
		if ( is_wp_error( $clean ) ) {
			return $clean;
		}
		$table    = Schema::table( 'score_rules' );
		$model_id = self::model( $kind )['id'];
		$now      = current_time( 'mysql', true );
		$existing = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE model_id = %d', $table, $model_id ) ) );
		$kept     = array();
		foreach ( $clean as $position => $rule ) {
			$row = array(
				'name'       => $rule['name'],
				'signal_key' => $rule['signal'],
				'params'     => wp_json_encode( $rule['params'] ),
				'points'     => $rule['points'],
				'cap_points' => $rule['cap_points'],
				'cap_period' => $rule['cap_period'],
				'enabled'    => $rule['enabled'] ? 1 : 0,
				'position'   => $position,
				'updated_at' => $now,
			);
			if ( $rule['id'] && in_array( $rule['id'], $existing, true ) ) {
				$wpdb->update( $table, $row, array( 'id' => $rule['id'] ) );
				$kept[] = $rule['id'];
			} else {
				$wpdb->insert(
					$table,
					$row + array(
						'model_id'   => $model_id,
						'created_at' => $now,
					)
				);
			}
		}
		foreach ( array_diff( $existing, $kept ) as $gone ) {
			$wpdb->delete( $table, array( 'id' => $gone ), array( '%d' ) );
		}
		Audit::record( 'updated', 'scoring', null, array( 'model' => $kind ) );
		return self::get( $kind );
	}

	/**
	 * Validates rules without saving them, for saving and for the simulator.
	 *
	 * @param string       $kind  fit or engagement.
	 * @param array<mixed> $rules Rules.
	 * @return list<array<string, mixed>>|WP_Error
	 */
	public static function clean( string $kind, array $rules ) {
		if ( ! in_array( $kind, self::KINDS, true ) ) {
			return self::invalid( __( 'Unknown scoring model.', 'stedica-crm' ) );
		}
		if ( count( $rules ) > self::MAX_RULES ) {
			return self::invalid( __( 'A model can have at most 50 rules.', 'stedica-crm' ) );
		}
		$signals = Signals::all();
		$clean   = array();
		foreach ( array_values( $rules ) as $rule ) {
			$rule = is_array( $rule ) ? $rule : array();
			$name = mb_substr( sanitize_text_field( (string) ( $rule['name'] ?? '' ) ), 0, 190 );
			if ( '' === $name ) {
				return self::invalid( __( 'Every rule needs a name.', 'stedica-crm' ) );
			}
			$points = (int) ( $rule['points'] ?? 0 );
			if ( 0 === $points || abs( $points ) > 100 ) {
				return self::invalid(
					/* translators: %s: rule name. */
					sprintf( __( '“%s” needs between -100 and 100 points, and not 0.', 'stedica-crm' ), $name )
				);
			}
			$params = (array) ( $rule['params'] ?? array() );
			if ( 'fit' === $kind ) {
				$signal     = 'filter';
				$definition = self::clean_definition( $params['definition'] ?? null, $name );
				if ( is_wp_error( $definition ) ) {
					return $definition;
				}
				$params     = array( 'definition' => $definition );
				$cap_points = null;
				$cap_period = '';
			} else {
				$signal = (string) ( $rule['signal'] ?? '' );
				if ( ! isset( $signals[ $signal ] ) ) {
					return self::invalid(
						/* translators: %s: rule name. */
						sprintf( __( 'Choose what “%s” gives points for.', 'stedica-crm' ), $name )
					);
				}
				$value  = mb_substr( sanitize_text_field( (string) ( $params['value'] ?? '' ) ), 0, 100 );
				$params = '' === $signals[ $signal ]['param'] || '' === $value ? array() : array( 'value' => $value );
				$period = (string) ( $rule['cap_period'] ?? '' );
				$cap    = isset( $rule['cap_points'] ) && '' !== $rule['cap_points'] ? (int) $rule['cap_points'] : null;
				if ( null !== $cap || '' !== $period ) {
					if ( null === $cap || $cap < 1 || $cap > 1000 || ! in_array( $period, self::CAP_PERIODS, true ) ) {
						return self::invalid(
							/* translators: %s: rule name. */
							sprintf( __( 'Give “%s” a limit of at least 1 point per day, week, month or ever, or no limit.', 'stedica-crm' ), $name )
						);
					}
				}
				$cap_points = $cap;
				$cap_period = null === $cap ? '' : $period;
			}
			$clean[] = array(
				'id'         => (int) ( $rule['id'] ?? 0 ),
				'name'       => $name,
				'signal'     => $signal,
				'params'     => $params,
				'points'     => $points,
				'cap_points' => $cap_points,
				'cap_period' => $cap_period,
				'enabled'    => ! isset( $rule['enabled'] ) || in_array( $rule['enabled'], array( true, 1, '1', 'true' ), true ),
			);
		}
		return $clean;
	}

	/**
	 * The thresholds, in order.
	 *
	 * @return list<array{key: string, name: string, min_grade: string, min_engagement: int, from_stages: list<string>, to_stage: string, notify: bool}>
	 */
	public static function thresholds(): array {
		$saved = get_option( self::THRESHOLDS_OPTION, array() );
		return is_array( $saved ) ? array_values( $saved ) : array();
	}

	/**
	 * Validates thresholds.
	 *
	 * @param array<mixed> $thresholds Thresholds.
	 * @return list<array<string, mixed>>|WP_Error
	 */
	public static function clean_thresholds( array $thresholds ) {
		if ( count( $thresholds ) > self::MAX_THRESHOLDS ) {
			return self::invalid( __( 'You can have at most 10 thresholds.', 'stedica-crm' ) );
		}
		$stages = Lifecycle::keys();
		$clean  = array();
		$keys   = array();
		foreach ( array_values( $thresholds ) as $threshold ) {
			$threshold = is_array( $threshold ) ? $threshold : array();
			$name      = mb_substr( sanitize_text_field( (string) ( $threshold['name'] ?? '' ) ), 0, 100 );
			if ( '' === $name ) {
				return self::invalid( __( 'Every threshold needs a name.', 'stedica-crm' ) );
			}
			$grade      = (string) ( $threshold['min_grade'] ?? '' );
			$engagement = (int) ( $threshold['min_engagement'] ?? 0 );
			if ( '' !== $grade && ! in_array( $grade, self::GRADES, true ) ) {
				return self::invalid( __( 'Choose a grade from A to D.', 'stedica-crm' ) );
			}
			if ( $engagement < 0 || $engagement > 100 || ( '' === $grade && 0 === $engagement ) ) {
				return self::invalid(
					/* translators: %s: threshold name. */
					sprintf( __( '“%s” needs a grade, an engagement level from 1 to 100, or both.', 'stedica-crm' ), $name )
				);
			}
			$from = array_values( array_intersect( array_map( 'strval', (array) ( $threshold['from_stages'] ?? array() ) ), $stages ) );
			$to   = (string) ( $threshold['to_stage'] ?? '' );
			if ( '' !== $to && ( ! in_array( $to, $stages, true ) || ! $from || in_array( $to, $from, true ) ) ) {
				return self::invalid(
					/* translators: %s: threshold name. */
					sprintf( __( '“%s” moves contacts to a stage: choose that stage and the stages it moves them from.', 'stedica-crm' ), $name )
				);
			}
			$key = sanitize_key( (string) ( $threshold['key'] ?? '' ) );
			if ( '' === $key || isset( $keys[ $key ] ) ) {
				$key = substr( sanitize_key( str_replace( ' ', '_', remove_accents( strtolower( $name ) ) ) ), 0, 30 );
				$key = '' === $key ? 't' : $key;
				for ( $n = 2, $base = $key; isset( $keys[ $key ] ); $n++ ) {
					$key = $base . '_' . $n;
				}
			}
			$keys[ $key ] = true;
			$clean[]      = array(
				'key'            => $key,
				'name'           => $name,
				'min_grade'      => $grade,
				'min_engagement' => $engagement,
				'from_stages'    => '' === $to ? array() : $from,
				'to_stage'       => $to,
				'notify'         => ! empty( $threshold['notify'] ),
			);
		}
		return $clean;
	}

	/**
	 * Saves the half-life and thresholds.
	 *
	 * @param int          $half_life  Days.
	 * @param array<mixed> $thresholds Thresholds.
	 * @return true|WP_Error
	 */
	public static function save_settings( int $half_life, array $thresholds ) {
		global $wpdb;
		if ( $half_life < 1 || $half_life > 365 ) {
			return self::invalid( __( 'The half-life is between 1 and 365 days.', 'stedica-crm' ) );
		}
		$clean = self::clean_thresholds( $thresholds );
		if ( is_wp_error( $clean ) ) {
			return $clean;
		}
		$model                      = self::model( 'engagement' );
		$settings                   = $model['settings'];
		$settings['half_life_days'] = $half_life;
		$wpdb->update(
			Schema::table( 'score_models' ),
			array(
				'settings'   => wp_json_encode( $settings ),
				'updated_at' => current_time( 'mysql', true ),
			),
			array( 'id' => $model['id'] )
		);
		update_option( self::THRESHOLDS_OPTION, $clean, false );
		Audit::record( 'updated', 'scoring', null, array( 'model' => 'settings' ) );
		return true;
	}

	/**
	 * Whether a fit rule's filter is valid, and keeps away from sensitive fields.
	 *
	 * @param mixed  $definition Segment-style definition.
	 * @param string $name       Rule name, for messages.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function clean_definition( $definition, string $name ) {
		if ( ! is_array( $definition ) || empty( $definition['conditions'] ) ) {
			return self::invalid(
				/* translators: %s: rule name. */
				sprintf( __( 'Give “%s” at least one condition.', 'stedica-crm' ), $name )
			);
		}
		$sensitive = array();
		foreach ( Repo_Fields::by_key( 'contact' ) as $key => $field ) {
			if ( ! empty( $field['is_sensitive'] ) ) {
				$sensitive[] = 'cf:' . $key;
			}
		}
		$fields = array();
		array_walk_recursive(
			$definition,
			static function ( $value, $key ) use ( &$fields ) {
				if ( 'field' === $key ) {
					$fields[] = (string) $value;
				}
			}
		);
		if ( array_intersect( $fields, $sensitive ) ) {
			return self::invalid( __( 'Sensitive fields cannot be used for scoring.', 'stedica-crm' ) );
		}
		return Segment_Compiler::validate( $definition );
	}

	/**
	 * A stored rule as an array.
	 *
	 * @param array<string, mixed> $row Row.
	 * @return array<string, mixed>
	 */
	private static function hydrate( array $row ): array {
		$params = json_decode( (string) $row['params'], true );
		return array(
			'id'         => (int) $row['id'],
			'name'       => (string) $row['name'],
			'signal'     => (string) $row['signal_key'],
			'params'     => is_array( $params ) ? $params : array(),
			'points'     => (int) $row['points'],
			'cap_points' => null === $row['cap_points'] ? null : (int) $row['cap_points'],
			'cap_period' => (string) $row['cap_period'],
			'enabled'    => (bool) $row['enabled'],
		);
	}

	/**
	 * A 400 error.
	 *
	 * @param string $message Message.
	 */
	private static function invalid( string $message ): WP_Error {
		return new WP_Error( 'stedica_crm_scoring_invalid', $message, array( 'status' => 400 ) );
	}
}
// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
