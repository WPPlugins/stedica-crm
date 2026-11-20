<?php
/**
 * Database version and upgrades.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\DB;

use Stedica\CRM\Audit\Audit;
use Stedica\CRM\Capture\Capture;
use Stedica\CRM\Core\Lifecycle;
use Stedica\CRM\Core\Pipelines;
use Stedica\CRM\Commerce\Rfm;
use Stedica\CRM\Companies\Logos;
use Stedica\CRM\Quality\Quality;
use Stedica\CRM\Email\Queue;
use Stedica\CRM\Mail\Inbox;
use Stedica\CRM\Push\Reminders;
use Stedica\CRM\Scoring\Jobs;
use Stedica\CRM\Scoring\Rules;
use Stedica\CRM\Security\Roles;

defined( 'ABSPATH' ) || exit;

/**
 * Brings a site's tables, roles and schedules up to this release.
 *
 * dbDelta reshapes tables to the current definition on every upgrade. Data changes
 * that dbDelta cannot express are numbered steps in steps(), each run once, in order.
 */
final class Migrations {

	/**
	 * The database version this release expects. Bump it with every schema change.
	 */
	public const DB_VERSION = 14;

	public const OPTION = 'stedica_crm_db_version';

	public const LOCK = 'stedica_crm_migrating';

	/**
	 * A lock older than this is from a crashed run and may be taken over.
	 */
	private const LOCK_TTL = 600;

	/**
	 * Runs the upgrade when the stored version is behind. Cheap when it is not: one
	 * autoloaded option read.
	 */
	public static function maybe_run(): void {
		if ( self::installed_version() >= self::DB_VERSION ) {
			return;
		}
		self::run();
	}

	/**
	 * The version recorded on this site, 0 before the first install.
	 */
	public static function installed_version(): int {
		return (int) get_option( self::OPTION, 0 );
	}

	/**
	 * Upgrades under a lock, so two simultaneous requests cannot both migrate.
	 *
	 * @return bool Whether this call did the upgrade.
	 */
	public static function run(): bool {
		if ( ! self::acquire_lock() ) {
			return false;
		}
		try {
			$from = self::installed_version();
			Schema::install();
			foreach ( self::steps() as $version => $step ) {
				if ( $version > $from ) {
					$step();
				}
			}
			Roles::sync();
			// Scheduling reads every plugin's cron schedules, which some translate (WooCommerce
			// does): before init that loads their translations too early and logs a notice.
			if ( did_action( 'init' ) ) {
				self::schedule_events();
			} else {
				add_action( 'init', array( self::class, 'schedule_events' ), 20 );
			}
			update_option( self::OPTION, self::DB_VERSION, true );
		} finally {
			delete_option( self::LOCK );
		}
		return true;
	}

	/**
	 * Data steps keyed by the version that introduces them. Version 1 is the first schema,
	 * which Schema::install() creates.
	 *
	 * @return array<int, callable(): void>
	 */
	private static function steps(): array {
		return array(
			// 2: stages move into their own table, seeded with the built-in list.
			2  => array( Lifecycle::class, 'seed' ),
			// 3: deals arrive, with one sales pipeline to start from.
			3  => array( Pipelines::class, 'seed' ),
			// 5: scoring arrives: one fit and one engagement model, and each email's type.
			5  => array( Rules::class, 'seed' ),
			// 7: site accounts are linked to their contacts once, not matched by email per view.
			7  => array( Repo_Contacts::class, 'link_existing_accounts' ),
			// 11: orders are unique per store (WooCommerce or EDD), not by id alone.
			11 => array( self::class, 'drop_order_id_key' ),
			// 13: the setup checklist stays out of the way of sites already in use.
			13 => array( \Stedica\CRM\Setup\Setup::class, 'hide_for_existing_sites' ),
			// 14: connected forms' entries logged before 1.18.1 lose the passwords they kept.
			14 => array( Capture::class, 'forget_logged_passwords' ),
		);
	}

	/**
	 * Drops the orders table's old one-store unique key. dbDelta adds the new key
	 * (source, order_id) but never drops an index, so this step does.
	 */
	public static function drop_order_id_key(): void {
		global $wpdb;
		$table = Schema::table( 'orders' );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- A one-time schema step on the plugin's own table.
		$keys = (array) $wpdb->get_col( $wpdb->prepare( 'SHOW INDEX FROM %i WHERE Key_name = %s', $table, 'order_id' ), 2 );
		if ( $keys ) {
			$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP INDEX order_id', $table ) );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
	}

	/**
	 * Schedules the plugin's recurring events, once WordPress has initialised.
	 */
	public static function schedule_events(): void {
		Audit::schedule();
		Jobs::schedule();
		Rfm::schedule();
		Queue::schedule();
		\Stedica\CRM\Automation\Automations::schedule();
		Inbox::schedule();
		Reminders::schedule();
		Logos::schedule();
		Quality::schedule();
	}

	/**
	 * Takes the migration lock, or reclaims one left behind for longer than LOCK_TTL.
	 */
	private static function acquire_lock(): bool {
		if ( add_option( self::LOCK, time(), '', false ) ) {
			return true;
		}
		$since = (int) get_option( self::LOCK, 0 );
		if ( time() - $since > self::LOCK_TTL ) {
			update_option( self::LOCK, time(), false );
			return true;
		}
		return false;
	}
}
