<?php
/**
 * Runs: one contact's way through one version of an automation.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Automation;

use Stedica\CRM\DB\Repo_Automations;
use Stedica\CRM\DB\Repo_Activities;
use Stedica\CRM\DB\Schema;
use Stedica\CRM\Email\Sends;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own run tables, read and written live by the engine.

/**
 * A run is `active` while it has steps to do now, `waiting` in a wait, and then `completed`,
 * `cancelled` (taken out by hand, by another automation, or because the automation was
 * deleted) or `failed` (its version or step is gone). Each step it reaches is a row in
 * automation_run_steps, written before the step's effect: a step is never done twice.
 *
 * Who may enter is enforced by unique keys, not by checks that two requests could pass at
 * once: `idem` is unique per contact ("once"), per event ("every"), or per run ("after"), and
 * `live_key` is unique per contact while a run is unfinished ("once" and "after").
 */
final class Runs {

	/**
	 * Run statuses that are not finished.
	 */
	public const OPEN = array( 'active', 'waiting' );

	/**
	 * Starts a run, unless the contact may not enter.
	 *
	 * @param array<string, mixed> $automation Automation with `live_definition` and `live_version_id`.
	 * @param int                  $contact_id Contact.
	 * @param array<string, mixed> $context    What started it.
	 * @param string               $event      What makes this occurrence unique.
	 * @return int The new run, or 0.
	 */
	public static function start( array $automation, int $contact_id, array $context, string $event = '' ): int {
		global $wpdb;
		$depth = Runner::$depth + ( Runner::$running ? 1 : 0 );
		if ( $depth > Runner::MAX_CHAIN ) {
			Runner::$chain_stopped[] = (string) $automation['name'];
			return 0;
		}
		$status = $wpdb->get_var( $wpdb->prepare( 'SELECT status FROM %i WHERE id = %d', Schema::table( 'contacts' ), $contact_id ) );
		if ( null === $status || 'archived' === $status ) {
			return 0;
		}
		$id         = (int) $automation['id'];
		$definition = (array) $automation['live_definition'];
		$entry      = (string) ( $definition['entry'] ?? 'after' );
		$base       = 'a' . $id . ':c' . $contact_id;
		if ( 'once' === $entry ) {
			$idem = $base;
		} elseif ( 'every' === $entry ) {
			$idem = $base . ':' . ( '' !== $event ? md5( $event ) : wp_generate_uuid4() );
		} else {
			$idem = $base . ':' . wp_generate_uuid4();
		}
		$now     = current_time( 'mysql', true );
		$row     = array(
			'automation_id' => $id,
			'version_id'    => (int) $automation['live_version_id'],
			'contact_id'    => $contact_id,
			'status'        => 'active',
			'step'          => Definition::first( $definition ),
			'due_at'        => $now,
			'idem'          => $idem,
			'depth'         => min( 255, $depth ),
			'context'       => (string) wp_json_encode( self::small( $context ) ),
			'started_at'    => $now,
			'updated_at'    => $now,
		);
		$columns = array_keys( $row );
		$formats = array( '%d', '%d', '%d', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s' );
		$values  = array_values( $row );
		if ( 'every' !== $entry ) {
			$columns[] = 'live_key';
			$formats[] = '%s';
			$values[]  = $base;
		}
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Column names are this method's own; values are placeholders.
		$added = $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (' . implode( ', ', $columns ) . ') VALUES (' . implode( ', ', $formats ) . ')', array_merge( array( Schema::table( 'automation_runs' ) ), $values ) ) );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		if ( 1 !== (int) $added ) {
			return 0;
		}
		$run_id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE idem = %s', Schema::table( 'automation_runs' ), $idem ) );
		Repo_Automations::bump( $id, 'entered' );
		Repo_Activities::add(
			'contact',
			$contact_id,
			'automation_started',
			array(
				'subject' => (string) $automation['name'],
				'meta'    => array(
					'automation_id' => $id,
					'run_id'        => $run_id,
				),
				'user_id' => null,
			)
		);
		return $run_id;
	}

	/**
	 * Keeps only what a run needs from its trigger: scalars and short lists of scalars.
	 *
	 * @param array<string, mixed> $context Context.
	 * @return array<string, mixed>
	 */
	private static function small( array $context ): array {
		$out = array();
		foreach ( $context as $key => $value ) {
			if ( is_scalar( $value ) ) {
				$out[ (string) $key ] = is_string( $value ) ? mb_substr( $value, 0, 500 ) : $value;
			} elseif ( is_array( $value ) ) {
				$out[ (string) $key ] = array_slice( array_filter( $value, 'is_scalar' ), 0, 100, true );
			}
		}
		return $out;
	}

	/**
	 * One run.
	 *
	 * @param int $id Run.
	 * @return array<string, mixed>|null
	 */
	public static function find( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', Schema::table( 'automation_runs' ), $id ), ARRAY_A );
		return is_array( $row ) ? self::shape( $row ) : null;
	}

	/**
	 * A run row with its context decoded and numbers typed.
	 *
	 * @param array<string, mixed> $row Raw row.
	 * @return array<string, mixed>
	 */
	public static function shape( array $row ): array {
		foreach ( array( 'id', 'automation_id', 'version_id', 'contact_id', 'depth' ) as $key ) {
			$row[ $key ] = (int) $row[ $key ];
		}
		$context        = json_decode( (string) ( $row['context'] ?? '' ), true );
		$row['context'] = is_array( $context ) ? $context : array();
		return $row;
	}

	/**
	 * Something happened to a contact: end waits for it, and jump to goals it meets.
	 *
	 * @param string               $key        What happened (a trigger key).
	 * @param int                  $contact_id Contact.
	 * @param array<string, mixed> $context    Its details.
	 */
	public static function on_event( string $key, int $contact_id, array $context ): void {
		global $wpdb;
		$runs = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE contact_id = %d AND status IN ('active', 'waiting') AND claim IS NULL", Schema::table( 'automation_runs' ), $contact_id ), ARRAY_A );
		foreach ( (array) $runs as $row ) {
			$run        = self::shape( $row );
			$definition = Repo_Automations::version_definition( (int) $run['version_id'] );
			if ( null === $definition ) {
				continue;
			}
			$index = Definition::index( $definition );
			$step  = $index[ (string) $run['step'] ]['step'] ?? null;
			if ( null !== $step && 'waiting' === $run['status'] && 'wait_event' === $step['type'] && 'event' === $step['settings']['kind']
				&& Triggers::event_matches( (array) $step['settings']['event'], $key, $context, $run ) ) {
				self::resume( $run, 'happened' );
				continue;
			}
			foreach ( Definition::goals( $definition ) as $goal_id => $goal ) {
				if ( Triggers::event_matches( (array) $goal['settings']['event'], $key, $context, $run ) && self::jump_to_goal( $run, (string) $goal_id, $index ) ) {
					break;
				}
			}
		}
	}

	/**
	 * Ends a wait for an event that happened: the run goes down its "Happened" branch.
	 *
	 * @param array<string, mixed> $run    Run.
	 * @param string               $reason Why the wait ended.
	 */
	public static function resume( array $run, string $reason ): void {
		global $wpdb;
		$now     = current_time( 'mysql', true );
		$updated = $wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'active', due_at = %s, reason = %s, updated_at = %s WHERE id = %d AND step = %s AND status = 'waiting' AND claim IS NULL", Schema::table( 'automation_runs' ), $now, $reason, $now, (int) $run['id'], (string) $run['step'] ) );
		if ( $updated ) {
			Runner::kick();
		}
	}

	/**
	 * Moves a run to a goal it has not reached yet, when the goal is ahead of it on its own line.
	 *
	 * @param array<string, mixed>                                                         $run     Run.
	 * @param string                                                                       $goal_id Goal step.
	 * @param array<string, array{step: array<string, mixed>, next: string, path: string}> $index   Definition index.
	 * @return bool Whether it jumped.
	 */
	private static function jump_to_goal( array $run, string $goal_id, array $index ): bool {
		if ( ! Definition::ahead( $index, (string) $run['step'], $goal_id ) ) {
			// Behind the run, or down a branch or path the contact is not on.
			return false;
		}
		global $wpdb;
		$steps   = Schema::table( 'automation_run_steps' );
		$runs    = Schema::table( 'automation_runs' );
		$reached = self::step_row( (int) $run['id'], $goal_id );
		if ( null !== $reached && 'waiting' !== $reached['status'] ) {
			// Already reached or passed.
			return false;
		}
		$now   = current_time( 'mysql', true );
		$moved = $wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'active', step = %s, due_at = %s, reason = 'goal', updated_at = %s WHERE id = %d AND step = %s AND status IN ('active', 'waiting') AND claim IS NULL", $runs, (string) ( $index[ $goal_id ]['next'] ?? '' ), $now, $now, (int) $run['id'], (string) $run['step'] ) );
		if ( ! $moved ) {
			return false;
		}
		// Whatever the run was waiting in is cut short; the goal counts as reached.
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'done', reason = 'goal', finished_at = %s WHERE run_id = %d AND status = 'waiting' AND step_id <> %s", $steps, $now, (int) $run['id'], $goal_id ) );
		if ( null === $reached ) {
			self::record( $run, $goal_id, 'goal', 'done', '', 'reached' );
		} else {
			self::finish_step( (int) $run['id'], $goal_id, 'done', 'reached' );
		}
		Runner::kick();
		return true;
	}

	/**
	 * Writes a step row that is already finished (or waiting).
	 *
	 * @param array<string, mixed> $run     Run.
	 * @param string               $step_id Step.
	 * @param string               $type    Step type.
	 * @param string               $status  done, skipped, failed or waiting.
	 * @param string               $branch  yes, no or empty.
	 * @param string               $reason  Reason code.
	 * @param string               $detail  Detail.
	 * @return bool Whether the row was new.
	 */
	public static function record( array $run, string $step_id, string $type, string $status, string $branch = '', string $reason = '', string $detail = '' ): bool {
		global $wpdb;
		$now = current_time( 'mysql', true );
		// A wait has not finished yet: its finished_at stays NULL.
		$finished = 'waiting' === $status ? 'NULL' : '%s';
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $finished is a placeholder or NULL.
		return 1 === (int) $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO %i (run_id, automation_id, step_id, type, status, branch, reason, detail, started_at, finished_at) VALUES (%d, %d, %s, %s, %s, %s, %s, %s, %s, {$finished})",
				array_merge(
					array( Schema::table( 'automation_run_steps' ), (int) $run['id'], (int) $run['automation_id'], $step_id, $type, $status, $branch, $reason, mb_substr( $detail, 0, 255 ), $now ),
					'waiting' === $status ? array() : array( $now )
				)
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
	}

	/**
	 * A run's row for one step.
	 *
	 * @param int    $run_id  Run.
	 * @param string $step_id Step.
	 * @return array<string, mixed>|null
	 */
	public static function step_row( int $run_id, string $step_id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE run_id = %d AND step_id = %s', Schema::table( 'automation_run_steps' ), $run_id, $step_id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Finishes a step row.
	 *
	 * @param int    $run_id  Run.
	 * @param string $step_id Step.
	 * @param string $status  done, skipped or failed.
	 * @param string $reason  Reason code.
	 * @param string $detail  Detail.
	 * @param string $branch  Branch taken.
	 */
	public static function finish_step( int $run_id, string $step_id, string $status, string $reason = '', string $detail = '', string $branch = '' ): void {
		global $wpdb;
		$wpdb->update(
			Schema::table( 'automation_run_steps' ),
			array(
				'status'      => $status,
				'reason'      => $reason,
				'detail'      => mb_substr( $detail, 0, 255 ),
				'branch'      => $branch,
				'finished_at' => current_time( 'mysql', true ),
			),
			array(
				'run_id'  => $run_id,
				'step_id' => $step_id,
			)
		);
	}

	/**
	 * Ends a run.
	 *
	 * @param array<string, mixed> $run    Run.
	 * @param string               $status completed, cancelled or failed.
	 * @param string               $reason Why.
	 */
	public static function finish( array $run, string $status, string $reason = '' ): void {
		global $wpdb;
		$now     = current_time( 'mysql', true );
		$changed = $wpdb->query( $wpdb->prepare( "UPDATE %i SET status = %s, reason = %s, live_key = NULL, due_at = NULL, claim = NULL, finished_at = %s, updated_at = %s WHERE id = %d AND status IN ('active', 'waiting')", Schema::table( 'automation_runs' ), $status, $reason, $now, $now, (int) $run['id'] ) );
		if ( ! $changed ) {
			return;
		}
		// A wait that was still open ends with the run.
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'skipped', reason = %s, finished_at = %s WHERE run_id = %d AND status IN ('waiting', 'running')", Schema::table( 'automation_run_steps' ), $reason, $now, (int) $run['id'] ) );
		if ( 'completed' === $status ) {
			Repo_Automations::bump( (int) $run['automation_id'], 'completed' );
		}
		if ( 'cancelled' === $status ) {
			// Its emails that have not gone yet never go.
			$wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'skipped', reason = 'run_ended', claim = NULL WHERE run_id = %d AND status = 'queued'", Schema::table( 'sends' ), (int) $run['id'] ) );
		}
		$name = Repo_Automations::name( (int) $run['automation_id'] );
		Repo_Activities::add(
			'contact',
			(int) $run['contact_id'],
			'completed' === $status ? 'automation_finished' : 'automation_stopped',
			array(
				'subject' => $name,
				'meta'    => array(
					'automation_id' => (int) $run['automation_id'],
					'run_id'        => (int) $run['id'],
					'reason'        => $reason,
				),
				'user_id' => null,
			)
		);
	}

	/**
	 * Takes a contact out of an automation: every unfinished run there is cancelled.
	 *
	 * @param int    $automation_id Automation.
	 * @param int    $contact_id    Contact.
	 * @param string $reason        Why.
	 * @return int Runs ended.
	 */
	public static function cancel_for( int $automation_id, int $contact_id, string $reason ): int {
		global $wpdb;
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE automation_id = %d AND contact_id = %d AND status IN ('active', 'waiting')", Schema::table( 'automation_runs' ), $automation_id, $contact_id ), ARRAY_A );
		$count = 0;
		foreach ( (array) $rows as $row ) {
			self::finish( self::shape( $row ), 'cancelled', $reason );
			++$count;
		}
		return $count;
	}

	/**
	 * Ends every unfinished run of an automation (it was deleted), and skips its queued emails.
	 *
	 * @param int    $automation_id Automation.
	 * @param string $reason        Why.
	 */
	public static function cancel_all( int $automation_id, string $reason ): void {
		global $wpdb;
		$now = current_time( 'mysql', true );
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'cancelled', reason = %s, live_key = NULL, due_at = NULL, claim = NULL, finished_at = %s, updated_at = %s WHERE automation_id = %d AND status IN ('active', 'waiting')", Schema::table( 'automation_runs' ), $reason, $now, $now, $automation_id ) );
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'skipped', reason = %s, finished_at = %s WHERE automation_id = %d AND status IN ('waiting', 'running')", Schema::table( 'automation_run_steps' ), $reason, $now, $automation_id ) );
		Email_Step::skip_queued( $automation_id, $reason );
	}

	/**
	 * Whether the contact clicked an email this run sent (a given one, or any).
	 *
	 * @param int $run_id   Run.
	 * @param int $email_id Email (campaign row), 0 for any.
	 */
	public static function clicked( int $run_id, int $email_id ): bool {
		global $wpdb;
		$sends = Schema::table( 'sends' );
		if ( $email_id > 0 ) {
			return null !== $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE run_id = %d AND campaign_id = %d AND clicked_at IS NOT NULL LIMIT 1', $sends, $run_id, $email_id ) );
		}
		return null !== $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE run_id = %d AND clicked_at IS NOT NULL LIMIT 1', $sends, $run_id ) );
	}

	/**
	 * A contact's runs, newest first, with their steps.
	 *
	 * @param int $contact_id Contact.
	 * @param int $limit      Most runs.
	 * @return list<array<string, mixed>>
	 */
	public static function for_contact( int $contact_id, int $limit = 50 ): array {
		global $wpdb;
		$rows = array_map( array( self::class, 'shape' ), (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE contact_id = %d ORDER BY id DESC LIMIT %d', Schema::table( 'automation_runs' ), $contact_id, $limit ), ARRAY_A ) );
		return self::with_steps( $rows );
	}

	/**
	 * Runs with their step rows and their emails' send status.
	 *
	 * @param list<array<string, mixed>> $runs Runs.
	 * @return list<array<string, mixed>>
	 */
	public static function with_steps( array $runs ): array {
		global $wpdb;
		if ( ! $runs ) {
			return array();
		}
		$ids          = array_map( static fn( $run ) => (int) $run['id'], $runs );
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $placeholders is a list of %d.
		$steps = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE run_id IN ({$placeholders}) ORDER BY id ASC", array_merge( array( Schema::table( 'automation_run_steps' ) ), $ids ) ), ARRAY_A );
		$sends = $wpdb->get_results( $wpdb->prepare( "SELECT id, idem, run_id, campaign_id, status, reason, sent_at, clicked_at FROM %i WHERE run_id IN ({$placeholders})", array_merge( array( Schema::table( 'sends' ) ), $ids ) ), ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$by_run = array();
		foreach ( (array) $steps as $step ) {
			$by_run[ (int) $step['run_id'] ][] = $step;
		}
		$sent = array();
		foreach ( (array) $sends as $send ) {
			// Keyed by the step that queued it: a{run}:{step}.
			$sent[ (int) $send['run_id'] ][ (string) $send['idem'] ] = $send;
		}
		foreach ( $runs as &$run ) {
			$run['steps'] = $by_run[ (int) $run['id'] ] ?? array();
			$run['sends'] = $sent[ (int) $run['id'] ] ?? array();
		}
		unset( $run );
		return $runs;
	}

	/**
	 * Per-step figures for an automation, across its versions.
	 *
	 * @param int $automation_id Automation.
	 * @return array<string, array<string, mixed>> Step id => counts by status, plus `yes`, `no`, `here` (waiting there now) and `paths` (counts by the branch or path taken).
	 */
	public static function stats( int $automation_id ): array {
		global $wpdb;
		$out  = array();
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT step_id, status, branch, COUNT(*) AS n FROM %i WHERE automation_id = %d GROUP BY step_id, status, branch', Schema::table( 'automation_run_steps' ), $automation_id ), ARRAY_A );
		foreach ( (array) $rows as $row ) {
			$step                                    = (string) $row['step_id'];
			$out[ $step ][ (string) $row['status'] ] = ( $out[ $step ][ (string) $row['status'] ] ?? 0 ) + (int) $row['n'];
			$branch                                  = (string) $row['branch'];
			if ( 'yes' === $branch || 'no' === $branch ) {
				$out[ $step ][ $branch ] = ( $out[ $step ][ $branch ] ?? 0 ) + (int) $row['n'];
			}
			if ( '' !== $branch ) {
				$out[ $step ]['paths'][ $branch ] = ( $out[ $step ]['paths'][ $branch ] ?? 0 ) + (int) $row['n'];
			}
		}
		$here = $wpdb->get_results( $wpdb->prepare( "SELECT step, COUNT(*) AS n FROM %i WHERE automation_id = %d AND status = 'waiting' GROUP BY step", Schema::table( 'automation_runs' ), $automation_id ), ARRAY_A );
		foreach ( (array) $here as $row ) {
			$out[ (string) $row['step'] ]['here'] = (int) $row['n'];
		}
		return $out;
	}

	/**
	 * Counts of an automation's runs by status.
	 *
	 * @param int $automation_id Automation.
	 * @return array<string, int>
	 */
	public static function counts( int $automation_id ): array {
		global $wpdb;
		$out = array_fill_keys( array( 'active', 'waiting', 'completed', 'cancelled', 'failed' ), 0 );
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT status, COUNT(*) AS n FROM %i WHERE automation_id = %d GROUP BY status', Schema::table( 'automation_runs' ), $automation_id ), ARRAY_A ) as $row ) {
			$out[ (string) $row['status'] ] = (int) $row['n'];
		}
		return $out;
	}

	/**
	 * A page of an automation's runs, newest first.
	 *
	 * @param int    $automation_id Automation.
	 * @param string $status        A status, "open", or empty for all.
	 * @param int    $page          Page.
	 * @param int    $per_page      Per page.
	 * @return array{items: list<array<string, mixed>>, total: int}
	 */
	public static function page( int $automation_id, string $status, int $page, int $per_page ): array {
		global $wpdb;
		$table  = Schema::table( 'automation_runs' );
		$where  = 'automation_id = %d';
		$params = array( $automation_id );
		if ( 'open' === $status ) {
			$where .= " AND status IN ('active', 'waiting')";
		} elseif ( '' !== $status ) {
			$where   .= ' AND status = %s';
			$params[] = $status;
		}
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $where holds placeholders only.
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE {$where}", array_merge( array( $table ), $params ) ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE {$where} ORDER BY id DESC LIMIT %d OFFSET %d", array_merge( array( $table ), $params, array( $per_page, ( $page - 1 ) * $per_page ) ) ), ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
		return array(
			'items' => array_map( array( self::class, 'shape' ), (array) $rows ),
			'total' => $total,
		);
	}

	/**
	 * Deletes a contact's runs and their steps (erasure, or the contact was deleted).
	 *
	 * @param int $contact_id Contact.
	 */
	public static function forget( int $contact_id ): void {
		global $wpdb;
		$runs = Schema::table( 'automation_runs' );
		$ids  = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE contact_id = %d', $runs, $contact_id ) ) );
		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $placeholders is a list of %d.
			$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE run_id IN ({$placeholders})", array_merge( array( Schema::table( 'automation_run_steps' ) ), $chunk ) ) );
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
		}
		$wpdb->delete( $runs, array( 'contact_id' => $contact_id ), array( '%d' ) );
		$wpdb->delete( Schema::table( 'automation_members' ), array( 'contact_id' => $contact_id ), array( '%d' ) );
	}

	/**
	 * Moves runs to the contact a duplicate was merged into. Where both were in the same
	 * automation, the merged-away contact's unfinished run ends ("merged").
	 *
	 * @param int $from Contact merged away.
	 * @param int $to   Contact kept.
	 */
	public static function merge( int $from, int $to ): void {
		global $wpdb;
		$runs = Schema::table( 'automation_runs' );
		$open = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE contact_id = %d AND status IN ('active', 'waiting')", $runs, $from ), ARRAY_A );
		foreach ( (array) $open as $row ) {
			$both = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i WHERE contact_id = %d AND automation_id = %d AND status IN ('active', 'waiting')", $runs, $to, (int) $row['automation_id'] ) );
			if ( null !== $both ) {
				// Moved first, so the note that it stopped lands on the kept contact.
				$wpdb->update( $runs, array( 'contact_id' => $to ), array( 'id' => (int) $row['id'] ) );
				$row['contact_id'] = $to;
				self::finish( self::shape( $row ), 'cancelled', 'merged' );
			}
		}
		// The idempotency keys keep the old contact id (which is gone, so they stay unique); an
		// unfinished run's live key moves to the kept contact.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET contact_id = %d WHERE contact_id = %d AND live_key IS NULL', $runs, $to, $from ) );
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, automation_id FROM %i WHERE contact_id = %d', $runs, $from ), ARRAY_A ) as $row ) {
			$wpdb->update(
				$runs,
				array(
					'contact_id' => $to,
					'live_key'   => 'a' . (int) $row['automation_id'] . ':c' . $to,
				),
				array( 'id' => (int) $row['id'] )
			);
		}
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE contact_id = %d', Schema::table( 'automation_members' ), $from ) );
	}

	/**
	 * A contact's runs for the privacy export.
	 *
	 * @param int $contact_id Contact.
	 * @return list<array{name: string, value: string}>
	 */
	public static function export( int $contact_id ): array {
		$out      = array();
		$statuses = self::statuses();
		foreach ( self::for_contact( $contact_id, 500 ) as $run ) {
			$steps = count( $run['steps'] );
			$out[] = array(
				'name'  => Repo_Automations::name( (int) $run['automation_id'] ),
				'value' => sprintf(
					/* translators: 1: status such as Finished, 2: date and time in UTC, 3: number of steps. */
					_n( '%1$s; started %2$s UTC; %3$d step', '%1$s; started %2$s UTC; %3$d steps', $steps, 'stedica-crm' ),
					$statuses[ $run['status'] ] ?? (string) $run['status'],
					(string) $run['started_at'],
					$steps
				),
			);
		}
		return $out;
	}

	/**
	 * Run statuses by key.
	 *
	 * @return array<string, string>
	 */
	public static function statuses(): array {
		return array(
			'active'    => _x( 'Running', 'automation run status', 'stedica-crm' ),
			'waiting'   => _x( 'Waiting', 'automation run status', 'stedica-crm' ),
			'completed' => _x( 'Finished', 'automation run status', 'stedica-crm' ),
			'cancelled' => _x( 'Stopped', 'automation run status', 'stedica-crm' ),
			'failed'    => _x( 'Failed', 'automation run status', 'stedica-crm' ),
		);
	}

	/**
	 * Why a step was skipped or failed, or how a run ended, by code.
	 *
	 * @return array<string, string>
	 */
	public static function reasons(): array {
		/**
		 * Filters why a step was skipped or failed, or how a run ended, by code. Extensions
		 * add the codes their steps record; the plugin's own codes cannot be replaced.
		 *
		 * @param array<string, mixed> $reasons Sentences by code; only strings are kept.
		 */
		$more = (array) apply_filters( 'stedica_crm_automation_reasons', array() );
		$more = array_filter( $more, static fn( $text, $code ) => is_string( $text ) && 1 === preg_match( '/^[a-z0-9_]{1,40}$/', (string) $code ), ARRAY_FILTER_USE_BOTH );
		return self::own_reasons() + $more;
	}

	/**
	 * The plugin's own reasons.
	 *
	 * @return array<string, string>
	 */
	private static function own_reasons(): array {
		return Sends::reasons() + array(
			'no_consent'            => __( 'The contact has not agreed to marketing email and is not subscribed to any list.', 'stedica-crm' ),
			'email_missing'         => __( 'The email was deleted.', 'stedica-crm' ),
			'gone'                  => __( 'What this step uses was deleted.', 'stedica-crm' ),
			'refused'               => __( 'The contact withdrew consent to email or objected.', 'stedica-crm' ),
			'unsubscribed'          => __( 'The contact unsubscribed from this list before, so they were not added again.', 'stedica-crm' ),
			'already'               => __( 'Nothing to change: it was already so.', 'stedica-crm' ),
			'invalid'               => __( 'The change was refused.', 'stedica-crm' ),
			'no_deal'               => __( 'There is no deal to move.', 'stedica-crm' ),
			'no_owner'              => __( 'Nobody to notify: the contact has no owner, or the users cannot use the CRM.', 'stedica-crm' ),
			'no_recipient'          => __( 'Nobody to notify: none of the email addresses is valid.', 'stedica-crm' ),
			'not_sent'              => __( 'The email could not be sent.', 'stedica-crm' ),
			'not_active'            => __( 'That automation is not turned on.', 'stedica-crm' ),
			'itself'                => __( 'An automation cannot start or end itself.', 'stedica-crm' ),
			'chain'                 => __( 'Not started: too many automations started each other in a row.', 'stedica-crm' ),
			'already_in'            => __( 'Not started: the contact is already in it, or may enter only once.', 'stedica-crm' ),
			'not_in'                => __( 'The contact was not in that automation.', 'stedica-crm' ),
			'interrupted'           => __( 'This step was interrupted. It is not repeated, so nothing happens twice.', 'stedica-crm' ),
			'webhook_failed'        => __( 'The other service did not accept the webhook.', 'stedica-crm' ),
			'goal'                  => __( 'Cut short: the goal was reached.', 'stedica-crm' ),
			'removed'               => __( 'Taken out by hand.', 'stedica-crm' ),
			'removed_by_automation' => __( 'Taken out by another automation.', 'stedica-crm' ),
			'automation_deleted'    => __( 'The automation was deleted.', 'stedica-crm' ),
			'automation_paused'     => __( 'The automation was paused.', 'stedica-crm' ),
			'run_ended'             => __( 'The contact’s run in the automation ended.', 'stedica-crm' ),
			'merged'                => __( 'The contact was merged into another one that was already in this automation.', 'stedica-crm' ),
			'missing_step'          => __( 'The step this run was on no longer exists.', 'stedica-crm' ),
			'not_reached'           => __( 'The contact passed the goal without meeting it.', 'stedica-crm' ),
		);
	}
}
// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
