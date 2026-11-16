<?php
/**
 * Uninstall. Deletes data only when the site owner turned on "delete everything on
 * uninstall"; otherwise contacts survive a reinstall. Uploaded import files are always
 * removed; files shared through the client portal go only with the data.
 *
 * @package Stedica\CRM
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/includes/class-autoloader.php';
\Stedica\CRM\Autoloader::register( 'Stedica\\CRM\\', __DIR__ . '/includes/' );

/**
 * Uninstalls the current site.
 */
function stedica_crm_uninstall_site(): void {
	\Stedica\CRM\DB\Schema::uninstall_extensions();
	wp_clear_scheduled_hook( \Stedica\CRM\Audit\Audit::PURGE_HOOK );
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
	delete_transient( 'stedica_crm_sec_companies' );
	\Stedica\CRM\Import\Importer::uninstall();

	$settings = get_option( \Stedica\CRM\Core\Settings::OPTION, array() );
	if ( ! is_array( $settings ) || empty( $settings['delete_data_on_uninstall'] ) ) {
		return;
	}

	// Logos live in a public uploads folder of their own.
	\Stedica\CRM\Companies\Logos::delete_all();
	\Stedica\CRM\DB\Schema::drop();
	\Stedica\CRM\Security\Roles::remove_all();
	// Files shared through the client portal, then the private folder itself.
	\Stedica\CRM\Core\Storage::delete_all();
	delete_metadata( 'user', 0, \Stedica\CRM\Portal\Portal::meta_key(), '', true );
	delete_metadata( 'user', 0, \Stedica\CRM\Push\Push::LEAD_META, '', true );
	foreach ( array(
		\Stedica\CRM\Core\Settings::OPTION,
		\Stedica\CRM\DB\Migrations::OPTION,
		\Stedica\CRM\DB\Migrations::LOCK,
		\Stedica\CRM\Tracking\Page_Groups::OPTION,
		\Stedica\CRM\Capture\Provider::DETECTED_OPTION,
		'stedica_crm_tracking_rolled_until',
		\Stedica\CRM\Scoring\Rules::THRESHOLDS_OPTION,
		\Stedica\CRM\Scoring\Jobs::STATE,
		\Stedica\CRM\Scoring\Jobs::PENDING,
		\Stedica\CRM\Commerce\Rfm::OPTION,
		\Stedica\CRM\Commerce\Rfm::STATE,
		\Stedica\CRM\Commerce\Woo::STATE,
		\Stedica\CRM\Core\Storage::OPTION,
		\Stedica\CRM\Email\Secrets::OPTION,
		'stedica_crm_email_webhook_token',
		'stedica_crm_email_running',
		\Stedica\CRM\Automation\Automations::DATES_STATE,
		\Stedica\CRM\Documents\Document_Settings::OPTION,
		\Stedica\CRM\Documents\Numbering::OPTION,
		\Stedica\CRM\Portal\Portal::PAGE_OPTION,
		'stedica_crm_automation_running',
		\Stedica\CRM\Mail\Inbox::LOCK,
		\Stedica\CRM\Push\Push::KEYS_OPTION,
		\Stedica\CRM\Quality\Quality::MX_OPTION,
		\Stedica\CRM\Setup\Setup::OPTION,
	) as $option ) {
		delete_option( $option );
	}
}

if ( is_multisite() ) {
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $stedica_crm_site_id ) {
		switch_to_blog( (int) $stedica_crm_site_id );
		stedica_crm_uninstall_site();
		restore_current_blog();
	}
} else {
	stedica_crm_uninstall_site();
}
