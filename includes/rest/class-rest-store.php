<?php
/**
 * /store, /contacts/{id}/orders, /cart.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\REST;

use Stedica\CRM\Commerce\Carts;
use Stedica\CRM\Commerce\Orders;
use Stedica\CRM\Commerce\Rfm;
use Stedica\CRM\Commerce\Woo;
use Stedica\CRM\Integrations\Adapters\Edd;
use Stedica\CRM\Integrations\Integrations;
use Stedica\CRM\Core\Rate_Limit;
use Stedica\CRM\Core\Settings;
use Stedica\CRM\DB\Repo_Contacts;
use Stedica\CRM\Security\Capabilities;
use Stedica\CRM\Security\Scope;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Report readers see the store overview and RFM; carts hold shoppers' emails, so the list
 * needs the "see all records" capability; settings managers change the sync and start the
 * import. The two cart endpoints are public, rate-limited, only ever touch the caller's own
 * WooCommerce session, and need that session's token from the checkout page.
 */
final class Rest_Store extends Rest_Controller {

	/**
	 * WooCommerce's capability to open an order.
	 */
	private const ORDER_CAP = 'edit_shop_orders';

	private const SETTINGS = array( 'woo_sync', 'woo_customer_stage', 'woo_deals', 'woo_deal_pipeline', 'carts_enabled', 'carts_consent', 'carts_abandon_minutes', 'carts_lost_days', 'carts_retention_days', 'carts_create_contacts', 'carts_recovery' );

	/**
	 * Registers the routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/store',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => fn() => rest_ensure_response( $this->overview() ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::VIEW_REPORTS ),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/store/settings',
			array(
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'save_settings' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::MANAGE_SETTINGS ),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/store/import',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'import' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::MANAGE_SETTINGS ),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/store/run',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => static function () {
						if ( Woo::import_status()['running'] ) {
							Woo::import_run( 5 );
						}
						return rest_ensure_response( Woo::import_status() );
					},
					'permission_callback' => fn() => $this->require_cap( Capabilities::MANAGE_SETTINGS ),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/store/carts',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'carts' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::VIEW_ALL ),
					'args'                => array(
						'status' => array(
							'type'    => 'string',
							'enum'    => array( '', 'active', 'abandoned', 'recovered', 'converted', 'lost' ),
							'default' => '',
						),
						'page'   => array(
							'type'    => 'integer',
							'minimum' => 1,
							'default' => 1,
						),
						'days'   => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 365,
							'default' => 30,
						),
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/store/products',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => fn( $request ) => rest_ensure_response(
						array(
							'products'   => array_merge( Woo::products( (string) $request['search'] ), Integrations::enabled( 'edd' ) ? Edd::products( (string) $request['search'] ) : array() ),
							'categories' => array_merge( Woo::active() ? Woo::categories() : array(), Integrations::enabled( 'edd' ) ? Edd::categories() : array() ),
						)
					),
					'permission_callback' => fn() => $this->require_cap( Capabilities::ACCESS ),
					'args'                => array(
						'search' => array(
							'type'      => 'string',
							'maxLength' => 100,
							'default'   => '',
						),
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/contacts/(?P<id>[\d]+)/orders',
			array(
				'args' => array(
					'id' => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
				),
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'contact_orders' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::ACCESS ),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/cart/capture',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'capture' ),
					// Shoppers at checkout; the callback only reads the caller's own WooCommerce session.
					'permission_callback' => '__return_true',
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/cart/forget',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => static function ( $request ) {
						$response = new WP_REST_Response( null, 204 );
						$response->header( 'Cache-Control', 'no-store, private' );
						if ( ! Carts::verify( (string) $request->get_header( 'X-Stedica-Cart' ) ) ) {
							$response->set_status( 403 );
							return $response;
						}
						Carts::opt_out();
						return $response;
					},
					// Anyone may stop their own cart being saved.
					'permission_callback' => '__return_true',
				),
			)
		);
	}

	/**
	 * Saves store settings.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function save_settings( $request ) {
		$changes = array();
		foreach ( self::SETTINGS as $key ) {
			if ( $request->has_param( $key ) ) {
				$changes[ $key ] = $request->get_param( $key );
			}
		}
		Settings::update( $changes );
		if ( ! Settings::get( 'carts_enabled' ) ) {
			Carts::unschedule();
		}
		return rest_ensure_response( $this->overview() );
	}

	/**
	 * Starts importing past orders.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function import( $request ) {
		if ( ! Woo::active() || ! Settings::get( 'woo_sync' ) ) {
			return new WP_Error( 'stedica_crm_store_off', __( 'Turn on the WooCommerce sync first.', 'stedica-crm' ), array( 'status' => 400 ) );
		}
		Woo::import_start();
		return rest_ensure_response( Woo::import_status() );
	}

	/**
	 * Carts and their figures.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function carts( $request ) {
		$list = Carts::list( (string) $request['status'], (int) $request['page'] );
		foreach ( $list['items'] as &$cart ) {
			foreach ( array( 'created_at', 'updated_at', 'abandoned_at', 'closed_at' ) as $field ) {
				$cart[ $field ] = $this->rfc3339( $cart[ $field ] );
			}
		}
		unset( $cart );
		return rest_ensure_response( $list + array( 'stats' => Carts::stats( (int) $request['days'] ) ) );
	}

	/**
	 * A contact's orders and carts.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function contact_orders( $request ) {
		$contact = Repo_Contacts::find( (int) $request['id'], Scope::current() );
		if ( null === $contact ) {
			return new WP_Error( 'stedica_crm_not_found', __( 'That record does not exist or you cannot see it.', 'stedica-crm' ), array( 'status' => 404 ) );
		}
		$orders                   = Orders::for_contact( (int) $contact['id'] );
		$orders['first_order_at'] = $this->rfc3339( $orders['first_order_at'] );
		$orders['last_order_at']  = $this->rfc3339( $orders['last_order_at'] );
		foreach ( $orders['orders'] as &$order ) {
			$order['ordered_at'] = $this->rfc3339( $order['ordered_at'] );
			$order['edit_url']   = '';
			// An order from an outside store has no edit screen here.
			if ( Orders::is_local( (string) $order['source'] ) && current_user_can( 'edd' === $order['source'] ? 'edit_shop_payments' : self::ORDER_CAP ) ) {
				$order['edit_url'] = self::edit_url( (int) $order['order_id'], (string) $order['source'] );
			}
		}
		unset( $order );
		$carts = Carts::for_contact( (int) $contact['id'], (string) $contact['email'] );
		foreach ( $carts as &$cart ) {
			foreach ( array( 'created_at', 'updated_at', 'abandoned_at', 'closed_at' ) as $field ) {
				$cart[ $field ] = $this->rfc3339( $cart[ $field ] );
			}
		}
		unset( $cart );
		return rest_ensure_response( $orders + array( 'carts' => $carts ) );
	}

	/**
	 * Saves the caller's cart from the checkout page.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function capture( $request ) {
		$response = new WP_REST_Response( null, 200 );
		$response->header( 'Cache-Control', 'no-store, private' );
		if ( strlen( (string) $request->get_body() ) > 2048 ) {
			$response->set_status( 413 );
			return $response;
		}
		// The same pace as forms: each capture can add a contact.
		if ( ! Rate_Limit::allow( 'cart-capture', 5, MINUTE_IN_SECONDS ) || ! Rate_Limit::allow( 'cart-capture-hour', 30, HOUR_IN_SECONDS ) ) {
			$response->set_status( 429 );
			return $response;
		}
		if ( ! Carts::verify( (string) $request->get_header( 'X-Stedica-Cart' ) ) ) {
			$response->set_status( 403 );
			return $response;
		}
		$params = (array) $request->get_json_params();
		$email  = is_scalar( $params['email'] ?? null ) ? (string) $params['email'] : '';
		$response->set_data( array( 'status' => Carts::capture( $email, ! empty( $params['consent'] ), ! empty( $params['gpc'] ) ) ) );
		return $response;
	}

	/**
	 * Everything the Store screen shows.
	 *
	 * @return array<string, mixed>
	 */
	private function overview(): array {
		$settings = array();
		foreach ( self::SETTINGS as $key ) {
			$settings[ $key ] = Settings::get( $key );
		}
		$scope = Scope::current()->where();
		$rfm   = Rfm::overview( $scope );
		return array(
			'active'     => Woo::active(),
			'edd'        => Integrations::enabled( 'edd' ),
			'settings'   => $settings,
			'import'     => Woo::import_status(),
			'edd_import' => Integrations::enabled( 'edd' ) ? Edd::import_status() : null,
			'totals'     => Orders::totals( $scope ),
			'grid'       => (object) $rfm['grid'],
			'segments'   => $rfm['segments'],
			'currency'   => self::currency(),
		);
	}

	/**
	 * The store's currency: WooCommerce's, else Easy Digital Downloads', else the CRM's.
	 */
	private static function currency(): string {
		if ( Woo::active() && function_exists( 'get_woocommerce_currency' ) ) {
			return (string) get_woocommerce_currency();
		}
		if ( Integrations::enabled( 'edd' ) && function_exists( 'edd_get_currency' ) ) {
			return (string) edd_get_currency();
		}
		return (string) Settings::get( 'currency' );
	}

	/**
	 * The store's edit screen for an order: WooCommerce in either order storage, or Easy
	 * Digital Downloads. Empty when the store that took the order is no longer active.
	 *
	 * @param int    $order_id Store order id.
	 * @param string $source   The store that took it.
	 */
	private static function edit_url( int $order_id, string $source ): string {
		if ( 'edd' === $source ) {
			return function_exists( 'edd_get_admin_url' ) ? (string) edd_get_admin_url(
				array(
					'page' => 'edd-payment-history',
					'view' => 'view-order-details',
					'id'   => $order_id,
				)
			) : '';
		}
		if ( ! Woo::active() ) {
			return '';
		}
		if ( class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) ) {
			return (string) \Automattic\WooCommerce\Utilities\OrderUtil::get_order_admin_edit_url( $order_id );
		}
		return admin_url( 'post.php?post=' . $order_id . '&action=edit' );
	}
}
