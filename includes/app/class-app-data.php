<?php
/**
 * Boot data for the JavaScript app.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\App;

use Stedica\CRM\Core\Features;
use Stedica\CRM\Core\Lifecycle;
use Stedica\CRM\Core\Pipelines;
use Stedica\CRM\Core\Settings;
use Stedica\CRM\Security\Capabilities;

defined( 'ABSPATH' ) || exit;

/**
 * Everything the app needs before its first request, printed inline so the first
 * screen renders without waiting on the network. Capabilities here only shape the UI;
 * every REST route checks them again.
 */
final class App_Data {

	/**
	 * Data for the current user.
	 *
	 * @param string $shell `admin` or `app`.
	 * @return array<string, mixed>
	 */
	public static function get( string $shell ): array {
		$user = wp_get_current_user();

		return array(
			'version'         => STEDICA_CRM_VERSION,
			'shell'           => $shell,
			// The language the page is in, so dates and numbers match the text (src/app/i18n.js).
			// WordPress uses the user's language only when its language pack is installed.
			'locale'          => determine_locale(),
			'restNamespace'   => 'stedica-crm/v1',
			'user'            => array(
				'id'    => (int) $user->ID,
				'name'  => $user->display_name,
				'email' => $user->user_email,
			),
			'can'             => array(
				'viewAll'  => current_user_can( Capabilities::VIEW_ALL ),
				'edit'     => current_user_can( Capabilities::EDIT_RECORDS ),
				'delete'   => current_user_can( Capabilities::DELETE_RECORDS ),
				'import'   => current_user_can( Capabilities::IMPORT ),
				'export'   => current_user_can( Capabilities::EXPORT ),
				'reports'  => current_user_can( Capabilities::VIEW_REPORTS ),
				'audit'    => current_user_can( Capabilities::VIEW_AUDIT ),
				'settings' => current_user_can( Capabilities::MANAGE_SETTINGS ),
				'email'    => current_user_can( Capabilities::SEND_EMAIL ),
				'automate' => current_user_can( Capabilities::MANAGE_AUTOMATIONS ),
			),
			'lifecycleStages' => Lifecycle::stages(),
			'currency'        => (string) Settings::get( 'currency' ),
			'lostReasons'     => Pipelines::lost_reasons(),
			'features'        => Features::provided(),
			'woocommerce'     => \Stedica\CRM\Commerce\Woo::active(),
			'edd'             => \Stedica\CRM\Integrations\Integrations::enabled( 'edd' ),
			// Orders from any store, also an outside one: the store report, filters and scoring.
			'orders'          => \Stedica\CRM\Commerce\Orders::expected(),
			'integrations'    => \Stedica\CRM\Integrations\Integrations::labels(),
			'ai'              => \Stedica\CRM\AI\Assist::enabled(),
			'registries'      => \Stedica\CRM\Companies\Registries::enabled(),
			'push'            => (bool) Settings::get( 'push_reminders' ),
			'urls'            => array(
				'admin'       => admin_url( 'admin.php?page=' . \Stedica\CRM\Admin\Admin_Menu::SLUG ),
				'app'         => App_Shell::url(),
				'sw'          => App_Shell::sw_url(),
				'logout'      => wp_logout_url( App_Shell::url() ),
				'export'      => \Stedica\CRM\Export\Exporter::url(),
				'icon'        => \Stedica\CRM\Admin\Admin_Menu::icon_url(),
				// Where the app's screen files load from, even when an optimisation plugin moves app.js.
				'build'       => STEDICA_CRM_URL . 'build/',
				'emailEditor' => \Stedica\CRM\Email\Editor_Page::url(),
			),
		);
	}
}
