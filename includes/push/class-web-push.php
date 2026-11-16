<?php
/**
 * Standard Web Push, in plain PHP with OpenSSL.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Push;

defined( 'ABSPATH' ) || exit;

/**
 * Encrypts a notification for one browser (RFC 8291, aes128gcm content coding, RFC 8188) and
 * signs the request with the site's VAPID key (RFC 8292). The payload is encrypted end to
 * end: the browser's push service sees only where it goes, never what it says.
 *
 * The crypto parts take everything as arguments so they can be checked against the RFC's
 * test vector without WordPress.
 */
final class Web_Push {

	/**
	 * Record size written in the header.
	 */
	private const RECORD_SIZE = 4096;

	/**
	 * DER prefix of a P-256 public key (SubjectPublicKeyInfo) before the 65-byte point.
	 */
	private const P256_SPKI_PREFIX = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

	/**
	 * Base64url without padding.
	 *
	 * @param string $bytes Bytes.
	 */
	public static function b64u_encode( string $bytes ): string {
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Web Push keys and tokens are base64url.
	}

	/**
	 * Decodes base64url (padding optional). Null when it is not valid.
	 *
	 * @param string $text Text.
	 */
	public static function b64u_decode( string $text ): ?string {
		$text = strtr( trim( $text ), '-_', '+/' );
		if ( 1 !== preg_match( '#^[A-Za-z0-9+/]*={0,2}$#', $text ) ) {
			return null;
		}
		$bytes = base64_decode( str_pad( $text, (int) ( ceil( strlen( $text ) / 4 ) * 4 ), '=' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- As above.
		return false === $bytes ? null : $bytes;
	}

	/**
	 * A new P-256 key pair.
	 *
	 * @return array{public: string, private: string}|null Raw 65-byte public point and PEM private key.
	 */
	public static function new_keys(): ?array {
		$key = openssl_pkey_new(
			array(
				'curve_name'       => 'prime256v1',
				'private_key_type' => OPENSSL_KEYTYPE_EC,
			)
		);
		if ( false === $key || ! openssl_pkey_export( $key, $pem ) ) {
			return null;
		}
		$public = self::public_point( $key );
		return null === $public ? null : array(
			'public'  => $public,
			'private' => (string) $pem,
		);
	}

	/**
	 * The raw uncompressed public point of an EC key.
	 *
	 * @param \OpenSSLAsymmetricKey $key Key.
	 */
	public static function public_point( $key ): ?string {
		$details = openssl_pkey_get_details( $key );
		if ( ! is_array( $details ) || empty( $details['ec']['x'] ) || empty( $details['ec']['y'] ) ) {
			return null;
		}
		return "\x04" . str_pad( $details['ec']['x'], 32, "\0", STR_PAD_LEFT ) . str_pad( $details['ec']['y'], 32, "\0", STR_PAD_LEFT );
	}

	/**
	 * An OpenSSL public key from a raw 65-byte P-256 point.
	 *
	 * @param string $point Uncompressed point.
	 * @return \OpenSSLAsymmetricKey|null
	 */
	public static function public_key_from_point( string $point ) {
		if ( 65 !== strlen( $point ) || "\x04" !== $point[0] ) {
			return null;
		}
		$der = (string) hex2bin( self::P256_SPKI_PREFIX ) . $point;
		$pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split( base64_encode( $der ), 64, "\n" ) . "-----END PUBLIC KEY-----\n"; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- PEM.
		$key = openssl_pkey_get_public( $pem );
		return false === $key ? null : $key;
	}

	/**
	 * An OpenSSL private key from a raw 32-byte secret and its public point (for the test
	 * vector).
	 *
	 * @param string $secret Raw private scalar.
	 * @param string $point  Raw public point.
	 * @return \OpenSSLAsymmetricKey|null
	 */
	public static function private_key_from_raw( string $secret, string $point ) {
		if ( 32 !== strlen( $secret ) || 65 !== strlen( $point ) ) {
			return null;
		}
		// SEC 1 ECPrivateKey: version 1, the secret, the curve, the public point.
		$der = (string) hex2bin( '30770201010420' ) . $secret . (string) hex2bin( 'a00a06082a8648ce3d030107a144034200' ) . $point;
		$pem = "-----BEGIN EC PRIVATE KEY-----\n" . chunk_split( base64_encode( $der ), 64, "\n" ) . "-----END EC PRIVATE KEY-----\n"; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- PEM.
		$key = openssl_pkey_get_private( $pem );
		return false === $key ? null : $key;
	}

	/**
	 * Encrypts a payload for a browser (RFC 8291). The salt and sender key are made fresh
	 * unless given (the test vector gives them).
	 *
	 * @param string                     $payload     Plain text, at most about 3 KB.
	 * @param string                     $ua_public   Browser's raw public point (p256dh).
	 * @param string                     $auth_secret Browser's 16-byte auth secret.
	 * @param string|null                $salt        16 random bytes.
	 * @param \OpenSSLAsymmetricKey|null $sender      Sender's one-time key pair.
	 * @return string|null The request body, or null when a key is not usable.
	 */
	public static function encrypt( string $payload, string $ua_public, string $auth_secret, ?string $salt = null, $sender = null ): ?string {
		$peer = self::public_key_from_point( $ua_public );
		if ( null === $peer || 16 !== strlen( $auth_secret ) ) {
			return null;
		}
		if ( null === $sender ) {
			$sender = openssl_pkey_new(
				array(
					'curve_name'       => 'prime256v1',
					'private_key_type' => OPENSSL_KEYTYPE_EC,
				)
			);
			if ( false === $sender ) {
				return null;
			}
		}
		$as_public = self::public_point( $sender );
		$shared    = openssl_pkey_derive( $peer, $sender );
		if ( null === $as_public || ! is_string( $shared ) || 32 !== strlen( $shared ) ) {
			return null;
		}
		$salt  = $salt ?? random_bytes( 16 );
		$ikm   = hash_hkdf( 'sha256', $shared, 32, "WebPush: info\0" . $ua_public . $as_public, $auth_secret );
		$cek   = hash_hkdf( 'sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt );
		$nonce = hash_hkdf( 'sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt );
		$tag   = '';
		// One record: the payload, then the 0x02 delimiter that marks the last record.
		$cipher = openssl_encrypt( $payload . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag );
		if ( false === $cipher ) {
			return null;
		}
		return $salt . pack( 'N', self::RECORD_SIZE ) . chr( strlen( $as_public ) ) . $as_public . $cipher . $tag;
	}

	/**
	 * A VAPID Authorization header value for an endpoint (RFC 8292).
	 *
	 * @param string                $endpoint    Push endpoint URL.
	 * @param string                $public_key  Raw public point of the site's key.
	 * @param \OpenSSLAsymmetricKey $private_key The site's private key.
	 * @param string                $subject     Contact for the push service: an https URL or mailto:.
	 * @param int                   $expires     Unix time the token expires.
	 */
	public static function vapid( string $endpoint, string $public_key, $private_key, string $subject, int $expires ): ?string {
		$parts = wp_parse_url( $endpoint );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return null;
		}
		$audience = $parts['scheme'] . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
		$header   = self::b64u_encode(
			(string) wp_json_encode(
				array(
					'typ' => 'JWT',
					'alg' => 'ES256',
				)
			)
		);
		$claims   = self::b64u_encode(
			(string) wp_json_encode(
				array(
					'aud' => $audience,
					'exp' => $expires,
					'sub' => $subject,
				),
				JSON_UNESCAPED_SLASHES
			)
		);
		$signing  = $header . '.' . $claims;
		if ( ! openssl_sign( $signing, $der, $private_key, OPENSSL_ALGO_SHA256 ) ) {
			return null;
		}
		$raw = self::der_to_raw( (string) $der );
		return null === $raw ? null : 'vapid t=' . $signing . '.' . self::b64u_encode( $raw ) . ', k=' . self::b64u_encode( $public_key );
	}

	/**
	 * An ECDSA signature from OpenSSL's DER form to the 64-byte r||s that JWT uses.
	 *
	 * @param string $der DER signature.
	 */
	public static function der_to_raw( string $der ): ?string {
		$offset = 0;
		$read   = static function () use ( $der, &$offset ): ?string {
			if ( ! isset( $der[ $offset + 1 ] ) || "\x02" !== $der[ $offset ] ) {
				return null;
			}
			$length  = ord( $der[ $offset + 1 ] );
			$value   = substr( $der, $offset + 2, $length );
			$offset += 2 + $length;
			return str_pad( ltrim( $value, "\0" ), 32, "\0", STR_PAD_LEFT );
		};
		if ( ! isset( $der[1] ) || "\x30" !== $der[0] ) {
			return null;
		}
		$offset = 2;
		$r      = $read();
		$s      = $read();
		return ( null === $r || null === $s || 32 !== strlen( $r ) || 32 !== strlen( $s ) ) ? null : $r . $s;
	}
}
