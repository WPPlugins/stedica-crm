<?php
/**
 * The email editor's wp-admin page.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Email;

use Stedica\CRM\Admin\Admin_Menu;
use Stedica\CRM\App\App_Shell;
use Stedica\CRM\Core\I18n;
use Stedica\CRM\Core\Settings;
use Stedica\CRM\Security\Capabilities;

defined( 'ABSPATH' ) || exit;

/**
 * WordPress's block editor, on a page of its own so the CRM's other screens never load its
 * scripts. It edits one campaign, recovery email or template, chosen by the address
 * (`campaign=12` or `template=3`); the record itself is read and saved through the REST API,
 * which checks the user may.
 */
final class Editor_Page {

	public const SLUG = 'stedica-crm-email-editor';

	public const HANDLE = 'stedica-crm-email-editor';

	/**
	 * Hook suffix of the page.
	 *
	 * @var string
	 */
	private static string $hook = '';

	/**
	 * Hooks the page.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'add_page' ), 20 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
		add_filter( 'admin_body_class', array( self::class, 'body_class' ) );
		add_filter( 'parent_file', array( self::class, 'parent_file' ) );
	}

	/**
	 * The page's address.
	 */
	public static function url(): string {
		return admin_url( 'admin.php?page=' . self::SLUG );
	}

	/**
	 * Registers the page. It opens from a campaign or template, so its menu entry goes again
	 * before the menu is drawn (hide_entry).
	 */
	public static function add_page(): void {
		self::$hook = (string) add_submenu_page(
			Admin_Menu::SLUG,
			__( 'Email editor', 'stedica-crm' ),
			__( 'Email editor', 'stedica-crm' ),
			Capabilities::SEND_EMAIL,
			self::SLUG,
			array( self::class, 'render' )
		);
		add_action( 'admin_head', array( self::class, 'hide_entry' ) );
	}

	/**
	 * Removes the menu entry. WordPress checks access to the page against the menu, after
	 * admin_menu and before admin_head, so removing it any earlier would refuse the page.
	 */
	public static function hide_entry(): void {
		remove_submenu_page( Admin_Menu::SLUG, self::SLUG );
	}

	/**
	 * Keeps the CRM's menu open while the editor shows.
	 *
	 * @param string $parent_file Parent menu.
	 */
	public static function parent_file( $parent_file ): string {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		return $screen && '' !== self::$hook && self::$hook === $screen->id ? Admin_Menu::SLUG : (string) $parent_file;
	}

	/**
	 * The mount point.
	 */
	public static function render(): void {
		if ( ! file_exists( STEDICA_CRM_DIR . 'build/email-editor.asset.php' ) ) {
			printf( '<div class="wrap"><h1>%1$s</h1><p>%2$s</p></div>', esc_html__( 'Email editor', 'stedica-crm' ), esc_html__( 'The app files are missing. Reinstall the plugin from a release package.', 'stedica-crm' ) );
			return;
		}
		printf(
			'<div id="stedica-crm-email-editor" class="scrm-email-editor"><noscript>%s</noscript></div>',
			esc_html__( 'The email editor needs JavaScript.', 'stedica-crm' )
		);
	}

	/**
	 * Enqueues the editor, the block library and the media library on this page only.
	 *
	 * @param string $hook_suffix Current admin page.
	 */
	public static function enqueue( $hook_suffix ): void {
		if ( '' === self::$hook || self::$hook !== $hook_suffix || ! file_exists( STEDICA_CRM_DIR . 'build/email-editor.asset.php' ) ) {
			return;
		}
		$asset = require STEDICA_CRM_DIR . 'build/email-editor.asset.php';
		wp_enqueue_media();
		wp_enqueue_script( self::HANDLE, STEDICA_CRM_URL . 'build/email-editor.js', $asset['dependencies'], $asset['version'], array( 'in_footer' => true ) );
		wp_enqueue_style( self::HANDLE, STEDICA_CRM_URL . 'build/email-editor.css', array( 'wp-components', 'wp-block-editor', 'wp-block-library', 'wp-edit-blocks', 'wp-format-library' ), $asset['version'] );
		wp_style_add_data( self::HANDLE, 'rtl', 'replace' );
		wp_set_script_translations( self::HANDLE, I18n::DOMAIN, I18n::dir() );
		wp_add_inline_script( self::HANDLE, 'window.stedicaCRMEmailEditor = ' . wp_json_encode( self::boot(), JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
	}

	/**
	 * What the editor needs before it reads the record.
	 *
	 * @return array<string, mixed>
	 */
	private static function boot(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only choice of what to open; the REST API checks access.
		$campaign   = isset( $_GET['campaign'] ) ? absint( $_GET['campaign'] ) : 0;
		$template   = isset( $_GET['template'] ) ? absint( $_GET['template'] ) : 0;
		$automation = isset( $_GET['automation'] ) ? absint( $_GET['automation'] ) : 0;
		$from       = isset( $_GET['from'] ) && 'app' === $_GET['from'] ? 'app' : 'admin';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$colors = array();
		foreach ( Renderer::palette() as $slug => $color ) {
			$colors[] = array(
				'slug'  => $slug,
				'name'  => $color['name'],
				'color' => $color['color'],
			);
		}
		$sizes      = array(
			'small'   => __( 'Small', 'stedica-crm' ),
			'medium'  => __( 'Medium', 'stedica-crm' ),
			'large'   => __( 'Large', 'stedica-crm' ),
			'x-large' => __( 'Extra large', 'stedica-crm' ),
		);
		$font_sizes = array();
		foreach ( Renderer::FONT_SIZES as $slug => $px ) {
			$font_sizes[] = array(
				'slug' => $slug,
				'name' => $sizes[ $slug ],
				'size' => $px . 'px',
			);
		}
		$base = 'app' === $from ? App_Shell::url() : admin_url( 'admin.php?page=' . Admin_Menu::SLUG );
		if ( $template > 0 ) {
			$back = '#/email/templates';
		} elseif ( $automation > 0 ) {
			$back = '#/automations/' . $automation;
		} else {
			$back = '#/email/campaigns/' . $campaign;
		}
		return array(
			'kind'         => $template > 0 ? 'template' : 'campaign',
			'id'           => $template > 0 ? $template : $campaign,
			'back'         => $base . $back,
			'store'        => $base . '#/store/carts',
			'colors'       => $colors,
			'fontSizes'    => $font_sizes,
			'fonts'        => array_keys( Renderer::FONTS ),
			'blocks'       => Renderer::BLOCKS,
			'currency'     => (string) Settings::get( 'currency' ),
			'user'         => array( 'email' => wp_get_current_user()->user_email ),
			'canvasStyles' => self::canvas_styles(),
		);
	}

	/**
	 * The address of WordPress's block styles, for the editor's canvas. The canvas is an
	 * iframe, so the page's enqueued styles do not reach it; the editor hands it this one the
	 * way WordPress's own editors do. The theme's styles stay out: an email does not use them.
	 *
	 * @return list<string>
	 */
	private static function canvas_styles(): array {
		$style = wp_styles()->query( 'wp-block-library', 'registered' );
		if ( ! $style instanceof \_WP_Dependency || ! is_string( $style->src ) || '' === $style->src ) {
			return array();
		}
		$src = preg_match( '#^(https?:)?//#', $style->src ) ? $style->src : wp_styles()->base_url . $style->src;
		return array( esc_url_raw( add_query_arg( 'ver', is_string( $style->ver ) && '' !== $style->ver ? $style->ver : get_bloginfo( 'version' ), $src ) ) );
	}

	/**
	 * Marks the page so its styles can hide the admin menu and give the editor the room.
	 *
	 * @param string $classes Body classes.
	 */
	public static function body_class( $classes ): string {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && '' !== self::$hook && self::$hook === $screen->id ) {
			$classes .= ' stedica-crm-email-editor-screen';
		}
		return (string) $classes;
	}
}
