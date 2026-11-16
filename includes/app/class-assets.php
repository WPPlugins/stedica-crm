<?php
/**
 * The app's scripts and styles.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\App;

use Stedica\CRM\Core\I18n;

defined( 'ABSPATH' ) || exit;

/**
 * One bundle serves both shells. It is enqueued only on the CRM admin page and in the
 * /crm/ app, never anywhere else.
 */
final class Assets {

	public const HANDLE = 'stedica-crm-app';

	/**
	 * Whether the compiled bundle exists. A source checkout without a build has none.
	 */
	public static function built(): bool {
		return file_exists( STEDICA_CRM_DIR . 'build/app.asset.php' );
	}

	/**
	 * Enqueues the app with its boot data and translations.
	 *
	 * @param string $shell `admin` or `app`.
	 */
	public static function enqueue_app( string $shell ): void {
		if ( ! self::built() ) {
			return;
		}
		$asset = require STEDICA_CRM_DIR . 'build/app.asset.php';

		wp_enqueue_script( self::HANDLE, STEDICA_CRM_URL . 'build/app.js', $asset['dependencies'], $asset['version'], array( 'in_footer' => true ) );
		wp_enqueue_style( self::HANDLE, STEDICA_CRM_URL . 'build/app.css', array( 'wp-components' ), $asset['version'] );
		wp_style_add_data( self::HANDLE, 'rtl', 'replace' );
		wp_set_script_translations( self::HANDLE, I18n::DOMAIN, I18n::dir() );
		wp_add_inline_script( self::HANDLE, 'window.stedicaCRMData = ' . wp_json_encode( App_Data::get( $shell ), JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
		self::add_chunk_translations();
		self::add_list_translations();

		/**
		 * Fires after the app is enqueued. Extensions enqueue their own bundles here,
		 * depending on the `stedica-crm-app` handle, and register screens with
		 * `window.stedicaCRM.screens.register()`.
		 *
		 * @param string $shell `admin` or `app`.
		 */
		do_action( 'stedica_crm_enqueue_app', $shell );
	}

	/**
	 * Each screen is a separate file (a webpack chunk) that the app fetches itself, so
	 * WordPress never enqueues it and would not load its translations: neither the bundled
	 * ones nor a translate.wordpress.org language pack, which has one file per script. Each
	 * chunk's translations are read here the way WordPress reads a script's, from a language
	 * pack or the bundled languages/ folder, and handed to the app before it starts.
	 */
	private static function add_chunk_translations(): void {
		if ( 'en_US' === determine_locale() ) {
			return;
		}
		foreach ( (array) glob( STEDICA_CRM_DIR . 'build/*.js' ) as $file ) {
			$name = basename( (string) $file );
			if ( in_array( $name, array( 'app.js', 'blocks.js', 'email-editor.js' ), true ) ) {
				continue;
			}
			// A handle that is never enqueued, only so WordPress can find the chunk's file.
			$handle = self::HANDLE . '-' . sanitize_key( $name );
			wp_register_script( $handle, STEDICA_CRM_URL . 'build/' . $name, array(), STEDICA_CRM_VERSION, true );
			$json = load_script_textdomain( $handle, I18n::DOMAIN, I18n::dir() );
			wp_deregister_script( $handle );
			if ( is_string( $json ) && '' !== $json ) {
				wp_add_inline_script(
					self::HANDLE,
					'( function( d, t ) { var l = t.locale_data[ d ] || t.locale_data.messages; l[ "" ].domain = d; wp.i18n.setLocaleData( l, d ); } )( "' . I18n::DOMAIN . '", ' . $json . ' );',
					'before'
				);
			}
		}
	}

	/**
	 * The bundled list component uses WordPress's own (`default` domain) strings. Core
	 * ships their translations with the Site Editor's script, so those are merged in
	 * when the site has its language pack.
	 */
	private static function add_list_translations(): void {
		$json = load_script_textdomain( 'wp-edit-site', 'default' );
		if ( ! is_string( $json ) || '' === $json ) {
			return;
		}
		wp_add_inline_script(
			self::HANDLE,
			'( function( t ) { var d = t.locale_data && ( t.locale_data[ "default" ] || t.locale_data.messages ); if ( d && window.wp && wp.i18n ) { d[ "" ].domain = "default"; wp.i18n.setLocaleData( d, "default" ); } } )( ' . $json . ' );',
			'before'
		);
	}
}
