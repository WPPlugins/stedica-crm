<?php
/**
 * Moves runs along.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Automation;

use Stedica\CRM\DB\Repo_Automations;
use Stedica\CRM\DB\Repo_Contacts;
use Stedica\CRM\DB\Schema;
use Stedica\CRM\DB\Timeline;
use Stedica\CRM\Security\Scope;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own run table, claimed and written live.

/**
 * The same pattern as the email queue: a WP-Cron tick every five minutes, a kick right after
 * something starts a run, due runs claimed with a token so two runners never take the same
 * one, and a time budget per pass. A run goes through its steps until it reaches a wait or
 * its end. Runs of a paused automation stay where they are until it is turned on again.
 *
 * Since 1.18.0, a form submission that starts a run also asks for a short pass at the end of
 * the same request (soon()), so a site behind a full-page cache does not wait for WP-Cron. The
 * response goes to the visitor first where PHP allows it.
 */
final class Runner {

	public const TICK = 'stedica_crm_automation_tick';

	public const RUN = 'stedica_crm_automation_run';

	private const LOCK = 'stedica_crm_automation_running';

	/**
	 * Runs claimed per batch.
	 */
	private const BATCH = 50;

	/**
	 * Seconds per pass.
	 */
	private const TIME_BUDGET = 20;

	/**
	 * Most links in a chain of automations starting each other.
	 */
	public const MAX_CHAIN = 5;

	/**
	 * How often a wait for conditions looks again.
	 */
	public const RECHECK = 15 * MINUTE_IN_SECONDS;

	/**
	 * Whether a run's step is being executed in this request.
	 *
	 * @var bool
	 */
	public static bool $running = false;

	/**
	 * The chain depth of the run being executed.
	 *
	 * @var int
	 */
	public static int $depth = 0;

	/**
	 * Automations a step could not start because the chain was too long.
	 *
	 * @var list<string>
	 */
	public static array $chain_stopped = array();

	/**
	 * Seconds for the pass at the end of a request, once the visitor has the response.
	 */
	public const AFTER_BUDGET = 10;

	/**
	 * Seconds for that pass when the visitor still waits for the response.
	 */
	public const AFTER_BUDGET_WAITING = 3;

	/**
	 * Whether this request already has a pass set for its end.
	 *
	 * @var bool
	 */
	private static bool $after = false;

	/**
	 * Hooks the cron events.
	 */
	public static function register(): void {
		add_action( self::TICK, array( self::class, 'tick' ) );
		add_action( self::RUN, array( self::class, 'tick' ) );
	}

	/**
	 * A cron pass.
	 */
	public static function tick(): void {
		self::run();
	}

	/**
	 * Schedules the tick (the email queue's five-minute schedule).
	 */
	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::TICK ) ) {
			wp_schedule_event( time() + 5 * MINUTE_IN_SECONDS, 'stedica_crm_5min', self::TICK );
		}
	}

	/**
	 * Removes the scheduled events.
	 */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::TICK );
		wp_clear_scheduled_hook( self::RUN );
	}

	/**
	 * Asks for a pass as soon as possible.
	 */
	public static function kick(): void {
		if ( ! wp_next_scheduled( self::RUN ) ) {
			wp_schedule_single_event( time(), self::RUN );
		}
	}

	/**
	 * Asks for a short pass at the end of this request, besides the WP-Cron kick. Not in cron
	 * or WP-CLI, which have their own passes, and only once per request.
	 */
	public static function soon(): void {
		if ( self::$after || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return;
		}
		/**
		 * Filters whether a form submission that starts a run moves it at the end of the same
		 * request rather than waiting for WP-Cron.
		 *
		 * @since 1.18.0
		 *
		 * @param bool $soon Default true.
		 */
		if ( ! apply_filters( 'stedica_crm_run_after_submission', true ) ) {
			return;
		}
		self::$after = true;
		add_action( 'shutdown', array( self::class, 'after_request' ), 100 );
	}

	/**
	 * The pass at the end of a request: hands the response to the visitor where the server
	 * allows it, then moves due runs for a few seconds.
	 */
	public static function after_request(): void {
		$sent = false;
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			$sent = fastcgi_finish_request();
		} elseif ( function_exists( 'litespeed_finish_request' ) ) {
			$sent = litespeed_finish_request();
		}
		ignore_user_abort( true );
		self::run( $sent ? self::AFTER_BUDGET : self::AFTER_BUDGET_WAITING );
	}

	/**
	 * One pass: claims due runs and moves each as far as it can go.
	 *
	 * @param int $budget Seconds to start new runs in; a run under way may take up to as long
	 *                    again, at most ten seconds more.
	 * @return array{runs: int, more: bool}
	 */
	public static function run( int $budget = self::TIME_BUDGET ): array {
		if ( ! self::lock() ) {
			return array(
				'runs' => 0,
				'more' => true,
			);
		}
		$started = microtime( true );
		$count   = 0;
		$budget  = max( 1, $budget );
		$hard    = $budget + min( 10, $budget );
		try {
			self::release_stuck();
			while ( microtime( true ) - $started < $budget ) {
				$runs = self::claim( self::BATCH );
				if ( ! $runs ) {
					break;
				}
				foreach ( $runs as $index => $run ) {
					if ( microtime( true ) - $started >= $hard ) {
						self::release( array_slice( $runs, $index ) );
						break 2;
					}
					self::process( $run );
					++$count;
				}
			}
		} finally {
			delete_option( self::LOCK );
		}
		$more = self::has_work();
		if ( $more ) {
			self::kick();
		}
		return array(
			'runs' => $count,
			'more' => $more,
		);
	}

	/**
	 * Whether runs are due now.
	 */
	public static function has_work(): bool {
		global $wpdb;
		return null !== $wpdb->get_var( $wpdb->prepare( "SELECT r.id FROM %i AS r INNER JOIN %i AS a ON a.id = r.automation_id WHERE r.status IN ('active', 'waiting') AND r.due_at <= %s AND r.claim IS NULL AND a.status = 'active' LIMIT 1", Schema::table( 'automation_runs' ), Schema::table( 'automations' ), current_time( 'mysql', true ) ) );
	}

	/**
	 * Whether a run of an active automation has been due for longer than this.
	 *
	 * @param int $seconds How late.
	 */
	public static function overdue( int $seconds ): bool {
		global $wpdb;
		return null !== $wpdb->get_var( $wpdb->prepare( "SELECT r.id FROM %i AS r INNER JOIN %i AS a ON a.id = r.automation_id WHERE r.status IN ('active', 'waiting') AND r.due_at < %s AND a.status = 'active' LIMIT 1", Schema::table( 'automation_runs' ), Schema::table( 'automations' ), gmdate( 'Y-m-d H:i:s', time() - $seconds ) ) );
	}

	/**
	 * Claims due runs of active automations.
	 *
	 * @param int $limit Runs.
	 * @return list<array<string, mixed>>
	 */
	private static function claim( int $limit ): array {
		global $wpdb;
		$runs = Schema::table( 'automation_runs' );
		$now  = current_time( 'mysql', true );
		$ids  = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT r.id FROM %i AS r INNER JOIN %i AS a ON a.id = r.automation_id WHERE r.status IN ('active', 'waiting') AND r.due_at <= %s AND r.claim IS NULL AND a.status = 'active' ORDER BY r.due_at ASC, r.id ASC LIMIT %d", $runs, Schema::table( 'automations' ), $now, $limit ) ) );
		if ( ! $ids ) {
			return array();
		}
		$claim        = bin2hex( random_bytes( 16 ) );
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $placeholders is a list of %d.
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET claim = %s, claimed_at = %s WHERE claim IS NULL AND status IN ('active', 'waiting') AND id IN ({$placeholders})", array_merge( array( $runs, $claim, $now ), $ids ) ) );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
		return array_map( array( Runs::class, 'shape' ), (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE claim = %s ORDER BY due_at ASC, id ASC', $runs, $claim ), ARRAY_A ) );
	}

	/**
	 * Gives runs back unprocessed.
	 *
	 * @param list<array<string, mixed>> $runs Runs.
	 */
	private static function release( array $runs ): void {
		global $wpdb;
		foreach ( $runs as $run ) {
			$wpdb->update( Schema::table( 'automation_runs' ), array( 'claim' => null ), array( 'id' => (int) $run['id'] ) );
		}
	}

	/**
	 * Runs a dead pass left claimed go back to the queue. Their steps are safe to look at
	 * again: a step that was half done is marked interrupted, not repeated.
	 */
	private static function release_stuck(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET claim = NULL WHERE claim IS NOT NULL AND claimed_at < %s', Schema::table( 'automation_runs' ), gmdate( 'Y-m-d H:i:s', time() - 15 * MINUTE_IN_SECONDS ) ) );
	}

	/**
	 * Moves one claimed run as far as it can go now.
	 *
	 * @param array<string, mixed> $run Run.
	 */
	public static function process( array $run ): void {
		$definition = Repo_Automations::version_definition( (int) $run['version_id'] );
		$contact    = Repo_Contacts::find( (int) $run['contact_id'], Scope::everything() );
		if ( null === $definition ) {
			Runs::finish( $run, 'failed', 'missing_step' );
			return;
		}
		if ( null === $contact ) {
			Runs::finish( $run, 'cancelled', 'deleted' );
			return;
		}
		$index  = Definition::index( $definition );
		$source = Timeline::source();
		Timeline::set_source( 'automation' );
		self::$running = true;
		self::$depth   = (int) $run['depth'];
		try {
			// A run has at most MAX_STEPS steps and never visits one twice.
			for ( $guard = 0; $guard <= Definition::MAX_STEPS; $guard++ ) {
				$step_id = (string) $run['step'];
				if ( '' === $step_id ) {
					Runs::finish( $run, 'completed' );
					return;
				}
				if ( ! isset( $index[ $step_id ] ) ) {
					Runs::finish( $run, 'failed', 'missing_step' );
					return;
				}
				$next = self::step( $run, $index[ $step_id ], $contact, $index );
				if ( null === $next ) {
					// Waiting: the run's due time is set.
					return;
				}
				$run['step']   = $next;
				$run['status'] = 'active';
				self::save(
					$run,
					array(
						'step'   => $next,
						'status' => 'active',
					)
				);
				$fresh = Repo_Contacts::find( (int) $run['contact_id'], Scope::everything() );
				if ( null === $fresh ) {
					Runs::finish( $run, 'cancelled', 'deleted' );
					return;
				}
				$contact = $fresh;
			}
			Runs::finish( $run, 'failed', 'missing_step' );
		} finally {
			self::$running       = false;
			self::$depth         = 0;
			self::$chain_stopped = array();
			Timeline::set_source( $source );
			self::unclaim( $run );
		}
	}

	/**
	 * Does one step.
	 *
	 * @param array<string, mixed>                                                         $run     Run.
	 * @param array{step: array<string, mixed>, next: string, path: string}                $entry   The step and where it leads.
	 * @param array<string, mixed>                                                         $contact Contact.
	 * @param array<string, array{step: array<string, mixed>, next: string, path: string}> $index   Definition index.
	 * @return string|null The next step ("" for the end), or null when the run now waits.
	 */
	private static function step( array $run, array $entry, array $contact, array $index ): ?string {
		$step     = $entry['step'];
		$step_id  = (string) $step['id'];
		$type     = (string) $step['type'];
		$spec     = Steps::all()[ $type ] ?? null;
		$settings = (array) $step['settings'];
		$existing = Runs::step_row( (int) $run['id'], $step_id );
		$run_id   = (int) $run['id'];
		unset( $index );
		if ( null === $spec ) {
			Runs::record( $run, $step_id, $type, 'failed', '', 'missing_step' );
			return $entry['next'];
		}

		if ( 'wait' === $spec['flow'] ) {
			if ( null === $existing ) {
				$until = call_user_func( $spec['until'], $settings, $run, $contact, time() );
				if ( 'wait_event' === $type && 'conditions' === $settings['kind'] && Steps::matches( (array) $settings['conditions'], (int) $contact['id'] ) ) {
					Runs::record( $run, $step_id, $type, 'done', 'yes', 'matched' );
					return Definition::first( $step, 'yes' );
				}
				Runs::record( $run, $step_id, $type, 'waiting', '', '', null === $until ? '' : gmdate( 'Y-m-d H:i:s', (int) $until ) );
				self::wait( $run, $until, 'wait_event' === $type && 'conditions' === $settings['kind'] );
				return null;
			}
			if ( 'waiting' !== $existing['status'] ) {
				// Already finished (a goal cut it short): carry on.
				return 'wait_event' === $type ? Definition::first( $step, 'yes' === $existing['branch'] ? 'yes' : 'no' ) : $entry['next'];
			}
			if ( 'wait_event' === $type ) {
				$happened = 'happened' === (string) $run['reason'];
				if ( ! $happened && 'conditions' === $settings['kind'] ) {
					$happened = Steps::matches( (array) $settings['conditions'], (int) $contact['id'] );
					if ( ! $happened && strtotime( (string) $existing['detail'] . ' UTC' ) > time() ) {
						// Not yet, and time has not run out: look again later.
						self::wait( $run, (int) strtotime( (string) $existing['detail'] . ' UTC' ), true );
						return null;
					}
				}
				Runs::finish_step( $run_id, $step_id, 'done', $happened ? 'matched' : 'timeout', (string) $existing['detail'], $happened ? 'yes' : 'no' );
				self::save( $run, array( 'reason' => '' ) );
				return Definition::first( $step, $happened ? 'yes' : 'no' );
			}
			Runs::finish_step( $run_id, $step_id, 'done', '', (string) $existing['detail'] );
			return $entry['next'];
		}

		if ( 'branch' === $spec['flow'] ) {
			if ( null !== $existing ) {
				return Definition::first( $step, 'yes' === $existing['branch'] ? 'yes' : 'no' );
			}
			$yes = (bool) call_user_func( $spec['decide'], $settings, $run, $contact );
			Runs::record( $run, $step_id, $type, 'done', $yes ? 'yes' : 'no' );
			return Definition::first( $step, $yes ? 'yes' : 'no' );
		}

		if ( 'paths' === $spec['flow'] ) {
			if ( null !== $existing ) {
				return Definition::first_in( $step, (string) $existing['branch'] );
			}
			$paths = array_values( array_filter( (array) ( $step['paths'] ?? array() ), static fn( $path ) => is_array( $path ) && isset( $path['id'] ) ) );
			if ( ! $paths ) {
				Runs::record( $run, $step_id, $type, 'failed', '', 'missing_step' );
				return '';
			}
			try {
				$answer = call_user_func( $spec['choose'], $settings, $run, $contact, $paths );
			} catch ( \Throwable $e ) {
				$answer = array(
					'path'   => '',
					'reason' => 'invalid',
					'detail' => $e->getMessage(),
				);
			}
			$answer = is_array( $answer ) ? $answer : array( 'path' => $answer );
			$chosen = is_scalar( $answer['path'] ?? null ) ? (string) $answer['path'] : '';
			$ids    = array_map( static fn( $path ) => (string) $path['id'], $paths );
			// Anything that is not one of the paths takes the last one ("otherwise", when there is one).
			$chosen = in_array( $chosen, $ids, true ) ? $chosen : (string) end( $ids );
			Runs::record( $run, $step_id, $type, 'done', $chosen, is_scalar( $answer['reason'] ?? null ) ? (string) $answer['reason'] : '', is_scalar( $answer['detail'] ?? null ) ? (string) $answer['detail'] : '' );
			return Definition::first_in( $step, $chosen );
		}

		if ( 'goal' === $spec['flow'] ) {
			if ( null !== $existing ) {
				if ( 'waiting' === $existing['status'] ) {
					// Still waiting at the goal (due only if something reset it).
					self::wait( $run, null, false );
					return null;
				}
				return $entry['next'];
			}
			if ( 'wait' === $settings['on_reach'] ) {
				Runs::record( $run, $step_id, $type, 'waiting' );
				self::wait( $run, null, false );
				return null;
			}
			Runs::record( $run, $step_id, $type, 'skipped', '', 'not_reached' );
			return $entry['next'];
		}

		// An action. Its row is written first: if it already exists, a pass died in the
		// middle of it, and it is not done again.
		if ( null !== $existing || ! Runs::record( $run, $step_id, $type, 'running' ) ) {
			if ( null !== $existing && 'running' === $existing['status'] ) {
				Runs::finish_step( $run_id, $step_id, 'failed', 'interrupted' );
			}
			return $entry['next'];
		}
		self::$chain_stopped = array();
		$run['step']         = $step_id;
		try {
			$outcome = call_user_func( $spec['run'], $settings, $run, $contact );
		} catch ( \Throwable $e ) {
			$outcome = Steps::failed( 'invalid', $e->getMessage() );
		}
		$outcome = is_array( $outcome ) ? $outcome : Steps::failed( 'invalid' );
		Runs::finish_step( $run_id, $step_id, (string) ( $outcome['status'] ?? 'failed' ), (string) ( $outcome['reason'] ?? '' ), (string) ( $outcome['detail'] ?? '' ) );
		return $entry['next'];
	}

	/**
	 * Puts a run to wait.
	 *
	 * @param array<string, mixed> $run     Run.
	 * @param int|null             $until   When it is due again, or null until something happens.
	 * @param bool                 $recheck Whether to look again before then (waits for conditions).
	 */
	private static function wait( array $run, ?int $until, bool $recheck ): void {
		if ( null !== $until && $recheck ) {
			$until = min( $until, time() + self::RECHECK );
		}
		self::save(
			$run,
			array(
				'status' => 'waiting',
				'due_at' => null === $until ? null : gmdate( 'Y-m-d H:i:s', $until ),
			)
		);
	}

	/**
	 * Writes run columns.
	 *
	 * @param array<string, mixed> $run     Run.
	 * @param array<string, mixed> $changes Columns.
	 */
	private static function save( array $run, array $changes ): void {
		global $wpdb;
		$changes['updated_at'] = current_time( 'mysql', true );
		$wpdb->update( Schema::table( 'automation_runs' ), $changes, array( 'id' => (int) $run['id'] ) );
	}

	/**
	 * Lets go of a run after a pass; one still open and due goes on in the next batch.
	 *
	 * @param array<string, mixed> $run Run.
	 */
	private static function unclaim( array $run ): void {
		global $wpdb;
		$wpdb->update( Schema::table( 'automation_runs' ), array( 'claim' => null ), array( 'id' => (int) $run['id'] ) );
	}

	/**
	 * Takes the runner lock, or one left behind for more than two minutes.
	 */
	private static function lock(): bool {
		if ( add_option( self::LOCK, time(), '', false ) ) {
			return true;
		}
		if ( time() - (int) get_option( self::LOCK, 0 ) > 2 * MINUTE_IN_SECONDS ) {
			update_option( self::LOCK, time(), false );
			return true;
		}
		return false;
	}
}
// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
