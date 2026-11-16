<?php
/**
 * Task reminders by push.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Push;

use Stedica\CRM\App\App_Shell;
use Stedica\CRM\DB\Schema;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own task and subscription tables, read live so a reminder goes once.

/**
 * Every five minutes, open tasks coming due are sent to their owner's devices, at the due
 * time or 15 or 60 minutes before (each person's choice). Each task is reminded once per due
 * time; changing the due time sets up a new reminder. A task more than a day overdue when
 * reminders start is not sent.
 */
final class Reminders {

	/**
	 * Cron hook.
	 */
	public const CRON = 'stedica_crm_task_reminders';

	/**
	 * Tasks sent per run.
	 */
	private const BATCH = 100;

	/**
	 * Hooks the run.
	 */
	public static function register(): void {
		add_action( self::CRON, array( self::class, 'cron' ), 10, 0 );
		add_action( 'deleted_user', array( Push::class, 'forget_user' ) );
	}

	/**
	 * The scheduled run: cron passes no arguments and wants nothing back.
	 */
	public static function cron(): void {
		self::run();
	}

	/**
	 * Schedules the run while push is on and someone has a device, and stops it otherwise.
	 */
	public static function schedule(): void {
		global $wpdb;
		$next   = wp_next_scheduled( self::CRON );
		$needed = Push::enabled() && (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', Schema::table( 'push_subscriptions' ) ) ) > 0;
		if ( $needed && ! $next ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, 'stedica_crm_5min', self::CRON );
		} elseif ( ! $needed && $next ) {
			wp_clear_scheduled_hook( self::CRON );
		}
	}

	/**
	 * Sends the reminders that are due.
	 *
	 * @param int|null $now Unix time, for tests.
	 * @return int Tasks reminded.
	 */
	public static function run( ?int $now = null ): int {
		global $wpdb;
		if ( ! Push::enabled() ) {
			return 0;
		}
		$now   = $now ?? time();
		$max   = max( Push::LEADS );
		$tasks = (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT t.id, t.title, t.due_at, t.owner_id FROM %i t WHERE t.status = %s AND t.reminded_at IS NULL AND t.due_at IS NOT NULL AND t.due_at BETWEEN %s AND %s AND t.owner_id IN (SELECT user_id FROM %i) ORDER BY t.due_at ASC LIMIT %d',
				Schema::table( 'tasks' ),
				'open',
				gmdate( 'Y-m-d H:i:s', $now - DAY_IN_SECONDS ),
				gmdate( 'Y-m-d H:i:s', $now + $max * MINUTE_IN_SECONDS ),
				Schema::table( 'push_subscriptions' ),
				self::BATCH
			),
			ARRAY_A
		);
		$sent  = 0;
		foreach ( $tasks as $task ) {
			$owner = (int) $task['owner_id'];
			$due   = (int) strtotime( $task['due_at'] . ' UTC' );
			$lead  = Push::lead( $owner );
			if ( $due - $lead * MINUTE_IN_SECONDS > $now ) {
				continue;
			}
			// Claim the task first, so two runs never send it twice.
			$claimed = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET reminded_at = %s WHERE id = %d AND reminded_at IS NULL', Schema::table( 'tasks' ), gmdate( 'Y-m-d H:i:s', $now ), (int) $task['id'] ) );
			if ( 1 !== (int) $claimed ) {
				continue;
			}
			Push::notify( $owner, self::message( $task, $owner, $due, $now ) );
			++$sent;
		}
		if ( $sent ) {
			wp_cache_set_last_changed( 'stedica_crm_tasks' );
		}
		return $sent;
	}

	/**
	 * The notification for a task, in its owner's language.
	 *
	 * @param array<string, mixed> $task  Task row.
	 * @param int                  $owner Owner.
	 * @param int                  $due   Due time.
	 * @param int                  $now   Current time.
	 * @return array{title: string, body: string, url: string, tag: string}
	 */
	public static function message( array $task, int $owner, int $due, int $now ): array {
		$switched = switch_to_user_locale( $owner );
		$minutes  = (int) round( ( $due - $now ) / MINUTE_IN_SECONDS );
		if ( $minutes <= 0 ) {
			$title = $due < $now - 5 * MINUTE_IN_SECONDS ? __( 'Task overdue', 'stedica-crm' ) : __( 'Task due now', 'stedica-crm' );
		} else {
			/* translators: %d: minutes until the task is due. */
			$title = sprintf( _n( 'Task due in %d minute', 'Task due in %d minutes', $minutes, 'stedica-crm' ), $minutes );
		}
		$message = array(
			'title' => $title,
			'body'  => (string) $task['title'],
			'url'   => App_Shell::url() . '#/tasks',
			'tag'   => 'stedica-crm-task-' . (int) $task['id'],
		);
		if ( $switched ) {
			restore_previous_locale();
		}
		return $message;
	}
}
// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
