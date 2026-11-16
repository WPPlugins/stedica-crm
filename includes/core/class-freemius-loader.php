<?php
/**
 * Starts the Freemius SDK, the one instance on a site that holds the premium licence.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Core;

use Stedica\CRM\Admin\Admin_Menu;

defined( 'ABSPATH' ) || exit;

/**
 * Boots the vendored SDK in `vendor/freemius/`. The configuration is the Stedica LMS one
 * (PLAN.md §3.1), including the reasons for each key.
 *
 * This class answers nothing about licences, and nothing in the free package may ask. A
 * feature is available because the premium package registered it with
 * Features::provide(); licence state is read only inside the premium package.
 *
 * The premium package never starts the SDK. Its build fails if it calls the init
 * function or requires the SDK's start file.
 */
final class Freemius_Loader {

	/**
	 * Freemius product ID for Stedica CRM. Overridable with STEDICA_CRM_FS_ID (a sandbox
	 * product, for testing).
	 */
	public const PRODUCT_ID = '42795';

	/**
	 * The paid plan's ID, for the hosted checkout link. Overridable with
	 * STEDICA_CRM_FS_PLAN_ID.
	 */
	public const PLAN_ID = '74500';

	/**
	 * The product's PUBLIC key (`pk_…`). It is an identifier sent in the clear with every
	 * SDK request and ships in every copy. Overridable with STEDICA_CRM_FS_PUBLIC_KEY, which
	 * is how a sandbox key is tested. The secret key (`sk_…`) never belongs here: the SDK
	 * reads it only from a wp-config constant.
	 */
	public const PUBLIC_KEY = 'pk_acd336e394207a60944461caa7e28';

	/**
	 * The premium package's basename. The folder carries the suffix and the file does not;
	 * Freemius matches it as an exact string, and tools/build-premium.sh checks it against
	 * the premium package it builds.
	 */
	public const PREMIUM_BASENAME = 'stedica-crm-premium/stedica-crm.php';

	/**
	 * Trial length in days, no payment method. Must match the plan in the Freemius
	 * dashboard, which decides what actually happens.
	 */
	public const TRIAL_DAYS = 7;

	/**
	 * The query argument that marks the CRM page's address as the SDK's licence and
	 * opt-in page. Without it, the address shows the CRM.
	 */
	public const LICENCE_ARG = 'stedica-crm-licence';

	/**
	 * The started instance, or null.
	 *
	 * @var \Freemius|null
	 */
	private static ?\Freemius $fs = null;

	/**
	 * Why the SDK failed to start, if it did.
	 *
	 * @var string
	 */
	private static string $error = '';

	/**
	 * Starts the SDK. Called at file load, as Freemius requires, so its activation hooks
	 * attach to the plugin's main file.
	 */
	public static function init(): void {
		if ( null !== self::$fs || '' === self::product_id() || '' === self::public_key() ) {
			// Never start without a product and a key: the SDK throws an uncaught
			// exception at init, and the whole site answers 500 (seen with Stedica LMS).
			return;
		}
		$sdk = STEDICA_CRM_DIR . 'vendor/freemius/start.php';
		if ( ! is_readable( $sdk ) ) {
			return;
		}
		require_once $sdk;
		if ( ! function_exists( 'fs_dynamic_init' ) ) {
			return;
		}

		try {
			$fs = fs_dynamic_init(
				array(
					'id'                  => self::product_id(),
					'slug'                => 'stedica-crm',
					'type'                => 'plugin',
					'public_key'          => self::public_key(),
					// Must stay false: the SDK reads parallel_activation only while it is
					// false, and raises it itself once the premium package is active.
					'is_premium'          => false,
					'is_premium_only'     => false,
					'has_premium_version' => true,
					'premium_suffix'      => 'Premium',
					'has_addons'          => false,
					'has_paid_plans'      => true,
					'is_org_compliant'    => true,
					// Usable without opting in: the opt-in becomes a dismissible notice
					// instead of a connect screen in place of the CRM (Guideline 7).
					'anonymous_mode'      => true,
					'enable_anonymous'    => true,
					// The premium package runs beside this one instead of replacing it. This
					// also stops the SDK deactivating one plugin when the other activates.
					'parallel_activation' => array(
						'enabled'                  => true,
						'premium_version_basename' => self::PREMIUM_BASENAME,
					),
					'trial'               => array(
						'days'               => self::TRIAL_DAYS,
						'is_require_payment' => false,
					),
					'menu'                => array(
						'slug'           => Admin_Menu::SLUG,
						// The licence form takes over only the licence URL below, never the
						// CRM's own page (decided by Stedica, 5 Nov 2026).
						'override_exact' => true,
						'account'        => true,
						'contact'        => true,
						'support'        => false,
						'pricing'        => true,
					),
				)
			);
		} catch ( \Throwable $e ) {
			// Licensing is a convenience; the customer's site staying up is not. The CRM
			// carries on, and the failure is shown on the Plugins screen only.
			self::$error = $e->getMessage();
			add_action( 'admin_notices', array( self::class, 'failure_notice' ) );
			return;
		}

		// The SDK's own trial promotion is a site-wide notice that returns every 30 days
		// after it is dismissed (Guideline 11). The Upgrade item still reaches the trial.
		$fs->add_filter( 'show_trial', '__return_false' );
		// Nor any other promotion the SDK can raise outside the CRM's own pages.
		$fs->add_filter( 'show_affiliate_program_notice', '__return_false' );
		$fs->add_filter( 'show_customizer_upsell', '__return_false' );
		// With override_exact, the SDK shows its licence and opt-in forms only on the
		// activation URL. Without the extra argument that URL is the CRM's page itself, and
		// installing Premium would hide the whole CRM until a key was entered.
		$fs->add_filter(
			'connect_url',
			static function ( $url ): string {
				return add_query_arg( self::LICENCE_ARG, '1', (string) $url );
			}
		);
		$fs->add_filter(
			'plugin_icon',
			static function (): string {
				return STEDICA_CRM_DIR . Admin_Menu::ICON;
			}
		);
		if ( '' !== self::checkout_url() ) {
			// Hosted checkout: the SDK's in-admin pricing page rendered blank on two
			// Stedica sites.
			$fs->add_filter(
				'pricing_url',
				static function (): string {
					return self::checkout_url();
				}
			);
		}

		self::$fs = $fs;
		do_action( 'stedica_crm_fs_loaded' );
	}

	/**
	 * The started instance, or null when the SDK is not configured or failed to start.
	 */
	public static function instance(): ?\Freemius {
		return self::$fs;
	}

	/**
	 * Hosted checkout for the paid plan, starting the 7-day free trial.
	 */
	public static function checkout_url(): string {
		$plan = self::constant_or( 'STEDICA_CRM_FS_PLAN_ID', self::PLAN_ID );
		if ( '' === self::product_id() || '' === $plan ) {
			return '';
		}
		$url = sprintf( 'https://checkout.freemius.com/plugin/%s/plan/%s/', rawurlencode( self::product_id() ), rawurlencode( $plan ) );
		return (string) apply_filters( 'stedica_crm_checkout_url', add_query_arg( 'trial', 'free', $url ) );
	}

	/**
	 * The product ID in use.
	 */
	public static function product_id(): string {
		return self::constant_or( 'STEDICA_CRM_FS_ID', self::PRODUCT_ID );
	}

	/**
	 * The public key in use.
	 */
	public static function public_key(): string {
		return self::constant_or( 'STEDICA_CRM_FS_PUBLIC_KEY', self::PUBLIC_KEY );
	}

	/**
	 * Says, on the Plugins screen and to people who manage plugins, that the SDK did not
	 * start and that the CRM is running.
	 */
	public static function failure_notice(): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'plugins' !== $screen->id ) {
			return;
		}
		printf(
			'<div class="notice notice-warning"><p>%s</p><p><code>%s</code></p></div>',
			esc_html__( 'Stedica CRM: the Freemius SDK could not start. The CRM is running normally.', 'stedica-crm' ),
			esc_html( self::$error )
		);
	}

	/**
	 * A wp-config constant when it is a string, else the default.
	 *
	 * @param string $name     Constant name.
	 * @param string $fallback Value when the constant is not defined.
	 */
	private static function constant_or( string $name, string $fallback ): string {
		$value = defined( $name ) ? constant( $name ) : $fallback;
		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}
}
