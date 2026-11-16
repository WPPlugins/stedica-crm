<?php
/**
 * The scoring engine.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Scoring;

use Stedica\CRM\Core\Lifecycle;
use Stedica\CRM\Core\Settings;
use Stedica\CRM\DB\Repo_Activities;
use Stedica\CRM\DB\Repo_Contacts;
use Stedica\CRM\DB\Repo_Fields;
use Stedica\CRM\DB\Schema;
use Stedica\CRM\DB\Segment_Compiler;
use Stedica\CRM\DB\Timeline;
use Stedica\CRM\Security\Scope;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Scores are computed from live data and written to the plugin's own tables.

/**
 * Scores contacts in batches. One code path serves a single contact after something it did,
 * the nightly re-score, a re-score after a rule edit, and the simulator (which writes
 * nothing).
 *
 * - **Fit** (0–100): the points of every fit rule whose filter the contact matches, all in
 *   one query per batch. Grade A from 75, B from 50, C from 25, otherwise D.
 * - **Engagement** (0–100): signals are read back from where they live, oldest first. Each
 *   matching rule gives its points, up to its limit per period. Points halve every
 *   half-life; signals older than six half-lives are left out. Level 1 from 75, 2 from 50,
 *   3 from 25, otherwise 4.
 * - **Grade**: letter and level, such as A1, when both models have rules.
 * - **Receipts**: the engagement points, one row per rule and day, kept as the contact's
 *   "why". Fit reasons are worked out when asked for, from the current data.
 * - **Thresholds**: crossing one (not already being over it) can move the lifecycle stage,
 *   notify the owner and fire `stedica_crm_score_qualified`. A person who moves the contact
 *   back is not overruled until the contact drops below and crosses again.
 *
 * A contact who objected, or withdrew consent to profiling, is not scored at all, and their
 * receipts are deleted. With "score only with consent" on, only contacts who gave consent to
 * profiling are scored.
 */
final class Engine {

	public const LETTERS = array(
		'A' => 75,
		'B' => 50,
		'C' => 25,
	);

	public const LEVELS = array(
		1 => 75,
		2 => 50,
		3 => 25,
	);

	private const WINDOW_HALF_LIVES = 6;

	private const INLINE_LIMIT = 100;

	/**
	 * Contacts to score at the end of this request.
	 *
	 * @var array<int, true>
	 */
	private static array $queue = array();

	private static bool $flushing = false;

	/**
	 * Hooks the events that change a contact's score.
	 */
	public static function register(): void {
		add_action( 'stedica_crm_contact_created', array( self::class, 'record_changed' ) );
		add_action( 'stedica_crm_contact_updated', array( self::class, 'record_changed' ) );
		add_action( 'stedica_crm_activity_added', array( self::class, 'activity_added' ), 10, 2 );
		add_action( 'stedica_crm_consent_recorded', array( self::class, 'queue' ) );
		add_action( 'stedica_crm_deal_created', array( self::class, 'deal_created' ) );
		add_action( 'shutdown', array( self::class, 'flush' ) );
	}

	/**
	 * A contact was created or changed.
	 *
	 * @param array<string, mixed>|null $record Contact.
	 */
	public static function record_changed( $record ): void {
		if ( is_array( $record ) && ! empty( $record['id'] ) ) {
			self::queue( (int) $record['id'] );
		}
	}

	/**
	 * Something was added to a contact's timeline.
	 *
	 * @param string $object_type Record type.
	 * @param int    $object_id   Record id.
	 */
	public static function activity_added( $object_type, $object_id ): void {
		if ( 'contact' === $object_type ) {
			self::queue( (int) $object_id );
		}
	}

	/**
	 * A deal was created: its contacts may earn points.
	 *
	 * @param array<string, mixed>|null $record Deal.
	 */
	public static function deal_created( $record ): void {
		global $wpdb;
		if ( ! is_array( $record ) || empty( $record['id'] ) ) {
			return;
		}
		foreach ( $wpdb->get_col( $wpdb->prepare( 'SELECT contact_id FROM %i WHERE deal_id = %d', Schema::table( 'deal_contacts' ), (int) $record['id'] ) ) as $contact_id ) {
			self::queue( (int) $contact_id );
		}
	}

	/**
	 * Scores a contact at the end of the request, once, however many things happened.
	 *
	 * @param int $contact_id Contact.
	 */
	public static function queue( $contact_id ): void {
		$contact_id = (int) $contact_id;
		if ( $contact_id > 0 ) {
			self::$queue[ $contact_id ] = true;
		}
	}

	/**
	 * Scores the queued contacts. Large batches (a bulk edit, an import) go to the background
	 * job instead of slowing the request down.
	 */
	public static function flush(): void {
		if ( self::$flushing || ! self::$queue ) {
			return;
		}
		$config = Rules::config();
		if ( ! self::active( $config ) ) {
			self::$queue = array();
			return;
		}
		self::$flushing = true;
		try {
			// A second pass picks up contacts that the first pass itself changed (a stage move).
			foreach ( array( 1, 2 ) as $pass ) {
				if ( ! self::$queue ) {
					break;
				}
				$ids         = array_keys( self::$queue );
				self::$queue = array();
				if ( count( $ids ) > self::INLINE_LIMIT ) {
					Jobs::defer( $ids );
					continue;
				}
				self::score( $ids, $config );
			}
			self::$queue = array();
		} finally {
			self::$flushing = false;
		}
	}

	/**
	 * Whether any rule is switched on.
	 *
	 * @param array<string, mixed> $config Config.
	 */
	public static function active( array $config ): bool {
		foreach ( array( 'fit', 'engagement' ) as $kind ) {
			foreach ( (array) $config[ $kind ] as $rule ) {
				if ( ! empty( $rule['enabled'] ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Scores contacts.
	 *
	 * @param list<int>                 $ids    Contacts.
	 * @param array<string, mixed>|null $config Rules and settings; the saved ones by default.
	 * @param bool                      $write  False for a simulation.
	 * @return array<int, array<string, mixed>> Results by contact: fit, engagement, grade,
	 *                                          satisfied, blocked, receipts, matched, before.
	 */
	public static function score( array $ids, ?array $config = null, bool $write = true ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( ! $ids ) {
			return array();
		}
		$config    = $config ?? Rules::config();
		$fit_rules = array_values( array_filter( (array) $config['fit'], static fn( $rule ) => ! empty( $rule['enabled'] ) ) );
		$eng_rules = array_values( array_filter( (array) $config['engagement'], static fn( $rule ) => ! empty( $rule['enabled'] ) ) );
		$half_life = max( 1, (int) $config['half_life'] );
		$graded    = $fit_rules && $eng_rules;

		$rows = self::rows( $ids );
		if ( ! $rows ) {
			// Every one was deleted since it was queued.
			return array();
		}
		$blocked  = self::blocked( array_keys( $rows ) );
		$scorable = array_values( array_diff( array_keys( $rows ), $blocked ) );
		$fit      = self::fit( $scorable, $fit_rules );
		$receipts = self::engagement( $scorable, $eng_rules, $half_life );

		$results = array();
		foreach ( $rows as $id => $row ) {
			$before = array(
				'fit'        => (int) $row['fit_score'],
				'engagement' => (int) $row['engagement_score'],
				'grade'      => (string) $row['grade'],
				'qualified'  => array_values( array_filter( explode( ',', (string) $row['score_qualified'] ) ) ),
				'stage'      => (string) $row['lifecycle_stage'],
			);
			if ( in_array( $id, $blocked, true ) ) {
				$results[ $id ] = array(
					'fit'        => 0,
					'engagement' => 0,
					'grade'      => '',
					'satisfied'  => array(),
					'blocked'    => true,
					'receipts'   => array(),
					'matched'    => array(),
					'before'     => $before,
				);
				continue;
			}
			$fit_score  = $fit[ $id ]['score'] ?? 0;
			$engagement = self::decayed( array_values( $receipts[ $id ] ?? array() ), $half_life );
			$satisfied  = array();
			foreach ( (array) $config['thresholds'] as $threshold ) {
				if ( self::satisfies( $threshold, $fit_score, $engagement, (bool) $fit_rules, (bool) $eng_rules ) ) {
					$satisfied[] = (string) $threshold['key'];
				}
			}
			$results[ $id ] = array(
				'fit'        => $fit_score,
				'engagement' => $engagement,
				'grade'      => $graded ? self::letter( $fit_score ) . self::level( $engagement ) : '',
				'satisfied'  => $satisfied,
				'blocked'    => false,
				'receipts'   => array_values( $receipts[ $id ] ?? array() ),
				'matched'    => $fit[ $id ]['matched'] ?? array(),
				'before'     => $before,
			);
		}
		if ( $write ) {
			self::write( $results, $rows, (array) $config['thresholds'] );
		}
		return $results;
	}

	/**
	 * The grade letter for a fit score.
	 *
	 * @param int $fit Fit score.
	 */
	public static function letter( int $fit ): string {
		foreach ( self::LETTERS as $letter => $from ) {
			if ( $fit >= $from ) {
				return $letter;
			}
		}
		return 'D';
	}

	/**
	 * The engagement level for an engagement score.
	 *
	 * @param int $engagement Engagement score.
	 */
	public static function level( int $engagement ): int {
		foreach ( self::LEVELS as $level => $from ) {
			if ( $engagement >= $from ) {
				return $level;
			}
		}
		return 4;
	}

	/**
	 * Whether scores meet a threshold.
	 *
	 * @param array<string, mixed> $threshold  Threshold.
	 * @param int                  $fit        Fit score.
	 * @param int                  $engagement Engagement score.
	 * @param bool                 $has_fit    Whether the fit model has rules.
	 * @param bool                 $has_eng    Whether the engagement model has rules.
	 */
	public static function satisfies( array $threshold, int $fit, int $engagement, bool $has_fit, bool $has_eng ): bool {
		$grade = (string) ( $threshold['min_grade'] ?? '' );
		if ( '' !== $grade && ( ! $has_fit || strcmp( self::letter( $fit ), $grade ) > 0 ) ) {
			return false;
		}
		$min = (int) ( $threshold['min_engagement'] ?? 0 );
		return $min <= 0 || ( $has_eng && $engagement >= $min );
	}

	/**
	 * The current value of receipts after decay.
	 *
	 * @param list<array<string, mixed>> $receipts  Receipts.
	 * @param int                        $half_life Days.
	 */
	public static function decayed( array $receipts, int $half_life ): int {
		$sum = 0.0;
		foreach ( $receipts as $receipt ) {
			$sum += self::current( (int) $receipt['points'], (string) $receipt['occurred_at'], $half_life );
		}
		return (int) round( max( 0.0, min( 100.0, $sum ) ) );
	}

	/**
	 * What points earned at a time are worth now.
	 *
	 * @param int    $points    Points when earned.
	 * @param string $at        UTC, Y-m-d H:i:s.
	 * @param int    $half_life Days.
	 */
	public static function current( int $points, string $at, int $half_life ): float {
		$age = max( 0, time() - (int) strtotime( $at . ' UTC' ) ) / DAY_IN_SECONDS;
		return $points * pow( 0.5, $age / max( 1, $half_life ) );
	}

	/**
	 * Why a contact has its score: fit rules matched now, receipts, thresholds met.
	 *
	 * @param int $contact_id Contact.
	 * @return array<string, mixed>
	 */
	public static function explain( int $contact_id ): array {
		global $wpdb;
		$config    = Rules::config();
		$half_life = (int) $config['half_life'];
		$row       = self::rows( array( $contact_id ) )[ $contact_id ] ?? null;
		$blocked   = null !== $row && in_array( $contact_id, self::blocked( array( $contact_id ) ), true );
		$fit_rules = array_values( array_filter( $config['fit'], static fn( $rule ) => $rule['enabled'] ) );
		$matched   = $blocked ? array() : ( self::fit( array( $contact_id ), $fit_rules )[ $contact_id ]['matched'] ?? array() );
		$fit       = array();
		foreach ( $fit_rules as $rule ) {
			if ( in_array( $rule['id'], $matched, true ) ) {
				$fit[] = array(
					'rule'   => $rule['name'],
					'points' => $rule['points'],
				);
			}
		}
		$rows     = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE contact_id = %d AND model_id = %d ORDER BY occurred_at DESC, id DESC LIMIT 500', Schema::table( 'score_events' ), $contact_id, Rules::model( 'engagement' )['id'] ), ARRAY_A );
		$receipts = array();
		foreach ( (array) $rows as $receipt ) {
			$receipts[] = array(
				'rule'        => (string) $receipt['rule_name'],
				'signal'      => (string) $receipt['signal_key'],
				'day'         => (string) $receipt['day'],
				'signals'     => (int) $receipt['signals'],
				'points'      => (int) $receipt['points'],
				'now'         => round( self::current( (int) $receipt['points'], (string) $receipt['occurred_at'], $half_life ), 1 ),
				'detail'      => (string) $receipt['detail'],
				'occurred_at' => (string) $receipt['occurred_at'],
			);
		}
		$names = array_column( $config['thresholds'], 'name', 'key' );
		return array(
			'fit'        => (int) ( $row['fit_score'] ?? 0 ),
			'engagement' => (int) ( $row['engagement_score'] ?? 0 ),
			'grade'      => (string) ( $row['grade'] ?? '' ),
			'scored_at'  => $row['scored_at'] ?? null,
			'blocked'    => $blocked,
			'models'     => array(
				'fit'        => (bool) $fit_rules,
				'engagement' => (bool) array_filter( $config['engagement'], static fn( $rule ) => $rule['enabled'] ),
			),
			'half_life'  => $half_life,
			'fit_rules'  => $fit,
			'receipts'   => $receipts,
			'thresholds' => array_values( array_filter( array_map( static fn( $key ) => $names[ $key ] ?? '', array_filter( explode( ',', (string) ( $row['score_qualified'] ?? '' ) ) ) ) ) ),
		);
	}

	/**
	 * Contacts per grade.
	 *
	 * @param Scope $scope Viewer's scope.
	 * @return array<string, int>
	 */
	public static function matrix( Scope $scope ): array {
		global $wpdb;
		list( $scope_sql, $scope_params ) = $scope->where();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $scope_sql holds placeholders only.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT grade, COUNT(*) AS n FROM %i WHERE grade <> '' AND status = 'active'{$scope_sql} GROUP BY grade", array_merge( array( Schema::table( 'contacts' ) ), $scope_params ) ), ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[ (string) $row['grade'] ] = (int) $row['n'];
		}
		return $out;
	}

	/**
	 * Deletes a contact's receipts (the contact was deleted or erased).
	 *
	 * @param int $contact_id Contact.
	 */
	public static function forget_contact( int $contact_id ): void {
		global $wpdb;
		$wpdb->delete( Schema::table( 'score_events' ), array( 'contact_id' => $contact_id ), array( '%d' ) );
	}

	/**
	 * After a merge, the surviving contact is scored again from the combined history.
	 *
	 * @param int $from Merged contact.
	 * @param int $to   Surviving contact.
	 */
	public static function merge_contact( int $from, int $to ): void {
		self::forget_contact( $from );
		self::queue( $to );
	}

	/**
	 * The stored score columns of contacts.
	 *
	 * @param list<int> $ids Contacts.
	 * @return array<int, array<string, mixed>>
	 */
	private static function rows( array $ids ): array {
		global $wpdb;
		if ( ! $ids ) {
			return array();
		}
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $placeholders is a list of %d.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, first_name, last_name, email, owner_id, lifecycle_stage, version, fit_score, engagement_score, grade, score_qualified, scored_at FROM %i WHERE id IN ({$placeholders})",
				array_merge( array( Schema::table( 'contacts' ) ), $ids )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row['id'] ] = $row;
		}
		ksort( $out );
		return $out;
	}

	/**
	 * Contacts that must not be scored: an objection stands, profiling consent was withdrawn,
	 * or (with "score only with consent") it was never given. The premium package's AI steps
	 * obey the same answer.
	 *
	 * @param list<int> $ids Contacts.
	 * @return list<int>
	 */
	public static function blocked( array $ids ): array {
		global $wpdb;
		if ( ! $ids ) {
			return array();
		}
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $placeholders is a list of %d.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT contact_id, purpose, status FROM %i WHERE contact_id IN ({$placeholders})",
				array_merge( array( Schema::table( 'contact_consents' ) ), $ids )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$blocked   = array();
		$consented = array();
		foreach ( (array) $rows as $row ) {
			$id = (int) $row['contact_id'];
			if ( 'objected' === $row['status'] || ( 'profiling' === $row['purpose'] && 'withdrawn' === $row['status'] ) ) {
				$blocked[ $id ] = true;
			}
			if ( 'profiling' === $row['purpose'] && 'granted' === $row['status'] ) {
				$consented[ $id ] = true;
			}
		}
		if ( Settings::get( 'score_consent_only' ) ) {
			foreach ( $ids as $id ) {
				if ( ! isset( $consented[ $id ] ) ) {
					$blocked[ $id ] = true;
				}
			}
		}
		return array_map( 'intval', array_keys( $blocked ) );
	}

	/**
	 * Fit scores: every rule as a CASE in one query.
	 *
	 * @param list<int>                  $ids   Contacts.
	 * @param list<array<string, mixed>> $rules Enabled fit rules.
	 * @return array<int, array{score: int, matched: list<int>}>
	 */
	private static function fit( array $ids, array $rules ): array {
		global $wpdb;
		if ( ! $ids || ! $rules ) {
			return array();
		}
		$selects   = array();
		$params    = array();
		$used      = array();
		$sensitive = array_column( array_filter( Repo_Fields::all( 'contact' ), static fn( $field ) => ! empty( $field['is_sensitive'] ) ), 'key' );
		foreach ( $rules as $n => $rule ) {
			$definition = (array) ( $rule['params']['definition'] ?? array() );
			if ( $sensitive && array_intersect( $sensitive, Segment_Compiler::custom_fields( $definition ) ) ) {
				// A field marked sensitive after the rule was saved: it may no longer score anyone.
				continue;
			}
			$compiled = Segment_Compiler::compile( $definition );
			if ( is_wp_error( $compiled ) || '' === $compiled[0] ) {
				continue;
			}
			$selects[]  = "(CASE WHEN ({$compiled[0]}) THEN 1 ELSE 0 END) AS m{$n}";
			$params     = array_merge( $params, $compiled[1] );
			$used[ $n ] = $rule;
		}
		if ( ! $selects ) {
			return array();
		}
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$select_sql   = implode( ', ', $selects );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- The CASE expressions come from the segment compiler, which emits placeholders only; $placeholders is a list of %d.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, {$select_sql} FROM %i WHERE id IN ({$placeholders})",
				array_merge( $params, array( Schema::table( 'contacts' ) ), $ids )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$out = array();
		foreach ( (array) $rows as $row ) {
			$points  = 0;
			$matched = array();
			foreach ( $used as $n => $rule ) {
				if ( '1' === (string) $row[ 'm' . $n ] ) {
					$points   += (int) $rule['points'];
					$matched[] = (int) $rule['id'];
				}
			}
			$out[ (int) $row['id'] ] = array(
				'score'   => max( 0, min( 100, $points ) ),
				'matched' => $matched,
			);
		}
		return $out;
	}

	/**
	 * Engagement receipts: signals replayed through the rules, with limits per period.
	 *
	 * @param list<int>                  $ids       Contacts.
	 * @param list<array<string, mixed>> $rules     Enabled engagement rules.
	 * @param int                        $half_life Days.
	 * @return array<int, array<string, array<string, mixed>>> Receipts by contact, keyed by rule and day.
	 */
	private static function engagement( array $ids, array $rules, int $half_life ): array {
		if ( ! $ids || ! $rules ) {
			return array();
		}
		$since  = gmdate( 'Y-m-d H:i:s', time() - self::WINDOW_HALF_LIVES * $half_life * DAY_IN_SECONDS );
		$events = Signals::events( $ids, $since, array_values( array_unique( array_column( $rules, 'signal' ) ) ) );
		$text   = array_keys( array_filter( Signals::all(), static fn( $signal ) => in_array( $signal['param'], array( 'text', 'name' ), true ) ) );
		$lists  = array_keys( array_filter( Signals::all(), static fn( $signal ) => 'product' === $signal['param'] ) );
		$out    = array();
		foreach ( $events as $contact_id => $list ) {
			$used = array();
			foreach ( $list as $event ) {
				foreach ( $rules as $rule ) {
					if ( $rule['signal'] !== $event['signal'] ) {
						continue;
					}
					$want = strtolower( (string) ( $rule['params']['value'] ?? '' ) );
					if ( '' !== $want ) {
						if ( in_array( $rule['signal'], $text, true ) ) {
							$matches = str_contains( strtolower( $event['match'] ), $want );
						} elseif ( in_array( $rule['signal'], $lists, true ) ) {
							// An order matches if any of its products is the one asked for.
							$matches = in_array( $want, explode( ',', $event['match'] ), true );
						} else {
							$matches = strtolower( $event['match'] ) === $want;
						}
						if ( ! $matches ) {
							continue;
						}
					}
					$points = (int) $rule['points'];
					$day    = substr( $event['at'], 0, 10 );
					$key    = $rule['id'] . '|' . $day;
					if ( null !== $rule['cap_points'] && '' !== $rule['cap_period'] ) {
						$bucket = $rule['id'] . '|' . self::bucket( (string) $rule['cap_period'], $event['at'] );
						$left   = (int) $rule['cap_points'] - ( $used[ $bucket ] ?? 0 );
						if ( $left <= 0 ) {
							// Over the limit: counted on the day's receipt, worth nothing.
							if ( isset( $out[ $contact_id ][ $key ] ) ) {
								++$out[ $contact_id ][ $key ]['signals'];
							}
							continue;
						}
						$size            = min( abs( $points ), $left );
						$used[ $bucket ] = ( $used[ $bucket ] ?? 0 ) + $size;
						$points          = $points < 0 ? -$size : $size;
					}
					if ( ! isset( $out[ $contact_id ][ $key ] ) ) {
						$out[ $contact_id ][ $key ] = array(
							'rule_id'     => (int) $rule['id'],
							'rule_name'   => (string) $rule['name'],
							'signal'      => (string) $rule['signal'],
							'day'         => $day,
							'signals'     => 0,
							'points'      => 0,
							'detail'      => mb_substr( (string) $event['detail'], 0, 190 ),
							'occurred_at' => $event['at'],
						);
					}
					++$out[ $contact_id ][ $key ]['signals'];
					$out[ $contact_id ][ $key ]['points']     += $points;
					$out[ $contact_id ][ $key ]['occurred_at'] = $event['at'];
				}
			}
		}
		return $out;
	}

	/**
	 * The period a time falls in, for limits.
	 *
	 * @param string $period day, week, month or ever.
	 * @param string $at     UTC time.
	 */
	private static function bucket( string $period, string $at ): string {
		switch ( $period ) {
			case 'day':
				return substr( $at, 0, 10 );
			case 'week':
				return gmdate( 'o-W', (int) strtotime( $at . ' UTC' ) );
			case 'month':
				return substr( $at, 0, 7 );
		}
		return 'ever';
	}

	/**
	 * Stores results: score columns, receipts, and what crossing a threshold does.
	 *
	 * @param array<int, array<string, mixed>> $results    Results.
	 * @param array<int, array<string, mixed>> $rows       Contacts before.
	 * @param list<array<string, mixed>>       $thresholds Thresholds.
	 */
	private static function write( array $results, array $rows, array $thresholds ): void {
		global $wpdb;
		$contacts = Schema::table( 'contacts' );
		$events   = Schema::table( 'score_events' );
		$model    = Rules::model( 'engagement' )['id'];
		$now      = current_time( 'mysql', true );
		$changed  = false;
		foreach ( $results as $id => $result ) {
			$row     = $rows[ $id ];
			$changes = array(
				'fit_score'        => $result['fit'],
				'engagement_score' => $result['engagement'],
				'grade'            => $result['grade'],
				'score_qualified'  => implode( ',', $result['satisfied'] ),
			);
			foreach ( $changes as $column => $value ) {
				if ( (string) $value === (string) $row[ $column ] ) {
					unset( $changes[ $column ] );
				}
			}
			if ( $changes || null === $row['scored_at'] ) {
				$wpdb->update( $contacts, $changes + array( 'scored_at' => $now ), array( 'id' => $id ) );
				$changed = true;
			}
		}

		$ids          = array_keys( $results );
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $placeholders and $values are lists of placeholders.
		$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE model_id = %d AND contact_id IN ({$placeholders})", array_merge( array( $events, $model ), $ids ) ) );
		$rows_sql = array();
		$params   = array();
		foreach ( $results as $id => $result ) {
			foreach ( $result['receipts'] as $receipt ) {
				$rows_sql[] = '(%d, %d, %d, %s, %s, %s, %d, %d, %s, %s)';
				array_push( $params, $id, $model, $receipt['rule_id'], $receipt['rule_name'], $receipt['signal'], $receipt['day'], $receipt['signals'], $receipt['points'], $receipt['detail'], $receipt['occurred_at'] );
				if ( count( $rows_sql ) >= 200 ) {
					$values = implode( ', ', $rows_sql );
					$wpdb->query( $wpdb->prepare( "INSERT INTO %i (contact_id, model_id, rule_id, rule_name, signal_key, day, signals, points, detail, occurred_at) VALUES {$values}", array_merge( array( $events ), $params ) ) );
					$rows_sql = array();
					$params   = array();
				}
			}
		}
		if ( $rows_sql ) {
			$values = implode( ', ', $rows_sql );
			$wpdb->query( $wpdb->prepare( "INSERT INTO %i (contact_id, model_id, rule_id, rule_name, signal_key, day, signals, points, detail, occurred_at) VALUES {$values}", array_merge( array( $events ), $params ) ) );
		}
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
		if ( $changed ) {
			wp_cache_set_last_changed( 'stedica_crm_contacts' );
		}

		/**
		 * Fires after contacts' scores were written, whether or not they changed.
		 *
		 * @param list<int> $ids Contacts.
		 */
		do_action( 'stedica_crm_scores_written', $ids );

		$by_key = array_column( $thresholds, null, 'key' );
		foreach ( $results as $id => $result ) {
			foreach ( array_diff( $result['satisfied'], $result['before']['qualified'] ) as $key ) {
				if ( isset( $by_key[ $key ] ) ) {
					self::qualify( $rows[ $id ], $by_key[ $key ], $result );
				}
			}
		}
	}

	/**
	 * A contact crossed a threshold: move the stage if it applies, record it, tell the owner.
	 *
	 * @param array<string, mixed> $row       Contact before.
	 * @param array<string, mixed> $threshold Threshold.
	 * @param array<string, mixed> $result    New scores.
	 */
	private static function qualify( array $row, array $threshold, array $result ): void {
		$id    = (int) $row['id'];
		$moved = '';
		if ( '' !== $threshold['to_stage'] ) {
			if ( ! in_array( (string) $row['lifecycle_stage'], (array) $threshold['from_stages'], true ) ) {
				return;
			}
			Timeline::set_source( 'scoring' );
			$updated = Repo_Contacts::update( $id, array( 'lifecycle_stage' => $threshold['to_stage'] ), (int) $row['version'], Scope::everything() );
			Timeline::set_source( 'manual' );
			if ( is_wp_error( $updated ) ) {
				return;
			}
			$moved = (string) $threshold['to_stage'];
		}
		Repo_Activities::add(
			'contact',
			$id,
			'score_qualified',
			array(
				'subject' => (string) $threshold['name'],
				'meta'    => array(
					'threshold'  => (string) $threshold['key'],
					'grade'      => $result['grade'],
					'fit'        => $result['fit'],
					'engagement' => $result['engagement'],
					'from'       => (string) $row['lifecycle_stage'],
					'to'         => $moved,
				),
				'user_id' => null,
			)
		);
		if ( ! empty( $threshold['notify'] ) ) {
			self::notify( $row, $threshold, $result, $moved );
		}

		/**
		 * Fires when a contact crosses a scoring threshold.
		 *
		 * @param int                  $contact_id Contact.
		 * @param array<string, mixed> $threshold  Threshold.
		 * @param array<string, mixed> $result     Scores: fit, engagement, grade.
		 */
		do_action( 'stedica_crm_score_qualified', $id, $threshold, $result );
	}

	/**
	 * Emails the contact's owner, when the site asked for it. In-app, the contact appears on
	 * the owner's Today screen either way.
	 *
	 * @param array<string, mixed> $row       Contact.
	 * @param array<string, mixed> $threshold Threshold.
	 * @param array<string, mixed> $result    Scores.
	 * @param string               $moved     New stage, or empty.
	 */
	private static function notify( array $row, array $threshold, array $result, string $moved ): void {
		$owner = (int) $row['owner_id'];
		$user  = $owner > 0 ? get_userdata( $owner ) : false;
		if ( ! Settings::get( 'score_notify_email' ) || ! $user || '' === $user->user_email ) {
			return;
		}
		$switched = switch_to_user_locale( $owner );
		$name     = trim( $row['first_name'] . ' ' . $row['last_name'] );
		$name     = '' !== $name ? $name : (string) $row['email'];
		$lines    = array(
			/* translators: 1: grade such as A1, 2: fit score, 3: engagement score. */
			sprintf( __( 'Grade %1$s · fit %2$d · engagement %3$d', 'stedica-crm' ), $result['grade'] ? $result['grade'] : '—', $result['fit'], $result['engagement'] ),
		);
		if ( '' !== $moved ) {
			$labels  = array_column( Lifecycle::stages(), 'label', 'value' );
			$lines[] = sprintf(
				/* translators: %s: lifecycle stage. */
				__( 'Moved to: %s', 'stedica-crm' ),
				$labels[ $moved ] ?? $moved
			);
		}
		$lines[] = admin_url( 'admin.php?page=' . \Stedica\CRM\Admin\Admin_Menu::SLUG . '#/contacts/' . (int) $row['id'] );
		wp_mail(
			$user->user_email,
			sprintf(
				/* translators: 1: site name, 2: contact name, 3: threshold name. */
				__( '[%1$s] %2$s reached “%3$s”', 'stedica-crm' ),
				wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES ),
				$name,
				(string) $threshold['name']
			),
			implode( "\n\n", $lines )
		);
		if ( $switched ) {
			restore_previous_locale();
		}
	}
}
// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
