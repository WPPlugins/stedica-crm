<?php
/**
 * Private file storage.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Files that must never be public (uploaded imports, files shared through the client
 * portal) live under uploads, in a folder
 * whose name is derived from the site's secret salt so it cannot be guessed, with
 * deny-all files at each level. Nothing in it is ever linked; files are read by PHP only.
 */
final class Storage {

	/**
	 * Option holding the private folder's name.
	 */
	public const OPTION = 'stedica_crm_private_dir';


	/**
	 * The private directory for a purpose, created on first use. Null if uploads are not
	 * writable.
	 *
	 * @param string $purpose Sub-folder, e.g. imports.
	 */
	public static function private_dir( string $purpose ): ?string {
		$root = self::root();
		if ( null === $root ) {
			return null;
		}
		$dir = $root . '/' . sanitize_key( $purpose );
		if ( ! wp_mkdir_p( $dir ) ) {
			return null;
		}
		foreach ( array( $root, $dir ) as $level ) {
			self::protect( $level );
		}
		return $dir;
	}

	/**
	 * Deletes one purpose's folder and everything in it, if it exists.
	 *
	 * @param string $purpose Sub-folder, e.g. imports.
	 */
	public static function delete_dir( string $purpose ): void {
		$root = self::root();
		$dir  = null === $root ? '' : $root . '/' . sanitize_key( $purpose );
		if ( '' === $dir || ! is_dir( $dir ) ) {
			return;
		}
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
		( new \WP_Filesystem_Direct( null ) )->delete( $dir, true, 'd' );
	}

	/**
	 * Deletes the private folder and everything in it. Used on uninstall when the CRM's
	 * data goes too.
	 */
	public static function delete_all(): void {
		$root = self::root();
		if ( null === $root || ! is_dir( $root ) ) {
			return;
		}
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
		// The plugin wrote these files itself, so direct access always applies.
		( new \WP_Filesystem_Direct( null ) )->delete( $root, true, 'd' );
	}

	/**
	 * The private folder for this site, or null if uploads are unavailable.
	 */
	private static function root(): ?string {
		$uploads = wp_get_upload_dir();
		if ( ! empty( $uploads['error'] ) || empty( $uploads['basedir'] ) ) {
			return null;
		}
		$base = trailingslashit( $uploads['basedir'] );
		$name = (string) get_option( self::OPTION, '' );
		if ( 1 !== preg_match( '/^stedica-crm-[a-f0-9]{20}$/', $name ) ) {
			// The name used to come from the salts, so rotating them lost the folder. It is now
			// random and stored; a folder made the old way is kept.
			$legacy = 'stedica-crm-' . substr( hash( 'sha256', wp_salt( 'auth' ) . '|' . get_current_blog_id() ), 0, 20 );
			$name   = is_dir( $base . $legacy ) ? $legacy : 'stedica-crm-' . bin2hex( random_bytes( 10 ) );
			update_option( self::OPTION, $name, false );
		}
		return $base . $name;
	}

	/**
	 * Writes deny-all files into a directory if they are missing.
	 *
	 * @param string $dir Directory.
	 */
	private static function protect( string $dir ): void {
		$files = array(
			'index.php'  => "<?php\n// Silence is golden.\n",
			'.htaccess'  => "Require all denied\nDeny from all\n",
			'web.config' => "<?xml version=\"1.0\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n",
		);
		foreach ( $files as $name => $content ) {
			$path = $dir . '/' . $name;
			if ( ! file_exists( $path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- A few bytes of protection, written once, in a directory the plugin owns.
				file_put_contents( $path, $content );
			}
		}
	}
}
