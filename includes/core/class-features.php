<?php
/**
 * Registry of features provided by extensions.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Core;

defined( 'ABSPATH' ) || exit;

/**
 * A feature is available because a package that contains its code said so, never
 * because of a licence check. The free plugin provides nothing here; the premium
 * package calls provide() for what it ships.
 *
 * Unknown names fail closed: has() returns false and provide() refuses, so a typo
 * hides a feature instead of leaking one.
 */
final class Features {

	/**
	 * Every feature name an extension may provide.
	 */
	public const KNOWN = array(
		'mailbox_sync',
		'sequences',
		'sms',
		'whatsapp',
		'enrichment',
		'account_scoring',
		'intent',
		'scoring_models',
		'predictive_scoring',
		'ai_automation',
		'automation_paths',
		'email_revenue',
		'custom_objects',
		'teams',
		'report_builder',
		'payments',
		'external_sync',
		'zoom',
		'connected_sites',
	);

	/**
	 * Provided features, keyed by name.
	 *
	 * @var array<string, true>
	 */
	private static array $provided = array();

	/**
	 * Marks a feature as available.
	 *
	 * @param string $feature A name from KNOWN.
	 */
	public static function provide( string $feature ): void {
		if ( ! in_array( $feature, self::KNOWN, true ) ) {
			_doing_it_wrong( __METHOD__, esc_html( "Unknown feature: {$feature}" ), '0.1.0' );
			return;
		}
		self::$provided[ $feature ] = true;
	}

	/**
	 * Whether a feature is available.
	 *
	 * @param string $feature A name from KNOWN.
	 */
	public static function has( string $feature ): bool {
		if ( ! in_array( $feature, self::KNOWN, true ) ) {
			_doing_it_wrong( __METHOD__, esc_html( "Unknown feature: {$feature}" ), '0.1.0' );
			return false;
		}
		return isset( self::$provided[ $feature ] );
	}

	/**
	 * Names of every provided feature.
	 *
	 * @return list<string>
	 */
	public static function provided(): array {
		return array_keys( self::$provided );
	}

	/**
	 * Forgets every provided feature. For tests.
	 *
	 * @internal
	 */
	public static function reset(): void {
		self::$provided = array();
	}
}
