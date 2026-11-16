<?php
/**
 * Activation and deactivation.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\DB;

use Stedica\CRM\Audit\Audit;

defined( 'ABSPATH' ) || exit;

/**
 * Activation installs this site. Other sites of a network install themselves on their
 * first request, because Plugin::boot() runs Migrations::maybe_run() everywhere.
 */
final class Installer {

	/**
	 * Activation hook. Must stay silent: any output here becomes WordPress's
	 * "unexpected output during activation" warning.
	 */
	public static function activate(): void {
		Migrations::run();
	}

	/**
	 * Deactivation hook. Keeps all data; removes schedules and the app's rewrite rules.
	 */
	public static function deactivate(): void {
		wp_clear_scheduled_hook( Audit::PURGE_HOOK );
		wp_clear_scheduled_hook( \Stedica\CRM\Tracking\Tracking::CRON );
		\Stedica\CRM\Scoring\Jobs::unschedule();
		\Stedica\CRM\Commerce\Rfm::unschedule();
		\Stedica\CRM\Commerce\Carts::unschedule();
		\Stedica\CRM\Email\Queue::unschedule();
		\Stedica\CRM\Automation\Automations::unschedule();
		wp_clear_scheduled_hook( \Stedica\CRM\Commerce\Woo::IMPORT );
		wp_clear_scheduled_hook( \Stedica\CRM\Mail\Inbox::CRON );
		wp_clear_scheduled_hook( \Stedica\CRM\Push\Reminders::CRON );
		wp_clear_scheduled_hook( \Stedica\CRM\Companies\Logos::CRON );
		wp_clear_scheduled_hook( \Stedica\CRM\Companies\Logos::SOON );
		wp_clear_scheduled_hook( \Stedica\CRM\Quality\Quality::CRON );
		wp_clear_scheduled_hook( \Stedica\CRM\Quality\Quality::SOON );
		delete_option( \Stedica\CRM\App\App_Shell::FLUSHED_OPTION );
		// WordPress rebuilds the rules on the next request, without this plugin's.
		delete_option( 'rewrite_rules' );
	}
}
