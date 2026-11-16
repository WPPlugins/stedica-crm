<?php
/**
 * Signed links in emails.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Email;

defined( 'ABSPATH' ) || exit;

/**
 * Unsubscribe, preference, confirmation, click and cart links carry a small signed payload
 * instead of an id, so nobody can change someone else's preferences by editing a number.
 * The signature is an HMAC-SHA256 under a key derived from the site's salts, truncated to
 * 128 bits to keep links short; every token names its action and expires. A token never
 * logs anyone in.
 */
final class Tokens {

	/**
	 * How long unsubscribe, preference and click links work. US law asks for at least
	 * 30 days after sending; people unsubscribe from old emails too.
	 */
	public const LONG = 400 * DAY_IN_SECONDS;

	/**
	 * A signed token.
	 *
	 * @param string                    $action What the token allows (u, p, c, k, o, r).
	 * @param array<string, int|string> $data   Ids it applies to.
	 * @param int                       $ttl    Seconds it stays valid.
	 */
	public static function make( string $action, array $data, int $ttl ): string {
		$payload = self::encode(
			(string) wp_json_encode(
				array(
					'a' => $action,
					'e' => time() + $ttl,
				) + $data
			)
		);
		return $payload . '.' . self::sign( $payload );
	}

	/**
	 * The data in a token, or null when it is forged, for another action, or expired.
	 *
	 * @param string $token  Token from a link.
	 * @param string $action The action expected.
	 * @return array<string, mixed>|null
	 */
	public static function read( string $token, string $action ): ?array {
		$parts = explode( '.', $token );
		if ( 2 !== count( $parts ) || ! hash_equals( self::sign( $parts[0] ), $parts[1] ) ) {
			return null;
		}
		$data = json_decode( self::decode( $parts[0] ), true );
		if ( ! is_array( $data ) || ( $data['a'] ?? '' ) !== $action || (int) ( $data['e'] ?? 0 ) < time() ) {
			return null;
		}
		unset( $data['a'], $data['e'] );
		return $data;
	}

	/**
	 * The signature of a payload.
	 *
	 * @param string $payload Encoded payload.
	 */
	private static function sign( string $payload ): string {
		return self::encode( substr( hash_hmac( 'sha256', $payload, wp_salt( 'nonce' ) . '|stedica-crm-email', true ), 0, 16 ) );
	}

	/**
	 * Base64url without padding.
	 *
	 * @param string $raw Bytes.
	 */
	private static function encode( string $raw ): string {
		return rtrim( strtr( base64_encode( $raw ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- URL-safe token encoding.
	}

	/**
	 * Decodes base64url.
	 *
	 * @param string $text Encoded text.
	 */
	private static function decode( string $text ): string {
		$raw = base64_decode( strtr( $text, '-_', '+/' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- URL-safe token encoding.
		return false === $raw ? '' : $raw;
	}
}
