<?php
/**
 * Quote and invoice numbers.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Documents;

use Stedica\CRM\DB\Schema;
use WP_Error;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The highest number must be read live: a cached value could hand out a number twice.

/**
 * A number is the type's prefix and a sequence padded to four digits, given when a quote is
 * first sent or an invoice is issued, never to a draft.
 *
 * The next sequence is the higher of the stored counter and one past the highest number in
 * use, so numbers never repeat, even after a quote is deleted, and never skip. Two requests
 * that pick the same number meet the table's unique key; the loser takes the next one.
 */
final class Numbering {

	public const OPTION = 'stedica_crm_document_next';

	private const PAD = 4;

	/**
	 * The sequence the next document of a type will get.
	 *
	 * @param string $type quote or invoice.
	 */
	public static function next( string $type ): int {
		global $wpdb;
		$highest = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(seq) FROM %i WHERE type = %s', Schema::table( 'documents' ), $type ) );
		return max( $highest + 1, self::stored( $type ), 1 );
	}

	/**
	 * The lowest next number allowed: one past the highest in use.
	 *
	 * @param string $type quote or invoice.
	 */
	public static function minimum( string $type ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(seq) FROM %i WHERE type = %s', Schema::table( 'documents' ), $type ) ) + 1;
	}

	/**
	 * Records that a sequence was given out, so the counter moves past it.
	 *
	 * @param string $type quote or invoice.
	 * @param int    $seq  The sequence just used.
	 */
	public static function used( string $type, int $seq ): void {
		$next = self::all();
		if ( ( $next[ $type ] ?? 0 ) <= $seq ) {
			$next[ $type ] = $seq + 1;
			update_option( self::OPTION, $next, false );
		}
	}

	/**
	 * Sets where a type's numbering continues, such as 1001 to carry on from another system.
	 *
	 * @param string $type quote or invoice.
	 * @param int    $next The next sequence.
	 * @return true|WP_Error
	 */
	public static function set_next( string $type, int $next ) {
		$minimum = self::minimum( $type );
		if ( $next < $minimum ) {
			return new WP_Error(
				'stedica_crm_document_number',
				/* translators: %s: the lowest number allowed. */
				sprintf( __( 'The next number must be at least %s, one past the highest number already used.', 'stedica-crm' ), number_format_i18n( $minimum ) ),
				array( 'status' => 400 )
			);
		}
		if ( $next > 99999999 ) {
			return new WP_Error( 'stedica_crm_document_number', __( 'The next number is too large.', 'stedica-crm' ), array( 'status' => 400 ) );
		}
		$all          = self::all();
		$all[ $type ] = $next;
		update_option( self::OPTION, $all, false );
		return true;
	}

	/**
	 * The printed number for a sequence.
	 *
	 * @param string $type quote or invoice.
	 * @param int    $seq  Sequence.
	 */
	public static function format( string $type, int $seq ): string {
		$prefix = (string) Document_Settings::get( 'invoice' === $type ? 'invoice_prefix' : 'quote_prefix' );
		return $prefix . str_pad( (string) $seq, self::PAD, '0', STR_PAD_LEFT );
	}

	/**
	 * The stored counter for a type, 0 when there is none.
	 *
	 * @param string $type quote or invoice.
	 */
	private static function stored( string $type ): int {
		return (int) ( self::all()[ $type ] ?? 0 );
	}

	/**
	 * Every stored counter.
	 *
	 * @return array<string, int>
	 */
	private static function all(): array {
		wp_cache_delete( self::OPTION, 'options' );
		$next = get_option( self::OPTION, array() );
		return is_array( $next ) ? array_map( 'intval', $next ) : array();
	}
}
// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
