<?php
/**
 * The installable app at /crm/.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\App;

use Stedica\CRM\Core\Settings;
use Stedica\CRM\Security\Capabilities;

defined( 'ABSPATH' ) || exit;

/**
 * A full-screen page outside the theme and outside wp-admin, with its own web manifest
 * and service worker, so the CRM installs to a phone's home screen. WordPress core has
 * no PWA support, so all three are served here.
 *
 * The page needs a logged-in user with CRM access, is never indexed and never cached.
 * The manifest and service worker are public: browsers fetch them without cookies.
 */
final class App_Shell {

	public const QUERY_VAR = 'stedica_crm_app';

	public const FLUSHED_OPTION = 'stedica_crm_rewrite_flushed';

	/**
	 * Hooks the routes.
	 */
	public static function register(): void {
		add_action( 'init', array( self::class, 'add_rules' ) );
		add_filter( 'query_vars', array( self::class, 'query_vars' ) );
		add_action( 'template_redirect', array( self::class, 'serve' ), 0 );
	}

	/**
	 * The app's path segment.
	 */
	public static function slug(): string {
		return (string) Settings::get( 'app_slug' );
	}

	/**
	 * Adds the rewrite rules, and flushes them once whenever the slug or version changes.
	 */
	public static function add_rules(): void {
		$slug = preg_quote( self::slug(), '#' );
		$base = 'index.php?' . self::QUERY_VAR . '=';
		add_rewrite_rule( '^' . $slug . '/?$', $base . 'shell', 'top' );
		add_rewrite_rule( '^' . $slug . '/manifest\.webmanifest$', $base . 'manifest', 'top' );
		add_rewrite_rule( '^' . $slug . '/sw\.js$', $base . 'sw', 'top' );

		$stamp = self::slug() . '|' . STEDICA_CRM_VERSION;
		if ( get_option( self::FLUSHED_OPTION ) !== $stamp ) {
			flush_rewrite_rules( false );
			update_option( self::FLUSHED_OPTION, $stamp, true );
		}
	}

	/**
	 * Registers the query variable.
	 *
	 * @param string[] $vars Public query variables.
	 * @return string[]
	 */
	public static function query_vars( $vars ): array {
		$vars[] = self::QUERY_VAR;
		return (array) $vars;
	}

	/**
	 * The app's address. Works without pretty permalinks too.
	 *
	 * @param string|null $slug Slug to build the address for; the saved one by default.
	 */
	public static function url( ?string $slug = null ): string {
		return self::route_url( 'shell', '/', $slug );
	}

	/**
	 * The web manifest's address.
	 */
	public static function manifest_url(): string {
		return self::route_url( 'manifest', '/manifest.webmanifest' );
	}

	/**
	 * The service worker's address. Its scope is the app's directory.
	 */
	public static function sw_url(): string {
		return self::route_url( 'sw', '/sw.js' );
	}

	/**
	 * Builds a route address.
	 *
	 * @param string      $view   Query value.
	 * @param string      $suffix Path after the slug.
	 * @param string|null $slug   Slug override.
	 */
	private static function route_url( string $view, string $suffix, ?string $slug = null ): string {
		if ( get_option( 'permalink_structure' ) ) {
			return home_url( '/' . ( $slug ?? self::slug() ) . $suffix );
		}
		return add_query_arg( self::QUERY_VAR, $view, home_url( '/' ) );
	}

	/**
	 * Serves the shell, manifest or service worker, then stops.
	 */
	public static function serve(): void {
		$view = get_query_var( self::QUERY_VAR );
		if ( 'shell' === $view ) {
			self::shell();
		} elseif ( 'manifest' === $view ) {
			self::manifest();
		} elseif ( 'sw' === $view ) {
			self::service_worker();
		} else {
			return;
		}
		exit;
	}

	/**
	 * The app page.
	 */
	private static function shell(): void {
		if ( ! is_user_logged_in() ) {
			auth_redirect();
			return;
		}
		if ( ! current_user_can( Capabilities::ACCESS ) ) {
			wp_die( esc_html__( 'Your account does not have access to the CRM.', 'stedica-crm' ), '', array( 'response' => 403 ) );
		}
		nocache_headers();
		header( 'X-Robots-Tag: noindex, nofollow' );
		// Never inside another site's frame, as wp-admin: no clickjacking of CRM actions.
		send_frame_options_header();
		header( "Content-Security-Policy: frame-ancestors 'self'" );
		header( 'Referrer-Policy: same-origin' );
		// The app is the user's own workspace: it speaks their profile language, as wp-admin does.
		switch_to_user_locale( get_current_user_id() );

		Assets::enqueue_app( 'app' );
		// No wp_head() here, so WordPress's leftover emoji style hook would run (and log a
		// deprecation notice) when the styles print. The app needs no emoji styles.
		remove_action( 'wp_print_styles', 'print_emoji_styles' );
		$icon = STEDICA_CRM_URL . 'assets/app/';
		?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php bloginfo( 'charset' ); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex, nofollow">
<meta name="theme-color" content="#121330">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-title" content="<?php echo esc_attr__( 'CRM', 'stedica-crm' ); ?>">
<title><?php echo esc_html__( 'Stedica CRM', 'stedica-crm' ); ?></title>
<link rel="manifest" href="<?php echo esc_url( self::manifest_url() ); ?>">
<link rel="icon" href="<?php echo esc_url( $icon . 'icon-192.png' ); ?>" sizes="192x192">
<link rel="apple-touch-icon" href="<?php echo esc_url( $icon . 'icon-180.png' ); ?>">
		<?php wp_print_styles(); ?>
</head>
<body class="stedica-crm-shell">
<div id="stedica-crm-app" class="stedica-crm-app stedica-crm-app--standalone"><noscript><?php echo esc_html__( 'Stedica CRM needs JavaScript.', 'stedica-crm' ); ?></noscript></div>
		<?php wp_print_scripts(); ?>
</body>
</html>
		<?php
	}

	/**
	 * The web manifest.
	 */
	private static function manifest(): void {
		$icons = STEDICA_CRM_URL . 'assets/app/';
		header( 'Content-Type: application/manifest+json; charset=utf-8' );
		header( 'Cache-Control: public, max-age=3600' );
		$manifest = array(
			'name'             => __( 'Stedica CRM', 'stedica-crm' ),
			'short_name'       => __( 'CRM', 'stedica-crm' ),
			'id'               => self::url(),
			'start_url'        => self::url() . '#/today',
			'scope'            => self::url(),
			'display'          => 'standalone',
			'background_color' => '#ffffff',
			'theme_color'      => '#121330',
			'icons'            => array(
				array(
					'src'   => $icons . 'icon-192.png',
					'sizes' => '192x192',
					'type'  => 'image/png',
				),
				array(
					'src'   => $icons . 'icon-512.png',
					'sizes' => '512x512',
					'type'  => 'image/png',
				),
				array(
					'src'     => $icons . 'icon-maskable-512.png',
					'sizes'   => '512x512',
					'type'    => 'image/png',
					'purpose' => 'maskable',
				),
			),
		);
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- A JSON document served as application/manifest+json, not HTML.
		echo wp_json_encode( $manifest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}

	/**
	 * The service worker: installable app, push reminders, and the offline copy a person can
	 * turn on per device. The script is assets/app/sw.js, after a line of settings; the
	 * version comment changes every release so browsers update it.
	 */
	private static function service_worker(): void {
		header( 'Content-Type: application/javascript; charset=utf-8' );
		header( 'Cache-Control: no-cache' );
		$rest   = (string) wp_parse_url( rest_url( 'stedica-crm/v1/' ), PHP_URL_PATH );
		$config = array(
			'version'   => STEDICA_CRM_VERSION,
			'app'       => self::url(),
			'restPath'  => '' === $rest ? '/wp-json/stedica-crm/v1/' : $rest,
			'restRoute' => '/stedica-crm/v1',
			'name'      => __( 'Stedica CRM', 'stedica-crm' ),
			'icon'      => STEDICA_CRM_URL . 'assets/app/icon-192.png',
			'offline'   => __( 'You are offline, and this has not been saved on this device yet.', 'stedica-crm' ),
		);
		$file   = STEDICA_CRM_DIR . 'assets/app/sw.js';
		$script = '/* Stedica CRM service worker ' . STEDICA_CRM_VERSION . " */\n"
			. 'const CONFIG = ' . wp_json_encode( $config, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG ) . ";\n"
			. ( is_readable( $file ) ? (string) file_get_contents( $file ) : '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- The plugin's own script file.
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- A JavaScript file: the plugin's own script after JSON settings, served as application/javascript.
		echo $script;
	}
}
