<?php
/**
 * Page groups: named sets of pages, such as "Pricing" or "Blog".
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Tracking;

use Stedica\CRM\Audit\Audit;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * A page belongs to the first group whose rules match it: a URL pattern (`/pricing*`), a
 * post type, or a category or tag. Groups turn raw page views into signals people can read
 * and segment on ("visited Pricing twice this week").
 */
final class Page_Groups {

	public const OPTION = 'stedica_crm_page_groups';

	/**
	 * Groups in order.
	 *
	 * @return list<array{key: string, name: string, patterns: list<string>, post_types: list<string>, terms: list<int>}>
	 */
	public static function all(): array {
		$saved = get_option( self::OPTION, array() );
		return is_array( $saved ) ? array_values( $saved ) : array();
	}

	/**
	 * Replaces the groups.
	 *
	 * @param array<mixed> $groups Groups in order: name, patterns, post_types, terms, and key for existing ones.
	 * @return list<array<string, mixed>>|WP_Error
	 */
	public static function save( array $groups ) {
		if ( count( $groups ) > 50 ) {
			return self::invalid( __( 'You can have at most 50 page groups.', 'stedica-crm' ) );
		}
		$clean = array();
		$taken = array();
		foreach ( $groups as $group ) {
			$group = is_array( $group ) ? $group : array();
			$name  = mb_substr( sanitize_text_field( (string) ( $group['name'] ?? '' ) ), 0, 60 );
			if ( '' === $name ) {
				return self::invalid( __( 'Every page group needs a name.', 'stedica-crm' ) );
			}
			$key = sanitize_key( (string) ( $group['key'] ?? '' ) );
			if ( '' === $key || isset( $taken[ $key ] ) ) {
				$key = self::unique_key( $name, $taken );
			}
			$patterns = array();
			foreach ( array_slice( (array) ( $group['patterns'] ?? array() ), 0, 20 ) as $pattern ) {
				$pattern = trim( sanitize_text_field( (string) $pattern ) );
				if ( '' === $pattern ) {
					continue;
				}
				$patterns[] = '/' . ltrim( mb_substr( $pattern, 0, 200 ), '/' );
			}
			$post_types = array_values( array_intersect( array_map( 'sanitize_key', (array) ( $group['post_types'] ?? array() ) ), get_post_types( array( 'public' => true ) ) ) );
			$terms      = array_values( array_filter( array_map( 'absint', (array) ( $group['terms'] ?? array() ) ) ) );
			if ( ! $patterns && ! $post_types && ! $terms ) {
				return self::invalid(
					/* translators: %s: page group name. */
					sprintf( __( 'Give “%s” at least one address, post type or category.', 'stedica-crm' ), $name )
				);
			}
			$taken[ $key ] = true;
			$clean[]       = array(
				'key'        => $key,
				'name'       => $name,
				'patterns'   => $patterns,
				'post_types' => $post_types,
				'terms'      => array_slice( $terms, 0, 50 ),
			);
		}
		update_option( self::OPTION, $clean, true );
		Audit::record( 'updated', 'settings', null, array( 'keys' => array( 'page_groups' ) ) );
		return $clean;
	}

	/**
	 * The group a page belongs to, or an empty string.
	 *
	 * @param string $path    URL path, such as /pricing/.
	 * @param int    $post_id The page's post, or 0.
	 */
	public static function classify( string $path, int $post_id ): string {
		$groups = self::all();
		if ( ! $groups ) {
			return '';
		}
		$post_type = $post_id > 0 ? (string) get_post_type( $post_id ) : '';
		$terms     = array();
		foreach ( $groups as $group ) {
			if ( $group['terms'] && $post_id > 0 && ! $terms ) {
				$terms = array_map( 'intval', (array) wp_get_post_terms( $post_id, get_object_taxonomies( $post_type ? $post_type : 'post' ), array( 'fields' => 'ids' ) ) );
			}
			if ( '' !== $post_type && in_array( $post_type, $group['post_types'], true ) ) {
				return $group['key'];
			}
			if ( $group['terms'] && array_intersect( $group['terms'], $terms ) ) {
				return $group['key'];
			}
			foreach ( $group['patterns'] as $pattern ) {
				if ( self::matches( $path, $pattern ) ) {
					return $group['key'];
				}
			}
		}
		return '';
	}

	/**
	 * Whether a path matches a pattern. `*` matches anything; case and a trailing slash
	 * are ignored.
	 *
	 * @param string $path    URL path.
	 * @param string $pattern Pattern.
	 */
	public static function matches( string $path, string $pattern ): bool {
		$normal = static fn( string $value ): string => strtolower( '/' . trim( $value, '/' ) );
		$regex  = '#^' . str_replace( '\*', '.*', preg_quote( $normal( $pattern ), '#' ) ) . '$#';
		return 1 === preg_match( $regex, $normal( $path ) );
	}

	/**
	 * Group names by key.
	 *
	 * @return array<string, string>
	 */
	public static function names(): array {
		return array_column( self::all(), 'name', 'key' );
	}

	/**
	 * A key from a name that is not taken yet.
	 *
	 * @param string              $name  Group name.
	 * @param array<string, bool> $taken Keys in use.
	 */
	private static function unique_key( string $name, array $taken ): string {
		$base = substr( sanitize_key( str_replace( ' ', '_', remove_accents( $name ) ) ), 0, 32 );
		$base = '' === $base ? 'group' : $base;
		$key  = $base;
		for ( $i = 2; isset( $taken[ $key ] ); $i++ ) {
			$key = $base . '_' . $i;
		}
		return $key;
	}

	/**
	 * A 400 error.
	 *
	 * @param string $message Message.
	 */
	private static function invalid( string $message ): WP_Error {
		return new WP_Error( 'stedica_crm_page_groups', $message, array( 'status' => 400 ) );
	}
}
