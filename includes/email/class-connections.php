<?php
/**
 * The two sending connections and their providers.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Email;

use Stedica\CRM\Core\Settings;
use Stedica\CRM\Email\Drivers\Brevo;
use Stedica\CRM\Email\Drivers\Driver;
use Stedica\CRM\Email\Drivers\Mailgun;
use Stedica\CRM\Email\Drivers\Postmark;
use Stedica\CRM\Email\Drivers\Resend;
use Stedica\CRM\Email\Drivers\Sendgrid;
use Stedica\CRM\Email\Drivers\Ses;
use Stedica\CRM\Email\Drivers\Wp_Mail;

defined( 'ABSPATH' ) || exit;

/**
 * Marketing email (campaigns, recovery emails) and transactional email (confirmations,
 * one-to-one email) each use a provider of their own, so a marketing problem never holds
 * up a confirmation. Every provider is the site owner's own account; nothing is sent to a
 * provider until the owner chooses it and enters its key.
 */
final class Connections {

	public const PROVIDERS = array( 'wp_mail', 'ses', 'postmark', 'sendgrid', 'mailgun', 'brevo', 'resend' );

	/**
	 * Providers with what each needs. Names are brands, so they are not translated.
	 *
	 * @return array<string, array{label: string, secrets: list<string>, webhook_secrets: list<string>}>
	 */
	public static function catalogue(): array {
		return array(
			'wp_mail'  => array(
				'label'           => 'WordPress (wp_mail)',
				'secrets'         => array(),
				'webhook_secrets' => array(),
			),
			'ses'      => array(
				'label'           => 'Amazon SES',
				'secrets'         => array( 'ses_key_id', 'ses_secret' ),
				'webhook_secrets' => array(),
			),
			'postmark' => array(
				'label'           => 'Postmark',
				'secrets'         => array( 'postmark_key' ),
				'webhook_secrets' => array(),
			),
			'sendgrid' => array(
				'label'           => 'SendGrid',
				'secrets'         => array( 'sendgrid_key' ),
				'webhook_secrets' => array( 'sendgrid_webhook_key' ),
			),
			'mailgun'  => array(
				'label'           => 'Mailgun',
				'secrets'         => array( 'mailgun_key' ),
				'webhook_secrets' => array( 'mailgun_webhook_key' ),
			),
			'brevo'    => array(
				'label'           => 'Brevo',
				'secrets'         => array( 'brevo_key' ),
				'webhook_secrets' => array(),
			),
			'resend'   => array(
				'label'           => 'Resend',
				'secrets'         => array( 'resend_key' ),
				'webhook_secrets' => array( 'resend_webhook_secret' ),
			),
		);
	}

	/**
	 * The provider a kind of email goes through.
	 *
	 * @param string $kind marketing or transactional.
	 */
	public static function provider_for( string $kind ): string {
		$provider = (string) Settings::get( 'marketing' === $kind ? 'email_marketing' : 'email_transactional' );
		return in_array( $provider, self::PROVIDERS, true ) ? $provider : 'wp_mail';
	}

	/**
	 * A provider's driver.
	 *
	 * @param string $provider A key from PROVIDERS.
	 */
	public static function driver( string $provider ): Driver {
		/**
		 * Filters the driver for a provider, so tests and extensions can replace one.
		 *
		 * @param Driver|null $driver   A driver to use instead, or null.
		 * @param string      $provider Provider key.
		 */
		$custom = apply_filters( 'stedica_crm_email_driver', null, $provider );
		if ( $custom instanceof Driver ) {
			return $custom;
		}
		switch ( $provider ) {
			case 'ses':
				return new Ses();
			case 'postmark':
				return new Postmark();
			case 'sendgrid':
				return new Sendgrid();
			case 'mailgun':
				return new Mailgun();
			case 'brevo':
				return new Brevo();
			case 'resend':
				return new Resend();
		}
		return new Wp_Mail();
	}

	/**
	 * Every provider with whether it is ready, for the settings screen.
	 *
	 * @return list<array{key: string, label: string, configured: bool, secrets: list<string>, webhook_secrets: list<string>}>
	 */
	public static function overview(): array {
		$out = array();
		foreach ( self::catalogue() as $key => $provider ) {
			$out[] = array(
				'key'        => $key,
				'configured' => self::driver( $key )->configured(),
			) + $provider;
		}
		return $out;
	}

	/**
	 * The site's webhook token, created on first use. It is part of every webhook address,
	 * so only the provider the owner gave the address to can call it.
	 */
	public static function webhook_token(): string {
		$token = (string) get_option( 'stedica_crm_email_webhook_token', '' );
		if ( '' === $token ) {
			$token = wp_generate_password( 32, false );
			update_option( 'stedica_crm_email_webhook_token', $token, false );
		}
		return $token;
	}

	/**
	 * The webhook address to give a provider.
	 *
	 * @param string $provider A key from PROVIDERS.
	 */
	public static function webhook_url( string $provider ): string {
		return rest_url( 'stedica-crm/v1/email/webhook/' . $provider . '/' . self::webhook_token() );
	}
}
