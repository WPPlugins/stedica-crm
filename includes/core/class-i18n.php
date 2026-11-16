<?php
/**
 * Bundled translations.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Core;

defined( 'ABSPATH' ) || exit;

/**
 * WordPress loads language packs from translate.wordpress.org on its own. The
 * wordpress.org package carries no translation files, so there this does nothing. A copy
 * built from source (development, the test rig) has the Spanish files in languages/, and
 * then this loads them when no language pack is installed; other Spanish locales use
 * Spanish (Mexico). The same fallback applies to the app's JavaScript, whose screens load
 * their translations in Assets::add_chunk_translations().
 */
final class I18n {

	public const DOMAIN = 'stedica-crm';

	/**
	 * Hooks the loaders.
	 */
	public static function register(): void {
		add_action( 'init', array( self::class, 'load_bundled' ), 0 );
		// On a locale switch (the app in the user's language, an email in the owner's)
		// WordPress reloads the exact locale's file by itself; this keeps the Spanish
		// fallback, so a user in es_ES still gets es_MX.
		add_action( 'change_locale', array( self::class, 'load_bundled' ) );
		add_filter( 'load_script_translation_file', array( self::class, 'script_file_fallback' ), 10, 3 );
	}

	/**
	 * Loads languages/stedica-crm-{locale}.mo when no language pack is installed.
	 *
	 * @param string $locale The locale switched to; the request's own when empty.
	 */
	public static function load_bundled( string $locale = '' ): void {
		$locale = '' !== $locale ? $locale : determine_locale();
		if ( 'en_US' === $locale || self::has_language_pack( $locale ) ) {
			return;
		}
		foreach ( self::candidates( $locale ) as $candidate ) {
			$file = self::dir() . self::DOMAIN . '-' . $candidate . '.mo';
			if ( file_exists( $file ) ) {
				load_textdomain( self::DOMAIN, $file, $locale );
				return;
			}
		}
	}

	/**
	 * Points a missing es_* script translation at the bundled es_MX one.
	 *
	 * @param string|false $file   Translation file WordPress is about to read.
	 * @param string       $handle Script handle.
	 * @param string       $domain Text domain.
	 * @return string|false
	 */
	public static function script_file_fallback( $file, $handle, $domain ) {
		if ( self::DOMAIN !== $domain || ! is_string( $file ) || file_exists( $file ) ) {
			return $file;
		}
		if ( ! str_starts_with( $file, self::dir() ) ) {
			return $file;
		}
		$locale = determine_locale();
		foreach ( self::candidates( $locale ) as $candidate ) {
			$alternative = str_replace( '-' . $locale . '-', '-' . $candidate . '-', $file );
			if ( file_exists( $alternative ) ) {
				return $alternative;
			}
		}
		return $file;
	}

	/**
	 * Directory of bundled translations, with a trailing slash.
	 */
	public static function dir(): string {
		return STEDICA_CRM_DIR . 'languages/';
	}

	/**
	 * Whether a translate.wordpress.org language pack is installed for this locale.
	 *
	 * @param string $locale Locale.
	 */
	private static function has_language_pack( string $locale ): bool {
		foreach ( array( '.l10n.php', '.mo' ) as $ext ) {
			if ( file_exists( WP_LANG_DIR . '/plugins/' . self::DOMAIN . '-' . $locale . $ext ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The locale, then es_MX for any other Spanish locale.
	 *
	 * @param string $locale Locale.
	 * @return list<string>
	 */
	private static function candidates( string $locale ): array {
		$candidates = array( $locale );
		if ( str_starts_with( $locale, 'es_' ) && 'es_MX' !== $locale ) {
			$candidates[] = 'es_MX';
		}
		return $candidates;
	}
}
