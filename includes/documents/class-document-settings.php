<?php
/**
 * Settings for quotes and invoices.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Documents;

use Stedica\CRM\Audit\Audit;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * The business details printed on documents, numbering, terms and tax rates. Kept apart from
 * the main settings because they hold a list (tax rates) and long text.
 *
 * The next numbers are not stored here: Numbering keeps them, so saving these settings can
 * never move a number back.
 */
final class Document_Settings {

	public const OPTION = 'stedica_crm_documents';

	public const PAPERS = array( 'a4', 'letter' );

	public const MAX_RATES = 20;

	/**
	 * Locales whose paper is US Letter.
	 */
	private const LETTER_LOCALES = array( 'en_US', 'en_CA', 'es_MX', 'es_CO', 'es_CL', 'es_VE', 'es_PR', 'es_GT', 'es_CR', 'fr_CA', 'en_PH', 'fil' );

	/**
	 * Every setting with its default.
	 *
	 * @return array{business_name: string, business_address: string, business_tax_id: string, business_email: string, business_phone: string, business_website: string, logo_id: int, quote_prefix: string, invoice_prefix: string, quote_valid_days: int, invoice_due_days: int, payment_instructions: string, quote_notes: string, quote_terms: string, invoice_notes: string, invoice_terms: string, tax_rates: list<array{key: string, name: string, rate: float}>, default_tax: string, prices_include_tax: bool, pay_online: bool, paper: string}
	 */
	public static function defaults(): array {
		return array(
			'business_name'        => (string) get_bloginfo( 'name' ),
			'business_address'     => '',
			'business_tax_id'      => '',
			'business_email'       => (string) get_option( 'admin_email' ),
			'business_phone'       => '',
			'business_website'     => (string) home_url( '/' ),
			'logo_id'              => 0,
			'quote_prefix'         => 'Q-',
			'invoice_prefix'       => 'INV-',
			'quote_valid_days'     => 30,
			'invoice_due_days'     => 14,
			'payment_instructions' => '',
			'quote_notes'          => '',
			'quote_terms'          => '',
			'invoice_notes'        => '',
			'invoice_terms'        => '',
			'tax_rates'            => array(),
			'default_tax'          => '',
			'prices_include_tax'   => false,
			'pay_online'           => false,
			'paper'                => in_array( determine_locale(), self::LETTER_LOCALES, true ) ? 'letter' : 'a4',
		);
	}

	/**
	 * Every setting, saved values over defaults.
	 *
	 * @return array<string, mixed>
	 */
	public static function all(): array {
		$saved = get_option( self::OPTION, array() );
		$saved = is_array( $saved ) ? array_intersect_key( $saved, self::defaults() ) : array();
		return array_merge( self::defaults(), $saved );
	}

	/**
	 * One setting.
	 *
	 * @param string $key A key from defaults().
	 * @return mixed
	 */
	public static function get( string $key ) {
		return self::all()[ $key ] ?? null;
	}

	/**
	 * A tax rate by key, or null when there is no such rate.
	 *
	 * @param string $key Rate key.
	 * @return array{key: string, name: string, rate: float}|null
	 */
	public static function tax_rate( string $key ): ?array {
		foreach ( (array) self::get( 'tax_rates' ) as $rate ) {
			if ( $rate['key'] === $key ) {
				return $rate;
			}
		}
		return null;
	}

	/**
	 * Whether "Pay online" can be offered: the setting is on and WooCommerce is active.
	 */
	public static function pay_online(): bool {
		return (bool) self::get( 'pay_online' ) && class_exists( 'WooCommerce' ) && function_exists( 'wc_create_order' );
	}

	/**
	 * Saves the given keys after checking them.
	 *
	 * @param array<string, mixed> $changes Keys from defaults().
	 * @return array<string, mixed>|WP_Error Every setting after the change.
	 */
	public static function update( array $changes ) {
		$before = self::all();
		$after  = $before;
		foreach ( array_intersect_key( $changes, self::defaults() ) as $key => $value ) {
			$clean = self::sanitize( $key, $value );
			if ( is_wp_error( $clean ) ) {
				return $clean;
			}
			$after[ $key ] = $clean;
		}
		if ( '' !== $after['default_tax'] && ! in_array( $after['default_tax'], array_column( $after['tax_rates'], 'key' ), true ) ) {
			$after['default_tax'] = '';
		}
		if ( $after === $before ) {
			return $after;
		}
		update_option( self::OPTION, $after, false );
		$changed = array_keys( array_diff_assoc( array_map( 'wp_json_encode', $after ), array_map( 'wp_json_encode', $before ) ) );
		Audit::record( 'settings_updated', 'settings', null, array( 'keys' => $changed ) );
		return $after;
	}

	/**
	 * Checks and coerces one value.
	 *
	 * @param string $key   A key from defaults().
	 * @param mixed  $value Submitted value.
	 * @return mixed|WP_Error
	 */
	private static function sanitize( string $key, $value ) {
		switch ( $key ) {
			case 'business_name':
			case 'business_tax_id':
			case 'business_phone':
				return mb_substr( sanitize_text_field( (string) $value ), 0, 'business_name' === $key ? 190 : 100 );
			case 'business_email':
				$email = sanitize_email( (string) $value );
				if ( '' !== trim( (string) $value ) && ! is_email( $email ) ) {
					return self::invalid( __( 'Enter a valid email address.', 'stedica-crm' ) );
				}
				return $email;
			case 'business_website':
				$url = esc_url_raw( trim( (string) $value ), array( 'http', 'https' ) );
				return mb_substr( $url, 0, 190 );
			case 'business_address':
			case 'payment_instructions':
			case 'quote_notes':
			case 'quote_terms':
			case 'invoice_notes':
			case 'invoice_terms':
				return mb_substr( sanitize_textarea_field( (string) $value ), 0, 'business_address' === $key ? 500 : 5000 );
			case 'logo_id':
				$id = absint( $value );
				if ( $id > 0 && ! wp_attachment_is_image( $id ) ) {
					return self::invalid( __( 'Choose an image from the media library for the logo.', 'stedica-crm' ) );
				}
				return $id;
			case 'quote_prefix':
			case 'invoice_prefix':
				// Letters, digits and simple separators only: the number is printed and searched.
				return mb_substr( (string) preg_replace( '/[^\p{L}\p{N}\-\/_.# ]/u', '', sanitize_text_field( (string) $value ) ), 0, 20 );
			case 'quote_valid_days':
			case 'invoice_due_days':
				return max( 'quote_valid_days' === $key ? 1 : 0, min( 365, absint( $value ) ) );
			case 'tax_rates':
				return self::sanitize_rates( $value );
			case 'default_tax':
				return sanitize_key( (string) $value );
			case 'prices_include_tax':
			case 'pay_online':
				return (bool) $value;
			case 'paper':
				return in_array( $value, self::PAPERS, true ) ? $value : self::defaults()['paper'];
		}
		return $value;
	}

	/**
	 * Checks a list of tax rates. A rate without a key gets one; keys stay as they are, so
	 * lines on existing drafts keep pointing at their rate after a rename.
	 *
	 * @param mixed $value Submitted list.
	 * @return list<array{key: string, name: string, rate: float}>|WP_Error
	 */
	private static function sanitize_rates( $value ) {
		if ( ! is_array( $value ) ) {
			return array();
		}
		if ( count( $value ) > self::MAX_RATES ) {
			/* translators: %d: the most tax rates allowed. */
			return self::invalid( sprintf( __( 'Add at most %d tax rates.', 'stedica-crm' ), self::MAX_RATES ) );
		}
		$rates = array();
		$keys  = array();
		foreach ( $value as $rate ) {
			$rate = is_array( $rate ) ? $rate : array();
			$name = mb_substr( sanitize_text_field( (string) ( $rate['name'] ?? '' ) ), 0, 60 );
			if ( '' === $name ) {
				return self::invalid( __( 'Every tax rate needs a name.', 'stedica-crm' ) );
			}
			$percent = $rate['rate'] ?? null;
			if ( ! is_numeric( $percent ) || (float) $percent < 0 || (float) $percent > 100 ) {
				return self::invalid( __( 'A tax rate is a percentage from 0 to 100.', 'stedica-crm' ) );
			}
			$key = substr( sanitize_key( (string) ( $rate['key'] ?? '' ) ), 0, 20 );
			if ( '' === $key || isset( $keys[ $key ] ) ) {
				$key = 't' . strtolower( wp_generate_password( 8, false, false ) );
			}
			$keys[ $key ] = true;
			$rates[]      = array(
				'key'  => $key,
				'name' => $name,
				'rate' => round( (float) $percent, 3 ),
			);
		}
		return $rates;
	}

	/**
	 * A 400 error.
	 *
	 * @param string $message Message.
	 */
	private static function invalid( string $message ): WP_Error {
		return new WP_Error( 'stedica_crm_document_settings', $message, array( 'status' => 400 ) );
	}
}
