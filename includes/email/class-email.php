<?php
/**
 * Wires email to WordPress.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Email;

use Stedica\CRM\Core\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the queue, the pages links lead to, Site Health tests and the hooks other parts
 * of the CRM fire (carts closing, contacts deleted or merged).
 */
final class Email {

	/**
	 * Hooks everything.
	 */
	public static function register(): void {
		Queue::register();
		Public_Pages::register();
		Site_Health::register();
		if ( is_admin() ) {
			Editor_Page::register();
		}
		add_action( 'init', array( Queue::class, 'schedule' ), 20 );
		add_action( 'stedica_crm_cart_closed', array( Recovery::class, 'cart_closed' ) );
		add_action( 'update_option_' . Settings::OPTION, array( self::class, 'settings_saved' ), 10, 2 );
	}

	/**
	 * Turning recovery on creates its three emails.
	 *
	 * @param mixed $before Old settings.
	 * @param mixed $after  New settings.
	 */
	public static function settings_saved( $before, $after ): void {
		if ( empty( $before['carts_recovery'] ) && ! empty( $after['carts_recovery'] ) ) {
			Recovery::ensure();
		}
	}
}
