<?php
/**
 * Plugin settings, stored in one option.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Core;

use Stedica\CRM\Audit\Audit;
use Stedica\CRM\Security\Roles;

defined( 'ABSPATH' ) || exit;

/**
 * Every setting has a default and a type; unknown keys are dropped on read and write.
 */
final class Settings {

	public const OPTION = 'stedica_crm_settings';

	/**
	 * Defaults, which also define the allowed keys and their types.
	 *
	 * The currency follows WooCommerce's when it is active, so deal values and orders agree.
	 * An empty list of lost reasons means the translated defaults. Website tracking is off
	 * until the site owner turns it on. An empty sender name or address means the site's
	 * name and admin email; an hourly limit of 0 means automatic. Provider keys are not
	 * settings: Email\Secrets keeps them, encrypted, outside this option, so reading
	 * settings never returns one.
	 *
	 * @return array{app_slug: string, sales_sees_own_only: bool, delete_data_on_uninstall: bool, audit_retention_days: int, currency: string, deal_stalled_days: int, lost_reasons: list<string>, tracking_enabled: bool, tracking_uk_exemption: bool, tracking_anonymous_days: int, tracking_identified_days: int, score_consent_only: bool, score_notify_email: bool, woo_sync: bool, woo_customer_stage: bool, woo_deals: bool, woo_deal_pipeline: int, carts_enabled: bool, carts_consent: string, carts_abandon_minutes: int, carts_lost_days: int, carts_retention_days: int, carts_create_contacts: bool, carts_recovery: bool, email_from_name: string, email_from_email: string, email_reply_to: string, email_postal_address: string, email_footer: string, email_marketing: string, email_transactional: string, email_fallback: bool, email_hourly_limit: int, email_track_clicks: bool, email_track_opens: bool, email_double_opt_in: bool, email_ses_region: string, email_mailgun_domain: string, email_mailgun_region: string, email_dkim_selector: string, ai_assist: bool, push_reminders: bool, company_logos: bool, registry_companies_house: bool, registry_gleif: bool, registry_sec: bool, registry_sirene: bool, quality_mx: bool}
	 */
	public static function defaults(): array {
		return array(
			'app_slug'                 => 'crm',
			'sales_sees_own_only'      => false,
			'delete_data_on_uninstall' => false,
			'audit_retention_days'     => 90,
			'currency'                 => function_exists( 'get_woocommerce_currency' ) ? (string) get_woocommerce_currency() : 'USD',
			'deal_stalled_days'        => 14,
			'lost_reasons'             => array(),
			'tracking_enabled'         => false,
			'tracking_uk_exemption'    => false,
			'tracking_anonymous_days'  => 90,
			'tracking_identified_days' => 395,
			'score_consent_only'       => false,
			'score_notify_email'       => false,
			'woo_sync'                 => false,
			'woo_customer_stage'       => true,
			'woo_deals'                => false,
			'woo_deal_pipeline'        => 0,
			'carts_enabled'            => false,
			'carts_consent'            => 'ask_eu',
			'carts_abandon_minutes'    => 60,
			'carts_lost_days'          => 7,
			'carts_retention_days'     => 90,
			'carts_create_contacts'    => true,
			'carts_recovery'           => false,
			'email_from_name'          => '',
			'email_from_email'         => '',
			'email_reply_to'           => '',
			'email_postal_address'     => '',
			'email_footer'             => '',
			'email_marketing'          => 'wp_mail',
			'email_transactional'      => 'wp_mail',
			'email_fallback'           => true,
			'email_hourly_limit'       => 0,
			'email_track_clicks'       => false,
			'email_track_opens'        => false,
			'email_double_opt_in'      => true,
			'email_ses_region'         => 'us-east-1',
			'email_mailgun_domain'     => '',
			'email_mailgun_region'     => 'us',
			'email_dkim_selector'      => '',
			'ai_assist'                => false,
			'push_reminders'           => false,
			'company_logos'            => false,
			'registry_companies_house' => false,
			'registry_gleif'           => false,
			'registry_sec'             => false,
			'registry_sirene'          => false,
			'quality_mx'               => true,
		);
	}

	/**
	 * Every setting, saved values over defaults.
	 *
	 * @return array{app_slug: string, sales_sees_own_only: bool, delete_data_on_uninstall: bool, audit_retention_days: int, currency: string, deal_stalled_days: int, lost_reasons: list<string>, tracking_enabled: bool, tracking_uk_exemption: bool, tracking_anonymous_days: int, tracking_identified_days: int, score_consent_only: bool, score_notify_email: bool, woo_sync: bool, woo_customer_stage: bool, woo_deals: bool, woo_deal_pipeline: int, carts_enabled: bool, carts_consent: string, carts_abandon_minutes: int, carts_lost_days: int, carts_retention_days: int, carts_create_contacts: bool, carts_recovery: bool, email_from_name: string, email_from_email: string, email_reply_to: string, email_postal_address: string, email_footer: string, email_marketing: string, email_transactional: string, email_fallback: bool, email_hourly_limit: int, email_track_clicks: bool, email_track_opens: bool, email_double_opt_in: bool, email_ses_region: string, email_mailgun_domain: string, email_mailgun_region: string, email_dkim_selector: string, ai_assist: bool, push_reminders: bool, company_logos: bool, registry_companies_house: bool, registry_gleif: bool, registry_sec: bool, registry_sirene: bool, quality_mx: bool}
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
	 * @return string|bool|int|list<string>|null
	 */
	public static function get( string $key ) {
		return self::all()[ $key ] ?? null;
	}

	/**
	 * Saves the given keys, sanitised by type, and applies their side effects.
	 *
	 * @param array<string, mixed> $changes Keys from defaults().
	 * @return array<string, mixed> Every setting after the change.
	 */
	public static function update( array $changes ): array {
		$before = self::all();
		$after  = $before;
		foreach ( array_intersect_key( $changes, self::defaults() ) as $key => $value ) {
			$after[ $key ] = self::sanitize( $key, $value );
		}
		if ( $after === $before ) {
			return $after;
		}

		update_option( self::OPTION, $after, true );

		$changed = array_keys( array_diff_assoc( array_map( 'wp_json_encode', $after ), array_map( 'wp_json_encode', $before ) ) );
		if ( in_array( 'sales_sees_own_only', $changed, true ) ) {
			Roles::sync();
		}
		if ( in_array( 'push_reminders', $changed, true ) ) {
			\Stedica\CRM\Push\Reminders::schedule();
		}
		if ( in_array( 'company_logos', $changed, true ) ) {
			\Stedica\CRM\Companies\Logos::changed();
		}
		if ( in_array( 'quality_mx', $changed, true ) ) {
			\Stedica\CRM\Quality\Quality::mx_changed();
		}
		Audit::record( 'settings_updated', 'settings', null, array( 'keys' => $changed ) );

		return $after;
	}

	/**
	 * Coerces one value to its setting's type.
	 *
	 * @param string $key   A key from defaults().
	 * @param mixed  $value The submitted value.
	 * @return string|bool|int|list<string>
	 */
	private static function sanitize( string $key, $value ) {
		switch ( $key ) {
			case 'app_slug':
				$slug = sanitize_title( is_scalar( $value ) ? (string) $value : '' );
				return '' === $slug ? self::defaults()['app_slug'] : $slug;
			case 'audit_retention_days':
				return max( 7, min( 3650, absint( $value ) ) );
			case 'deal_stalled_days':
				return max( 1, min( 365, absint( $value ) ) );
			case 'tracking_anonymous_days':
				return max( 7, min( 730, absint( $value ) ) );
			case 'tracking_identified_days':
				return max( 30, min( 1095, absint( $value ) ) );
			case 'woo_deal_pipeline':
				return absint( $value );
			case 'carts_consent':
				return in_array( $value, array( 'ask', 'ask_eu', 'notice' ), true ) ? (string) $value : 'ask_eu';
			case 'carts_abandon_minutes':
				return max( 15, min( 1440, absint( $value ) ) );
			case 'carts_lost_days':
				return max( 1, min( 30, absint( $value ) ) );
			case 'carts_retention_days':
				return max( 30, min( 365, absint( $value ) ) );
			case 'email_from_name':
				return mb_substr( sanitize_text_field( is_scalar( $value ) ? (string) $value : '' ), 0, 190 );
			case 'email_from_email':
			case 'email_reply_to':
				$email = sanitize_email( is_scalar( $value ) ? (string) $value : '' );
				return is_email( $email ) ? strtolower( $email ) : '';
			case 'email_postal_address':
			case 'email_footer':
				return mb_substr( sanitize_textarea_field( is_scalar( $value ) ? (string) $value : '' ), 0, 500 );
			case 'email_marketing':
			case 'email_transactional':
				return in_array( $value, \Stedica\CRM\Email\Connections::PROVIDERS, true ) ? (string) $value : 'wp_mail';
			case 'email_hourly_limit':
				// 0 is automatic: 300 an hour through wp_mail(), 3,000 through a provider.
				return 0 === absint( $value ) ? 0 : max( 10, min( 100000, absint( $value ) ) );
			case 'email_ses_region':
				$region = strtolower( is_scalar( $value ) ? trim( (string) $value ) : '' );
				return 1 === preg_match( '/^[a-z]{2}(-[a-z]+)+-\d$/', $region ) ? $region : 'us-east-1';
			case 'email_mailgun_region':
				return 'eu' === $value ? 'eu' : 'us';
			case 'email_mailgun_domain':
				$domain = strtolower( is_scalar( $value ) ? trim( (string) $value ) : '' );
				return 1 === preg_match( '/^([a-z0-9-]+\.)+[a-z]{2,}$/', $domain ) ? $domain : '';
			case 'email_dkim_selector':
				$selector = strtolower( is_scalar( $value ) ? trim( (string) $value ) : '' );
				return 1 === preg_match( '/^[a-z0-9._-]{1,63}$/', $selector ) ? $selector : '';
			case 'currency':
				$code = strtoupper( is_scalar( $value ) ? trim( (string) $value ) : '' );
				return 1 === preg_match( '/^[A-Z]{3}$/', $code ) ? $code : self::defaults()['currency'];
			case 'lost_reasons':
				$reasons = array();
				foreach ( is_array( $value ) ? $value : array() as $reason ) {
					$reason = mb_substr( sanitize_text_field( is_scalar( $reason ) ? (string) $reason : '' ), 0, 100 );
					if ( '' !== $reason && ! in_array( $reason, $reasons, true ) ) {
						$reasons[] = $reason;
					}
				}
				return array_slice( $reasons, 0, 30 );
			default:
				return is_bool( $value ) ? $value : rest_sanitize_boolean( is_scalar( $value ) ? (string) $value : '' );
		}
	}
}
