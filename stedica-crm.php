<?php
/**
 * Plugin Name:       Stedica CRM
 * Description:       A complete CRM inside WordPress: contacts, companies, pipelines, lead scoring and WooCommerce customers, with an app that installs on your phone.
 * Version:           1.18.1
 * Requires at least: 6.9
 * Requires PHP:      8.1
 * Author:            Stedica LLC
 * Author URI:        https://stedica.com/
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       stedica-crm
 * Domain Path:       /languages
 * WC requires at least: 8.2
 * WC tested up to:   11.2
 *
 * @package Stedica\CRM
 */

defined( 'ABSPATH' ) || exit;

// A second copy (for example a renamed folder) must not declare everything twice.
if ( defined( 'STEDICA_CRM_VERSION' ) ) {
	return;
}

define( 'STEDICA_CRM_VERSION', '1.18.1' );
define( 'STEDICA_CRM_FILE', __FILE__ );
define( 'STEDICA_CRM_DIR', plugin_dir_path( __FILE__ ) );
define( 'STEDICA_CRM_URL', plugin_dir_url( __FILE__ ) );

require_once STEDICA_CRM_DIR . 'includes/class-autoloader.php';
\Stedica\CRM\Autoloader::register( 'Stedica\\CRM\\', STEDICA_CRM_DIR . 'includes/' );

// Freemius, for the premium package's licence. Started at file load, as the SDK requires;
// it does nothing until the product ID and public key are set.
\Stedica\CRM\Core\Freemius_Loader::init();

if ( ! function_exists( 'stedica_crm_fs' ) ) {
	/**
	 * The Freemius instance that holds the premium licence, or null when the SDK is not
	 * configured. Declared here because Freemius looks for a global `<slug>_fs()`.
	 */
	function stedica_crm_fs(): ?\Freemius {
		return \Stedica\CRM\Core\Freemius_Loader::instance();
	}
}

register_activation_hook( __FILE__, array( \Stedica\CRM\DB\Installer::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( \Stedica\CRM\DB\Installer::class, 'deactivate' ) );

add_action( 'plugins_loaded', array( \Stedica\CRM\Plugin::class, 'boot' ) );
