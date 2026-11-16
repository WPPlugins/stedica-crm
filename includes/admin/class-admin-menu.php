<?php
/**
 * The wp-admin page.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Admin;

use Stedica\CRM\App\App_Shell;
use Stedica\CRM\App\Assets;
use Stedica\CRM\Security\Capabilities;

defined( 'ABSPATH' ) || exit;

/**
 * One menu page that hosts the app, and a link to the installable /crm/ app.
 */
final class Admin_Menu {

	public const SLUG = 'stedica-crm';

	/**
	 * The plugin icon, relative to the plugin folder: the menu, page titles and the banner.
	 */
	public const ICON = 'assets/images/stedica-crm-icon.svg';

	/**
	 * Hook suffix of the page, set when the menu is built.
	 *
	 * @var string
	 */
	private static string $hook = '';

	/**
	 * Hooks the menu and assets.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'add_pages' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
		add_filter( 'admin_body_class', array( self::class, 'body_class' ) );
	}

	/**
	 * Adds the menu, just below the Dashboard.
	 */
	public static function add_pages(): void {
		self::$hook = (string) add_menu_page(
			__( 'Stedica CRM', 'stedica-crm' ),
			__( 'Stedica CRM', 'stedica-crm' ),
			Capabilities::ACCESS,
			self::SLUG,
			array( self::class, 'render' ),
			self::icon_url(),
			2.71
		);
		add_submenu_page( self::SLUG, __( 'Stedica CRM', 'stedica-crm' ), __( 'Home', 'stedica-crm' ), Capabilities::ACCESS, self::SLUG );
		add_submenu_page( self::SLUG, __( 'Mobile app', 'stedica-crm' ), __( 'Mobile app', 'stedica-crm' ), Capabilities::ACCESS, App_Shell::url() );
	}

	/**
	 * The mount point. The app renders into it; without a build, it says so.
	 */
	public static function render(): void {
		if ( ! Assets::built() ) {
			printf(
				'<div class="wrap"><h1>%1$s</h1><p>%2$s</p></div>',
				esc_html__( 'Stedica CRM', 'stedica-crm' ),
				esc_html__( 'The app files are missing. Reinstall the plugin from a release package.', 'stedica-crm' )
			);
			return;
		}
		printf(
			'<div id="stedica-crm-app" class="stedica-crm-app"><noscript>%s</noscript></div>',
			esc_html__( 'Stedica CRM needs JavaScript.', 'stedica-crm' )
		);
	}

	/**
	 * Enqueues the app on its own page only. On every admin page, the menu shows the icon in
	 * full colour, as the other Stedica plugins do: WordPress dims image icons by default.
	 *
	 * @param string $hook_suffix Current admin page.
	 */
	public static function enqueue( $hook_suffix ): void {
		wp_add_inline_style( 'admin-menu', '#adminmenu .toplevel_page_' . self::SLUG . ' .wp-menu-image img{width:20px;height:20px;padding:7px 0 0;opacity:1}' );
		if ( '' !== self::$hook && self::$hook === $hook_suffix ) {
			Assets::enqueue_app( 'admin' );
		}
	}

	/**
	 * Marks the CRM page so its styles can reach the page frame and nothing else.
	 *
	 * @param string $classes Body classes.
	 */
	public static function body_class( $classes ): string {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && '' !== self::$hook && self::$hook === $screen->id ) {
			$classes .= ' stedica-crm-screen';
		}
		return (string) $classes;
	}

	/**
	 * The plugin icon's address. A file URL, not a data URI: WordPress repaints data-URI
	 * SVGs in the admin colour scheme, and the icon keeps the Stedica colours.
	 */
	public static function icon_url(): string {
		return STEDICA_CRM_URL . self::ICON;
	}
}
