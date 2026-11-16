<?php
/**
 * Wires every part of the plugin to WordPress.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM;

use Stedica\CRM\Abilities\Abilities;
use Stedica\CRM\Admin\Admin_Menu;
use Stedica\CRM\Admin\Dashboard_Widget;
use Stedica\CRM\App\App_Shell;
use Stedica\CRM\Audit\Audit;
use Stedica\CRM\Automation\Automations;
use Stedica\CRM\Capture\Capture;
use Stedica\CRM\CLI\Command;
use Stedica\CRM\Capture\Form_Block;
use Stedica\CRM\Capture\Providers;
use Stedica\CRM\Core\I18n;
use Stedica\CRM\Documents\Documents;
use Stedica\CRM\Portal\Portal;
use Stedica\CRM\DB\Migrations;
use Stedica\CRM\Email\Email;
use Stedica\CRM\DB\Repo_Contacts;
use Stedica\CRM\DB\Timeline;
use Stedica\CRM\Export\Exporter;
use Stedica\CRM\Import\Importer;
use Stedica\CRM\Integrations\Integrations;
use Stedica\CRM\Mail\Inbox;
use Stedica\CRM\Push\Reminders;
use Stedica\CRM\Privacy\Privacy;
use Stedica\CRM\REST\Rest_Registry;
use Stedica\CRM\Commerce\Carts;
use Stedica\CRM\Commerce\Rfm;
use Stedica\CRM\Commerce\Woo;
use Stedica\CRM\Companies\Logos;
use Stedica\CRM\Quality\Quality;
use Stedica\CRM\Scoring\Engine;
use Stedica\CRM\Scoring\Jobs;
use Stedica\CRM\Security\Capabilities;
use Stedica\CRM\Setup\Setup;
use Stedica\CRM\Tracking\Tracking;

defined( 'ABSPATH' ) || exit;

/**
 * Boots on plugins_loaded. Nothing here may translate a string: translations are not
 * loaded until init, and WordPress 6.7+ logs a notice for anything earlier.
 */
final class Plugin {

	/**
	 * Whether boot() already ran.
	 *
	 * @var bool
	 */
	private static bool $booted = false;

	/**
	 * Registers every hook. Extensions (the premium package included) hook in on
	 * `stedica_crm_loaded`, after the free plugin's registries exist.
	 */
	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		Migrations::maybe_run();

		I18n::register();
		Capabilities::register();
		Audit::register();
		Timeline::register();
		Exporter::register();
		Privacy::register();
		add_action( Audit::PURGE_HOOK, array( Importer::class, 'purge' ) );
		add_action( Audit::PURGE_HOOK, array( Capture::class, 'purge_entries' ) );
		add_action( 'user_register', array( Repo_Contacts::class, 'on_user_register' ) );
		Tracking::register();
		Form_Block::register();
		Providers::register();
		Engine::register();
		Jobs::register();
		Woo::register();
		Carts::register();
		Integrations::register();
		Inbox::register();
		Reminders::register();
		Logos::register();
		Quality::register();
		Abilities::register();
		Command::register();
		Rfm::register();
		Email::register();
		Automations::register();
		Documents::register();
		Portal::register();
		Rest_Registry::register();
		Admin_Menu::register();
		Dashboard_Widget::register();
		App_Shell::register();
		Setup::register();

		/**
		 * Fires once Stedica CRM has registered its own hooks.
		 */
		do_action( 'stedica_crm_loaded' );
	}
}
