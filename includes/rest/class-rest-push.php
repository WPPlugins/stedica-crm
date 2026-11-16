<?php
/**
 * /push.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\REST;

use Stedica\CRM\App\App_Shell;
use Stedica\CRM\Core\Rate_Limit;
use Stedica\CRM\Push\Push;
use Stedica\CRM\Security\Capabilities;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Each person's devices for push reminders, and when to be reminded. Anyone with CRM access
 * manages their own; nobody sees anyone else's.
 */
final class Rest_Push extends Rest_Controller {

	/**
	 * Registers the routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/push',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_state' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::ACCESS ),
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_preferences' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::ACCESS ),
					'args'                => array(
						'lead' => array(
							'type'     => 'integer',
							'enum'     => Push::LEADS,
							'required' => true,
						),
					),
				),
			)
		);
		$endpoint = array(
			'type'      => 'string',
			'format'    => 'uri',
			'maxLength' => 2000,
			'required'  => true,
		);
		register_rest_route(
			$this->namespace,
			'/push/subscriptions',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'subscribe' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::ACCESS ),
					'args'                => array(
						'endpoint' => $endpoint,
						'keys'     => array(
							'type'       => 'object',
							'required'   => true,
							'properties' => array(
								'p256dh' => array(
									'type'      => 'string',
									'maxLength' => 200,
									'required'  => true,
								),
								'auth'   => array(
									'type'      => 'string',
									'maxLength' => 100,
									'required'  => true,
								),
							),
						),
						'device'   => array(
							'type'      => 'string',
							'maxLength' => 100,
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'unsubscribe' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::ACCESS ),
					'args'                => array( 'endpoint' => $endpoint ),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/push/test',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'test' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::ACCESS ),
				),
			)
		);
	}

	/**
	 * Whether push is on, the key to subscribe with, the lead time and the user's devices.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function get_state( $request ): WP_REST_Response {
		unset( $request );
		$user = get_current_user_id();
		return rest_ensure_response(
			array(
				'enabled'    => Push::enabled(),
				'public_key' => Push::enabled() ? Push::public_key() : '',
				'lead'       => Push::lead( $user ),
				'devices'    => array_map(
					fn( array $device ) => array(
						'id'           => (int) $device['id'],
						'endpoint'     => (string) $device['endpoint'],
						'device'       => (string) $device['device'],
						'created_at'   => $this->rfc3339( $device['created_at'] ),
						'last_used_at' => $this->rfc3339( $device['last_used_at'] ),
					),
					Push::devices( $user )
				),
			)
		);
	}

	/**
	 * Saves when to be reminded.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function update_preferences( $request ): WP_REST_Response {
		update_user_meta( get_current_user_id(), Push::LEAD_META, (int) $request['lead'] );
		return $this->get_state( $request );
	}

	/**
	 * Saves this device.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function subscribe( $request ) {
		$keys = (array) $request['keys'];
		$id   = Push::subscribe( get_current_user_id(), (string) $request['endpoint'], (string) ( $keys['p256dh'] ?? '' ), (string) ( $keys['auth'] ?? '' ), (string) $request['device'] );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$response = $this->get_state( $request );
		$response->set_status( 201 );
		return $response;
	}

	/**
	 * Forgets this device.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function unsubscribe( $request ): WP_REST_Response {
		Push::unsubscribe( get_current_user_id(), (string) $request['endpoint'] );
		return $this->get_state( $request );
	}

	/**
	 * Sends a test notification to the user's devices.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function test( $request ) {
		unset( $request );
		if ( ! Push::enabled() ) {
			return new WP_Error( 'stedica_crm_push_off', __( 'Push reminders are turned off for this site.', 'stedica-crm' ), array( 'status' => 400 ) );
		}
		if ( ! Rate_Limit::allow( 'push-test-' . get_current_user_id(), 10, HOUR_IN_SECONDS ) ) {
			return new WP_Error( 'stedica_crm_rate_limited', __( 'Too many tries. Wait a little and try again.', 'stedica-crm' ), array( 'status' => 429 ) );
		}
		return rest_ensure_response(
			Push::notify(
				get_current_user_id(),
				array(
					'title' => __( 'Reminders work', 'stedica-crm' ),
					'body'  => __( 'This device will remind you of tasks as they come due.', 'stedica-crm' ),
					'url'   => App_Shell::url() . '#/tasks',
					'tag'   => 'stedica-crm-test',
				)
			)
		);
	}
}
