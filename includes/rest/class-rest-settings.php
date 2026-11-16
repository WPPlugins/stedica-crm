<?php
/**
 * /settings.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\REST;

use Stedica\CRM\App\App_Shell;
use Stedica\CRM\Core\Pipelines;
use Stedica\CRM\Core\Settings;
use Stedica\CRM\Security\Capabilities;
use Stedica\CRM\Tracking\Tracking;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and saves plugin settings.
 */
final class Rest_Settings extends Rest_Controller {

	/**
	 * Registers /settings.
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/settings',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_settings' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::MANAGE_SETTINGS ),
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_settings' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::MANAGE_SETTINGS ),
					'args'                => array(
						'app_slug'                 => array(
							'type'      => 'string',
							'pattern'   => '^[a-z0-9-]{1,40}$',
							'minLength' => 1,
						),
						'sales_sees_own_only'      => array( 'type' => 'boolean' ),
						'delete_data_on_uninstall' => array( 'type' => 'boolean' ),
						'audit_retention_days'     => array(
							'type'    => 'integer',
							'minimum' => 7,
							'maximum' => 3650,
						),
						'currency'                 => array(
							'type'    => 'string',
							'pattern' => '^[A-Za-z]{3}$',
						),
						'deal_stalled_days'        => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 365,
						),
						'push_reminders'           => array( 'type' => 'boolean' ),
						'company_logos'            => array( 'type' => 'boolean' ),
						'registry_companies_house' => array( 'type' => 'boolean' ),
						'registry_gleif'           => array( 'type' => 'boolean' ),
						'registry_sec'             => array( 'type' => 'boolean' ),
						'registry_sirene'          => array( 'type' => 'boolean' ),
						'quality_mx'               => array( 'type' => 'boolean' ),
						'tracking_enabled'         => array( 'type' => 'boolean' ),
						'tracking_uk_exemption'    => array( 'type' => 'boolean' ),
						'tracking_anonymous_days'  => array(
							'type'    => 'integer',
							'minimum' => 7,
							'maximum' => 730,
						),
						'tracking_identified_days' => array(
							'type'    => 'integer',
							'minimum' => 30,
							'maximum' => 1095,
						),
						'lost_reasons'             => array(
							'type'     => 'array',
							'items'    => array(
								'type'      => 'string',
								'maxLength' => 100,
							),
							'maxItems' => 30,
						),
					),
				),
			)
		);
	}

	/**
	 * Every setting, plus the app address they produce.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function get_settings( $request ) {
		return rest_ensure_response( $this->payload( Settings::all() ) );
	}

	/**
	 * Saves the sent settings.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_settings( $request ) {
		$changes = array();
		foreach ( array_keys( Settings::defaults() ) as $key ) {
			if ( $request->has_param( $key ) ) {
				$changes[ $key ] = $request->get_param( $key );
			}
		}
		if ( isset( $changes['app_slug'] ) && Settings::get( 'app_slug' ) !== $changes['app_slug'] && self::slug_taken( (string) $changes['app_slug'] ) ) {
			return new WP_Error( 'stedica_crm_slug_taken', __( 'That address is already used on your site. Choose another one.', 'stedica-crm' ), array( 'status' => 400 ) );
		}
		return rest_ensure_response( $this->payload( Settings::update( $changes ) ) );
	}

	/**
	 * Whether an app address would hide something the site already serves there: a page, a
	 * post, a product, or one of WordPress's own paths.
	 *
	 * @param string $slug Proposed address.
	 */
	private static function slug_taken( string $slug ): bool {
		$reserved = array( 'wp-admin', 'wp-content', 'wp-includes', 'wp-json', 'wp-login', 'feed', 'embed', 'page', 'comments', 'search', 'author', 'category', 'tag', 'type', 'attachment', 'shop', 'cart', 'checkout', 'my-account', 'product', 'store' );
		if ( in_array( $slug, $reserved, true ) ) {
			return true;
		}
		$types = array_values( array_diff( get_post_types( array( 'public' => true ) ), array( 'attachment' ) ) );
		return null !== get_page_by_path( $slug, OBJECT, $types );
	}

	/**
	 * Settings with the derived app URL and what the tracker can rely on here.
	 *
	 * @param array<string, mixed> $settings Settings.
	 * @return array<string, mixed>
	 */
	private function payload( array $settings ): array {
		$settings['app_url']             = App_Shell::url( (string) $settings['app_slug'] );
		$settings['lost_reasons_in_use'] = Pipelines::lost_reasons();
		$settings['tracking_status']     = Tracking::status();
		$settings['registries']          = \Stedica\CRM\Companies\Registries::enabled();
		return $settings;
	}
}
