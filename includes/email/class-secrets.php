<?php
/**
 * Sending providers' keys.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Email;

defined( 'ABSPATH' ) || exit;

/**
 * A key comes from a constant in wp-config.php when one is defined (the recommended way:
 * it never touches the database), or else from the database, encrypted with libsodium under
 * a key derived from the site's salts. Keys are never sent back to the browser: the REST API
 * only says whether each one is set and where it comes from.
 *
 * If the site's salts change, saved keys can no longer be read and must be entered again;
 * status() reports them as unreadable.
 */
final class Secrets {

	public const OPTION = 'stedica_crm_email_secrets';

	/**
	 * Every secret, by name. The constant for a name is STEDICA_CRM_ plus the name in
	 * capitals, e.g. STEDICA_CRM_POSTMARK_KEY.
	 */
	public const NAMES = array(
		'ses_key_id',
		'ses_secret',
		'postmark_key',
		'sendgrid_key',
		'sendgrid_webhook_key',
		'mailgun_key',
		'mailgun_webhook_key',
		'brevo_key',
		'resend_key',
		'resend_webhook_secret',
		'companies_house_key',
	);

	/**
	 * A secret's value, or an empty string when it is not set or cannot be read.
	 *
	 * @param string $name A name from NAMES.
	 */
	public static function get( string $name ): string {
		if ( ! in_array( $name, self::NAMES, true ) ) {
			return '';
		}
		$constant = self::constant( $name );
		if ( defined( $constant ) ) {
			return (string) constant( $constant );
		}
		$saved = self::saved();
		if ( empty( $saved[ $name ] ) ) {
			return '';
		}
		return self::decrypt( (string) $saved[ $name ] );
	}

	/**
	 * Saves a secret, encrypted. An empty value removes it.
	 *
	 * @param string $name  A name from NAMES.
	 * @param string $value The secret.
	 */
	public static function set( string $name, string $value ): void {
		if ( ! in_array( $name, self::NAMES, true ) ) {
			return;
		}
		$saved = self::saved();
		$value = trim( $value );
		if ( '' === $value ) {
			unset( $saved[ $name ] );
		} else {
			$saved[ $name ] = self::encrypt( $value );
		}
		update_option( self::OPTION, $saved, false );
	}

	/**
	 * Where each secret comes from: constant, saved, unreadable (saved under old salts), or
	 * an empty string when it is not set.
	 *
	 * @return array<string, string>
	 */
	public static function status(): array {
		$saved = self::saved();
		$out   = array();
		foreach ( self::NAMES as $name ) {
			if ( defined( self::constant( $name ) ) ) {
				$out[ $name ] = 'constant';
			} elseif ( empty( $saved[ $name ] ) ) {
				$out[ $name ] = '';
			} else {
				$out[ $name ] = '' === self::decrypt( (string) $saved[ $name ] ) ? 'unreadable' : 'saved';
			}
		}
		return $out;
	}

	/**
	 * The constant that holds a secret.
	 *
	 * @param string $name A name from NAMES.
	 */
	public static function constant( string $name ): string {
		return 'STEDICA_CRM_' . strtoupper( $name );
	}

	/**
	 * Encrypts a value kept somewhere else (a mailbox password, the push key), under the same
	 * key as the saved secrets. An empty value stays empty.
	 *
	 * @param string $value Plain text.
	 */
	public static function seal( string $value ): string {
		return '' === $value ? '' : self::encrypt( $value );
	}

	/**
	 * Decrypts a value from seal(), or returns an empty string when it cannot be read.
	 *
	 * @param string $stored Output of seal().
	 */
	public static function open( string $stored ): string {
		return '' === $stored ? '' : self::decrypt( $stored );
	}

	/**
	 * The stored, encrypted secrets.
	 *
	 * @return array<string, string>
	 */
	private static function saved(): array {
		$saved = get_option( self::OPTION, array() );
		return is_array( $saved ) ? array_map( 'strval', $saved ) : array();
	}

	/**
	 * The encryption key, derived from the site's salts.
	 */
	private static function key(): string {
		return sodium_crypto_generichash( wp_salt( 'auth' ) . '|stedica-crm-secrets', '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
	}

	/**
	 * Encrypts a value: a random nonce, then the sealed value, base64 encoded.
	 *
	 * @param string $value Plain text.
	 */
	private static function encrypt( string $value ): string {
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		return base64_encode( $nonce . sodium_crypto_secretbox( $value, $nonce, self::key() ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Binary ciphertext stored in an option.
	}

	/**
	 * Decrypts a value, or returns an empty string when it cannot be read.
	 *
	 * @param string $stored Output of encrypt().
	 */
	private static function decrypt( string $stored ): string {
		$raw = base64_decode( $stored, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Binary ciphertext stored in an option.
		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return '';
		}
		$plain = sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), self::key() );
		return false === $plain ? '' : $plain;
	}
}
