<?php
/**
 * Class autoloader.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM;

defined( 'ABSPATH' ) || exit;

/**
 * Maps namespaced classes to WordPress-style file names:
 * Stedica\CRM\DB\Repo_Contacts lives in includes/db/class-repo-contacts.php.
 */
final class Autoloader {

	/**
	 * Registers a loader for one namespace prefix.
	 *
	 * @param string $prefix   Namespace prefix with a trailing backslash.
	 * @param string $base_dir Directory with a trailing slash.
	 */
	public static function register( string $prefix, string $base_dir ): void {
		spl_autoload_register(
			static function ( string $class_name ) use ( $prefix, $base_dir ): void {
				$file = self::file_for( $class_name, $prefix, $base_dir );
				if ( null !== $file && is_readable( $file ) ) {
					require_once $file;
				}
			}
		);
	}

	/**
	 * The file a class would live in, or null when the class is not this loader's.
	 *
	 * The premium namespace is never resolved here: the premium package registers its
	 * own loader for it, so a free install can never pick up a stray premium file.
	 *
	 * @param string $class_name Fully qualified class name.
	 * @param string $prefix     Namespace prefix with a trailing backslash.
	 * @param string $base_dir   Directory with a trailing slash.
	 */
	public static function file_for( string $class_name, string $prefix, string $base_dir ): ?string {
		if ( ! str_starts_with( $class_name, $prefix ) ) {
			return null;
		}
		$relative = substr( $class_name, strlen( $prefix ) );
		if ( 'Stedica\\CRM\\' === $prefix && str_starts_with( $relative, 'Premium\\' ) ) {
			return null;
		}

		$parts = explode( '\\', $relative );
		$name  = array_pop( $parts );
		$dirs  = array_map( array( self::class, 'slug' ), $parts );

		return $base_dir . ( $dirs ? implode( '/', $dirs ) . '/' : '' ) . 'class-' . self::slug( $name ) . '.php';
	}

	/**
	 * Repo_Contacts becomes repo-contacts; REST becomes rest.
	 *
	 * @param string $part One namespace or class segment.
	 */
	private static function slug( string $part ): string {
		return strtolower( str_replace( '_', '-', $part ) );
	}
}
