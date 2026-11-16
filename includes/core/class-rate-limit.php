<?php
/**
 * Rate limits for public endpoints.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Core;

use Stedica\CRM\Privacy\Consent;

defined( 'ABSPATH' ) || exit;

/**
 * Fixed-window counters per client, kept in transients (or the object cache when the site
 * has a persistent one). The client is identified by a salted hash of its IP address, so no
 * address is stored.
 */
final class Rate_Limit {

	/**
	 * Counts a hit and says whether the client is still under the limit.
	 *
	 * @param string $bucket What is being limited, such as form-submit.
	 * @param int    $limit  Hits allowed per window.
	 * @param int    $window Window in seconds.
	 */
	public static function allow( string $bucket, int $limit, int $window ): bool {
		$client = substr( hash_hmac( 'sha256', self::client(), wp_salt( 'nonce' ) ), 0, 20 );
		$key    = 'scrm_rl_' . substr( md5( $bucket . '|' . $client . '|' . (int) floor( time() / max( 1, $window ) ) ), 0, 24 );
		if ( wp_using_ext_object_cache() ) {
			// Atomic where the cache supports it, so parallel requests cannot slip past.
			wp_cache_add( $key, 0, 'stedica_crm_rate', $window );
			$hits = wp_cache_incr( $key, 1, 'stedica_crm_rate' );
			return false !== $hits && $hits <= $limit;
		}
		$hits = (int) get_transient( $key );
		if ( $hits >= $limit ) {
			return false;
		}
		set_transient( $key, $hits + 1, $window );
		return true;
	}

	/**
	 * Who is counted: the IP address, or for IPv6 its /64 network, since one connection
	 * usually holds a whole /64 and could otherwise start a fresh count with every address.
	 */
	private static function client(): string {
		$ip = Consent::client_ip();
		if ( false !== filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			$packed = inet_pton( $ip );
			if ( false !== $packed ) {
				return (string) inet_ntop( substr( $packed, 0, 8 ) . str_repeat( "\0", 8 ) ) . '/64';
			}
		}
		return $ip;
	}
}
